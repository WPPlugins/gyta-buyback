<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x; renaming breaks backwards compatibility.
/**
 * P1-A — Trade-in device details capture (condition / IMEI / notes).
 *
 * For the items a customer is TRADING IN (Buyback & Dual modes), capture each
 * device's condition, IMEI/serial and notes, stored as visible line-item meta
 * (WooCommerce renders it on the order, emails, and the order view natively).
 *
 * IMPORTANT — this is NOT the Net "trade in toward a purchase" picker. That is a
 * separate flow in includes/net_settlement.php (the customer selecting an old
 * device for credit toward a NEW purchase), shown only in Net store mode. Keep
 * the two separate: this file only runs for trade-in items in Buyback/Dual.
 *
 * Source of truth = the cart item's `_wcpti_device` data, so details captured at
 * ANY enabled placement (product page / cart / checkout — classic or block) flow
 * through to the order line item. Premium + opt-in.
 *
 * @package GytaBuyback
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Line-item meta keys.
 *
 * These are STABLE, language-independent keys. Until 1.6.1 the details were
 * stored under the *translated* label ("Condition", "IMEI / Serial", …), which
 * meant the stored key changed with the site language — so a store that
 * switched locale (or a report/CSV/export written in English) could no longer
 * find the value it had just written. The human label is applied at display
 * time instead, via woocommerce_order_item_display_meta_key below.
 *
 * They deliberately do NOT start with an underscore: WooCommerce treats
 * "_"-prefixed item meta as hidden and would drop it from the order screen,
 * emails and the customer's order view — the three places these belong.
 */
define( 'WCPTI_ITEM_META_CONDITION', 'wcpti_condition' );
define( 'WCPTI_ITEM_META_IMEI', 'wcpti_imei' );
define( 'WCPTI_ITEM_META_NOTES', 'wcpti_notes' );

/**
 * Map each stable line-item meta key to its translated display label.
 *
 * @return array<string,string> Stable meta key => translated display label.
 */
function wcpti_item_meta_labels() {
	return array(
		WCPTI_ITEM_META_CONDITION => __( 'Condition', 'gyta-buyback' ),
		WCPTI_ITEM_META_IMEI      => __( 'IMEI / Serial', 'gyta-buyback' ),
		WCPTI_ITEM_META_NOTES     => __( 'Customer Notes', 'gyta-buyback' ),
	);
}

// Show the friendly, translated label wherever WooCommerce renders item meta
// (order screen, emails, thank-you page, My Account, packing slips).
add_filter( 'woocommerce_order_item_display_meta_key', 'wcpti_item_display_meta_key', 10, 2 );
/**
 * Swap a stable device meta key for its translated display label.
 *
 * @param string $display_key The key as WooCommerce would display it.
 * @param object $meta        The WC_Meta_Data being rendered.
 * @return string The translated label, or the original display key.
 */
function wcpti_item_display_meta_key( $display_key, $meta ) {
	$labels = wcpti_item_meta_labels();
	$key    = is_object( $meta ) ? (string) $meta->key : '';
	return isset( $labels[ $key ] ) ? $labels[ $key ] : $display_key;
}

/**
 * Read one device detail off an order line item.
 *
 * Reads the stable key first, then falls back to the pre-1.6.1 translated keys
 * (current locale, then English) so orders placed before the upgrade still
 * render and still export.
 *
 * @param WC_Order_Item $item  Line item.
 * @param string        $which 'condition' | 'imei' | 'notes'.
 * @return string
 */
function wcpti_item_device_meta( $item, $which ) {
	if ( ! $item instanceof WC_Order_Item ) {
		return '';
	}
	$map = array(
		'condition' => array( WCPTI_ITEM_META_CONDITION, __( 'Condition', 'gyta-buyback' ), 'Condition' ),
		'imei'      => array( WCPTI_ITEM_META_IMEI, __( 'IMEI / Serial', 'gyta-buyback' ), 'IMEI / Serial' ),
		'notes'     => array( WCPTI_ITEM_META_NOTES, __( 'Customer Notes', 'gyta-buyback' ), 'Customer Notes' ),
	);
	if ( ! isset( $map[ $which ] ) ) {
		return '';
	}
	foreach ( $map[ $which ] as $key ) {
		$val = (string) $item->get_meta( $key );
		if ( '' !== $val ) {
			return $val;
		}
	}
	return '';
}

