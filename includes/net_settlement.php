<?php
/**
 * Structure C — Net settlement (trade-in toward a purchase), Apple/Samsung-style.
 *
 * The retail "upgrade" model: the customer is BUYING a new product and offsets it
 * with credit for an old device, paying the difference. The trade-in selector is
 * integrated into the purchase flow (cart + checkout), NOT a separate page.
 *
 * Money flow is a normal forward purchase (real gateways, taxed, stock reduced).
 * The credit is delivered as a session-scoped VIRTUAL coupon (no DB post) — the
 * only discount primitive that works in both classic and the Store API/blocks.
 * The traded device is recorded on the order and a prepaid RETURN label is
 * produced; how that label reaches the customer is admin-configurable:
 *   - apple   : included WITH the new item's shipment (flagged for the fulfiller)
 *   - samsung : emailed to the customer at checkout
 *   - none    : manual
 *
 * Everything here is gated on `wcpti_net_active()` (store mode 'net' + premium),
 * so buyback/dual modes and existing stores are unaffected.
 *
 * @package GytaBuyBack
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ───────────────────────────── Core helpers ───────────────────────────── */

/** @return bool Is the store in net-settlement mode? */
function wcpti_net_active() {
	return 'net' === wcpti_store_mode();
}

/** @return string The per-session virtual coupon code used for the credit. */
function wcpti_net_coupon_code() {
	return 'wcpti-trade-in-credit';
}

/** @return string Return-label delivery mode: 'apple' | 'samsung' | 'none'. */
function wcpti_net_label_mode() {
	$m = get_option( 'wcpti_settings_net_return_label_mode', 'apple' );
	return in_array( $m, array( 'apple', 'samsung', 'none' ), true ) ? $m : 'apple';
}

/** @return int Days the customer has to return the device (deadline copy). */
function wcpti_net_return_days() {
	$d = (int) get_option( 'wcpti_settings_net_return_days', 14 );
	return $d > 0 ? $d : 14;
}

/** @return string How to handle credit beyond the cart total: 'coupon' | 'zero'. */
function wcpti_net_excess_handling() {
	$m = get_option( 'wcpti_settings_net_excess_handling', 'coupon' );
	return in_array( $m, array( 'coupon', 'zero' ), true ) ? $m : 'coupon';
}

/** @return string Where to show the selector: 'both' | 'cart' | 'checkout'. */
function wcpti_net_placement() {
	$p = get_option( 'wcpti_settings_net_selector_placement', 'both' );
	return in_array( $p, array( 'both', 'cart', 'checkout' ), true ) ? $p : 'both';
}

/** @return string The CTA label for the selector. */
function wcpti_net_cta_label() {
	$l = trim( (string) get_option( 'wcpti_settings_net_tradein_label', '' ) );
	return '' !== $l ? $l : __( 'Have a device to trade in? Get instant credit', 'gyta-buyback' );
}

/**
 * Catalog split: a product is a TRADE-IN device (offered in the selector) when
 * its capability is buyback/both. Sellable NEW products are sell/both/inherit.
 *
 * @param WC_Product|int $product Product or ID.
 * @return bool
 */
function wcpti_product_tradeable_for_credit( $product ) {
	if ( ! wcpti_net_active() ) {
		return false;
	}
	$roles = wcpti_product_roles( $product );
	return $roles['tradeable'];
}

/**
 * In net mode, buyback-only products are trade-in devices, not for sale — make
 * them non-purchasable so they can't be added to the cart as a purchase. (They
 * still appear in the trade-in selector.) Net-only; no effect on other modes.
 *
 * @param bool       $purchasable Current purchasability.
 * @param WC_Product $product     Product (or variation).
 * @return bool
 */
add_filter( 'woocommerce_is_purchasable', 'wcpti_net_filter_purchasable', 10, 2 );
add_filter( 'woocommerce_variation_is_purchasable', 'wcpti_net_filter_purchasable', 10, 2 );

