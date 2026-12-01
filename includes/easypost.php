<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
/**
 * EasyPost Integration — Thin Wrapper
 *
 * Delegates to WCPTI_EasyPost_Client (SDK-first, legacy fallback).
 * Public interface preserved for backward compatibility.
 *
 * @package GytaBuyback
 * @since 1.5.0
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- established public API/file layout since 1.x — renaming breaks backwards compatibility.

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Static facade over the EasyPost client: address validation and shipping-label purchase.
 */
class WCPTI_EasyPost {

	/**
	 * Countries whose state rule is kept exactly as before 1.6.7: the eight the
	 * store-country list used to offer. State required for all but GB.
	 */
	const LEGACY_STATE_RULE_COUNTRIES = array( 'US', 'AU', 'AT', 'CA', 'DE', 'ES', 'MX', 'GB' );

	/**
	 * Whether a customer address in this country must have a state/province.
	 *
	 * 1.6.7: the store country list now offers every WooCommerce country. For
	 * the eight countries it offered before, nothing changes (state required,
	 * except GB). For any other country, follow WooCommerce's own checkout
	 * locale: if WooCommerce doesn't require or show a state there (the
	 * Netherlands, for example), neither do we. Without WooCommerce's data,
	 * keep the old rule.
	 *
	 * @param string $country Two-letter country code.
	 * @return bool
	 */
	public static function stateRequired( $country ) {
		$country = strtoupper( trim( (string) $country ) );
		if ( 'GB' === $country ) {
			return false;
		}
		if ( '' === $country || in_array( $country, self::LEGACY_STATE_RULE_COUNTRIES, true ) ) {
			return true;
		}
		if ( ! function_exists( 'WC' ) ) {
			return true;
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->countries ) || ! is_object( $wc->countries ) || ! method_exists( $wc->countries, 'get_country_locale' ) ) {
			return true;
		}
		$locale = $wc->countries->get_country_locale();
		$state  = ( is_array( $locale ) && isset( $locale[ $country ]['state'] ) && is_array( $locale[ $country ]['state'] ) )
			? $locale[ $country ]['state']
			: array();
		if ( ! empty( $state['hidden'] ) ) {
			return false;
		}
		if ( array_key_exists( 'required', $state ) ) {
			return (bool) $state['required'];
		}
		return true;
	}

	/**
	 * Validate a customer's address via EasyPost.
	 *
	 * @param array $params Billing address fields + order_id.
	 * @return array ['success' => bool, 'message' => string|array, 'response' => string]
	 */
	public static function validateAddress( $params = array() ) {
		$easypost_api_key = get_option( 'wcpti_settings_easypost_api_key' );
		if ( '' == $easypost_api_key ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- get_option() may return false when unset; loose empty check intentional.
			return array(
				'success' => false,
				'message' => 'EasyPost API Key not on file, cannot verify address',
			);
		}

		// Build address array from billing params.
		$address            = array();
		$address['street1'] = $params['billing_address_1'];
		$street2            = $params['billing_address_2'];
		if ( $street2 ) {
			$address['street2'] = $street2;
		}
		$address['city']    = $params['billing_city'];
		$address['state']   = $params['billing_state'];
		$address['zip']     = $params['billing_postcode'];
		$address['country'] = $params['billing_country'];
		$address['phone']   = preg_replace( '/[^0-9]/', '', $params['billing_phone'] );

		// Validate required fields before hitting the API.
		if ( strlen( $address['phone'] ) < 10 ) {
			return array(
				'success' => false,
				'message' => 'Invalid phone number: must be 10 digits',
			);
		}
		if ( '' == $address['street1'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- billing field may be null; loose empty check intentional.
			return array(
				'success' => false,
				'message' => 'Required field missing: Street',
			);
		}
		if ( '' == $address['city'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- billing field may be null; loose empty check intentional.
			return array(
				'success' => false,
				'message' => 'Required field missing: City',
			);
		}
		// UK addresses don't require a state/province; 1.6.7: nor do countries
		// WooCommerce itself doesn't ask a state for (e.g. the Netherlands).
		if ( self::stateRequired( (string) $address['country'] ) && '' == $address['state'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- billing field may be null; loose check intentional.
			return array(
				'success' => false,
				'message' => 'Required field missing: State, Province',
			);
		}
		if ( '' == $address['zip'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- billing field may be null; loose empty check intentional.
			return array(
				'success' => false,
				'message' => 'Required field missing: Postal Code',
			);
		}
		if ( '' == $address['country'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- billing field may be null; loose empty check intentional.
			return array(
				'success' => false,
				'message' => 'Required field missing: Country',
			);
		}

		// Delegate to SDK wrapper.
		$client = new WCPTI_EasyPost_Client();
		$result = $client->validate_address( $address );

		// Store response on the order if available.
		$order_id = isset( $params['order_id'] ) ? $params['order_id'] : 0;
		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$response_body = isset( $result['response'] ) ? $result['response'] : wp_json_encode( $result );
				$order->update_meta_data( '_wcpti_easypost_address_validation_response_body', $response_body );
				$order->save();
			} else {
				return array(
					'success'  => false,
					'message'  => 'Order not found.',
					'response' => isset( $result['response'] ) ? $result['response'] : '',
				);
			}
		}

		return $result;
	}

	/**
	 * Create a shipping label for an order.
	 *
	 * @param array $params {
	 *     Label creation arguments.
	 *
	 *     @type WC_Order $orderObj  The WooCommerce order object.
	 *     @type int      $order_id  The order ID.
	 *     @type string   $direction Optional. 'inbound' (customer → store,
	 *                               default — the classic trade-in label) or
	 *                               'outbound' (store → customer: returned
	 *                               devices, trade-in kits).
	 *     @type string   $role      Optional. 'inbound' (default) | 'return' |
	 *                               'kit' — selects the order-meta namespace so
	 *                               a second shipment never collides with the
	 *                               inbound label, and tunes insurance/parcel.
	 *     @type array    $options   Optional. Merged over the built EasyPost
	 *                               options (e.g. a print_custom_1 override).
	 * }
	 * @return bool|null True on success, null on failure (errors stored in order meta).
	 */
	public static function createLabel( $params = array() ) {
		$order_obj = $params['orderObj'];
		$order_id  = $params['order_id'];
		$order     = wc_get_order( $order_id );
		$direction = ( isset( $params['direction'] ) && 'outbound' === $params['direction'] ) ? 'outbound' : 'inbound';
		$role      = ( isset( $params['role'] ) && in_array( $params['role'], array( 'return', 'kit' ), true ) ) ? $params['role'] : 'inbound';
		$meta_ns   = 'inbound' === $role ? '' : $role;
		$ns_prefix = '' === $meta_ns ? '_wcpti_easypost_' : '_wcpti_easypost_' . $meta_ns . '_';

		// Clear previous errors (namespaced per role).
		$order->update_meta_data( $ns_prefix . 'error', null );
		$order->update_meta_data( $ns_prefix . 'error_debug', null );
		$order->save();

		$easypost_api_key = get_option( 'wcpti_settings_easypost_api_key' );
		if ( '' == $easypost_api_key ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- get_option() may return false when unset; loose empty check intentional.
			$order->update_meta_data( $ns_prefix . 'error', 'Configuration Error Code 212' );
			$order->save();
			return;
		}

		// Every label (inbound, return, kit) has the shop at one end. With a
		// blank shop address EasyPost answers a raw "422 ... parameters were
		// invalid", which reached customers on the thank-you page. Don't call
		// it: say what to fix. The checkout's background retry still runs, so
		// setting the address lets a pending retry make the label.
		if ( wcpti_shop_address_is_blank() ) {
			$order->update_meta_data( $ns_prefix . 'error', wcpti_blank_shop_address_reason() );
			$order->save();
			return null;
		}

		// Build both endpoints ONCE, then assign by direction. We deliberately
		// do NOT use EasyPost's is_return flag: inbound labels have always been
		// modeled as plain forward shipments here, and an outbound label
		// (return / kit) is a genuine forward shipment too.
		$store_address            = array();
		$store_address['name']    = sanitize_text_field( get_option( 'wcpti_settings_shipping_name' ) );
		$store_address['street1'] = sanitize_text_field( get_option( 'wcpti_settings_address_1' ) );
		$street2                  = sanitize_text_field( get_option( 'wcpti_settings_address_2' ) );
		if ( $street2 ) {
			$store_address['street2'] = $street2;
		}
		$store_address['city']    = sanitize_text_field( get_option( 'wcpti_settings_city' ) );
		$store_address['state']   = sanitize_text_field( get_option( 'wcpti_settings_state' ) );
		$store_address['zip']     = sanitize_text_field( get_option( 'wcpti_settings_postal_code' ) );
		$store_address['country'] = sanitize_text_field( get_option( 'wcpti_settings_country' ) );
		$store_address['company'] = sanitize_text_field( get_option( 'wcpti_settings_company_name' ) );
		$store_address['phone']   = sanitize_text_field( get_option( 'wcpti_settings_shipping_phone_number' ) );

		$customer_address            = array();
		$customer_address['name']    = sanitize_text_field( $order_obj->get_shipping_first_name() . ' ' . $order_obj->get_shipping_last_name() );
		$customer_address['street1'] = sanitize_text_field( $order_obj->get_shipping_address_1() );
		$street2                     = sanitize_text_field( $order_obj->get_shipping_address_2() );
		if ( $street2 ) {
			$customer_address['street2'] = $street2;
		}
		$customer_address['city'] = sanitize_text_field( $order_obj->get_shipping_city() );
		if ( $order_obj->get_shipping_state() ) {
			$customer_address['state'] = sanitize_text_field( $order_obj->get_shipping_state() );
		}
		$customer_address['zip']     = sanitize_text_field( $order_obj->get_shipping_postcode() );
		$customer_address['country'] = sanitize_text_field( $order_obj->get_shipping_country() );
		$shipping_from_array         = $order_obj->get_address();
		$customer_address['phone']   = sanitize_text_field( $shipping_from_array['phone'] );

		if ( 'outbound' === $direction ) {
			$to_address   = $customer_address;
			$from_address = $store_address;
		} else {
			$to_address   = $store_address;
			$from_address = $customer_address;
		}
		// Note: the client sets return_address = from_address for BOTH
		// directions — inbound: undeliverable parcels go back to the customer;
		// outbound: back to the store. That invariant is intentional.

		// Calculate weight in ounces. A kit is an empty box: fixed weight from
		// settings, never the cart weight.
		if ( 'kit' === $role ) {
			$kit_oz        = (float) get_option( 'wcpti_settings_kit_weight_oz', 16 );
			$weight        = '';
			$weight_ounces = $kit_oz > 0 ? $kit_oz : 16;
		} else {
			$weight        = $order->get_meta( '_cart_weight' );
			$weight_ounces = false;
			if ( '' == $weight || '0' == $weight ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- order meta may be absent, '', or numeric; loose empty check intentional.
				$item_count = $order_obj->get_item_count();
				if ( '' == $item_count ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- mixed-type comparison, loose intentional.
					$item_count = 1;
				}
				$weight_ounces = ( $item_count * 16 ); // Assume 16 oz (1 lb) per item.
			} else {
				$weight_units = get_option( 'woocommerce_weight_unit' );
				if ( 'lbs' == $weight_units ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value is mixed-type; loose intentional.
					$weight_ounces = round( $weight * 16.0, 1 );
				} elseif ( 'kg' == $weight_units ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value is mixed-type; loose intentional.
					$weight_ounces = round( $weight * 35.274, 1 );
				} elseif ( 'g' == $weight_units ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value is mixed-type; loose intentional.
					$weight_ounces = round( $weight / 28.35, 1 );
				} elseif ( 'oz' == $weight_units ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value is mixed-type; loose intentional.
					$weight_ounces = round( $weight, 1 );
				}
			}
		}

		// Build parcel.
		$parcel           = array();
		$parcel['weight'] = $weight_ounces;
		$carrier_service  = get_option( 'wcpti_settings_easypost_compound_carrier_service' );
		$carrier          = '';
		$service          = '';
		if ( '' != $carrier_service ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- get_option() may return false when unset; loose empty check intentional.
			list( $carrier, $service ) = explode( '.', $carrier_service );
		}
		if ( 'royalmail' === strtolower( $carrier ) && get_option( 'wcpti_settings_easypost_royal_mail_predefined_package_size' ) != '' ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- get_option() may return false when unset; loose empty check intentional.
			$parcel['predefined_package'] = get_option( 'wcpti_settings_easypost_royal_mail_predefined_package_size' );
		}

		// Build options.
		$options = array( 'print_custom_1' => 'Order # ' . $order_obj->get_id() );

		// Interlink Express needs PDF label format.
		if ( str_starts_with( strtolower( $carrier ), 'interlink' ) ) {
			$options['label_format'] = 'PDF';
			$options['label_size']   = '8.5x11';
		}

		// Label format override (Phase 4D).
		$label_format = get_option( 'wcpti_settings_easypost_label_format', '' );
		if ( $label_format && 'default' !== $label_format ) {
			$options['label_format'] = $label_format;
		}

		// Caller-supplied option overrides (e.g. a return-label print_custom_1).
		if ( ! empty( $params['options'] ) && is_array( $params['options'] ) ) {
			$options = array_merge( $options, $params['options'] );
		}

		// Insurance (Phase 4C). The toggle option is
		// wcpti_settings_easypost_enable_insurance (as saved by settings.php) and
		// wcpti_settings_easypost_insurance_amount is a MODE select
		// (order_total|custom), never a dollar figure — the dollar value for
		// "custom" lives in wcpti_settings_easypost_insurance_custom_amount.
		// A kit is an empty box — never insured, regardless of settings.
		$insurance_amount = 0;
		if ( 'kit' !== $role && get_option( 'wcpti_settings_easypost_enable_insurance' ) === 'yes' ) {
			$insurance_mode = get_option( 'wcpti_settings_easypost_insurance_amount', 'order_total' );
			if ( 'custom' === $insurance_mode ) {
				$insurance_amount = (float) get_option( 'wcpti_settings_easypost_insurance_custom_amount', '100' );
			} else {
				$insurance_amount = (float) $order->get_total();
			}
		}

		// QR drop-off: when it's on for this (inbound) label and the merchant
		// pinned no carrier, ask the client to prefer a QR-capable carrier —
		// otherwise the cheapest rate is often UPSDAP, which cannot produce a
		// QR code and the advertised feature silently does nothing.
		$prefer_qr = ( '' === $meta_ns )
			&& 'yes' === get_option( 'wcpti_settings_easypost_qr_dropoff', 'no' )
			&& function_exists( 'wcpti_fs' ) && wcpti_fs()->can_use_premium_code__premium_only();

		// Delegate to SDK wrapper.
		$client = new WCPTI_EasyPost_Client();
		$result = $client->create_and_buy_shipment(
			array(
				'to_address'        => $to_address,
				'from_address'      => $from_address,
				'parcel'            => $parcel,
				'options'           => $options,
				'carrier'           => $carrier,
				'service'           => $service,
				'insurance'         => $insurance_amount > 0 ? (string) $insurance_amount : '',
				'prefer_qr_carrier' => $prefer_qr,
			),
			$order,
			$meta_ns
		);

		if ( $result['success'] ) {
			// First-label onboarding notice trigger — inbound labels only (this
			// is the single success choke point: checkout, batch, CLI, net).
			if ( '' === $meta_ns && ! get_option( 'wcpti_first_label_created' ) ) {
				update_option( 'wcpti_first_label_created', time(), false );
			}
			// QR drop-off (Pro, inbound only, opt-in): runtime self-probe. The
			// printed label always remains the fallback, but when a QR code
			// can't be issued we tell the merchant WHY on the order — silence
			// here is what made this feature look broken in 1.6.1.
			if ( $prefer_qr ) {
				$qr_order  = wc_get_order( $order_id );
				$qr_result = $client->generate_qr_form( $qr_order );
				if ( empty( $qr_result['success'] ) ) {
					$qr_order  = wc_get_order( $order_id );
					$rate_meta = $qr_order->get_meta( 'wcpti_easypost_selected_rate' );
					$used      = is_array( $rate_meta ) && ! empty( $rate_meta['carrier'] ) ? $rate_meta['carrier'] : __( 'this carrier', 'gyta-buyback' );
					$qr_order->add_order_note(
						sprintf(
						/* translators: 1: carrier used for the label, 2: comma-separated list of QR-capable carriers */
							__( 'QR drop-off unavailable: EasyPost only issues QR codes for %2$s, and this label shipped via %1$s. The printed label still works. To offer QR codes, pick a supported carrier under Gyta Buyback → EasyPost → Carrier/Service.', 'gyta-buyback' ),
							$used,
							implode( ', ', array( 'USPS', 'CanadaPost', 'Evri', 'UPS' ) )
						) 
					);
				}
			}
			/**
			 * Fires after a label is successfully purchased (comms/SMS seam).
			 *
			 * @param WC_Order $order Order (fresh instance).
			 * @param string   $role  'inbound' | 'return' | 'kit'.
			 */
			do_action( 'wcpti_label_created', wc_get_order( $order_id ), $role );
			return true;
		}

		return null;
	}
}

/**
 * Whether Gyta's own shop address (where customers mail their items) is too
 * empty for EasyPost to make a label: no street, town/city or country, or no
 * postcode in a country where WooCommerce requires one.
 *
 * @param array|null $values Optional field => value overrides (e.g. a settings
 *                           form being saved right now); otherwise the saved options.
 * @return bool
 */
function wcpti_shop_address_is_blank( $values = null ) {
	$read = static function ( $field ) use ( $values ) {
		if ( is_array( $values ) && array_key_exists( $field, $values ) ) {
			return trim( (string) $values[ $field ] );
		}
		return trim( (string) get_option( $field, '' ) );
	};
	foreach ( array( 'wcpti_settings_address_1', 'wcpti_settings_city', 'wcpti_settings_country' ) as $wcpti_field ) {
		if ( '' === $read( $wcpti_field ) ) {
			return true;
		}
	}
	if ( '' === $read( 'wcpti_settings_postal_code' ) ) {
		// Some countries have no postcodes (Hong Kong, for example); follow
		// WooCommerce's own checkout rules for the shop's country.
		$country  = strtoupper( $read( 'wcpti_settings_country' ) );
		$required = true;
		if ( function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->countries ) && is_object( WC()->countries ) && method_exists( WC()->countries, 'get_country_locale' ) ) {
			$locale = WC()->countries->get_country_locale();
			if ( isset( $locale[ $country ]['postcode']['required'] ) && false === $locale[ $country ]['postcode']['required'] ) {
				$required = false;
			}
		}
		if ( $required ) {
			return true;
		}
	}
	return false;
}

/**
 * The reason stored on an order when no label was made because the shop
 * address is blank. Shown to the store owner only (order screen, notes).
 *
 * @return string
 */
function wcpti_blank_shop_address_reason() {
	return __( 'No shipping label: the shop address for labels is incomplete. Fill it in under Gyta Buyback > Settings > Address.', 'gyta-buyback' );
}

/** Order meta: this order's label waits for the shop address ('inbound' or 'kit'). */
const WCPTI_LABEL_WAITING_FOR_ADDRESS_META = '_wcpti_label_waiting_for_address';

/**
 * Whether an order is closed for good, so no shipping label should be bought for it any more
 * (cancelled, refunded, failed, trashed or an unfinished checkout draft). A label wait can last days;
 * the owner may close the order meanwhile.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function wcpti_order_needs_no_label( $order ) {
	return in_array( (string) $order->get_status(), array( 'cancelled', 'refunded', 'failed', 'trash', 'checkout-draft' ), true );
}

/**
 * Stop treating this order's label as on its way (it was made, the order closed, or the retries gave up).
 *
 * @param WC_Order $order Order.
 */
function wcpti_stop_waiting_for_label( $order ) {
	if ( '' !== (string) $order->get_meta( WCPTI_LABEL_WAITING_FOR_ADDRESS_META ) ) {
		$order->delete_meta_data( WCPTI_LABEL_WAITING_FOR_ADDRESS_META );
		$order->save();
	}
}

/**
 * Whether a background label retry is queued for this order (inbound or kit).
 *
 * @param int $order_id Order id.
 * @return bool
 */
function wcpti_label_retry_pending( $order_id ) {
	if ( ! function_exists( 'as_next_scheduled_action' ) ) {
		return false;
	}
	foreach ( array( false, true ) as $wcpti_is_kit ) {
		if ( false !== as_next_scheduled_action( 'wcpti_retry_label', array( (int) $order_id, $wcpti_is_kit ), 'gyta-buyback' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether this order's label is still on its way: a retry is queued, or the
 * label waits for the store owner to fill in the shop address (it is then
 * made automatically, see wcpti_requeue_labels_waiting_for_address()).
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function wcpti_label_still_coming( $order ) {
	return wcpti_label_retry_pending( $order->get_id() )
		|| '' !== (string) $order->get_meta( WCPTI_LABEL_WAITING_FOR_ADDRESS_META );
}

/**
 * What the customer is told when their order has no shipping label yet.
 *
 * Never includes the stored error: that is EasyPost's raw text (once
 * "422: Unable to create shipment, one or more parameters were invalid.") or a
 * note meant for the store owner.
 *
 * @param WC_Order $order Order.
 * @return string Plain text.
 */
function wcpti_label_problem_customer_message( $order ) {
	if ( wcpti_label_still_coming( $order ) ) {
		return __( 'Your prepaid shipping label is still being created. We\'ll email it to you as soon as it\'s ready.', 'gyta-buyback' );
	}
	return __( 'We couldn\'t create your prepaid shipping label yet. Please contact us and we\'ll send you one.', 'gyta-buyback' );
}

/**
 * Mark a checkout label as waiting for the shop address instead of running
 * the timed retry chain (which would give up after 5 tries, ~5.5 hours, long
 * before an owner may notice). The label is made as soon as the address is
 * saved.
 *
 * @param WC_Order $order  Order.
 * @param bool     $is_kit Kit (outbound) flow.
 */
function wcpti_wait_for_shop_address( $order, $is_kit = false ) {
	$order->update_meta_data( WCPTI_LABEL_WAITING_FOR_ADDRESS_META, $is_kit ? 'kit' : 'inbound' );
	$order->save();
	$order->add_order_note( __( 'No shipping label yet: the shop address for labels is incomplete (Gyta Buyback > Settings > Address). A retry has been scheduled for when the address is saved; the customer is emailed automatically once the label exists.', 'gyta-buyback' ) );
	if ( class_exists( 'WCPTI_Logger' ) ) {
		WCPTI_Logger::warning( 'Label for order #' . $order->get_id() . ' waits for the shop address (blank).' );
	}
}

/**
 * When the shop address is saved complete, queue the label for every order
 * that was waiting for it. Hooked to the address options' add/update.
 */
function wcpti_requeue_labels_waiting_for_address() {
	// Saving the settings form updates several address options in a row; each
	// call re-queues the same retries (unschedule + schedule), so that is harmless.
	if ( wcpti_shop_address_is_blank() || ! function_exists( 'wc_get_orders' ) || ! function_exists( 'as_schedule_single_action' ) ) {
		return;
	}
	$orders = wc_get_orders(
		array(
			// Every waiting order: each one leaves the list once its label is made, its order closes or its
			// retries give up, so the list stays short; a cap would leave the rest waiting until the next save.
			'limit'                     => -1,
			'type'                      => 'shop_order',
			// HPOS reads meta_query; the posts order store drops it, so the
			// custom arg below is mapped by wcpti_waiting_for_address_cpt_query().
			'meta_query'                => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- rare: only when the shop address is saved.
				array(
					'key'     => WCPTI_LABEL_WAITING_FOR_ADDRESS_META,
					'compare' => 'EXISTS',
				),
			),
			'wcpti_waiting_for_address' => true,
		)
	);
	foreach ( (array) $orders as $wcpti_order ) {
		$waiting = (string) $wcpti_order->get_meta( WCPTI_LABEL_WAITING_FOR_ADDRESS_META );
		if ( '' === $waiting ) {
			continue; // Never queue a label for an order that isn't waiting for one.
		}
		if ( wcpti_order_needs_no_label( $wcpti_order ) ) {
			wcpti_stop_waiting_for_label( $wcpti_order ); // Closed meanwhile: never buy a paid label for it.
			continue;
		}
		$is_kit = 'kit' === $waiting;
		$args   = array( (int) $wcpti_order->get_id(), $is_kit );
		$wcpti_order->update_meta_data( '_wcpti_label_retry_count', 0 );
		$wcpti_order->save();
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( 'wcpti_retry_label', $args, 'gyta-buyback' );
		}
		as_schedule_single_action( time() + 10, 'wcpti_retry_label', $args, 'gyta-buyback' );
	}
}
/**
 * Posts order store (HPOS off): wc_get_orders() drops meta_query, so map the
 * custom 'wcpti_waiting_for_address' arg onto the WP_Query meta_query.
 *
 * @param array $query      WP_Query args.
 * @param array $query_vars wc_get_orders() args.
 * @return array
 */
function wcpti_waiting_for_address_cpt_query( $query, $query_vars ) {
	if ( ! empty( $query_vars['wcpti_waiting_for_address'] ) ) {
		$query['meta_query']   = isset( $query['meta_query'] ) && is_array( $query['meta_query'] ) ? $query['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- rare: only when the shop address is saved.
		$query['meta_query'][] = array(
			'key'     => WCPTI_LABEL_WAITING_FOR_ADDRESS_META,
			'compare' => 'EXISTS',
		);
	}
	return $query;
}
add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', 'wcpti_waiting_for_address_cpt_query', 10, 2 );

foreach ( array( 'wcpti_settings_address_1', 'wcpti_settings_city', 'wcpti_settings_postal_code', 'wcpti_settings_country' ) as $wcpti_address_option ) {
	add_action( 'add_option_' . $wcpti_address_option, 'wcpti_requeue_labels_waiting_for_address' );
	add_action( 'update_option_' . $wcpti_address_option, 'wcpti_requeue_labels_waiting_for_address' );
}
unset( $wcpti_address_option );

/**
 * Queue a background label retry when the checkout-time purchase produced
 * nothing.
 *
 * Checkout buys the label inline (so it appears on the thank-you page) but with
 * a short timeout, because a slow EasyPost must never hold a customer on a
 * spinner. When that attempt fails — outage, rate limit, timeout — the order
 * would otherwise sit with no label and no automatic recovery, which is a
 * guaranteed support ticket. Action Scheduler retries it out of band.
 *
 * @param int  $order_id Order id.
 * @param bool $is_kit   Whether this order uses the kit (outbound) flow.
 */
function wcpti_maybe_schedule_label_retry( $order_id, $is_kit = false ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	// Did the inline attempt actually produce a label?
	$key = $is_kit ? '_wcpti_easypost_kit_postage_label_png_url' : '_wcpti_easypost_postage_label_png_url';
	if ( '' !== (string) $order->get_meta( $key ) ) {
		return;
	}
	if ( wcpti_shop_address_is_blank() ) {
		// Retrying on a timer can't help until the owner saves the address.
		wcpti_wait_for_shop_address( $order, $is_kit );
		return;
	}
	if ( ! function_exists( 'as_schedule_single_action' ) ) {
		return;
	}
	// One pending retry per order.
	if ( function_exists( 'as_unschedule_action' ) ) {
		as_unschedule_action( 'wcpti_retry_label', array( (int) $order_id, (bool) $is_kit ), 'gyta-buyback' );
	}
	as_schedule_single_action( time() + 120, 'wcpti_retry_label', array( (int) $order_id, (bool) $is_kit ), 'gyta-buyback' );
	$order->add_order_note( __( 'Shipping label could not be created at checkout — a retry has been scheduled. The customer is emailed automatically once the label exists.', 'gyta-buyback' ) );
}

add_action( 'wcpti_retry_label', 'wcpti_retry_label_cb', 10, 2 );

/**
 * Action Scheduler callback: re-attempt a label purchase that failed at
 * checkout. Revalidates at runtime and gives up after a bounded number of
 * attempts so a permanently misconfigured store cannot retry forever.
 *
 * @param int  $order_id Order id.
 * @param bool $is_kit   Whether this order uses the kit (outbound) flow.
 */
function wcpti_retry_label_cb( $order_id, $is_kit = false ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	$key = $is_kit ? '_wcpti_easypost_kit_postage_label_png_url' : '_wcpti_easypost_postage_label_png_url';
	if ( '' !== (string) $order->get_meta( $key ) ) {
		wcpti_stop_waiting_for_label( $order );
		return; // a label arrived in the meantime.
	}
	if ( wcpti_order_needs_no_label( $order ) ) {
		wcpti_stop_waiting_for_label( $order );
		return; // cancelled, refunded or failed meanwhile: never buy a paid label for it.
	}
	if ( wcpti_shop_address_is_blank() ) {
		// Don't burn an attempt: wait until the owner saves the address, which
		// queues this retry again (wcpti_requeue_labels_waiting_for_address()).
		if ( '' === (string) $order->get_meta( WCPTI_LABEL_WAITING_FOR_ADDRESS_META ) ) {
			wcpti_wait_for_shop_address( $order, $is_kit );
		}
		return;
	}
	// CRITICAL: never buy a second label for a shipment that may already have
	// been purchased. createLabel() persists the shipment id BEFORE the buy
	// call, so a buy that succeeded at EasyPost but timed out on our side
	// leaves an id with no label URL — exactly the state that got us here.
	// Creating a fresh shipment now would charge the merchant twice, and the
	// orphaned first label would be invisible everywhere except their EasyPost
	// invoice. Ask EasyPost what really happened first.
	$ns_prefix = $is_kit ? '_wcpti_easypost_kit_' : '_wcpti_easypost_';
	$existing  = (string) $order->get_meta( $ns_prefix . 'shipment_id' );
	if ( '' !== $existing && class_exists( 'WCPTI_EasyPost_Client' ) ) {
		$client   = new WCPTI_EasyPost_Client();
		$shipment = $client->retrieve_shipment( $existing );
		$label    = ( $shipment && ! empty( $shipment->postage_label ) && ! empty( $shipment->postage_label->label_url ) )
			? (string) $shipment->postage_label->label_url
			: '';
		if ( '' !== $label ) {
			// It WAS bought. Recover it instead of buying another.
			$order->update_meta_data( $key, $label );
			if ( ! empty( $shipment->tracking_code ) ) {
				$order->update_meta_data( $ns_prefix . 'tracking_code', (string) $shipment->tracking_code );
			}
			$order->update_meta_data( $ns_prefix . 'error', null );
			$order->save();
			$order->add_order_note( __( 'Shipping label recovered — the original purchase had gone through at EasyPost despite the timeout, so no second label was bought.', 'gyta-buyback' ) );
			WCPTI_Logger::info( 'Label retry: recovered already-purchased shipment ' . $existing . ' for order #' . $order_id );
			return;
		}
		if ( null === $shipment ) {
			// Could not reach EasyPost to check. Refuse to guess — try again
			// later rather than risk double-buying.
			WCPTI_Logger::warning( 'Label retry: could not verify shipment ' . $existing . ' for order #' . $order_id . '; deferring rather than risk a duplicate purchase.' );
			as_schedule_single_action( time() + 900, 'wcpti_retry_label', array( (int) $order_id, (bool) $is_kit ), 'gyta-buyback' );
			return;
		}
	}

	$attempt = (int) $order->get_meta( '_wcpti_label_retry_count' ) + 1;
	$order->update_meta_data( '_wcpti_label_retry_count', $attempt );
	$order->save();

	$params = array(
		'orderObj' => $order,
		'order_id' => $order_id,
	);
	if ( $is_kit ) {
		$params['direction'] = 'outbound';
		$params['role']      = 'kit';
	}
	WCPTI_EasyPost::createLabel( $params );

	$order = wc_get_order( $order_id );
	if ( '' !== (string) $order->get_meta( $key ) ) {
		wcpti_stop_waiting_for_label( $order );
		$order->add_order_note( __( 'Shipping label created on retry.', 'gyta-buyback' ), 1 );
		return;
	}
	if ( $attempt < 5 ) {
		// Back off: 5m, 20m, 1h, 4h.
		$delays = array( 300, 1200, 3600, 14400 );
		$delay  = isset( $delays[ $attempt - 1 ] ) ? $delays[ $attempt - 1 ] : 14400;
		as_schedule_single_action( time() + $delay, 'wcpti_retry_label', array( (int) $order_id, (bool) $is_kit ), 'gyta-buyback' );
		return;
	}
	// Out of tries: the customer is now told to contact the store, not that the label is still coming.
	wcpti_stop_waiting_for_label( $order );
	$order->add_order_note(
		sprintf(
		/* translators: %d: number of attempts */
			__( 'Shipping label still could not be created after %d attempts. Create it manually from this order, or check your EasyPost settings.', 'gyta-buyback' ),
			$attempt
		) 
	);
}