/**
 * Whether per-device detail capture is active (premium + opt-in).
 *
 * @return bool True when the premium code can run and the setting is on.
 */
function wcpti_device_details_enabled() {
	return wcpti_fs()->can_use_premium_code__premium_only()
		&& 'yes' === get_option( 'wcpti_settings_collect_device_details' );
}

/**
 * The configured placement for the device detail fields.
 *
 * @return string Placement: 'checkout' | 'cart' | 'product' | 'all'.
 */
function wcpti_device_details_placement() {
	$p = get_option( 'wcpti_settings_device_details_placement', 'checkout' );
	return in_array( $p, array( 'checkout', 'cart', 'product', 'all' ), true ) ? $p : 'checkout';
}

/**
 * Whether the device detail fields should render at a given location.
 *
 * @param string $where Location being rendered: 'product' | 'cart' | 'checkout'.
 * @return bool True when the feature is on and the placement matches.
 */
function wcpti_device_show_at( $where ) {
	if ( ! wcpti_device_details_enabled() ) {
		return false;
	}
	$p = wcpti_device_details_placement();
	return 'all' === $p || $p === $where;
}

/**
 * The condition options offered in the Condition select.
 *
 * @return string[] Configured condition options (one per line), with defaults.
 */
function wcpti_device_condition_options() {
	$raw  = (string) get_option( 'wcpti_settings_device_conditions', '' );
	$opts = array();
	foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
		$line = trim( $line );
		if ( '' !== $line ) {
			$opts[] = $line;
		}
	}
	if ( empty( $opts ) ) {
		$opts = array(
			__( 'Like New', 'gyta-buyback' ),
			__( 'Good', 'gyta-buyback' ),
			__( 'Fair', 'gyta-buyback' ),
			__( 'Broken / For Parts', 'gyta-buyback' ),
		);
	}
	return $opts;
}

/**
 * Whether a product is trade-in-eligible for device detail capture.
 *
 * @param WC_Product $product The product being checked.
 * @return bool True when eligible (Buyback: all; Dual: per role; Net: no).
 */
function wcpti_device_product_eligible( $product ) {
	$mode = wcpti_store_mode();
	if ( 'buyback' === $mode ) {
		return true;
	}
	if ( 'dual' === $mode && function_exists( 'wcpti_product_allows_tradein' ) ) {
		return wcpti_product_allows_tradein( $product );
	}
	return false; // Net handles its own trade-in selector.
}

/**
 * Shared, consistent "device details" card markup (reused on product page, cart
 * and classic checkout). Field names are nested under $name_base.
 *
 * @param string $name_base Input name prefix, e.g. "wcpti_device[KEY]".
 * @param array  $values    Current values { condition, imei, notes }.
 * @param string $heading   Optional card heading (item name).
 */
function wcpti_render_device_fields( $name_base, $values = array(), $heading = '' ) {
	$conditions = wcpti_device_condition_options();
	$required   = 'yes' === get_option( 'wcpti_settings_device_imei_required' );
	$cond       = isset( $values['condition'] ) ? $values['condition'] : '';
	$imei       = isset( $values['imei'] ) ? $values['imei'] : '';
	$notes      = isset( $values['notes'] ) ? $values['notes'] : '';

	echo '<div class="wcpti-device-card" style="margin:10px 0;padding:12px 14px;border:1px solid #e0e0e0;border-radius:6px;background:#fafbfc;max-width:380px;">';
	if ( '' !== $heading ) {
		echo '<div class="wcpti-device-card__title" style="font-weight:600;margin-bottom:8px;">' . esc_html( $heading ) . '</div>';
	}
	// When the condition QUIZ prices the item, its snapshot is the condition
	// record — hide the free-text condition select to avoid double-asking.
	if ( ! function_exists( 'wcpti_quiz_enabled' ) || ! wcpti_quiz_enabled() ) {
		echo '<p style="margin:0 0 8px;"><label style="display:block;font-size:13px;margin-bottom:3px;">' . esc_html__( 'Condition', 'gyta-buyback' ) . '</label>';
		echo '<select name="' . esc_attr( $name_base ) . '[condition]" style="width:100%;">';
		echo '<option value="">' . esc_html__( 'Select condition…', 'gyta-buyback' ) . '</option>';
		foreach ( $conditions as $c ) {
			echo '<option value="' . esc_attr( $c ) . '"' . selected( $cond, $c, false ) . '>' . esc_html( $c ) . '</option>';
		}
		echo '</select></p>';
	}
	echo '<p style="margin:0 0 8px;"><label style="display:block;font-size:13px;margin-bottom:3px;">' . esc_html__( 'IMEI / Serial', 'gyta-buyback' ) . ( $required ? ' *' : '' ) . '</label>';
	echo '<input type="text" name="' . esc_attr( $name_base ) . '[imei]" value="' . esc_attr( $imei ) . '" autocomplete="off"' . ( $required ? ' required' : '' ) . ' style="width:100%;"></p>';
	echo '<p style="margin:0;"><label style="display:block;font-size:13px;margin-bottom:3px;">' . esc_html__( 'Notes (optional)', 'gyta-buyback' ) . '</label>';
	echo '<textarea name="' . esc_attr( $name_base ) . '[notes]" rows="2" style="width:100%;">' . esc_textarea( $notes ) . '</textarea></p>';
	echo '</div>';
}