function wcpti_net_filter_purchasable( $purchasable, $product ) {
	if ( ! wcpti_net_active() || ! $product instanceof WC_Product ) {
		return $purchasable;
	}
	// A product that isn't sellable (a trade-in-only device) can't be bought —
	// it still appears in the trade-in selector. Resolved roles handle the
	// "trade-in devices also for sale" toggle and per-product overrides.
	$roles = wcpti_product_roles( $product );
	if ( ! $roles['sellable'] ) {
		return false;
	}
	return $purchasable;
}

/**
 * Quote for a traded device = its (variation) price.
 *
 * @param int $product_id   Parent product ID.
 * @param int $variation_id Variation ID (0 for simple).
 * @return float
 */
function wcpti_net_quote( $product_id, $variation_id = 0 ) {
	$parent = wc_get_product( $product_id );
	if ( ! $parent || ! wcpti_product_tradeable_for_credit( $parent ) ) {
		return 0.0;
	}
	$priced = $variation_id ? wc_get_product( $variation_id ) : $parent;
	return $priced ? (float) $priced->get_price() : 0.0;
}

/** @return array|null The currently applied trade-in (session), or null. */
function wcpti_net_get_applied() {
	return ( function_exists( 'WC' ) && WC()->session ) ? WC()->session->get( 'wcpti_net_tradein' ) : null;
}

/**
 * Apply (or update) a trade-in credit on the current cart.
 *
 * @param int    $product_id   Parent product ID of the traded device.
 * @param int    $variation_id Variation ID (condition), 0 for simple.
 * @param string $imei         Optional IMEI / serial.
 * @return float|WP_Error Quote amount on success.
 */
function wcpti_net_apply_credit( $product_id, $variation_id = 0, $imei = '' ) {
	if ( ! wcpti_net_active() || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
		return new WP_Error( 'wcpti_net_inactive', __( 'Trade-in credit is not available.', 'gyta-buyback' ) );
	}
	if ( WC()->cart->is_empty() ) {
		return new WP_Error( 'wcpti_net_empty', __( 'Add the item you want to buy before applying a trade-in.', 'gyta-buyback' ) );
	}
	$quote = wcpti_net_quote( $product_id, $variation_id );
	if ( $quote <= 0 ) {
		return new WP_Error( 'wcpti_net_ineligible', __( 'That item is not eligible for trade-in credit.', 'gyta-buyback' ) );
	}

	$priced    = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );
	$condition = '';
	if ( $variation_id && $priced instanceof WC_Product_Variation ) {
		$condition = wc_get_formatted_variation( $priced, true );
	}

	WC()->session->set(
		'wcpti_net_tradein',
		array(
			'product_id'   => (int) $product_id,
			'variation_id' => (int) $variation_id,
			'quote'        => $quote,
			'label'        => $priced ? $priced->get_name() : '',
			'imei'         => sanitize_text_field( $imei ),
			'condition'    => $condition,
		)
	);

	if ( ! WC()->cart->has_discount( wcpti_net_coupon_code() ) ) {
		WC()->cart->apply_coupon( wcpti_net_coupon_code() );
	} else {
		WC()->cart->calculate_totals();
	}
	return $quote;
}

/** Remove the trade-in credit from the cart/session. */
function wcpti_net_remove_credit() {
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->remove_coupon( wcpti_net_coupon_code() );
	}
	if ( function_exists( 'WC' ) && WC()->session ) {
		WC()->session->set( 'wcpti_net_tradein', null );
	}
}

/**
 * Register the credit as a virtual coupon (no DB post). Amount + label come from
 * the session, so the code represents each customer's own trade-in.
 *
 * @param mixed  $data Coupon data (false if not found).
 * @param string $code Requested coupon code.
 * @return mixed
 */
add_filter( 'woocommerce_get_shop_coupon_data', 'wcpti_net_virtual_coupon', 10, 2 );

