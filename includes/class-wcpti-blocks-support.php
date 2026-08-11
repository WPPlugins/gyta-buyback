<?php
/**
 * WooCommerce Block Checkout – Payment Gateway Support
 *
 * Registers the plugin's custom payment gateways with the block-based cart
 * and checkout so they appear when the merchant uses the Checkout Block.
 *
 * @package GytaBuyback
 * @since   1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bootstrap block-checkout support once WooCommerce Blocks is loaded.
 */
add_action( 'woocommerce_blocks_loaded', 'wcpti_register_block_payment_methods' );

/**
 * Register every enabled WCPTI payout gateway with the Blocks Payments API.
 *
 * @return void
 */
function wcpti_register_block_payment_methods() {

	// Bail if the Blocks Payments API is not available.
	if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		return;
	}

	// Include the generic block payment method class.
	require_once __DIR__ . '/class-wcpti-block-payment-method.php';

	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $registry ) {
			// --- Free gateways (always registered) ---
			$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_check' ) );
			$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_paypal' ) );
			// NOTE: must match the classic gateway id (wcpti_amazon_giftcard) so
			// WCPTI_Block_Payment_Method::get_gateway() can resolve it. The old
			// 'wcpti_amazon_gift_card' never matched and the method silently
			// failed to appear in block checkout.
			$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_amazon_giftcard' ) );

			// --- Premium gateways ---
			if ( function_exists( 'wcpti_fs' ) && wcpti_fs()->can_use_premium_code__premium_only() ) {
				$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_store_credit' ) );
				$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_zelle' ) );
				$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_venmo' ) );
				$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_interac' ) );
				$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_ach_no_input' ) );
				$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_uk_bank_transfer' ) );
				$registry->register( new WCPTI_Block_Payment_Method( 'wcpti_crypto' ) );
			}
		}
	);
}

/**
 * Bridge block-checkout (Store API) payment fields into $_POST and stamp the
 * trade-in flag.
 *
 * The legacy gateway process_payment() reads payout-destination fields from
 * $_POST. On the block/Store API checkout path $_POST is empty (fields arrive
 * as the request's `payment_data` array), so those fields were silently
 * dropped — merchants got block orders with no payout destination. We copy
 * payment_data into $_POST here, before the gateway runs, so the existing
 * process_payment() persists them unchanged (no duplicated meta-save logic).
 *
 * We also stamp `_wcpti_is_tradein` (+ cart weight for trade-ins) here, because
 * the Store API does NOT fire the classic `woocommerce_checkout_update_order_meta`
 * hook that wcpti_save_weight_order() relies on.
 *
 * @param WC_Order        $order   The order being created.
 * @param WP_REST_Request $request The Store API checkout request.
 */
add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'wcpti_blocks_bridge_payment_data', 10, 2 );

/**
 * Stamp trade-in metadata onto orders created through the block checkout.
 *
 * @param WC_Order        $order   Order being created by the Store API.
 * @param WP_REST_Request $request The Store API checkout request.
 * @return void
 */
function wcpti_blocks_bridge_payment_data( $order, $request ) {
	if ( function_exists( 'wcpti_cart_is_tradein' ) ) {
		$is_tradein = wcpti_cart_is_tradein();
		$order->update_meta_data( '_wcpti_is_tradein', $is_tradein ? 'yes' : 'no' );
		if ( $is_tradein && function_exists( 'WC' ) && WC()->cart ) {
			$order->update_meta_data( '_cart_weight', sanitize_text_field( WC()->cart->get_cart_contents_weight() ) );
		}
	}

	$payment_data = isset( $request['payment_data'] ) ? $request['payment_data'] : array();
	if ( ! empty( $payment_data ) && is_array( $payment_data ) ) {
		foreach ( $payment_data as $pair ) {
			if ( isset( $pair['key'], $pair['value'] ) ) {
				$_POST[ sanitize_text_field( $pair['key'] ) ] = wc_clean( wp_unslash( $pair['value'] ) );
			}
		}
	}
}

/**
 * Declare compatibility with the WooCommerce cart/checkout blocks feature.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'cart_checkout_blocks',
				WCPTI_PLUGIN_DIR . 'gyta-buyback.php',
				true
			);
		}
	} 
);

/**
 * Buyback mode — relabel the block checkout "Place order" button.
 *
 * The classic `woocommerce_order_button_text` filter (includes/buttons.php) does
 * not reach the block checkout, whose button is React-rendered. WooCommerce
 * Blocks exposes the `placeOrderButtonLabel` checkout filter for exactly this;
 * we register it inline (no separate asset) with the server-rendered, already-
 * translated label JSON-injected. Only loads on a block checkout in buyback mode.
 */
add_action( 'wp_enqueue_scripts', 'wcpti_buyback_block_checkout_button' );

/**
 * Relabel the block-checkout Place Order button for buyback mode.
 *
 * @return void
 */
function wcpti_buyback_block_checkout_button() {
	if ( ! function_exists( 'wcpti_store_mode' ) || 'buyback' !== wcpti_store_mode() ) {
		return;
	}
	if ( ! function_exists( 'is_checkout' ) || ! is_checkout()
		|| ! function_exists( 'has_block' ) || ! has_block( 'woocommerce/checkout' ) ) {
		return;
	}
	if ( ! wp_script_is( 'wc-blocks-checkout', 'registered' ) ) {
		return;
	}
	wp_enqueue_script( 'wc-blocks-checkout' );
	$label = wp_json_encode( wcpti_buyback_checkout_button_label() );
	wp_add_inline_script(
		'wc-blocks-checkout',
		'window.wc && wc.blocksCheckout && wc.blocksCheckout.registerCheckoutFilters(' .
		'"gyta-buyback",{placeOrderButtonLabel:function(){return ' . $label . ';}});'
	);
}
