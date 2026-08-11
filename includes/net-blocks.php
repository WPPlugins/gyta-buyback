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
 * @package GytaBuyback
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'woocommerce_blocks_loaded', 'wcpti_net_blocks_register' );

/**
 * Register the Store API integration: cart extension data and the update callback.
 *
 * @return void
 */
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

/**
 * Build the cart extension data payload for the Store API.
 *
 * @return array Cart extension data: every applied trade-in item (multi-item).
 */
function wcpti_net_blocks_cart_data() {
	$items = function_exists( 'wcpti_net_get_items' ) ? wcpti_net_get_items() : array();
	$out   = array();
	foreach ( $items as $it ) {
		$out[] = array(
			'id'        => isset( $it['id'] ) ? (string) $it['id'] : '',
			'quote'     => (float) ( isset( $it['quote'] ) ? $it['quote'] : 0 ),
			'label'     => isset( $it['label'] ) ? (string) $it['label'] : '',
			'condition' => isset( $it['condition'] ) ? (string) $it['condition'] : '',
		);
	}
	return array(
		'items'   => $out,
		'total'   => function_exists( 'wcpti_net_total_quote' ) ? (float) wcpti_net_total_quote() : 0.0,
		// Back-compat single-item view for any cached block JS.
		'applied' => empty( $out ) ? null : array(
			'quote'     => function_exists( 'wcpti_net_total_quote' ) ? (float) wcpti_net_total_quote() : $out[0]['quote'],
			'label'     => $out[0]['label'],
			'condition' => $out[0]['condition'],
		),
	);
}

/**
 * Describe the cart extension data for the Store API.
 *
 * @return array Schema for the cart extension data.
 */
function wcpti_net_blocks_cart_schema() {
	$item_props = array(
		'id'        => array(
			'type'     => 'string',
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		),
		'quote'     => array(
			'type'     => 'number',
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		),
		'label'     => array(
			'type'     => 'string',
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		),
		'condition' => array(
			'type'     => 'string',
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		),
	);
	return array(
		'items'   => array(
			'description' => __( 'Applied trade-in items.', 'gyta-buyback' ),
			'type'        => 'array',
			'readonly'    => true,
			'context'     => array( 'view', 'edit' ),
			'items'       => array(
				'type'       => 'object',
				'properties' => $item_props,
			),
		),
		'total'   => array(
			'description' => __( 'Total trade-in credit.', 'gyta-buyback' ),
			'type'        => 'number',
			'readonly'    => true,
			'context'     => array( 'view', 'edit' ),
		),
		'applied' => array(
			'description' => __( 'Applied trade-in credit (aggregate, back-compat).', 'gyta-buyback' ),
			'type'        => array( 'object', 'null' ),
			'readonly'    => true,
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'quote'     => array(
					'type'     => 'number',
					'context'  => array( 'view', 'edit' ),
					'readonly' => true,
				),
				'label'     => array(
					'type'     => 'string',
					'context'  => array( 'view', 'edit' ),
					'readonly' => true,
				),
				'condition' => array(
					'type'     => 'string',
					'context'  => array( 'view', 'edit' ),
					'readonly' => true,
				),
			),
		),
	);
}

/**
 * Store API update callback (extensionCartUpdate namespace 'wcpti-net').
 *
 * @param array $data { action: 'apply'|'remove', item: 'pid:vid', imei: string }.
 *
 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When applying the credit fails, so the block surfaces the error.
 */
function wcpti_net_blocks_update( $data ) {
	if ( ! function_exists( 'wcpti_net_active' ) || ! wcpti_net_active() ) {
		return;
	}
	$action = isset( $data['action'] ) ? sanitize_text_field( $data['action'] ) : '';
	if ( 'remove' === $action ) {
		$item_id = isset( $data['item_id'] ) ? sanitize_text_field( $data['item_id'] ) : '';
		wcpti_net_remove_credit( $item_id );
		return;
	}
	if ( 'apply' === $action ) {
		$item              = isset( $data['item'] ) ? sanitize_text_field( $data['item'] ) : '';
		$imei              = isset( $data['imei'] ) ? sanitize_text_field( $data['imei'] ) : '';
		$answers           = isset( $data['answers'] ) && is_array( $data['answers'] ) ? $data['answers'] : array();
		list( $pid, $vid ) = array_pad( explode( ':', $item ), 2, 0 );
		$res               = wcpti_net_apply_credit( (int) $pid, (int) $vid, $imei, $answers );
		if ( is_wp_error( $res ) && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			// Surface as a 400 so extensionCartUpdate rejects and the block shows the message.
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( $res->get_error_code() ), esc_html( $res->get_error_message() ), 400 );
		}
	}
}

add_action( 'wp_enqueue_scripts', 'wcpti_net_blocks_enqueue' );

/**
 * Enqueue the block selector JS on block cart/checkout pages (net mode only),
 * with the static catalog + CTA localized.
 *
 * @return void
 */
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
			// Quiz pricing: labels/keys for the radios; pcts are display-only —
			// the server recomputes the quote from the submitted keys.
			'quiz'    => array(
				'enabled'   => function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled(),
				'questions' => function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled() ? wcpti_quiz_questions() : array(),
			),
			'i18n'    => array(
				'error' => __( 'Could not apply the trade-in credit. Please try again.', 'gyta-buyback' ),
			),
		)
	);

	// Load the bundled JSON translations for this block script — without
	// this the languages/*-<md5>.json catalogues are never fetched and every
	// wp.i18n __() string in the block renders in English.
	if ( function_exists( 'wp_set_script_translations' ) ) {
		wp_set_script_translations( 'wcpti-net-block', 'gyta-buyback', WCPTI_PLUGIN_DIR . 'languages' );
	}
}