function wcpti_net_virtual_coupon( $data, $code ) {
	if ( strtolower( $code ) !== wcpti_net_coupon_code() || ! function_exists( 'WC' ) || ! WC()->session ) {
		return $data;
	}
	$t = WC()->session->get( 'wcpti_net_tradein' );
	if ( empty( $t['quote'] ) ) {
		return $data;
	}
	return array(
		'id'                   => 99999999, // virtual sentinel, no DB post.
		'amount'               => (float) $t['quote'],
		'discount_type'        => 'fixed_cart',
		'individual_use'       => false,
		'usage_limit'          => '',
		'expiry_date'          => '',
		'free_shipping'        => false,
		'product_ids'          => array(),
		'excluded_product_ids' => array(),
		'exclude_sale_items'   => false,
		'minimum_amount'       => '',
		'maximum_amount'       => '',
		'customer_email'       => array(),
	);
}

/**
 * Label the credit line clearly in cart/checkout totals: "Trade-in credit — X".
 *
 * @param string    $label  Coupon label.
 * @param WC_Coupon $coupon Coupon.
 * @return string
 */
add_filter( 'woocommerce_cart_totals_coupon_label', 'wcpti_net_coupon_label', 10, 2 );

function wcpti_net_coupon_label( $label, $coupon ) {
	if ( ! $coupon instanceof WC_Coupon || strtolower( $coupon->get_code() ) !== wcpti_net_coupon_code() ) {
		return $label;
	}
	$t = wcpti_net_get_applied();
	if ( ! empty( $t['label'] ) ) {
		/* translators: %s: traded device name */
		return esc_html( sprintf( __( 'Trade-in credit — %s', 'gyta-buyback' ), $t['label'] ) );
	}
	return __( 'Trade-in credit', 'gyta-buyback' );
}

/** Ensure coupons are usable in net mode (the credit is delivered as one). */
add_filter( 'woocommerce_coupons_enabled', 'wcpti_net_enable_coupons' );

function wcpti_net_enable_coupons( $enabled ) {
	return wcpti_net_active() ? true : $enabled;
}

/* ─────────────────── Tradeable device catalog (selector data) ─────────────────── */

/**
 * Build grouped tradeable options for the selector: per device → conditions.
 *
 * @return array[] each: ['name' => product name, 'options' => [['value'=>'pid:vid','label'=>'Good — $400'], ...]]
 */
function wcpti_net_tradeable_groups() {
	$cat_ids = wcpti_tradein_category_ids();

	$base = array(
		'post_type'      => 'product',
		'posts_per_page' => -1, // all eligible trade-in devices (IDs only) — no silent cap.
		'fields'         => 'ids',
		'post_status'    => 'publish',
	);

	// Candidates: explicit buyback/both overrides, plus everything in a
	// designated trade-in category. Resolved roles then filter precisely
	// (excludes 'sell' overrides; respects the devices-sellable toggle).
	$by_cap = get_posts(
		array_merge(
			$base,
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query' => array(
					array(
						'key'     => '_wcpti_product_capability',
						'value'   => array( 'buyback', 'both' ),
						'compare' => 'IN',
					),
				),
			)
		)
	);

	$by_cat = array();
	if ( ! empty( $cat_ids ) ) {
		$by_cat = get_posts(
			array_merge(
				$base,
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query
					'tax_query' => array(
						array(
							'taxonomy'         => 'product_cat',
							'field'            => 'term_id',
							'terms'            => $cat_ids,
							'include_children' => true,
						),
					),
				)
			)
		);
	}

	$ids = array_values( array_unique( array_merge( $by_cap, $by_cat ) ) );

	$currency = get_woocommerce_currency_symbol();
	$groups   = array();
	foreach ( $ids as $pid ) {
		$product = wc_get_product( $pid );
		if ( ! $product || ! wcpti_product_tradeable_for_credit( $product ) ) {
			continue;
		}
		$opts = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_available_variations() as $v ) {
				$vp = wc_get_product( $v['variation_id'] );
				if ( ! $vp ) {
					continue;
				}
				$cond  = wc_get_formatted_variation( $vp, true );
				$opts[] = array(
					'value' => $pid . ':' . $v['variation_id'],
					'label' => ( $cond ? $cond : $vp->get_name() ) . ' — ' . $currency . wc_format_decimal( $vp->get_price(), '' ),
				);
			}
		} else {
			$opts[] = array(
				'value' => $pid . ':0',
				'label' => $currency . wc_format_decimal( $product->get_price(), '' ),
			);
		}
		if ( $opts ) {
			$groups[] = array(
				'name'    => $product->get_name(),
				'options' => $opts,
			);
		}
	}
	return $groups;
}