/**
 * Sanitize a raw { condition, imei, notes } array.
 *
 * @param mixed $raw Raw submitted value (any non-array becomes empty fields).
 * @return array Sanitized { condition, imei, notes } strings.
 */
function wcpti_device_sanitize( $raw ) {
	$raw = is_array( $raw ) ? $raw : array();
	return array(
		'condition' => isset( $raw['condition'] ) ? sanitize_text_field( $raw['condition'] ) : '',
		'imei'      => isset( $raw['imei'] ) ? sanitize_text_field( $raw['imei'] ) : '',
		'notes'     => isset( $raw['notes'] ) ? sanitize_textarea_field( $raw['notes'] ) : '',
	);
}

/* ───────────────────────── Product page placement ───────────────────────── */

add_action( 'woocommerce_before_add_to_cart_button', 'wcpti_device_product_fields' );
/**
 * Render the device detail fields on the single product page.
 */
function wcpti_device_product_fields() {
	global $product;
	if ( ! wcpti_device_show_at( 'product' ) || ! $product instanceof WC_Product || ! wcpti_device_product_eligible( $product ) ) {
		return;
	}
	echo '<div class="wcpti-device-pdp" style="margin:14px 0;">';
	echo '<h4 style="margin:0 0 6px;">' . esc_html__( 'Tell us about your device', 'gyta-buyback' ) . '</h4>';
	wcpti_render_device_fields( 'wcpti_device_pdp' );
	echo '</div>';
}

// Capture product-page values into the cart item.
add_filter( 'woocommerce_add_cart_item_data', 'wcpti_device_capture_pdp', 20 );
/**
 * Capture product-page device details into the new cart item's data.
 *
 * @param array $cart_item_data Cart item data being built.
 * @return array Cart item data with `_wcpti_device` added when posted.
 */
