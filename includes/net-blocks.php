<?php
/**
 * Net settlement — block (Store API) checkout integration.
 *
 * Bridges the integrated trade-in selector into the Cart/Checkout blocks:
 *   - A Store API **update callback** (`wcpti-net`) runs apply/remove on the live
 *     cart, so the block re-fetches the updated cart (with the virtual coupon
 *     discount) automatically — no page reload.
 *   - The applied state is exposed as **cart extension data** (`wcpti_net`) so the
 *     block re-renders after each update.
 *   - The (static) tradeable catalog + CTA are passed to the block JS via
 *     localized script data.
 *
 * The selector UI is a `@wordpress/plugins` fill into the blocks' Discounts slot
 * (see assets/js/net-tradein-block.js). Net-only; loads only on block cart/checkout.
 *
 * @package GytaBuyBack
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'woocommerce_blocks_loaded', 'wcpti_net_blocks_register' );

function wcpti_net_blocks_register() {

	// Expose the applied trade-in as cart extension data (refreshes after updates).
	if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) && class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema' ) ) {
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => 'wcpti_net',
				'data_callback'   => 'wcpti_net_blocks_cart_data',
				'schema_callback' => 'wcpti_net_blocks_cart_schema',
				'schema_type'     => ARRAY_A,
			)
		);
	}

	// Server-side apply/remove driven by the block via extensionCartUpdate().
	if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'wcpti-net',
				'callback'  => 'wcpti_net_blocks_update',
			)
		);
	}
}

/** @return array Cart extension data: the currently applied trade-in (or null). */
function wcpti_net_blocks_cart_data() {
	$applied = function_exists( 'wcpti_net_get_applied' ) ? wcpti_net_get_applied() : null;
	if ( empty( $applied['quote'] ) ) {
		return array( 'applied' => null );
	}
	return array(
		'applied' => array(
			'quote'     => (float) $applied['quote'],
			'label'     => isset( $applied['label'] ) ? (string) $applied['label'] : '',
			'condition' => isset( $applied['condition'] ) ? (string) $applied['condition'] : '',
		),
	);
}

/** @return array Schema for the cart extension data. */
function wcpti_net_blocks_cart_schema() {
	return array(
		'applied' => array(
			'description' => __( 'Applied trade-in credit.', 'gyta-buyback' ),
			'type'        => array( 'object', 'null' ),
			'readonly'    => true,
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'quote'     => array( 'type' => 'number', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
				'label'     => array( 'type' => 'string', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
				'condition' => array( 'type' => 'string', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
			),
		),
	);
}

/**
 * Store API update callback (extensionCartUpdate namespace 'wcpti-net').
 *
 * @param array $data { action: 'apply'|'remove', item: 'pid:vid', imei: string }.
 */
function wcpti_net_blocks_update( $data ) {
	if ( ! function_exists( 'wcpti_net_active' ) || ! wcpti_net_active() ) {
		return;
	}
	$action = isset( $data['action'] ) ? sanitize_text_field( $data['action'] ) : '';
	if ( 'remove' === $action ) {
		wcpti_net_remove_credit();
		return;
	}
	if ( 'apply' === $action ) {
		$item = isset( $data['item'] ) ? sanitize_text_field( $data['item'] ) : '';
		$imei = isset( $data['imei'] ) ? sanitize_text_field( $data['imei'] ) : '';
		list( $pid, $vid ) = array_pad( explode( ':', $item ), 2, 0 );
		wcpti_net_apply_credit( (int) $pid, (int) $vid, $imei );
	}
}

/**
 * Enqueue the block selector JS on block cart/checkout pages (net mode only),
 * with the static catalog + CTA localized.
 */
add_action( 'wp_enqueue_scripts', 'wcpti_net_blocks_enqueue' );

function wcpti_net_blocks_enqueue() {
	if ( ! function_exists( 'wcpti_net_active' ) || ! wcpti_net_active() || ! function_exists( 'has_block' ) ) {
		return;
	}
	$on_block_checkout = ( function_exists( 'is_checkout' ) && is_checkout() && has_block( 'woocommerce/checkout' ) );
	$on_block_cart     = ( function_exists( 'is_cart' ) && is_cart() && has_block( 'woocommerce/cart' ) );
	if ( ! $on_block_checkout && ! $on_block_cart ) {
		return;
	}

	wp_enqueue_script(
		'wcpti-net-block',
		WCPTI_PLUGIN_URL . 'assets/js/net-tradein-block.js',
		array( 'wc-blocks-checkout', 'wp-element', 'wp-data', 'wp-plugins', 'wp-i18n', 'wp-html-entities' ),
		WCPTI_VERSION,
		true
	);
	wp_localize_script(
		'wcpti-net-block',
		'WCPTINetBlock',
		array(
			'active'  => true,
			'cta'     => wcpti_net_cta_label(),
			'catalog' => wcpti_net_tradeable_groups(),
		)
	);
}