/* ─────────────────────── Integrated selector (classic) ─────────────────────── */

/**
 * Render the trade-in selector. Used by the cart hook, checkout hook, and the
 * back-compat shortcode. Shows the applied state or the picker.
 */
function wcpti_net_render_selector() {
	if ( ! wcpti_net_active() || ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
		return;
	}

	$applied  = wcpti_net_get_applied();
	$currency = get_woocommerce_currency_symbol();

	echo '<div class="wcpti-net-credit" style="margin:18px 0;padding:14px 16px;border:1px solid #dcdcde;border-radius:8px;background:#fafbfc;">';

	if ( ! empty( $applied['quote'] ) ) {
		echo '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">';
		echo '<div><strong>' . esc_html__( 'Trade-in applied', 'gyta-buyback' ) . ':</strong> '
			. esc_html( $applied['label'] )
			. ( ! empty( $applied['condition'] ) ? ' <span style="color:#646970;">(' . esc_html( $applied['condition'] ) . ')</span>' : '' )
			. ' — <strong style="color:#1f7a4d;">−' . esc_html( $currency . wc_format_decimal( $applied['quote'], '' ) ) . '</strong></div>';
		echo '<button type="button" class="button wcpti-net-remove">' . esc_html__( 'Remove', 'gyta-buyback' ) . '</button>';
		echo '</div>';
		echo '<p style="margin:8px 0 0;color:#646970;font-size:12px;">' . esc_html( wcpti_net_return_instructions_text() ) . '</p>';
		echo '</div>';
		return;
	}

	$groups = wcpti_net_tradeable_groups();
	if ( empty( $groups ) ) {
		echo '<p style="margin:0;color:#646970;">' . esc_html__( 'No trade-in devices are available right now.', 'gyta-buyback' ) . '</p></div>';
		return;
	}

	echo '<h3 style="margin:0 0 4px;font-size:16px;">📱 ' . esc_html( wcpti_net_cta_label() ) . '</h3>';
	echo '<p style="margin:0 0 10px;color:#646970;font-size:13px;">' . esc_html__( 'Select your old device to instantly knock its value off your order.', 'gyta-buyback' ) . '</p>';

	echo '<p style="margin:0 0 8px;"><label><span style="display:block;font-size:13px;margin-bottom:3px;">' . esc_html__( 'Your device', 'gyta-buyback' ) . '</span>';
	echo '<select class="wcpti-net-item" style="max-width:360px;width:100%;"><option value="">' . esc_html__( 'Select a device & condition…', 'gyta-buyback' ) . '</option>';
	foreach ( $groups as $g ) {
		echo '<optgroup label="' . esc_attr( $g['name'] ) . '">';
		foreach ( $g['options'] as $o ) {
			echo '<option value="' . esc_attr( $o['value'] ) . '">' . esc_html( $o['label'] ) . '</option>';
		}
		echo '</optgroup>';
	}
	echo '</select></label></p>';

	echo '<p style="margin:0 0 8px;"><label><span style="display:block;font-size:13px;margin-bottom:3px;">' . esc_html__( 'IMEI / Serial (optional)', 'gyta-buyback' ) . '</span>';
	echo '<input type="text" class="wcpti-net-imei" style="max-width:360px;width:100%;" autocomplete="off"></label></p>';

	echo '<button type="button" class="button alt wcpti-net-apply">' . esc_html__( 'Apply trade-in credit', 'gyta-buyback' ) . '</button>';
	echo ' <span class="wcpti-net-msg" style="color:#b32d2e;font-size:13px;margin-left:8px;"></span>';
	echo '</div>';
}

