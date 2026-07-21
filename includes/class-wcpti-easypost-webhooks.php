<?php
/**
 * EasyPost Webhook Handler
 *
 * Registers a WP REST API endpoint to receive EasyPost webhook events
 * and processes tracker updates to automatically update order tracking data.
 *
 * @package GytaBuyBack
 * @since   2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_EasyPost_Webhooks {

    /** Option holding the timestamp the post-upgrade grace window expires. */
    const GRACE_OPTION = 'wcpti_easypost_webhook_grace_until';

    /**
     * Set once the upgrade grace window has been granted. Rotating the signing
     * secret must never buy another unsigned-webhook window.
     */
    const GRACE_USED_OPTION = 'wcpti_easypost_webhook_grace_used';

    /** How long an upgrading store may keep sending unsigned webhooks. */
    const GRACE_PERIOD = 14 * DAY_IN_SECONDS;

    /**
     * Register hooks.
     */
    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_endpoint' ) );
        // Runs on every load but writes at most once per install/upgrade.
        add_action( 'init', array( __CLASS__, 'ensure_secret' ), 5 );
    }

    /**
     * Guarantee a webhook signing secret exists.
     *
     * The endpoint refuses unsigned requests, so a store with no secret would
     * simply stop receiving tracking updates. Generating one here means both
     * fresh installs AND stores upgrading from <= 1.6.1 (where the secret was
     * optional and usually blank) end up closed by default rather than open.
     *
     * @return string The secret.
     */
    public static function ensure_secret() {
        $secret = (string) get_option( 'wcpti_settings_easypost_webhook_secret', '' );
        if ( '' !== $secret ) {
            return $secret;
        }

        $secret = wp_generate_password( 40, false );
        update_option( 'wcpti_settings_easypost_webhook_secret', $secret );

        // Is this an UPGRADE of a store that was already receiving webhooks, or
        // a fresh install? An existing EasyPost key means the former: EasyPost
        // is configured to POST here and will keep sending UNSIGNED requests
        // until the merchant pastes this secret into their EasyPost dashboard.
        // Enforcing immediately would silently stop tracking updates — and with
        // them auto-complete-on-delivery and any payout that hangs off it — with
        // nothing on screen to explain why. So we grant a grace window, warn
        // loudly, and enforce after it. A fresh install has no live webhook to
        // break and is enforced from the first request.
        // ...and only ONCE, ever. This runs every time a secret is generated, so
        // without the marker a merchant ROTATING their secret — most likely
        // because it leaked, i.e. exactly when enforcement matters most — silently
        // reopened a fresh 14-day window in which unsigned webhooks are accepted
        // again. Worse, it only did so for stores that had already completed the
        // first grace period correctly.
        if ( '' !== (string) get_option( 'wcpti_settings_easypost_api_key', '' )
            && ! get_option( self::GRACE_USED_OPTION, false ) ) {
            add_option( self::GRACE_OPTION, time() + self::GRACE_PERIOD, '', false );
            update_option( self::GRACE_USED_OPTION, time(), false );
            WCPTI_Logger::warning(
                'EasyPost webhook signing secret generated for an existing install. Unsigned webhooks '
                . 'are still accepted until ' . gmdate( 'Y-m-d', time() + self::GRACE_PERIOD )
                . ' — add the secret to your EasyPost webhook configuration before then.'
            );
        } else {
            WCPTI_Logger::info( 'EasyPost webhook signing secret generated. Add it to your EasyPost webhook configuration.' );
        }

        return $secret;
    }

    /**
     * Is this store still inside the post-upgrade grace window?
     *
     * @return bool
     */
    public static function in_grace_period() {
        $until = (int) get_option( self::GRACE_OPTION, 0 );
        return $until > 0 && time() < $until;
    }

    /** @return int Unix timestamp the grace window ends, 0 if not applicable. */
    public static function grace_ends_at() {
        return (int) get_option( self::GRACE_OPTION, 0 );
    }

    /**
     * End the grace window — called the moment a correctly signed webhook
     * arrives, because that proves the merchant has finished the job.
     */
    public static function end_grace_period() {
        if ( get_option( self::GRACE_OPTION, false ) !== false ) {
            delete_option( self::GRACE_OPTION );
            delete_option( 'wcpti_dismissed_wcpti_webhook_secret' );
            WCPTI_Logger::info( 'EasyPost webhook: signed request received — signature enforcement is now active.' );
        }
    }

    /**
     * Register the webhook endpoint.
     * URL: POST /wp-json/wcpti/v1/easypost-webhook
     */
    public static function register_endpoint() {
        register_rest_route( 'wcpti/v1', '/easypost-webhook', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'handle_webhook' ),
            'permission_callback' => '__return_true', // Public endpoint, verified by HMAC
        ) );
    }

    /**
     * Handle an incoming EasyPost webhook event.
     *
     * @param WP_REST_Request $request The request object.
     * @return WP_REST_Response
     */
    public static function handle_webhook( $request ) {
        $body    = $request->get_body();
        $payload = json_decode( $body, true );

        if ( empty( $payload ) || ! isset( $payload['description'] ) ) {
            WCPTI_Logger::warning( 'EasyPost webhook: Empty or invalid payload received.' );
            return new WP_REST_Response( array( 'error' => 'Invalid payload' ), 400 );
        }

        // Signature verification is MANDATORY. This endpoint is public
        // (permission_callback __return_true) and it moves money: a tracker
        // event can complete an order, which can trigger a real payout. The
        // order is found by TRACKING CODE, which is not a secret — it is
        // printed on the label and emailed to the customer — so an unsigned
        // request must never be trusted. A secret is auto-generated on
        // activation/upgrade (wcpti_ensure_webhook_secret), so an empty value
        // means a deliberate wipe: refuse rather than fall open.
        $webhook_secret = (string) get_option( 'wcpti_settings_easypost_webhook_secret', '' );
        if ( '' === $webhook_secret ) {
            WCPTI_Logger::error( 'EasyPost webhook rejected: no signing secret configured.' );
            return new WP_REST_Response( array( 'error' => 'Webhook not configured' ), 401 );
        }

        $signature = $request->get_header( 'X-Hmac-Signature' );
        $grace     = self::in_grace_period();

        if ( empty( $signature ) ) {
            if ( ! $grace ) {
                WCPTI_Logger::warning( 'EasyPost webhook: Missing HMAC signature.' );
                return new WP_REST_Response( array( 'error' => 'Missing signature' ), 401 );
            }
            // Inside the upgrade grace window: accept, but make the noise
            // impossible to miss in the log so this is never silent.
            WCPTI_Logger::warning(
                'EasyPost webhook ACCEPTED UNSIGNED during the upgrade grace window (ends '
                . gmdate( 'Y-m-d H:i', self::grace_ends_at() ) . ' UTC). Add the signing secret to '
                . 'your EasyPost webhook configuration — after that date unsigned requests are rejected.'
            );
        } else {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- EasyPost sends the HMAC base64-encoded.
            $expected = base64_encode( hash_hmac( 'sha256', $body, $webhook_secret, true ) );
            if ( ! hash_equals( $expected, (string) $signature ) ) {
                WCPTI_Logger::error( 'EasyPost webhook: Invalid HMAC signature.' );
                return new WP_REST_Response( array( 'error' => 'Invalid signature' ), 401 );
            }
            // A valid signature proves the merchant finished the setup.
            self::end_grace_period();
        }

        $event_type = $payload['description'];
        WCPTI_Logger::info( 'EasyPost webhook received: ' . $event_type );

        switch ( $event_type ) {
            case 'tracker.created':
            case 'tracker.updated':
                self::handle_tracker_event( $payload );
                break;

            default:
                WCPTI_Logger::debug( 'EasyPost webhook: Unhandled event type: ' . $event_type );
                break;
        }

        return new WP_REST_Response( array( 'status' => 'ok' ), 200 );
    }

    /**
     * Process a tracker event — update order tracking meta.
     *
     * @param array $payload Webhook payload.
     */
    private static function handle_tracker_event( $payload ) {
        if ( empty( $payload['result'] ) || empty( $payload['result']['tracking_code'] ) ) {
            WCPTI_Logger::warning( 'EasyPost webhook: Tracker event missing tracking_code.' );
            return;
        }

        $tracker        = $payload['result'];
        $tracking_code  = $tracker['tracking_code'];
        $tracking_status = isset( $tracker['status'] ) ? $tracker['status'] : '';
        $public_url     = isset( $tracker['public_url'] ) ? $tracker['public_url'] : '';

        WCPTI_Logger::info( "EasyPost tracker update: {$tracking_code} → {$tracking_status}" );

        // Find the order AND which shipment role this tracker belongs to:
        // 'inbound' (device → store), 'kit' (empty box → customer), or
        // 'return' (declined device → customer).
        list( $order, $role ) = self::find_order_and_role_by_tracking( $tracking_code );
        if ( ! $order ) {
            WCPTI_Logger::warning( "EasyPost webhook: No order found for tracking code {$tracking_code}" );
            return;
        }

        $order_id  = $order->get_id();
        $ns_prefix = 'inbound' === $role ? '_wcpti_easypost_' : '_wcpti_easypost_' . $role . '_';

        // Update tracking meta (namespaced per shipment role)
        $tracking_data = $order->get_meta( $ns_prefix . 'tracking' );
        if ( ! is_array( $tracking_data ) ) {
            $tracking_data = array();
        }
        $tracking_data['status']         = $tracking_status;
        $tracking_data['tracking_code']  = $tracking_code;
        $tracking_data['public_url']     = $public_url;
        $tracking_data['updated_at']     = current_time( 'mysql' );

        if ( isset( $tracker['est_delivery_date'] ) ) {
            $tracking_data['est_delivery_date'] = $tracker['est_delivery_date'];
        }

        // Store tracking details (latest event)
        if ( ! empty( $tracker['tracking_details'] ) ) {
            $latest = end( $tracker['tracking_details'] );
            $tracking_data['latest_event'] = isset( $latest['message'] ) ? $latest['message'] : '';
            $tracking_data['latest_event_date'] = isset( $latest['datetime'] ) ? $latest['datetime'] : '';
        }

        $order->update_meta_data( $ns_prefix . 'tracking', $tracking_data );
        $order->update_meta_data( $ns_prefix . 'tracking_status', $tracking_status );
        $order->save();

        // Add order note
        $role_label = 'inbound' === $role ? '' : ( 'kit' === $role ? ' [kit]' : ' [return]' );
        $note = "Tracking Update{$role_label} ({$tracking_code}): {$tracking_status}";
        if ( ! empty( $tracking_data['latest_event'] ) ) {
            $note .= "\n" . $tracking_data['latest_event'];
        }
        $order->add_order_note( $note );

        /**
         * A tracker event was routed to an order shipment.
         * Kits/comms hook this (reminder scheduling, SMS) instead of the
         * webhook knowing about them.
         *
         * @param WC_Order $order           Order.
         * @param string   $role            inbound|kit|return.
         * @param string   $tracking_status EasyPost tracker status.
         */
        do_action( 'wcpti_shipment_tracker_event', $order, $role, $tracking_status );

        // Auto-complete on delivery — INBOUND ONLY. A delivered kit is an empty
        // box arriving at the customer and a delivered return is the device
        // going back: completing the order on either would be flatly wrong.
        if ( $tracking_status === 'delivered' ) {
            if ( 'inbound' !== $role ) {
                WCPTI_Logger::debug( "Order #{$order_id}: '{$role}' shipment delivered — auto-complete not applicable." );
                return;
            }
            $auto_complete = get_option( 'wcpti_settings_easypost_auto_complete_on_delivery', 'no' );
            if ( $auto_complete === 'yes' && ! $order->has_status( 'completed' ) ) {
                $order->update_status( 'completed', 'Auto-completed: Package delivered (EasyPost webhook).' );
                WCPTI_Logger::info( "Order #{$order_id} auto-completed — package delivered." );
            }
        }
    }

    /**
     * Find a WooCommerce order and the shipment role for a tracking code.
     *
     * @param string $tracking_code EasyPost tracking code.
     * @return array{0: WC_Order|null, 1: string} Order (or null) + role.
     */
    private static function find_order_and_role_by_tracking( $tracking_code ) {
        $lookups = array(
            'inbound' => '_wcpti_easypost_tracking_code',
            'kit'     => '_wcpti_easypost_kit_tracking_code',
            'return'  => '_wcpti_easypost_return_tracking_code',
        );
        foreach ( $lookups as $role => $meta_key ) {
            $orders = wc_get_orders( array(
                'meta_key'   => $meta_key,
                'meta_value' => $tracking_code,
                'limit'      => 1,
            ) );
            if ( ! empty( $orders ) ) {
                return array( $orders[0], $role );
            }
        }
        return array( null, 'inbound' );
    }

    /**
     * Get the webhook URL for display in settings.
     *
     * @return string
     */
    public static function get_webhook_url() {
        return rest_url( 'wcpti/v1/easypost-webhook' );
    }
}