function wcpti_device_capture_pdp( $cart_item_data ) {
	if ( ! wcpti_device_show_at( 'product' ) ) {
		return $cart_item_data;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- runs inside WooCommerce's add-to-cart nonce flow.
	if ( isset( $_POST['wcpti_device_pdp'] ) && is_array( $_POST['wcpti_device_pdp'] ) ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- array sanitized field-by-field in wcpti_device_sanitize(); WooCommerce add-to-cart nonce flow.
		$cart_item_data['_wcpti_device'] = wcpti_device_sanitize( wp_unslash( $_POST['wcpti_device_pdp'] ) );
	}
	return $cart_item_data;
}

/* ───────────────────────────── Cart placement ───────────────────────────── */

add_action( 'woocommerce_after_cart_item_name', 'wcpti_device_cart_fields', 10, 2 );
/**
 * Render the device detail fields under each item on the cart page.
 *
 * @param array  $cart_item     The cart item being rendered.
 * @param string $cart_item_key The cart item key.
 */
function wcpti_device_cart_fields( $cart_item, $cart_item_key ) {
	if ( ! wcpti_device_show_at( 'cart' ) || ! wcpti_cart_is_tradein() ) {
		return;
	}
	$values = isset( $cart_item['_wcpti_device'] ) ? $cart_item['_wcpti_device'] : array();
	echo '<div class="wcpti-device-cart">';
	wcpti_render_device_fields( 'cart[' . esc_attr( $cart_item_key ) . '][wcpti_device]', $values );
	echo '<p style="font-size:12px;color:#646970;margin:4px 0 0;">' . esc_html__( 'Click “Update cart” to save.', 'gyta-buyback' ) . '</p>';
	echo '</div>';
}

// Save cart-page values when the cart is updated.
add_action( 'woocommerce_cart_updated', 'wcpti_device_save_cart_fields' );
/**
 * Persist cart-page device details into the cart session on cart update.
 */
function wcpti_device_save_cart_fields() {
	if ( ! wcpti_device_show_at( 'cart' ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- each item is sanitized below via wcpti_device_sanitize(); runs on WooCommerce's cart update (its own nonce).
	$cart_post = ( isset( $_POST['cart'] ) && is_array( $_POST['cart'] ) ) ? wp_unslash( $_POST['cart'] ) : array();
	if ( empty( $cart_post ) ) {
		return;
	}
	$changed = false;
	foreach ( WC()->cart->get_cart() as $key => $item ) {
		if ( isset( $cart_post[ $key ]['wcpti_device'] ) ) {
			WC()->cart->cart_contents[ $key ]['_wcpti_device'] = wcpti_device_sanitize( $cart_post[ $key ]['wcpti_device'] );
			$changed = true;
		}
	}
	if ( $changed ) {
		WC()->cart->set_session();
	}
}

/* ──────────────────────── Checkout (classic) placement ──────────────────────── */

add_action( 'woocommerce_after_order_notes', 'wcpti_render_device_details_fields' );
/**
 * Render one device detail card per trade-in cart item on classic checkout.
 */
function wcpti_render_device_details_fields() {
	if ( ! wcpti_device_show_at( 'checkout' ) || ! wcpti_cart_is_tradein() || ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	echo '<div id="wcpti-device-details">';
	echo '<h3>' . esc_html__( 'Device Details', 'gyta-buyback' ) . '</h3>';
	echo '<p>' . esc_html__( 'Tell us about the item(s) you are sending in.', 'gyta-buyback' ) . '</p>';
	foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
		$product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
		$name    = ( $product && is_callable( array( $product, 'get_name' ) ) ) ? $product->get_name() : __( 'Item', 'gyta-buyback' );
		$values  = isset( $cart_item['_wcpti_device'] ) ? $cart_item['_wcpti_device'] : array();
		wcpti_render_device_fields( "wcpti_device[$cart_item_key]", $values, $name );
	}
	echo '</div>';
}

/**
 * Is every trade-in cart item missing its required IMEI?
 *
 * Shared by the classic checkout and the Store API so the rule cannot be
 * bypassed by checking out through the block cart — the setting exists as a
 * fraud/dispute control, and a device with no serial to match it against
 * defeats the point.
 *
 * @param array $posted Optional posted wcpti_device map (classic checkout).
 * @return bool True when at least one item has no IMEI.
 */
function wcpti_device_imei_missing( $posted = array() ) {
	if ( ! wcpti_device_details_enabled() || ! wcpti_cart_is_tradein() ) {
		return false;
	}
	if ( 'yes' !== get_option( 'wcpti_settings_device_imei_required' ) ) {
		return false;
	}
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return false;
	}
	foreach ( WC()->cart->get_cart() as $key => $cart_item ) {
		$imei = isset( $posted[ $key ]['imei'] ) ? trim( sanitize_text_field( $posted[ $key ]['imei'] ) ) : '';
		if ( '' === $imei && ! empty( $cart_item['_wcpti_device']['imei'] ) ) {
			$imei = $cart_item['_wcpti_device']['imei'];
		}
		if ( '' === $imei ) {
			return true;
		}
	}
	return false;
}

/**
 * The shared IMEI-required validation error message.
 *
 * @return string The translated error message.
 */
function wcpti_device_imei_error() {
	return __( 'Please provide the IMEI / serial number for each device.', 'gyta-buyback' );
}

add_action( 'woocommerce_checkout_process', 'wcpti_validate_device_details' );
/**
 * Classic checkout validation: reject checkout when a required IMEI is missing.
 */
function wcpti_validate_device_details() {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- values sanitized per-field in wcpti_device_imei_missing(); inside WooCommerce's checkout nonce flow.
	$posted = ( isset( $_POST['wcpti_device'] ) && is_array( $_POST['wcpti_device'] ) ) ? wp_unslash( $_POST['wcpti_device'] ) : array();
	if ( wcpti_device_imei_missing( $posted ) ) {
		wc_add_notice( wcpti_device_imei_error(), 'error' );
	}
}

// Block checkout / Store API: the classic hook above never runs there, so the
// same requirement is enforced on the cart-errors seam (mirrors the pattern
// already used for the condition quiz in includes/quiz.php).
add_action( 'woocommerce_store_api_cart_errors', 'wcpti_validate_device_details_store_api', 10, 1 );
/**
 * Store API (block checkout) validation: enforce the same IMEI requirement.
 *
 * The hook is an action; the shared WP_Error object is mutated in place.
 *
 * @param WP_Error $errors Cart errors collection.
 */
function wcpti_validate_device_details_store_api( $errors ) {
	if ( wcpti_device_imei_missing() && $errors instanceof WP_Error ) {
		$errors->add( 'wcpti_imei_required', wcpti_device_imei_error() );
	}
}

/* ────────────────────────── Persist to the order ────────────────────────── */

add_action( 'woocommerce_checkout_create_order_line_item', 'wcpti_save_device_details_line_item', 10, 3 );
/**
 * Persist device details onto the order line item at checkout.
 *
 * @param WC_Order_Item $item          The order line item being created.
 * @param string        $cart_item_key The originating cart item key.
 * @param array         $values        The originating cart item data.
 */
function wcpti_save_device_details_line_item( $item, $cart_item_key, $values ) {
	if ( ! wcpti_device_details_enabled() ) {
		return;
	}
	// Cart item data (product/cart/block) is the base; classic-checkout POST overrides.
	$d = isset( $values['_wcpti_device'] ) ? $values['_wcpti_device'] : array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- sanitized below via wcpti_device_sanitize(); inside WooCommerce's checkout nonce flow.
	$posted = ( isset( $_POST['wcpti_device'] ) && is_array( $_POST['wcpti_device'] ) ) ? wp_unslash( $_POST['wcpti_device'] ) : array();
	if ( isset( $posted[ $cart_item_key ] ) ) {
		$d = array_merge( $d, wcpti_device_sanitize( $posted[ $cart_item_key ] ) );
	}
	if ( empty( $d ) ) {
		return;
	}
	// The quiz snapshot is the condition record when quiz pricing is on —
	// skip the duplicate free-text Condition meta.
	if ( ! empty( $d['condition'] ) && ( ! function_exists( 'wcpti_quiz_enabled' ) || ! wcpti_quiz_enabled() ) ) {
		$item->add_meta_data( WCPTI_ITEM_META_CONDITION, sanitize_text_field( $d['condition'] ), true );
	}
	if ( ! empty( $d['imei'] ) ) {
		$item->add_meta_data( WCPTI_ITEM_META_IMEI, sanitize_text_field( $d['imei'] ), true );
	}
	if ( ! empty( $d['notes'] ) ) {
		$item->add_meta_data( WCPTI_ITEM_META_NOTES, sanitize_textarea_field( $d['notes'] ), true );
	}
}

/* ──────────────────── Checkout (block / Store API) placement ──────────────────── */

add_action( 'woocommerce_blocks_loaded', 'wcpti_device_blocks_register' );
/**
 * Register the Store API cart extension data and the block update callback.
 */
function wcpti_device_blocks_register() {
	if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) && class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema' ) ) {
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => 'wcpti_device',
				'data_callback'   => 'wcpti_device_blocks_cart_data',
				'schema_callback' => 'wcpti_device_blocks_cart_schema',
				'schema_type'     => ARRAY_A,
			)
		);
	}
	if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'wcpti-device',
				'callback'  => 'wcpti_device_blocks_update',
			)
		);
	}
}