/** @return string Customer-facing return instructions based on the label mode. */
function wcpti_net_return_instructions_text() {
	$days = wcpti_net_return_days();
	switch ( wcpti_net_label_mode() ) {
		case 'samsung':
			/* translators: %d: number of days */
			return sprintf( __( 'A prepaid return label will be emailed to you. Mail your trade-in within %d days of receiving your new item.', 'gyta-buyback' ), $days );
		case 'none':
			return __( 'We will send return instructions for your trade-in after your order is placed.', 'gyta-buyback' );
		case 'apple':
		default:
			/* translators: %d: number of days */
			return sprintf( __( 'A prepaid return label will be included with your new item. Mail your trade-in within %d days of receiving it.', 'gyta-buyback' ), $days );
	}
}

// Cart page + checkout placement (respecting the placement setting).
add_action( 'woocommerce_cart_collaterals', 'wcpti_net_render_cart' );
function wcpti_net_render_cart() {
	if ( in_array( wcpti_net_placement(), array( 'both', 'cart' ), true ) ) {
		wcpti_net_render_selector();
	}
}
add_action( 'woocommerce_review_order_before_payment', 'wcpti_net_render_checkout' );
function wcpti_net_render_checkout() {
	if ( in_array( wcpti_net_placement(), array( 'both', 'checkout' ), true ) ) {
		wcpti_net_render_selector();
	}
}

// Back-compat shortcode → same integrated selector.
add_shortcode( 'wcpti_tradein_credit', 'wcpti_net_credit_shortcode' );
function wcpti_net_credit_shortcode( $atts ) {
	if ( ! wcpti_net_active() ) {
		return '';
	}
	ob_start();
	wcpti_net_render_selector();
	return ob_get_clean();
}

/* ───────────────────────────── AJAX (classic) ───────────────────────────── */

add_action( 'wp_enqueue_scripts', 'wcpti_net_enqueue_assets' );
function wcpti_net_enqueue_assets() {
	if ( ! wcpti_net_active() || ! function_exists( 'is_cart' ) ) {
		return;
	}
	if ( ! is_cart() && ! is_checkout() ) {
		return;
	}
	wp_enqueue_script(
		'wcpti-net-tradein',
		WCPTI_PLUGIN_URL . 'assets/js/net-tradein.js',
		array( 'jquery' ),
		WCPTI_VERSION,
		true
	);
	wp_localize_script(
		'wcpti-net-tradein',
		'WCPTINet',
		array(
			'ajax_url' => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'wcpti_net' ),
			'i18n'     => array(
				'choose' => __( 'Please select a device first.', 'gyta-buyback' ),
				'error'  => __( 'Could not apply the trade-in credit. Please try again.', 'gyta-buyback' ),
			),
		)
	);
}

add_action( 'wp_ajax_wcpti_net_apply', 'wcpti_net_ajax_apply' );
add_action( 'wp_ajax_nopriv_wcpti_net_apply', 'wcpti_net_ajax_apply' );
function wcpti_net_ajax_apply() {
	check_ajax_referer( 'wcpti_net', 'nonce' );
	$item = isset( $_POST['item'] ) ? sanitize_text_field( wp_unslash( $_POST['item'] ) ) : '';
	$imei = isset( $_POST['imei'] ) ? sanitize_text_field( wp_unslash( $_POST['imei'] ) ) : '';
	list( $pid, $vid ) = array_pad( explode( ':', $item ), 2, 0 );
	$res = wcpti_net_apply_credit( (int) $pid, (int) $vid, $imei );
	if ( is_wp_error( $res ) ) {
		wp_send_json_error( array( 'message' => $res->get_error_message() ) );
	}
	wp_send_json_success( array( 'quote' => $res ) );
}

