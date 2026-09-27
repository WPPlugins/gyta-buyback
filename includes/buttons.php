<?php
/**
 * Phase 2 — Trade-in button injection (Dual store mode) + Buyback relabeling.
 *
 * Two distinct jobs:
 *   • Dual mode: adds a "Trade in / Sell to us" affordance next to (or in place
 *     of) the normal Add-to-Cart button, based on each product's capability.
 *     A trade-in add carries `wcpti_tradein=1`, which the cart layer
 *     (includes/cart.php) reads — after re-checking server-side that the product
 *     is actually trade-in-eligible — to flag the cart item. NO-OP unless dual.
 *   • Buyback mode: the whole store is a trade-in, so every "Add to cart" /
 *     "Select options" is really a sell. There we simply relabel the existing
 *     product buttons and the checkout button (no second button, no cart flag) —
 *     see wcpti_loop_add_to_cart_text() / wcpti_order_button_text() below.
 *
 * @package GytaBuyback
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Are we rendering dual-mode buttons at all?
 *
 * @return bool
 */
function wcpti_dual_buttons_active() {
	return 'dual' === wcpti_store_mode();
}

/* ─────────────────────── Single product page ─────────────────────── */

add_action( 'woocommerce_after_add_to_cart_button', 'wcpti_single_tradein_button' );

/**
 * Inject the trade-in affordance inside the single add-to-cart form.
 *
 * Trade-in-only products get a hidden wcpti_tradein flag on the native button;
 * products that allow both get a second trade-in submit button.
 */
function wcpti_single_tradein_button() {
	if ( ! wcpti_dual_buttons_active() ) {
		return;
	}
	global $product;
	if ( ! $product instanceof WC_Product ) {
		return;
	}
	$plan = wcpti_button_plan( $product );
	if ( empty( $plan['tradein'] ) ) {
		return; // sell-only.
	}

	if ( empty( $plan['sell'] ) ) {
		// Trade-in only: the native button IS the trade-in. Flag every submit.
		echo '<input type="hidden" name="wcpti_tradein" value="1" />';
		return;
	}

	// Both: keep the native (buy) button and add a second trade-in submit. The
	// hidden add-to-cart ensures WooCommerce's handler runs when the trade-in
	// button (which carries its own name) is the one clicked. Sharing the
	// single_add_to_cart_button class lets Woo's variation script enable/disable
	// it alongside the buy button for variable products.
	echo '<input type="hidden" name="add-to-cart" value="' . esc_attr( (string) $product->get_id() ) . '" />';
	echo '<button type="submit" name="wcpti_tradein" value="1" class="button alt single_add_to_cart_button wp-element-button wcpti-tradein-button" style="margin-top:8px;">'
		. esc_html( wcpti_tradein_button_label() )
		. '</button>';
}

add_filter( 'woocommerce_product_single_add_to_cart_text', 'wcpti_single_add_to_cart_text', PHP_INT_MAX, 2 ); // merchant setting wins — see wcpti_order_button_text().

/**
 * Relabel the native button to the trade-in label for trade-in-only products.
 *
 * @param string     $text    Button text.
 * @param WC_Product $product Product.
 * @return string
 */
function wcpti_single_add_to_cart_text( $text, $product = null ) {
	// Buyback mode: the whole store is a trade-in, so relabel every sell button.
	if ( 'buyback' === wcpti_store_mode() ) {
		return wcpti_buyback_button_label();
	}
	if ( ! wcpti_dual_buttons_active() || ! $product instanceof WC_Product ) {
		return $text;
	}
	$plan = wcpti_button_plan( $product );
	if ( ! empty( $plan['tradein'] ) && empty( $plan['sell'] ) ) {
		return wcpti_tradein_button_label();
	}
	return $text;
}

/**
 * Buyback mode — relabel the shop-loop / archive add-to-cart button.
 *
 * One filter covers both the simple-product "Add to cart" and the variable-
 * product "Select options" text. Unavailable products keep WooCommerce's
 * "Read more" (external/grouped/out-of-stock are not purchasable), so we only
 * relabel a genuine add-to-cart affordance.
 */
add_filter( 'woocommerce_product_add_to_cart_text', 'wcpti_loop_add_to_cart_text', PHP_INT_MAX, 2 ); // merchant setting wins — see wcpti_order_button_text().

/**
 * Relabel the shop-loop / archive add-to-cart button in buyback mode.
 *
 * @param string     $text    Button text.
 * @param WC_Product $product Product.
 * @return string
 */
function wcpti_loop_add_to_cart_text( $text, $product = null ) {
	if ( is_admin() || 'buyback' !== wcpti_store_mode() ) {
		return $text;
	}
	if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
		return $text; // preserve "Read more" for unavailable / external / grouped products.
	}
	return wcpti_buyback_button_label();
}