/** Cart extension data: active flag, conditions, and per-item current values. */
function wcpti_device_blocks_cart_data() {
	$active = wcpti_device_show_at( 'checkout' ) && function_exists( 'wcpti_cart_is_tradein' ) && wcpti_cart_is_tradein();
	$items  = array();
	if ( $active && function_exists( 'WC' ) && WC()->cart ) {
		foreach ( WC()->cart->get_cart() as $key => $cart_item ) {
			$product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
			$d       = isset( $cart_item['_wcpti_device'] ) ? $cart_item['_wcpti_device'] : array();
			$items[] = array(
				'key'       => (string) $key,
				'name'      => ( $product && is_callable( array( $product, 'get_name' ) ) ) ? $product->get_name() : __( 'Item', 'gyta-buyback' ),
				'condition' => isset( $d['condition'] ) ? (string) $d['condition'] : '',
				'imei'      => isset( $d['imei'] ) ? (string) $d['imei'] : '',
				'notes'     => isset( $d['notes'] ) ? (string) $d['notes'] : '',
			);
		}
	}
	return array(
		'active'     => (bool) $active,
		'required'   => ( 'yes' === get_option( 'wcpti_settings_device_imei_required' ) ),
		'conditions' => array_values( wcpti_device_condition_options() ),
		'items'      => $items,
	);
}