add_action( 'wp_ajax_wcpti_net_remove', 'wcpti_net_ajax_remove' );
add_action( 'wp_ajax_nopriv_wcpti_net_remove', 'wcpti_net_ajax_remove' );
function wcpti_net_ajax_remove() {
	check_ajax_referer( 'wcpti_net', 'nonce' );
	wcpti_net_remove_credit();
	wp_send_json_success();
}

/* ──────────────────── Order persistence + return shipping ──────────────────── */

add_action( 'woocommerce_checkout_order_processed', 'wcpti_net_save_to_order', 20, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'wcpti_net_save_to_order', 20, 1 );

function wcpti_net_save_to_order( $order ) {
	if ( ! wcpti_net_active() ) {
		return;
	}
	if ( ! $order instanceof WC_Order ) {
		$order = wc_get_order( $order );
	}
	if ( ! $order ) {
		return;
	}
	$t = wcpti_net_get_applied();
	if ( empty( $t['quote'] ) ) {
		return;
	}

	$mode        = wcpti_net_label_mode();
	$t['label_mode'] = $mode;
	$order->update_meta_data( '_wcpti_has_net_tradein', 'yes' );
	$order->update_meta_data( '_wcpti_net_tradein', $t );

	// Audit note for the merchant.
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );
	$order->add_order_note(
		sprintf(
			/* translators: 1: device, 2: credit amount with symbol */
			__( 'Trade-in credit applied: %1$s (−%2$s). Customer returns this device.', 'gyta-buyback' ),
			$t['label'] . ( ! empty( $t['condition'] ) ? ' / ' . $t['condition'] : '' ),
			$currency . wc_format_decimal( $t['quote'], '' )
		)
	);

	// Excess credit: the fixed_cart coupon caps at the cart total, so a trade-in
	// worth more than the purchase would silently lose the difference. Optionally
	// issue a coupon for the leftover.
	$purchase_subtotal = (float) $order->get_subtotal();
	$remainder         = round( (float) $t['quote'] - $purchase_subtotal, wc_get_price_decimals() );
	if ( $remainder > 0 && 'coupon' === wcpti_net_excess_handling() && function_exists( 'wcpti_create_credit_coupon' ) ) {
		$excess_code = wcpti_create_credit_coupon(
			$remainder,
			$order->get_billing_email(),
			/* translators: %d: order ID */
			sprintf( __( 'Trade-in excess credit for order #%d (trade-in value exceeded the purchase).', 'gyta-buyback' ), $order->get_id() ),
			'TRADE-'
		);
		if ( '' !== $excess_code ) {
			$order->update_meta_data( '_wcpti_net_excess_credit_code', $excess_code );
			$order->update_meta_data( '_wcpti_net_excess_credit_amount', $remainder );
			$order->add_order_note(
				sprintf(
					/* translators: 1: coupon code, 2: amount with symbol */
					__( 'Trade-in exceeded the purchase — issued excess-credit coupon %1$s worth %2$s.', 'gyta-buyback' ),
					$excess_code,
					$currency . wc_format_decimal( $remainder, '' )
				)
			);
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount with symbol, 2: coupon code */
					__( 'Your trade-in was worth more than your purchase. Here is a coupon for the difference: %1$s — use code %2$s on your next order (single use; tied to your email).', 'gyta-buyback' ),
					$currency . wc_format_decimal( $remainder, '' ),
					$excess_code
				),
				true
			);
		}
	}

	// Generate the prepaid RETURN label (inbound: customer → store) unless manual.
	if ( 'none' !== $mode
		&& function_exists( 'isLocalPickup' ) && ! isLocalPickup( $order )
		&& 'no' !== get_option( 'wcpti_settings_vpfi_use_easypost' )
		&& class_exists( 'WCPTI_EasyPost' ) ) {

		WCPTI_EasyPost::createLabel( array( 'orderObj' => $order, 'order_id' => $order->get_id() ) );

		if ( 'apple' === $mode ) {
			// Don't email it — the fulfiller includes it in the box with the new item.
			$order->update_meta_data( '_wcpti_net_label_include_with_shipment', 'yes' );
			$order->add_order_note( __( 'ACTION: include the prepaid trade-in RETURN label in the box with the new item.', 'gyta-buyback' ) );
		}
	}
	$order->save();

	WC()->session->set( 'wcpti_net_tradein', null );
}