/* ─────────────────────────── Checkout button ─────────────────────────── */

/**
 * Buyback mode — relabel the classic checkout "Place order" button.
 *
 * (The block checkout button is relabeled separately via the Blocks
 * `placeOrderButtonLabel` filter — see includes/class-wcpti-blocks-support.php.)
 *
 * Priority: this must run LAST. The label is an explicit merchant setting, and
 * checkout builders relabel the same button at high priority — CartFlows hooks
 * `woocommerce_order_button_text` at 99 and appends the cart total, so at the
 * default 10 the merchant's "Get my offer" silently became "Place Order 4,409 EGP"
 * on a Pro trial store (Sep 2026). PHP_INT_MAX cannot be out-prioritised.
 */
add_filter( 'woocommerce_order_button_text', 'wcpti_order_button_text', PHP_INT_MAX );

/**
 * Relabel the classic checkout "Place order" button in buyback mode.
 *
 * @param string $text Button text.
 * @return string
 */
function wcpti_order_button_text( $text ) {
	return 'buyback' === wcpti_store_mode() ? wcpti_buyback_checkout_button_label() : $text;
}

/* ───────────────────────────── Shop loop ─────────────────────────── */

/**
 * Adjust the loop add-to-cart link for trade-in products.
 */
add_filter( 'woocommerce_loop_add_to_cart_link', 'wcpti_loop_add_to_cart_link', 10, 3 );

/**
 * Adjust the loop add-to-cart link for trade-in products (dual mode).
 *
 * @param string     $html    Default link HTML.
 * @param WC_Product $product Product.
 * @param array      $args    Link args.
 * @return string
 */
function wcpti_loop_add_to_cart_link( $html, $product, $args = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- hook signature.
	if ( ! wcpti_dual_buttons_active() || ! $product instanceof WC_Product ) {
		return $html;
	}
	$plan = wcpti_button_plan( $product );
	if ( empty( $plan['tradein'] ) ) {
		return $html; // sell-only.
	}

	$tradein_link = wcpti_loop_tradein_link( $product );

	if ( empty( $plan['sell'] ) ) {
		// Trade-in only: replace the default link.
		return $tradein_link;
	}

	// Both: keep the buy link and append the trade-in link (simple products only;
	// for variable products the buy link already points to the product page where
	// both buttons render).
	if ( $product->is_type( 'variable' ) ) {
		return $html;
	}
	return $html . ' ' . $tradein_link;
}

/**
 * Build a loop trade-in link for a product.
 *
 * Variable products link to the product page (a condition/variation must be
 * chosen first). Simple products use a plain (non-AJAX) add-to-cart link so the
 * wcpti_tradein flag survives — the core AJAX adder would drop it.
 *
 * @param WC_Product $product Product.
 * @return string
 */
function wcpti_loop_tradein_link( $product ) {
	$label = wcpti_tradein_button_label();

	// Variable products — and EVERY product when quiz pricing is on (answers
	// must be collected before the add) — route to the product page.
	if ( $product->is_type( 'variable' )
		|| ( function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled() ) ) {
		return sprintf(
			'<a href="%s" class="button wp-element-button wcpti-tradein-button">%s</a>',
			esc_url( get_permalink( $product->get_id() ) ),
			esc_html( $label )
		);
	}

	$url = add_query_arg(
		array(
			'add-to-cart'   => $product->get_id(),
			'wcpti_tradein' => '1',
		),
		get_permalink( $product->get_id() )
	);

	return sprintf(
		'<a href="%s" class="button wp-element-button wcpti-tradein-button" data-product_id="%d">%s</a>',
		esc_url( $url ),
		(int) $product->get_id(),
		esc_html( $label )
	);
}

/* ─────────────────── Shortcode (Elementor / manual) ──────────────── */

/**
 * [wcpti_tradein_button id="123"] — manual placement for page builders whose
 * product widgets bypass the standard hooks (e.g. Elementor).
 */
add_shortcode( 'wcpti_tradein_button', 'wcpti_tradein_button_shortcode' );

/**
 * Render the [wcpti_tradein_button] shortcode.
 *
 * @param array $atts Shortcode attributes; supports `id` (product ID, defaults to the current post).
 * @return string Trade-in link HTML, or empty string when the product is missing or not trade-in-eligible.
 */
function wcpti_tradein_button_shortcode( $atts ) {
	$atts    = shortcode_atts( array( 'id' => 0 ), $atts, 'wcpti_tradein_button' );
	$product = $atts['id'] ? wc_get_product( (int) $atts['id'] ) : ( function_exists( 'wc_get_product' ) ? wc_get_product( get_the_ID() ) : null );

	if ( ! $product instanceof WC_Product ) {
		return '';
	}
	if ( ! wcpti_product_allows_tradein( $product ) ) {
		return '';
	}
	return wcpti_loop_tradein_link( $product );
}