/** Schema for the device cart extension data. */
function wcpti_device_blocks_cart_schema() {
	return array(
		'active'     => array(
			'type'     => 'boolean',
			'readonly' => true,
			'context'  => array( 'view', 'edit' ),
		),
		'required'   => array(
			'type'     => 'boolean',
			'readonly' => true,
			'context'  => array( 'view', 'edit' ),
		),
		'conditions' => array(
			'type'     => 'array',
			'readonly' => true,
			'context'  => array( 'view', 'edit' ),
			'items'    => array( 'type' => 'string' ),
		),
		'items'      => array(
			'type'     => 'array',
			'readonly' => true,
			'context'  => array( 'view', 'edit' ),
			'items'    => array( 'type' => 'object' ),
		),
	);
}

/**
 * Store API update callback: set a cart item's device details from the block.
 *
 * @param array $data Posted data: { key, condition, imei, notes }.
 */
function wcpti_device_blocks_update( $data ) {
	if ( ! wcpti_device_details_enabled() || ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	$key = isset( $data['key'] ) ? sanitize_text_field( $data['key'] ) : '';
	if ( '' === $key || ! isset( WC()->cart->cart_contents[ $key ] ) ) {
		return;
	}
	WC()->cart->cart_contents[ $key ]['_wcpti_device'] = wcpti_device_sanitize(
		array(
			'condition' => isset( $data['condition'] ) ? $data['condition'] : '',
			'imei'      => isset( $data['imei'] ) ? $data['imei'] : '',
			'notes'     => isset( $data['notes'] ) ? $data['notes'] : '',
		) 
	);
	WC()->cart->set_session();
}

// Enqueue the block fill on block cart/checkout.
add_action( 'wp_enqueue_scripts', 'wcpti_device_blocks_enqueue' );
/**
 * Enqueue the block checkout/cart script (and its JSON translations).
 */
function wcpti_device_blocks_enqueue() {
	if ( ! wcpti_device_show_at( 'checkout' ) || ! function_exists( 'has_block' ) ) {
		return;
	}
	$on_block = ( function_exists( 'is_checkout' ) && is_checkout() && has_block( 'woocommerce/checkout' ) )
		|| ( function_exists( 'is_cart' ) && is_cart() && has_block( 'woocommerce/cart' ) );
	if ( ! $on_block ) {
		return;
	}
	wp_enqueue_script(
		'wcpti-device-block',
		WCPTI_PLUGIN_URL . 'assets/js/device-details-block.js',
		array( 'wc-blocks-checkout', 'wp-element', 'wp-data', 'wp-plugins', 'wp-i18n', 'wp-html-entities' ),
		WCPTI_VERSION,
		true
	);

	// Load the bundled JSON translations for this block script — without
	// this the languages/*-<md5>.json catalogues are never fetched and every
	// wp.i18n __() string in the block renders in English.
	if ( function_exists( 'wp_set_script_translations' ) ) {
		wp_set_script_translations( 'wcpti-device-block', 'gyta-buyback', WCPTI_PLUGIN_DIR . 'languages' );
	}
}