/* ───────────────────────────── Customer comms ───────────────────────────── */

/**
 * Show the trade-in + return instructions on customer emails (samsung mode shows
 * the label link; apple mode tells them it's in the box).
 */
add_action( 'woocommerce_email_after_order_table', 'wcpti_net_email_block', 22, 4 );
function wcpti_net_email_block( $order, $sent_to_admin, $plain_text, $email ) {
	if ( $sent_to_admin || ! $order instanceof WC_Order || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) ) {
		return;
	}
	$t        = $order->get_meta( '_wcpti_net_tradein' );
	$mode     = isset( $t['label_mode'] ) ? $t['label_mode'] : wcpti_net_label_mode();
	$days     = wcpti_net_return_days();
	$label    = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );

	$heading = esc_html__( 'Your trade-in', 'gyta-buyback' );
	$device  = isset( $t['label'] ) ? $t['label'] : '';
	$credit  = isset( $t['quote'] ) ? $currency . wc_format_decimal( $t['quote'], '' ) : '';

	if ( 'samsung' === $mode && $label ) {
		/* translators: %d days */
		$instr = sprintf( __( 'Your prepaid return label is ready. Mail %1$s within %2$d days of receiving your new item.', 'gyta-buyback' ), $device, $days );
	} elseif ( 'apple' === $mode ) {
		/* translators: %d days */
		$instr = sprintf( __( 'A prepaid return label is included with your new item. Mail %1$s within %2$d days of receiving it.', 'gyta-buyback' ), $device, $days );
	} else {
		$instr = __( 'We will send return instructions shortly.', 'gyta-buyback' );
	}

	if ( $plain_text ) {
		echo "\n==========\n" . $heading . "\n==========\n";
		echo $device . ( $credit ? " — credit {$credit}" : '' ) . "\n";
		echo wp_strip_all_tags( $instr ) . "\n";
		if ( 'samsung' === $mode && $label ) {
			echo esc_html__( 'Return label:', 'gyta-buyback' ) . ' ' . esc_url( $label ) . "\n";
		}
		echo "\n";
		return;
	}
	?>
	<div style="margin-bottom:30px;padding:15px;background:#f0f6fc;border-left:4px solid #2271b1;border-radius:4px;">
		<h3 style="margin:0 0 8px;font-size:16px;color:#333;"><?php echo esc_html( $heading ); ?></h3>
		<p style="margin:4px 0;"><strong><?php echo esc_html( $device ); ?></strong><?php echo $credit ? ' — ' . esc_html__( 'credit', 'gyta-buyback' ) . ' ' . esc_html( $credit ) : ''; ?></p>
		<p style="margin:4px 0;color:#444;"><?php echo esc_html( $instr ); ?></p>
		<?php if ( 'samsung' === $mode && $label ) : ?>
			<p style="margin:8px 0 0;"><a href="<?php echo esc_url( $label ); ?>" target="_blank" style="color:#2271b1;"><?php esc_html_e( 'Download / print return label', 'gyta-buyback' ); ?></a></p>
		<?php endif; ?>
	</div>
	<?php
}

