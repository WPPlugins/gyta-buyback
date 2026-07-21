<?php
/**
 * EasyPost SDK Client Wrapper
 *
 * Abstraction layer between the plugin and the EasyPost PHP SDK.
 * Attempts to use the official SDK first; gracefully falls back
 * to legacy wp_remote_post() calls if the SDK is unavailable.
 *
 * @package GytaBuyBack
 * @since 1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_EasyPost_Client {

    /** @var \EasyPost\EasyPostClient|null */
    private $client = null;

    /** @var bool Whether the SDK is available and initialized */
    private $use_sdk = false;

    /** @var string EasyPost API key */
    private $api_key = '';

    /**
     * Constructor — attempt to initialize the SDK.
     *
     * @param string|null $api_key Optional override; defaults to saved option.
     */
    public function __construct( $api_key = null ) {
        $this->api_key = $api_key ?: get_option( 'wcpti_settings_easypost_api_key', '' );

        if ( empty( $this->api_key ) ) {
            return;
        }

        if ( class_exists( '\EasyPost\EasyPostClient' ) ) {
            try {
                /**
                 * Filter the EasyPost SDK request timeout, in seconds.
                 *
                 * The SDK default (60s) is fine for background work but far too
                 * long inside checkout: a slow EasyPost would hold the customer
                 * on a spinner and risk the request being killed mid-purchase.
                 * includes/payment_methods.php lowers this during checkout and
                 * falls back to an async retry.
                 *
                 * @param float $timeout Seconds.
                 */
                $timeout       = (float) apply_filters( 'wcpti_easypost_timeout', 60.0 );
                $this->client  = new \EasyPost\EasyPostClient( $this->api_key, $timeout );
                $this->use_sdk = true;
                WCPTI_Logger::debug( 'EasyPost SDK initialized successfully.' );
            } catch ( \Exception $e ) {
                WCPTI_Logger::warning( 'EasyPost SDK init failed, using legacy API: ' . $e->getMessage() );
                $this->use_sdk = false;
            }
        } else {
            WCPTI_Logger::debug( 'EasyPost SDK not available, using legacy API.' );
        }

        /**
         * Support escape hatch: force the raw REST fallback even when the SDK
         * is present — `add_filter( 'wcpti_easypost_force_legacy', '__return_true' )`.
         * Useful when a host's cURL/OpenSSL stack fights the SDK, and as the
         * seam our test harness uses to intercept label traffic.
         *
         * @param bool $force Default false.
         */
        if ( apply_filters( 'wcpti_easypost_force_legacy', false ) ) {
            $this->use_sdk = false;
        }
    }

    /**
     * Check whether the SDK is active.
     *
     * @return bool
     */
    public function is_sdk_active() {
        return $this->use_sdk;
    }

    /**
     * Get the underlying EasyPost SDK client.
     * Used by batch operations (scan forms, etc.) that need direct SDK access.
     *
     * @return \EasyPost\EasyPostClient|null
     */
    public function get_client() {
        return $this->client;
    }

    /**
     * Detect whether a test key or production key is being used.
     *
     * @return string 'test', 'production', or 'unknown'
     */
    public function get_key_mode() {
        if ( empty( $this->api_key ) ) {
            return 'unknown';
        }
        if ( str_starts_with( $this->api_key, 'EZTK' ) ) {
            return 'test';
        }
        if ( str_starts_with( $this->api_key, 'EZAK' ) ) {
            return 'production';
        }
        return 'unknown';
    }

    /**
     * Convert an EasyPost SDK object to a plain array.
     *
     * The SDK objects have private properties that don't serialize via json_encode(),
     * but they provide a __toArray() method.
     *
     * @param mixed $obj EasyPost object or any value.
     * @return array|mixed Plain array if SDK object, otherwise the original value.
     */
    private function ep_to_array( $obj ) {
        if ( is_object( $obj ) && method_exists( $obj, '__toArray' ) ) {
            return $obj->__toArray();
        }
        if ( is_object( $obj ) ) {
            return (array) $obj;
        }
        return $obj;
    }

    // ─── Address Validation ──────────────────────────────────

    /**
     * Validate an address via EasyPost.
     *
     * @param array $address_params Address fields (street1, city, state, zip, country, phone).
     * @return array ['success' => bool, 'message' => string|array, 'response' => string]
     */
    public function validate_address( $address_params ) {
        if ( $this->use_sdk ) {
            return $this->validate_address_sdk( $address_params );
        }
        return $this->validate_address_legacy( $address_params );
    }

    /**
     * SDK-based address validation.
     */
    private function validate_address_sdk( $params ) {
        try {
            $address = $this->client->address->create( array_merge( $params, array( 'verify' => array( 'delivery' ) ) ) );

            $response_json = json_encode( $address );

            if ( isset( $address->verifications->delivery->success ) && $address->verifications->delivery->success === true ) {
                return array(
                    'success'  => true,
                    'message'  => (array) $address->verifications,
                    'response' => $response_json,
                );
            }

            // Collect error messages
            $messages = array();
            if ( isset( $address->verifications->delivery->errors ) && is_array( $address->verifications->delivery->errors ) ) {
                foreach ( $address->verifications->delivery->errors as $err ) {
                    $messages[] = isset( $err->message ) ? $err->message : (string) $err;
                }
            }

            return array(
                'success'  => false,
                'message'  => ! empty( $messages ) ? $messages : (array) $address->verifications,
                'response' => $response_json,
            );
        } catch ( \EasyPost\Exception\Api\ApiException $e ) {
            WCPTI_Logger::error( 'EasyPost SDK address validation error: ' . $e->getMessage() );
            return array( 'success' => false, 'message' => $e->getMessage() );
        } catch ( \Exception $e ) {
            WCPTI_Logger::error( 'EasyPost address validation exception: ' . $e->getMessage() );
            // Fall back to legacy
            return $this->validate_address_legacy( $params );
        }
    }

    /**
     * Legacy wp_remote_post address validation (preserved from original code).
     */
    private function validate_address_legacy( $params ) {
        $url      = 'https://api.easypost.com/v2/addresses';
        $response = wp_remote_post( $url, array(
            'method'  => 'POST',
            // Explicit: WP defaults to 5s, which is shorter than EasyPost's
            // label purchase routinely takes — a timeout there looks like a
            // failure even though the postage was bought and charged.
            'timeout' => 30,
            'body'    => wp_json_encode( array( 'address' => $params, 'verify' => 'delivery' ) ),
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $this->api_key ),
                'Content-Type'  => 'application/json',
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            return array( 'success' => false, 'message' => $response->get_error_message() );
        }

        $body      = wp_remote_retrieve_body( $response );
        $jresponse = json_decode( $body, true );

        if ( is_array( $jresponse ) && isset( $jresponse['verifications']['delivery'] ) ) {
            $delivery = $jresponse['verifications']['delivery'];
            if ( $delivery['success'] === true ) {
                return array( 'success' => true, 'message' => $jresponse['verifications'], 'response' => $body );
            } elseif ( is_array( $delivery['errors'] ) ) {
                $messages = array();
                foreach ( $delivery['errors'] as $jerror ) {
                    $messages[] = $jerror['message'];
                }
                return array( 'success' => false, 'message' => $messages, 'response' => $body );
            } else {
                return array( 'success' => false, 'message' => $jresponse['verifications'], 'response' => $body );
            }
        }

        return array( 'success' => false, 'message' => isset( $jresponse['verifications'] ) ? $jresponse['verifications'] : 'Unknown error', 'response' => $body );
    }

    // ─── Shipment Create + Buy ───────────────────────────────

    /**
     * Create a shipment and buy it at the best rate.
     *
     * @param array $shipment_data {
     *     @type array  $to_address     Destination address fields.
     *     @type array  $from_address   Origin (customer) address fields.
     *     @type array  $parcel         Parcel dimensions/weight.
     *     @type array  $options        EasyPost options (print_custom_1, label_format, etc.).
     *     @type string $carrier        Preferred carrier (e.g., 'usps').
     *     @type string $service        Preferred service (e.g., 'Priority').
     *     @type float  $insurance      Optional insurance amount.
     * }
     * @param WC_Order $order          WooCommerce order object for meta storage.
     * @return array ['success' => bool, 'shipment' => array|null, 'error' => string|null]
     */
    /**
     * Meta namespace for the CURRENT shipment call: '' = the legacy inbound
     * key set (including the two historical non-underscore keys), 'return' or
     * 'kit' = a fully private `_wcpti_easypost_{ns}_*` key set so a second
     * shipment on the same order never collides with the inbound one.
     *
     * @var string
     */
    private $meta_ns = '';

    /**
     * Map a meta-key suffix into the active namespace.
     *
     * @param string $suffix Key suffix (e.g. 'tracking_code').
     * @return string Full meta key.
     */
    private function mk( $suffix ) {
        if ( '' === $this->meta_ns ) {
            // Exact legacy keys — including the two public (no underscore)
            // quirks that existing installs already carry.
            if ( 'selected_rate' === $suffix || 'postage_label' === $suffix ) {
                return 'wcpti_easypost_' . $suffix;
            }
            return '_wcpti_easypost_' . $suffix;
        }
        return '_wcpti_easypost_' . $this->meta_ns . '_' . $suffix;
    }

    /**
     * Carriers EasyPost will issue a `label_qr_code` form for.
     *
     * Verified live against the API — buying with any other carrier returns
     * "Label QR codes can only be generated for USPS, CanadaPost, Evri, and UPS
     * shipments". Note UPSDAP (UPS Digital Access Program, frequently the
     * cheapest rate) is a DISTINCT carrier that EasyPost does NOT accept here,
     * which is why it must be listed explicitly rather than matched by prefix.
     *
     * @return string[] Lowercased carrier names.
     */
    public static function qr_capable_carriers() {
        /**
         * Filter the carriers considered QR-capable.
         *
         * @param string[] $carriers Lowercased carrier names.
         */
        return array_map( 'strtolower', (array) apply_filters(
            'wcpti_qr_capable_carriers',
            array( 'USPS', 'CanadaPost', 'Evri', 'UPS' )
        ) );
    }

    /**
     * Is a carrier able to produce a QR drop-off code?
     *
     * @param string $carrier Carrier name from a rate.
     * @return bool
     */
    public static function carrier_supports_qr( $carrier ) {
        return in_array( strtolower( (string) $carrier ), self::qr_capable_carriers(), true );
    }

    /**
     * Generate a QR drop-off code for the order's INBOUND shipment (Pro).
     *
     * Runtime self-probe: EasyPost's `label_qr_code` form type is carrier/
     * account dependent, so this tries once per shipment and records the
     * outcome (`_wcpti_easypost_qr_supported` yes|no). Failures are informational
     * — never customer-facing errors, the printed label always works.
     *
     * @param WC_Order $order Order carrying legacy-namespace shipment meta.
     * @return array { success: bool, url?: string }
     */
    public function generate_qr_form( $order ) {
        $shipment_id = (string) $order->get_meta( '_wcpti_easypost_shipment_id' );
        if ( '' === $shipment_id ) {
            return array( 'success' => false );
        }
        try {
            if ( $this->use_sdk && $this->client ) {
                $shipment = $this->client->shipment->generateForm( $shipment_id, 'label_qr_code' );
                $forms    = isset( $shipment->forms ) ? $shipment->forms : array();
            } else {
                $response = wp_remote_post(
                    'https://api.easypost.com/v2/shipments/' . rawurlencode( $shipment_id ) . '/forms',
                    array(
                        'timeout' => 30,
                    'body'    => wp_json_encode( array( 'form' => array( 'type' => 'label_qr_code' ) ) ),
                        'headers' => array(
                            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
                            'Authorization' => 'Basic ' . base64_encode( $this->api_key ),
                            'Content-Type'  => 'application/json',
                        ),
                    )
                );
                if ( is_wp_error( $response ) ) {
                    return array( 'success' => false );
                }
                $body  = json_decode( wp_remote_retrieve_body( $response ), false );
                $forms = isset( $body->forms ) ? $body->forms : array();
            }
            foreach ( (array) $forms as $form ) {
                $type = is_object( $form ) ? ( isset( $form->form_type ) ? $form->form_type : '' ) : ( isset( $form['form_type'] ) ? $form['form_type'] : '' );
                $url  = is_object( $form ) ? ( isset( $form->form_url ) ? $form->form_url : '' ) : ( isset( $form['form_url'] ) ? $form['form_url'] : '' );
                $fid  = is_object( $form ) ? ( isset( $form->id ) ? $form->id : '' ) : ( isset( $form['id'] ) ? $form['id'] : '' );
                if ( 'label_qr_code' === $type && '' !== $url ) {
                    $order->update_meta_data( '_wcpti_easypost_qr_form_url', $url );
                    $order->update_meta_data( '_wcpti_easypost_qr_form_id', $fid );
                    $order->update_meta_data( '_wcpti_easypost_qr_supported', 'yes' );
                    $order->save();
                    WCPTI_Logger::info( 'EasyPost QR code generated for order #' . $order->get_id() );
                    return array( 'success' => true, 'url' => $url );
                }
            }
            $order->update_meta_data( '_wcpti_easypost_qr_supported', 'no' );
            $order->save();
            WCPTI_Logger::info( 'EasyPost QR code not available for order #' . $order->get_id() . ' (carrier/account does not support label_qr_code)' );
        } catch ( \Exception $e ) {
            $order->update_meta_data( '_wcpti_easypost_qr_supported', 'no' );
            $order->save();
            WCPTI_Logger::info( 'EasyPost QR probe failed gracefully for order #' . $order->get_id() . ': ' . $e->getMessage() );
        }
        return array( 'success' => false );
    }

    public function create_and_buy_shipment( $shipment_data, $order, $meta_ns = '' ) {
        $this->meta_ns = in_array( $meta_ns, array( 'return', 'kit' ), true ) ? $meta_ns : '';
        if ( $this->use_sdk ) {
            $result = $this->create_and_buy_shipment_sdk( $shipment_data, $order );
        } else {
            $result = $this->create_and_buy_shipment_legacy( $shipment_data, $order );
        }
        $this->meta_ns = '';
        return $result;
    }

    /**
     * SDK-based shipment creation and purchase.
     */
    private function create_and_buy_shipment_sdk( $data, $order ) {
        try {
            // Build shipment params
            $shipment_params = array(
                'to_address'     => $data['to_address'],
                'from_address'   => $data['from_address'],
                'return_address' => $data['from_address'],
                'parcel'         => $data['parcel'],
                'options'        => isset( $data['options'] ) ? $data['options'] : array(),
            );

            // Log the request
            $order->update_meta_data( $this->mk( 'submit_body' ), wp_json_encode( array( 'shipment' => $shipment_params ) ) );
            $order->save();

            WCPTI_Logger::debug( 'EasyPost SDK: Creating shipment for order #' . $order->get_id() );

            // Create shipment
            $shipment = $this->client->shipment->create( $shipment_params );

            // Store the response
            $order->update_meta_data( $this->mk( 'response_body' ), json_encode( $shipment ) );
            $order->save();

            // Check for rates
            if ( empty( $shipment->rates ) ) {
                $error_msg = 'No rates available. Error Code 213.';
                if ( ! empty( $shipment->messages ) ) {
                    $messages = array();
                    foreach ( $shipment->messages as $msg ) {
                        if ( isset( $msg->message ) ) {
                            $messages[] = $msg->message;
                        }
                    }
                    if ( ! empty( $messages ) ) {
                        $error_msg = implode( '. ', $messages );
                    }
                }
                $order->update_meta_data( $this->mk( 'error' ), $error_msg );
                $order->update_meta_data( $this->mk( 'error_debug' ), json_encode( $shipment ) );
                $order->save();
                return array( 'success' => false, 'error' => $error_msg );
            }

            // Find the best rate
            $carrier = isset( $data['carrier'] ) ? $data['carrier'] : '';
            $service = isset( $data['service'] ) ? $data['service'] : '';
            $rate    = null;

            if ( $carrier && $service ) {
                try {
                    $rate = $shipment->lowestRate( array( $carrier ), array( $service ) );
                } catch ( \Exception $e ) {
                    // Preferred rate not found, fall back to absolute lowest
                    WCPTI_Logger::info( 'Preferred rate not found (' . $carrier . '.' . $service . '), using lowest available.' );
                    $rate = $shipment->lowestRate();
                }
            } elseif ( ! empty( $data['prefer_qr_carrier'] ) ) {
                // QR drop-off is on and the merchant pinned no carrier: take the
                // cheapest rate AMONG QR-capable carriers so the advertised "no
                // printer needed" flow actually works. Without this the absolute
                // cheapest rate is often UPSDAP, which cannot produce a QR code.
                // Disclosed in the QR setting description.
                try {
                    $rate = $shipment->lowestRate( self::qr_capable_carriers() );
                } catch ( \Exception $e ) {
                    WCPTI_Logger::info( 'No QR-capable rate available; using lowest available rate.' );
                    $rate = $shipment->lowestRate();
                }
            } else {
                $rate = $shipment->lowestRate();
            }

            // Store shipment ID before buying
            $order->update_meta_data( $this->mk( 'shipment_id' ), $shipment->id );
            $order->save();

            // Buy the shipment
            $buy_params = array( 'rate' => $rate );

            // Insurance support (Phase 4)
            if ( ! empty( $data['insurance'] ) ) {
                $buy_params['insurance'] = $data['insurance'];
            }

            $bought_shipment = $this->client->shipment->buy( $shipment->id, $buy_params );

            // Store successful results — same meta keys as legacy code
            // Use __toArray() since SDK objects don't serialize via json_encode()
            $selected_rate_array = $this->ep_to_array( $bought_shipment->selected_rate );
            $postage_label_array = $this->ep_to_array( $bought_shipment->postage_label );

            $order->update_meta_data( $this->mk( 'selected_rate' ), $selected_rate_array );
            $order->update_meta_data( $this->mk( 'postage_label' ), $postage_label_array );
            $order->update_meta_data( $this->mk( 'postage_label_png_url' ), $bought_shipment->postage_label->label_url );

            if ( ! empty( $bought_shipment->tracker ) ) {
                $tracker_array = $this->ep_to_array( $bought_shipment->tracker );
                $order->update_meta_data( $this->mk( 'tracking' ), $tracker_array );
                $order->update_meta_data( $this->mk( 'tracking_code' ), $bought_shipment->tracker->tracking_code );
            }

            $order->save();

            // Add order note with label link and tracking
            $note_parts = array();
            if ( 'return' === $this->meta_ns ) {
                $note_parts[] = __( 'Return label (store → customer) created via EasyPost.', 'gyta-buyback' );
            } elseif ( 'kit' === $this->meta_ns ) {
                $note_parts[] = __( 'Trade-in kit label (store → customer) created via EasyPost.', 'gyta-buyback' );
            } else {
                $note_parts[] = __( 'Shipping label created via EasyPost SDK.', 'gyta-buyback' );
            }
            if ( $bought_shipment->postage_label->label_url ) {
                $label_url = esc_url( $bought_shipment->postage_label->label_url );
                /* translators: 1: opening link tag, 2: closing link tag */
                $note_parts[] = sprintf( __( 'Label: %1$sDownload / Print Label%2$s', 'gyta-buyback' ), '<a href="' . $label_url . '" target="_blank">', '</a>' );
            }
            if ( ! empty( $bought_shipment->tracker ) ) {
                /* translators: %s: tracking code */
                $note_parts[] = sprintf( __( 'Tracking: %s', 'gyta-buyback' ), $bought_shipment->tracker->tracking_code );
            }
            if ( isset( $selected_rate_array['rate'] ) ) {
                /* translators: 1: rate amount, 2: carrier name, 3: service level */
                $note_parts[] = sprintf( __( 'Rate: $%1$s (%2$s %3$s)', 'gyta-buyback' ), $selected_rate_array['rate'], $selected_rate_array['carrier'], $selected_rate_array['service'] );
            }
            $order->add_order_note( implode( "\n", $note_parts ) );

            WCPTI_Logger::info( 'EasyPost SDK: Shipment purchased for order #' . $order->get_id() . ' (shipment: ' . $shipment->id . ')' );

            return array( 'success' => true, 'shipment' => $this->ep_to_array( $bought_shipment ) );

        } catch ( \EasyPost\Exception\Api\ApiException $e ) {
            $error_msg = $e->getHttpStatus() . ': ' . $e->getMessage();
            WCPTI_Logger::error( 'EasyPost SDK API error: ' . $error_msg );
            $order->update_meta_data( $this->mk( 'error' ), $error_msg );
            $order->update_meta_data( $this->mk( 'error_debug' ), array( 'code' => $e->getHttpStatus(), 'message' => $e->getMessage() ) );
            $order->save();
            return array( 'success' => false, 'error' => $error_msg );
        } catch ( \Exception $e ) {
            WCPTI_Logger::error( 'EasyPost SDK exception, falling back to legacy: ' . $e->getMessage() );
            // Graceful fallback to legacy API
            return $this->create_and_buy_shipment_legacy( $data, $order );
        }
    }

    /**
     * Legacy wp_remote_post shipment creation and purchase.
     * This is the original easypost.php logic, preserved as a fallback.
     */
    private function create_and_buy_shipment_legacy( $data, $order ) {
        $jdata = array(
            'to_address'     => $data['to_address'],
            'from_address'   => $data['from_address'],
            'return_address' => $data['from_address'],
            'parcel'         => $data['parcel'],
            'options'        => isset( $data['options'] ) ? $data['options'] : array(),
        );

        $body_array = array( 'shipment' => $jdata );
        $order->update_meta_data( $this->mk( 'submit_body' ), wp_json_encode( $body_array ) );
        $order->save();

        // Step 1: Create shipment
        $url      = 'https://api.easypost.com/v2/shipments';
        $response = wp_remote_post( $url, array(
            'method'  => 'POST',
            // Explicit: WP defaults to 5s, which is shorter than EasyPost's
            // label purchase routinely takes — a timeout there looks like a
            // failure even though the postage was bought and charged.
            'timeout' => 30,
            'body'    => wp_json_encode( $body_array ),
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $this->api_key ),
                'Content-Type'  => 'application/json',
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            $order->update_meta_data( $this->mk( 'error' ), $response->get_error_message() );
            $order->save();
            return array( 'success' => false, 'error' => $response->get_error_message() );
        }

        $body      = wp_remote_retrieve_body( $response );
        $jresponse = json_decode( $body, true );
        $order->update_meta_data( $this->mk( 'response_body' ), $body );
        $order->save();

        if ( isset( $jresponse['error'] ) ) {
            $error_display = $jresponse['error']['code'] . ': ' . $jresponse['error']['message'];
            $order->update_meta_data( $this->mk( 'error' ), $error_display );
            $order->update_meta_data( $this->mk( 'error_debug' ), $jresponse['error'] );
            $order->save();
            return array( 'success' => false, 'error' => $error_display );
        }

        if ( ! isset( $jresponse['rates'] ) || ! is_array( $jresponse['rates'] ) || count( $jresponse['rates'] ) === 0 ) {
            // Handle messages-only response
            $error_msg = 'No rates available. Error Code 213.';
            if ( isset( $jresponse['messages'] ) ) {
                $messages = array();
                foreach ( $jresponse['messages'] as $tmsg ) {
                    if ( isset( $tmsg['message'] ) ) {
                        $messages[] = $tmsg['message'];
                    }
                }
                if ( ! empty( $messages ) ) {
                    $error_msg = implode( '. ', $messages );
                }
            }
            $order->update_meta_data( $this->mk( 'error' ), $error_msg );
            $order->update_meta_data( $this->mk( 'error_debug' ), $jresponse );
            $order->save();
            return array( 'success' => false, 'error' => $error_msg );
        }

        // Step 2: Select rate
        $shipment_id = $jresponse['id'];
        $carrier     = isset( $data['carrier'] ) ? $data['carrier'] : '';
        $service     = isset( $data['service'] ) ? $data['service'] : '';
        $rate_id         = false;
        $cheapest_amount = false;
        $chosen_rate     = false;
        // Mirrors the SDK path: when QR drop-off is on and no carrier is pinned,
        // prefer the cheapest QR-CAPABLE rate so the QR flow actually works.
        $prefer_qr       = ! empty( $data['prefer_qr_carrier'] );
        $qr_rate_id      = false;
        $qr_cheapest     = false;
        $qr_chosen       = false;

        foreach ( $jresponse['rates'] as $rate ) {
            if ( $carrier && $service && strtolower( $rate['carrier'] ) === strtolower( $carrier ) && strtolower( $rate['service'] ) === strtolower( $service ) ) {
                $rate_id     = $rate['id'];
                $chosen_rate = $rate;
                break;
            }
            if ( $cheapest_amount === false || $rate['rate'] < $cheapest_amount ) {
                $cheapest_amount = $rate['rate'];
                $rate_id         = $rate['id'];
                $chosen_rate     = $rate;
            }
            if ( $prefer_qr && self::carrier_supports_qr( $rate['carrier'] )
                && ( $qr_cheapest === false || $rate['rate'] < $qr_cheapest ) ) {
                $qr_cheapest = $rate['rate'];
                $qr_rate_id  = $rate['id'];
                $qr_chosen   = $rate;
            }
        }

        // No pinned carrier + a QR-capable rate exists → take it.
        if ( $prefer_qr && ! ( $carrier && $service ) && $qr_rate_id ) {
            $rate_id     = $qr_rate_id;
            $chosen_rate = $qr_chosen;
        }

        if ( ! $rate_id ) {
            $order->update_meta_data( $this->mk( 'error' ), 'Error selecting rate. Error Code 214.' );
            $order->update_meta_data( $this->mk( 'error_debug' ), $jresponse );
            $order->save();
            return array( 'success' => false, 'error' => 'Error selecting rate. Error Code 214.' );
        }

        // Step 3: Buy shipment
        $order->update_meta_data( $this->mk( 'shipment_id' ), $shipment_id );
        $order->save();

        $buy_data = array( 'rate' => array( 'id' => $rate_id ) );
        if ( ! empty( $data['insurance'] ) ) {
            $buy_data['insurance'] = $data['insurance'];
        }

        $url      = 'https://api.easypost.com/v2/shipments/' . $shipment_id . '/buy';
        $response = wp_remote_post( $url, array(
            'method'  => 'POST',
            // Explicit: WP defaults to 5s, which is shorter than EasyPost's
            // label purchase routinely takes — a timeout there looks like a
            // failure even though the postage was bought and charged.
            'timeout' => 30,
            'body'    => wp_json_encode( $buy_data ),
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $this->api_key ),
                'Content-Type'  => 'application/json',
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            $order->update_meta_data( $this->mk( 'error' ), $response->get_error_message() );
            $order->save();
            return array( 'success' => false, 'error' => $response->get_error_message() );
        }

        $body      = wp_remote_retrieve_body( $response );
        $jresponse = json_decode( $body, true );

        if ( isset( $jresponse['error'] ) ) {
            $error_display = $jresponse['error']['code'] . ': ' . $jresponse['error']['message'];
            $order->update_meta_data( $this->mk( 'error' ), $error_display );
            $order->update_meta_data( $this->mk( 'error_debug' ), $jresponse['error'] );
            $order->save();
            return array( 'success' => false, 'error' => $error_display );
        }

        // Store results — identical meta keys as original code
        $order->update_meta_data( $this->mk( 'selected_rate' ), $jresponse['selected_rate'] );
        $order->update_meta_data( $this->mk( 'postage_label' ), $jresponse['postage_label'] );
        $order->update_meta_data( $this->mk( 'postage_label_png_url' ), $jresponse['postage_label']['label_url'] );

        if ( isset( $jresponse['tracker'] ) && is_array( $jresponse['tracker'] ) && count( $jresponse['tracker'] ) > 0 ) {
            $order->update_meta_data( $this->mk( 'tracking' ), $jresponse['tracker'] );
            $order->update_meta_data( $this->mk( 'tracking_code' ), $jresponse['tracker']['tracking_code'] );
        }

        $order->save();
        return array( 'success' => true, 'shipment' => $jresponse );
    }

    // ─── Refund Shipment (Phase 4B) ──────────────────────────

    /**
     * Refund a shipment's shipping label.
     *
     * @param string $shipment_id EasyPost shipment ID.
     * @return array ['success' => bool, 'status' => string, 'error' => string|null]
     */
    /**
     * Re-read a shipment from EasyPost.
     *
     * Used to answer "did that buy actually go through?" after a client-side
     * timeout. EasyPost may well have purchased and charged the postage before
     * our HTTP call gave up, and the only way to know is to ask.
     *
     * @param string $shipment_id EasyPost shipment id (shp_...).
     * @return object|null The shipment, or null if it cannot be retrieved.
     */
    public function retrieve_shipment( $shipment_id ) {
        $shipment_id = (string) $shipment_id;
        if ( '' === $shipment_id || ! $this->is_sdk_active() ) {
            return null;
        }
        try {
            return $this->client->shipment->retrieve( $shipment_id );
        } catch ( \Exception $e ) {
            WCPTI_Logger::warning( 'EasyPost: could not retrieve shipment ' . $shipment_id . ': ' . $e->getMessage() );
            return null;
        }
    }

    public function refund_shipment( $shipment_id ) {
        if ( $this->use_sdk ) {
            try {
                $refund = $this->client->shipment->refund( $shipment_id );
                WCPTI_Logger::info( 'Shipment refund requested: ' . $shipment_id . ' — status: ' . $refund->refund_status );
                return array(
                    'success' => true,
                    'status'  => $refund->refund_status, // 'submitted', 'refunded', 'rejected'
                );
            } catch ( \EasyPost\Exception\Api\ApiException $e ) {
                WCPTI_Logger::error( 'EasyPost refund error: ' . $e->getMessage() );
                return array( 'success' => false, 'error' => $e->getMessage() );
            }
        }

        // Legacy fallback
        $url      = 'https://api.easypost.com/v2/shipments/' . $shipment_id . '/refund';
        $response = wp_remote_post( $url, array(
            'method'  => 'POST',
            // Explicit: WP defaults to 5s, which is shorter than EasyPost's
            // label purchase routinely takes — a timeout there looks like a
            // failure even though the postage was bought and charged.
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $this->api_key ),
                'Content-Type'  => 'application/json',
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            return array( 'success' => false, 'error' => $response->get_error_message() );
        }

        $jresponse = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $jresponse['refund_status'] ) ) {
            return array( 'success' => true, 'status' => $jresponse['refund_status'] );
        }

        return array( 'success' => false, 'error' => isset( $jresponse['error'] ) ? $jresponse['error']['message'] : 'Unknown error' );
    }
}