/** Thank-you page summary. */
add_action( 'woocommerce_thankyou', 'wcpti_net_thankyou', 8, 1 );
function wcpti_net_thankyou( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) ) {
		return;
	}
	$t        = $order->get_meta( '_wcpti_net_tradein' );
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );
	echo '<section class="wcpti-net-thankyou" style="margin:18px 0;padding:14px 16px;border:1px solid #dcdcde;border-radius:8px;background:#f0f6fc;">';
	echo '<h3 style="margin:0 0 6px;">' . esc_html__( 'Your trade-in', 'gyta-buyback' ) . '</h3>';
	echo '<p style="margin:4px 0;"><strong>' . esc_html( isset( $t['label'] ) ? $t['label'] : '' ) . '</strong>'
		. ( ! empty( $t['condition'] ) ? ' <span style="color:#646970;">(' . esc_html( $t['condition'] ) . ')</span>' : '' )
		. ( isset( $t['quote'] ) ? ' — ' . esc_html__( 'credit', 'gyta-buyback' ) . ' ' . esc_html( $currency . wc_format_decimal( $t['quote'], '' ) ) : '' )
		. '</p>';
	echo '<p style="margin:4px 0;color:#444;">' . esc_html( wcpti_net_return_instructions_text() ) . '</p>';
	echo '</section>';
}

/* ───────────────────────────── Admin order panel ───────────────────────────── */

add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_net_admin_display' );
function wcpti_net_admin_display( $order ) {
	if ( ! $order instanceof WC_Order || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) ) {
		return;
	}
	$t        = $order->get_meta( '_wcpti_net_tradein' );
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );
	$mode     = isset( $t['label_mode'] ) ? $t['label_mode'] : '';
	$label    = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );

	echo '<div class="wcpti-net-tradein" style="clear:both;margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:4px;">';
	echo '<h3 style="margin-top:0;">' . esc_html__( 'Trade-In Credit Applied', 'gyta-buyback' ) . '</h3>';
	if ( ! empty( $t['label'] ) ) {
		echo '<p style="margin:4px 0;"><strong>' . esc_html__( 'Device:', 'gyta-buyback' ) . '</strong> ' . esc_html( $t['label'] ) . '</p>';
	}
	if ( ! empty( $t['condition'] ) ) {
		echo '<p style="margin:4px 0;"><strong>' . esc_html__( 'Condition:', 'gyta-buyback' ) . '</strong> ' . esc_html( $t['condition'] ) . '</p>';
	}
	if ( ! empty( $t['imei'] ) ) {
		echo '<p style="margin:4px 0;"><strong>' . esc_html__( 'IMEI / Serial:', 'gyta-buyback' ) . '</strong> ' . esc_html( $t['imei'] ) . '</p>';
	}
	if ( isset( $t['quote'] ) ) {
		echo '<p style="margin:4px 0;"><strong>' . esc_html__( 'Credit given:', 'gyta-buyback' ) . '</strong> ' . esc_html( $currency . wc_format_decimal( $t['quote'], '' ) ) . '</p>';
	}
	if ( 'yes' === $order->get_meta( '_wcpti_net_label_include_with_shipment' ) ) {
		echo '<p style="margin:8px 0 4px;padding:6px 8px;background:#fcf3cf;border-radius:4px;"><strong>📦 ' . esc_html__( 'Include the prepaid RETURN label in the box with the new item.', 'gyta-buyback' ) . '</strong></p>';
	} elseif ( 'samsung' === $mode ) {
		echo '<p style="margin:8px 0 4px;color:#646970;">' . esc_html__( 'Return label emailed to the customer.', 'gyta-buyback' ) . '</p>';
	}
	if ( $label ) {
		echo '<p style="margin:4px 0;"><a href="' . esc_url( $label ) . '" target="_blank">' . esc_html__( 'View / print return label', 'gyta-buyback' ) . '</a></p>';
	}
	echo '<p style="color:#646970;font-size:12px;margin:6px 0 0;">' . esc_html__( 'Inspect the device on arrival; adjust manually (refund/charge) if it differs from what was declared.', 'gyta-buyback' ) . '</p>';
	echo '</div>';
}
