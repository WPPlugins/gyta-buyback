<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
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
 * @package GytaBuyback
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ───────────────────────────── Core helpers ───────────────────────────── */

/**
 * Whether net-settlement mode is on.
 *
 * @return bool Is the store in net-settlement mode?
 */
function wcpti_net_active() {
	return 'net' === wcpti_store_mode();
}

/**
 * The virtual coupon code that carries the trade-in credit.
 *
 * @return string The per-session virtual coupon code used for the credit.
 */
function wcpti_net_coupon_code() {
	return 'wcpti-trade-in-credit';
}

/**
 * How the prepaid return label reaches the customer.
 *
 * @return string Return-label delivery mode: 'apple' | 'samsung' | 'none'.
 */
function wcpti_net_label_mode() {
	$m = get_option( 'wcpti_settings_net_return_label_mode', 'apple' );
	return in_array( $m, array( 'apple', 'samsung', 'none' ), true ) ? $m : 'apple';
}

/**
 * The return window shown in customer-facing copy.
 *
 * @return int Days the customer has to return the device (deadline copy).
 */
function wcpti_net_return_days() {
	$d = (int) get_option( 'wcpti_settings_net_return_days', 14 );
	return $d > 0 ? $d : 14;
}

/**
 * The excess-credit policy setting.
 *
 * @return string How to handle credit beyond the cart total: 'coupon' | 'zero'.
 */
function wcpti_net_excess_handling() {
	$m = get_option( 'wcpti_settings_net_excess_handling', 'coupon' );
	return in_array( $m, array( 'coupon', 'zero' ), true ) ? $m : 'coupon';
}

/**
 * The selector placement setting.
 *
 * @return string Where to show the selector: 'both' | 'cart' | 'checkout'.
 */
function wcpti_net_placement() {
	$p = get_option( 'wcpti_settings_net_selector_placement', 'both' );
	return in_array( $p, array( 'both', 'cart', 'checkout' ), true ) ? $p : 'both';
}

/**
 * Whether the product-page selector is enabled.
 *
 * @return bool Also show the trade-in picker on single product pages?
 */
function wcpti_net_show_on_product() {
	return 'yes' === get_option( 'wcpti_settings_net_selector_on_product', 'no' );
}

/**
 * The selector's call-to-action heading (custom or default).
 *
 * @return string The CTA label for the selector.
 */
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

add_filter( 'woocommerce_is_purchasable', 'wcpti_net_filter_purchasable', 10, 2 );
add_filter( 'woocommerce_variation_is_purchasable', 'wcpti_net_filter_purchasable', 10, 2 );

/**
 * In net mode, buyback-only products are trade-in devices, not for sale — make
 * them non-purchasable so they can't be added to the cart as a purchase. (They
 * still appear in the trade-in selector.) Net-only; no effect on other modes.
 *
 * @param bool       $purchasable Current purchasability.
 * @param WC_Product $product     Product (or variation).
 * @return bool
 */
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
 * Resolve the product whose price is the trade-in quote — safely.
 *
 * SECURITY: the product/variation pair arrives from an unauthenticated request
 * (the wcpti_net_apply AJAX action is registered for nopriv, and the Store API
 * update callback is equally public). Validating only the PARENT and then
 * trusting $variation_id let anyone price a cheap tradeable device at ANY other
 * product's price — an arbitrary cart discount. The variation must therefore be
 * a real variation OF THIS PARENT.
 *
 * @param int $product_id   Parent product ID (must be trade-in eligible).
 * @param int $variation_id Variation ID (0 for simple products).
 * @return WC_Product|null The priced product, or null when the pair is invalid.
 */
function wcpti_net_resolve_priced_product( $product_id, $variation_id = 0 ) {
	$parent = wc_get_product( $product_id );
	if ( ! $parent || ! wcpti_product_tradeable_for_credit( $parent ) ) {
		return null;
	}
	if ( ! $variation_id ) {
		return $parent;
	}
	$priced = wc_get_product( $variation_id );
	if ( ! $priced
		|| ! $priced->is_type( 'variation' )
		|| (int) $priced->get_parent_id() !== (int) $parent->get_id() ) {
		return null;
	}
	return $priced;
}

/**
 * Quote for a traded device = its (variation) price.
 *
 * @param int   $product_id   Parent product ID.
 * @param int   $variation_id Variation ID (0 for simple).
 * @param array $answers      Quiz answers (key => choice), when quiz pricing is on.
 * @return float
 */
function wcpti_net_quote( $product_id, $variation_id = 0, $answers = array() ) {
	$priced = wcpti_net_resolve_priced_product( $product_id, $variation_id );
	if ( ! $priced ) {
		return 0.0;
	}
	$base = (float) $priced->get_price();

	// Quiz pricing: the price is the "perfect" base; answers adjust it.
	// Incomplete answers yield 0 (the caller surfaces the error).
	if ( function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled() ) {
		$answers = wcpti_quiz_sanitize_answers( $answers );
		if ( ! wcpti_quiz_is_complete( $answers ) ) {
			return 0.0;
		}
		return wcpti_quiz_apply( $base, $answers );
	}
	return $base;
}

/**
 * The applied trade-in ITEMS (session). Multi-item since 1.6.1: the session
 * value is array( 'items' => array( entry, ... ) ); a pre-multi-item flat
 * entry (one assoc array) is migrated to a one-item list on read. Each entry:
 * { id, product_id, variation_id, quote, label, imei, condition, quoted_at }.
 *
 * @return array List of entries (possibly empty).
 */
function wcpti_net_get_items() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return array();
	}
	$raw = WC()->session->get( 'wcpti_net_tradein' );
	if ( empty( $raw ) || ! is_array( $raw ) ) {
		return array();
	}
	if ( isset( $raw['items'] ) && is_array( $raw['items'] ) ) {
		return array_values( $raw['items'] );
	}
	// Legacy flat single entry (pre-1.6.1 session surviving a deploy).
	if ( ! empty( $raw['quote'] ) ) {
		$raw['id']        = isset( $raw['id'] ) ? $raw['id'] : uniqid( 'ti_' );
		$raw['quoted_at'] = isset( $raw['quoted_at'] ) ? $raw['quoted_at'] : time();
		return array( $raw );
	}
	return array();
}

/**
 * Persist the items list to the session (null when emptied).
 *
 * @param array $items List of trade-in entries to store.
 * @return void
 */
function wcpti_net_set_items( $items ) {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return;
	}
	WC()->session->set( 'wcpti_net_tradein', empty( $items ) ? null : array( 'items' => array_values( $items ) ) );
}

/**
 * Total credit currently applied.
 *
 * @return float Sum of all applied item quotes.
 */
function wcpti_net_total_quote() {
	$total = 0.0;
	foreach ( wcpti_net_get_items() as $it ) {
		$total += (float) ( isset( $it['quote'] ) ? $it['quote'] : 0 );
	}
	return $total;
}

/**
 * Back-compat aggregate view of the applied trade-in(s): quote = total, other
 * fields from the first item. Prefer wcpti_net_get_items() in new code.
 *
 * @return array|null
 */
function wcpti_net_get_applied() {
	$items = wcpti_net_get_items();
	if ( empty( $items ) ) {
		return null;
	}
	$first          = $items[0];
	$first['quote'] = wcpti_net_total_quote();
	return $first;
}

/**
 * Read a net order\'s trade-in items with the pre-1.6.1 single-item fallback,
 * so historical orders keep rendering in admin/emails.
 *
 * @param WC_Order $order Order.
 * @return array List of entries (possibly empty).
 */
function wcpti_net_order_items( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return array();
	}
	$multi = $order->get_meta( '_wcpti_net_tradeins' );
	if ( is_array( $multi ) && ! empty( $multi['items'] ) ) {
		return array_values( $multi['items'] );
	}
	$legacy = $order->get_meta( '_wcpti_net_tradein' );
	if ( is_array( $legacy ) && ! empty( $legacy['quote'] ) ) {
		return array( $legacy );
	}
	return array();
}

/**
 * The return-label mode recorded on a net order (multi-item meta, then the
 * legacy single-item meta, then the current setting).
 *
 * @param WC_Order $order Order.
 * @return string apple|samsung|none
 */
function wcpti_net_order_label_mode( $order ) {
	$multi = $order instanceof WC_Order ? $order->get_meta( '_wcpti_net_tradeins' ) : null;
	if ( is_array( $multi ) && ! empty( $multi['label_mode'] ) ) {
		return $multi['label_mode'];
	}
	$legacy = $order instanceof WC_Order ? $order->get_meta( '_wcpti_net_tradein' ) : null;
	if ( is_array( $legacy ) && ! empty( $legacy['label_mode'] ) ) {
		return $legacy['label_mode'];
	}
	return wcpti_net_label_mode();
}

/**
 * Apply (add) a trade-in credit. Appends an entry to the session list; the
 * shared virtual coupon carries the SUM of all applied quotes.
 *
 * @param int    $product_id   Parent product ID of the traded device.
 * @param int    $variation_id Variation ID (condition), 0 for simple.
 * @param string $imei         Optional IMEI / serial.
 * @param array  $answers      Quiz answers (key => choice), when quiz pricing is on.
 * @return float|WP_Error Quote amount of the added item on success.
 */
function wcpti_net_apply_credit( $product_id, $variation_id = 0, $imei = '', $answers = array() ) {
	if ( ! wcpti_net_active() || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
		return new WP_Error( 'wcpti_net_inactive', __( 'Trade-in credit is not available.', 'gyta-buyback' ) );
	}

	$items = wcpti_net_get_items();

	/**
	 * Cap how many devices one order can trade in.
	 *
	 * @param int $max Maximum entries (default 5).
	 */
	$max = (int) apply_filters( 'wcpti_net_max_items', 5 );
	if ( count( $items ) >= $max ) {
		/* translators: %d: maximum number of trade-in devices */
		return new WP_Error( 'wcpti_net_max', sprintf( __( 'You can trade in up to %d devices per order.', 'gyta-buyback' ), $max ) );
	}

	$quiz_on = function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled();
	$answers = $quiz_on ? wcpti_quiz_sanitize_answers( $answers ) : array();
	if ( $quiz_on && ! wcpti_quiz_is_complete( $answers ) ) {
		return new WP_Error( 'wcpti_net_quiz', __( 'Please answer the device-condition questions to get your quote.', 'gyta-buyback' ) );
	}

	$quote = wcpti_net_quote( $product_id, $variation_id, $answers );
	if ( $quote <= 0 ) {
		return new WP_Error( 'wcpti_net_ineligible', __( 'That item is not eligible for trade-in credit.', 'gyta-buyback' ) );
	}

	// Same validated resolution as the quote — never re-derive from the raw
	// request, or the stored label/condition could describe another product.
	$priced = wcpti_net_resolve_priced_product( $product_id, $variation_id );
	if ( ! $priced ) {
		return new WP_Error( 'wcpti_net_ineligible', __( 'That item is not eligible for trade-in credit.', 'gyta-buyback' ) );
	}
	$condition = '';
	if ( $variation_id && $priced instanceof WC_Product_Variation ) {
		$condition = wc_get_formatted_variation( $priced, true );
	}
	$quiz_snap = array();
	if ( $quiz_on ) {
		$quiz_snap = wcpti_quiz_snapshot( $answers );
		$condition = wcpti_quiz_summary( $quiz_snap );
	}

	$items[] = array(
		'id'           => uniqid( 'ti_' ),
		'product_id'   => (int) $product_id,
		'variation_id' => (int) $variation_id,
		'quote'        => $quote,
		'label'        => $priced ? $priced->get_name() : '',
		'imei'         => sanitize_text_field( $imei ),
		'condition'    => $condition,
		'answers'      => $answers,
		'quiz'         => $quiz_snap,
		'quoted_at'    => time(),
	);
	wcpti_net_set_items( $items );

	/**
	 * Fires after a trade-in credit entry is applied (comms/abandoned-quote seam).
	 *
	 * @param array[] $items The full applied-items list.
	 */
	do_action( 'wcpti_net_credit_applied', $items );

	// Guests browsing with an empty cart have no WC session cookie yet — without
	// forcing one here, a selection made on the product page would be lost on
	// the very next request (WooCommerce only sets the cookie once the cart has
	// contents).
	if ( is_callable( array( WC()->session, 'set_customer_session_cookie' ) ) ) {
		WC()->session->set_customer_session_cookie( true );
	}

	// Cart-optional: with an empty cart (product-page selection) the trade-in
	// stays PENDING in the session; wcpti_net_apply_pending_credit() attaches
	// the coupon as soon as something is added to the cart.
	if ( ! WC()->cart->is_empty() ) {
		if ( ! WC()->cart->has_discount( wcpti_net_coupon_code() ) ) {
			WC()->cart->apply_coupon( wcpti_net_coupon_code() );
		} else {
			WC()->cart->calculate_totals();
		}
	}
	return $quote;
}

add_action( 'woocommerce_add_to_cart', 'wcpti_net_apply_pending_credit', 20 );

/**
 * Apply a pending (selected-before-cart) trade-in credit as soon as a cart
 * exists. Fires for the classic form POST, wc-ajax adds, and Store API adds —
 * they all funnel through WC_Cart::add_to_cart(). Idempotent via has_discount.
 *
 * @return void
 */
function wcpti_net_apply_pending_credit() {
	if ( ! wcpti_net_active() || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
		return;
	}
	if ( wcpti_net_total_quote() <= 0 || WC()->cart->has_discount( wcpti_net_coupon_code() ) ) {
		return;
	}
	WC()->cart->apply_coupon( wcpti_net_coupon_code() );
}

add_filter( 'woocommerce_coupon_message', 'wcpti_net_coupon_applied_message', 10, 3 );

/**
 * Friendlier success notice when our credit coupon is applied (the generic
 * "Coupon code applied successfully." reads oddly for an automatic credit).
 *
 * @param string    $msg      Message text.
 * @param int       $msg_code Message code.
 * @param WC_Coupon $coupon   Coupon.
 * @return string
 */
function wcpti_net_coupon_applied_message( $msg, $msg_code, $coupon ) {
	if ( $coupon instanceof WC_Coupon
		&& strtolower( $coupon->get_code() ) === wcpti_net_coupon_code()
		&& 200 === (int) $msg_code ) { // WC_Coupon::WC_COUPON_SUCCESS.
		return __( 'Trade-in credit applied.', 'gyta-buyback' );
	}
	return $msg;
}

/**
 * If the customer removes the credit via WooCommerce\'s native coupon-row
 * "[Remove]" link (which bypasses wcpti_net_remove_credit()), clear the session
 * selection too — otherwise the order would still record a trade-in (and
 * generate a return label) with no discount given.
 */
add_action( 'woocommerce_removed_coupon', 'wcpti_net_on_native_coupon_removed' );

/**
 * Clear the session trade-in selection when the credit coupon is removed natively.
 *
 * @param string $code Removed coupon code.
 * @return void
 */
function wcpti_net_on_native_coupon_removed( $code ) {
	if ( strtolower( (string) $code ) === wcpti_net_coupon_code() && function_exists( 'WC' ) && WC()->session ) {
		WC()->session->set( 'wcpti_net_tradein', null );
	}
}

/**
 * Remove one applied trade-in (by entry id) or all of them.
 * The shared coupon is dropped only when the list empties.
 *
 * @param string $item_id Entry id from wcpti_net_get_items(); '' = remove all.
 */
function wcpti_net_remove_credit( $item_id = '' ) {
	if ( '' === $item_id ) {
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->remove_coupon( wcpti_net_coupon_code() ); // also clears the session via the removed-coupon hook.
		}
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'wcpti_net_tradein', null );
		}
		return;
	}
	$items = array_values(
		array_filter(
			wcpti_net_get_items(),
			function ( $it ) use ( $item_id ) {
				return ( isset( $it['id'] ) ? $it['id'] : '' ) !== $item_id;
			} 
		) 
	);
	if ( empty( $items ) ) {
		wcpti_net_remove_credit();
		return;
	}
	wcpti_net_set_items( $items );
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->calculate_totals();
	}
}

/**
 * Register the credit as a virtual coupon (no DB post). The amount is the SUM
 * of every applied item\'s quote, so one coupon backs the whole bundle.
 */
add_filter( 'woocommerce_get_shop_coupon_data', 'wcpti_net_virtual_coupon', 10, 2 );

/**
 * Supply the virtual coupon's data when WooCommerce looks up our code.
 *
 * @param mixed  $data Coupon data (false if not found).
 * @param string $code Requested coupon code.
 * @return mixed
 */
function wcpti_net_virtual_coupon( $data, $code ) {
	if ( strtolower( $code ) !== wcpti_net_coupon_code() || ! function_exists( 'WC' ) || ! WC()->session ) {
		return $data;
	}
	$total = wcpti_net_total_quote();
	if ( $total <= 0 ) {
		return $data;
	}
	return array(
		'id'                   => 99999999, // virtual sentinel, no DB post.
		'amount'               => $total,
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

add_filter( 'woocommerce_cart_totals_coupon_label', 'wcpti_net_coupon_label', 10, 2 );

/**
 * Label the credit line clearly in cart/checkout totals.
 *
 * @param string    $label  Coupon label.
 * @param WC_Coupon $coupon Coupon.
 * @return string
 */
function wcpti_net_coupon_label( $label, $coupon ) {
	if ( ! $coupon instanceof WC_Coupon || strtolower( $coupon->get_code() ) !== wcpti_net_coupon_code() ) {
		return $label;
	}
	$items = wcpti_net_get_items();
	if ( 1 === count( $items ) && ! empty( $items[0]['label'] ) ) {
		/* translators: %s: traded device name */
		return esc_html( sprintf( __( 'Trade-in credit — %s', 'gyta-buyback' ), $items[0]['label'] ) );
	}
	if ( count( $items ) > 1 ) {
		/* translators: %d: number of traded devices */
		return esc_html( sprintf( _n( 'Trade-in credit — %d device', 'Trade-in credit — %d devices', count( $items ), 'gyta-buyback' ), count( $items ) ) );
	}
	return __( 'Trade-in credit', 'gyta-buyback' );
}

add_filter( 'woocommerce_coupons_enabled', 'wcpti_net_enable_coupons' );

/**
 * Ensure coupons are usable in net mode (the credit is delivered as one).
 *
 * @param bool $enabled Whether coupons are enabled.
 * @return bool
 */
function wcpti_net_enable_coupons( $enabled ) {
	return wcpti_net_active() ? true : $enabled;
}

/* ─────────────────── Tradeable device catalog (selector data) ─────────────────── */

/**
 * Grouped tradeable options for the selector: per device → conditions.
 *
 * Thin wrapper over the CACHED catalog: the only cart-dependent part is the
 * exclusion below, so the expensive product/variation walk is memoized and the
 * per-request work is a single array filter.
 *
 * @return array[] each: ['name' => product name, 'options' => [['value'=>'pid:vid','label'=>'Good — $400'], ...]]
 */
function wcpti_net_tradeable_groups() {
	// Don't offer the item(s) currently being purchased as their own trade-in
	// (a 'both'-role product would otherwise list itself). Keyed off cart
	// contents only — on a product page with an empty cart nothing is excluded.
	$in_cart = array();
	if ( function_exists( 'WC' ) && WC()->cart ) {
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$in_cart[] = (int) $cart_item['product_id'];
		}
	}

	$groups = array();
	foreach ( wcpti_net_tradeable_catalog() as $pid => $group ) {
		if ( in_array( (int) $pid, $in_cart, true ) ) {
			continue;
		}
		$groups[] = $group;
	}
	return $groups;
}

/**
 * Cache key for the tradeable catalog.
 *
 * @return string Transient key for the tradeable catalog (varies with what shapes the labels).
 */
function wcpti_net_catalog_cache_key() {
	$variant = array(
		get_woocommerce_currency_symbol(),
		implode( ',', (array) wcpti_tradein_category_ids() ),
		( function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled() ) ? '1' : '0',
		determine_locale(),
	);
	return 'wcpti_net_catalog_' . md5( implode( '|', $variant ) );
}

/** Drop the cached tradeable catalog. */
function wcpti_net_flush_catalog_cache() {
	delete_transient( wcpti_net_catalog_cache_key() );
}
// Any product edit can add/remove a device or move its price; the trade-in
// category setting reshapes the whole list.
add_action( 'woocommerce_update_product', 'wcpti_net_flush_catalog_cache' );
add_action( 'woocommerce_new_product', 'wcpti_net_flush_catalog_cache' );
add_action( 'update_option_wcpti_settings_tradein_categories', 'wcpti_net_flush_catalog_cache' );

/**
 * The cart-independent tradeable catalog, cached for an hour.
 *
 * This ran an unbounded product query plus get_available_variations() on EVERY
 * cart, checkout and product render — get_available_variations() builds the
 * full variation payload (images, attributes, price HTML) for every variation,
 * which on a 200-device catalog is thousands of queries per page view.
 *
 * @return array<int,array> pid => ['name' => …, 'options' => [...]]
 */
function wcpti_net_tradeable_catalog() {
	$key    = wcpti_net_catalog_cache_key();
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}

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
	// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- IDs-only candidate query; result is cached in an hourly transient.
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
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- IDs-only candidate query; result is cached in an hourly transient.
		$by_cat = get_posts(
			array_merge(
				$base,
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- runs once per hour behind the catalog transient.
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
			// get_children() + wc_get_product() — we need the id, the attribute
			// summary and the price, not the full get_available_variations()
			// payload (images, price HTML, availability, …) for each one.
			foreach ( $product->get_children() as $vid ) {
				$vp = wc_get_product( $vid );
				if ( ! $vp instanceof WC_Product_Variation || ! $vp->is_type( 'variation' ) || ! $vp->exists() ) {
					continue;
				}
				$cond   = wc_get_formatted_variation( $vp, true );
				$opts[] = array(
					'value' => $pid . ':' . (int) $vid,
					'label' => ( $cond ? $cond : $vp->get_name() ) . ' — ' . $currency . wc_format_decimal( $vp->get_price(), '' ),
				);
			}
		} else {
			// Include the name: the closed <select> shows only the option text
			// (optgroup labels don't carry over), so a bare price read as "$400".
			$price_label = $currency . wc_format_decimal( $product->get_price(), '' );
			if ( function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled() ) {
				/* translators: %s: maximum quote with currency symbol */
				$price_label = sprintf( __( 'up to %s', 'gyta-buyback' ), $price_label );
			}
			$opts[] = array(
				'value' => $pid . ':0',
				'label' => $product->get_name() . ' — ' . $price_label,
			);
		}
		if ( $opts ) {
			$groups[ (int) $pid ] = array(
				'name'    => $product->get_name(),
				'options' => $opts,
			);
		}
	}

	set_transient( $key, $groups, HOUR_IN_SECONDS );
	return $groups;
}

/* ─────────────────────── Integrated selector (classic) ─────────────────────── */

/**
 * Render the trade-in selector. Used by the cart hook, checkout hook, the
 * back-compat shortcode, and (context 'product') the single product page.
 * Shows the applied/pending state or the picker.
 *
 * @param array $args Optional args: 'context' => 'cart'|'product' (default 'cart').
 */
function wcpti_net_render_selector( $args = array() ) {
	$context = isset( $args['context'] ) ? $args['context'] : 'cart';
	if ( ! wcpti_net_active() || ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	$cart_empty = WC()->cart->is_empty();
	if ( 'product' !== $context && $cart_empty ) {
		return; // cart/checkout behavior unchanged: nothing to discount yet.
	}

	$items    = wcpti_net_get_items();
	$currency = get_woocommerce_currency_symbol();
	$max      = (int) apply_filters( 'wcpti_net_max_items', 5 );

	echo '<div class="wcpti-net-credit wcpti-box ' . esc_attr( wcpti_style_class() ) . '">';

	// Applied items — one row each, individually removable.
	if ( ! empty( $items ) ) {
		foreach ( $items as $it ) {
			echo '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:6px;">';
			echo '<div><strong>' . esc_html__( 'Trade-in applied', 'gyta-buyback' ) . ':</strong> '
				. esc_html( $it['label'] )
				. ( ! empty( $it['condition'] ) ? ' <span style="color:#646970;">(' . esc_html( $it['condition'] ) . ')</span>' : '' )
				. ' — <strong class="wcpti-credit-amount">−' . esc_html( $currency . wc_format_decimal( $it['quote'], '' ) ) . '</strong></div>';
			echo '<button type="button" class="button wcpti-net-remove wcpti-btn-outline" data-item-id="' . esc_attr( isset( $it['id'] ) ? $it['id'] : '' ) . '">' . esc_html__( 'Remove', 'gyta-buyback' ) . '</button>';
			echo '</div>';
		}
		if ( count( $items ) > 1 ) {
			echo '<p style="margin:2px 0 6px;"><strong>' . esc_html__( 'Total credit', 'gyta-buyback' ) . ': <span class="wcpti-credit-amount">−' . esc_html( $currency . wc_format_decimal( wcpti_net_total_quote(), '' ) ) . '</span></strong></p>';
		}
		echo '<p style="margin:2px 0 10px;color:#646970;font-size:12px;">'
			. ( $cart_empty
				? esc_html__( 'Trade-in saved — your credit applies as soon as you add this to your cart.', 'gyta-buyback' )
				: esc_html( wcpti_net_return_instructions_text() ) )
			. '</p>';
	}

	// The picker renders BELOW the applied list ("Add another device") until
	// the per-order cap is reached.
	if ( count( $items ) >= $max ) {
		echo '</div>';
		return;
	}

	$groups = wcpti_net_tradeable_groups();
	if ( empty( $groups ) ) {
		if ( empty( $items ) ) {
			echo '<p style="margin:0;color:#646970;">' . esc_html__( 'No trade-in devices are available right now.', 'gyta-buyback' ) . '</p>';
		}
		echo '</div>';
		return;
	}

	if ( empty( $items ) ) {
		echo '<h3 style="margin:0 0 4px;font-size:16px;">📱 ' . esc_html( wcpti_net_cta_label() ) . '</h3>';
		echo '<p style="margin:0 0 10px;color:#646970;font-size:13px;">'
			. ( 'product' === $context
				? esc_html__( 'Select your old device — its value comes off this purchase.', 'gyta-buyback' )
				: esc_html__( 'Select your old device to instantly knock its value off your order.', 'gyta-buyback' ) )
			. '</p>';
	} else {
		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Add another device', 'gyta-buyback' ) . '</strong></p>';
	}

	echo '<p style="margin:0 0 8px;"><label><span style="display:block;font-size:13px;margin-bottom:3px;">' . esc_html__( 'Your device', 'gyta-buyback' ) . '</span>';
	echo '<select class="wcpti-net-item"><option value="">' . esc_html__( 'Select a device & condition…', 'gyta-buyback' ) . '</option>';
	foreach ( $groups as $g ) {
		echo '<optgroup label="' . esc_attr( $g['name'] ) . '">';
		foreach ( $g['options'] as $o ) {
			echo '<option value="' . esc_attr( $o['value'] ) . '">' . esc_html( $o['label'] ) . '</option>';
		}
		echo '</optgroup>';
	}
	echo '</select></label></p>';

	echo '<p style="margin:0 0 8px;"><label><span style="display:block;font-size:13px;margin-bottom:3px;">' . esc_html__( 'IMEI / Serial (optional)', 'gyta-buyback' ) . '</span>';
	echo '<input type="text" class="wcpti-net-imei" autocomplete="off"></label></p>';

	// Quiz pricing: the shared question block (hidden until a device is chosen;
	// answers post as answers[qkey] with the apply request).
	if ( function_exists( 'wcpti_quiz_enabled' ) && wcpti_quiz_enabled() ) {
		echo '<div class="wcpti-net-quiz" style="display:none;">';
		wcpti_quiz_render_fields( 'wcpti_net_quiz' );
		echo '</div>';
	}

	echo '<button type="button" class="button alt wcpti-net-apply wcpti-btn">' . esc_html__( 'Apply trade-in credit', 'gyta-buyback' ) . '</button>';
	echo ' <span class="wcpti-net-msg" style="color:#b32d2e;font-size:13px;margin-left:8px;"></span>';
	echo '</div>';
}

/**
 * Return-instructions sentence for the current label mode.
 *
 * @return string Customer-facing return instructions based on the label mode.
 */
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

/**
 * Render the selector on the cart page when the placement setting allows it.
 *
 * @return void
 */
function wcpti_net_render_cart() {
	if ( in_array( wcpti_net_placement(), array( 'both', 'cart' ), true ) ) {
		wcpti_net_render_selector();
	}
}
add_action( 'woocommerce_review_order_before_payment', 'wcpti_net_render_checkout' );

/**
 * Render the selector on classic checkout when the placement setting allows it.
 *
 * @return void
 */
function wcpti_net_render_checkout() {
	if ( in_array( wcpti_net_placement(), array( 'both', 'checkout' ), true ) ) {
		wcpti_net_render_selector();
	}
}

// Single product page (Apple-style: pick the old device while viewing the new
// one). Opt-in via the "show selector on product pages" setting; only on
// sellable products (a trade-in-only device has nothing to buy).
add_action( 'woocommerce_after_add_to_cart_form', 'wcpti_net_render_product_selector' );

/**
 * Render the selector under the add-to-cart form on sellable products (opt-in).
 *
 * @return void
 */
function wcpti_net_render_product_selector() {
	if ( ! wcpti_net_active() || ! wcpti_net_show_on_product() ) {
		return;
	}
	global $product;
	if ( ! $product instanceof WC_Product ) {
		return;
	}
	$roles = wcpti_product_roles( $product );
	if ( empty( $roles['sellable'] ) ) {
		return;
	}
	wcpti_net_render_selector( array( 'context' => 'product' ) );
}

// Back-compat shortcode → same integrated selector.
add_shortcode( 'wcpti_tradein_credit', 'wcpti_net_credit_shortcode' );

/**
 * [wcpti_tradein_credit] shortcode: the integrated selector, buffered.
 *
 * @return string Selector markup ('' outside net mode).
 */
function wcpti_net_credit_shortcode() {
	if ( ! wcpti_net_active() ) {
		return '';
	}
	ob_start();
	wcpti_net_render_selector();
	return ob_get_clean();
}

/* ───────────────────────────── AJAX (classic) ───────────────────────────── */

add_action( 'wp_enqueue_scripts', 'wcpti_net_enqueue_assets' );

/**
 * Enqueue the classic selector JS (cart, checkout, opted-in product pages).
 *
 * @return void
 */
function wcpti_net_enqueue_assets() {
	if ( ! wcpti_net_active() || ! function_exists( 'is_cart' ) ) {
		return;
	}
	$on_product = function_exists( 'is_product' ) && is_product() && wcpti_net_show_on_product();
	if ( ! is_cart() && ! is_checkout() && ! $on_product ) {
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

/**
 * AJAX: apply a trade-in credit (classic selector). Nonce-checked.
 *
 * @return void
 */
function wcpti_net_ajax_apply() {
	check_ajax_referer( 'wcpti_net', 'nonce' );
	// Guests pass through (the nopriv registration is intentional — the trade-in
	// selector is a storefront surface), but a logged-in principal must hold at
	// least the baseline 'read' capability.
	if ( is_user_logged_in() && ! current_user_can( 'read' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do that.', 'gyta-buyback' ) ) );
	}
	$item = isset( $_POST['item'] ) ? sanitize_text_field( wp_unslash( $_POST['item'] ) ) : '';
	$imei = isset( $_POST['imei'] ) ? sanitize_text_field( wp_unslash( $_POST['imei'] ) ) : '';
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- whitelisted key-by-key in wcpti_quiz_sanitize_answers().
	$answers           = isset( $_POST['answers'] ) && is_array( $_POST['answers'] ) ? wp_unslash( $_POST['answers'] ) : array();
	list( $pid, $vid ) = array_pad( explode( ':', $item ), 2, 0 );
	$res               = wcpti_net_apply_credit( (int) $pid, (int) $vid, $imei, $answers );
	if ( is_wp_error( $res ) ) {
		wp_send_json_error( array( 'message' => $res->get_error_message() ) );
	}
	wp_send_json_success( array( 'quote' => $res ) );
}

add_action( 'wp_ajax_wcpti_net_remove', 'wcpti_net_ajax_remove' );
add_action( 'wp_ajax_nopriv_wcpti_net_remove', 'wcpti_net_ajax_remove' );

/**
 * AJAX: remove one (or all) applied trade-ins (classic selector). Nonce-checked.
 *
 * @return void
 */
function wcpti_net_ajax_remove() {
	check_ajax_referer( 'wcpti_net', 'nonce' );
	// Guests pass through (the nopriv registration is intentional — the trade-in
	// selector is a storefront surface), but a logged-in principal must hold at
	// least the baseline 'read' capability.
	if ( is_user_logged_in() && ! current_user_can( 'read' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do that.', 'gyta-buyback' ) ) );
	}
	$item_id = isset( $_POST['item_id'] ) ? sanitize_text_field( wp_unslash( $_POST['item_id'] ) ) : '';
	wcpti_net_remove_credit( $item_id );
	wp_send_json_success();
}

/* ──────────────────── Order persistence + return shipping ──────────────────── */

add_action( 'woocommerce_checkout_order_processed', 'wcpti_net_save_to_order', 20, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'wcpti_net_save_to_order', 20, 1 );

/**
 * Persist the applied trade-in(s) to the order at checkout: meta, audit notes,
 * excess-credit coupon, and the prepaid return label. Clears the session after.
 *
 * @param WC_Order|int $order Order object (Store API) or order ID (classic).
 * @return void
 */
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
	$items = wcpti_net_get_items();
	if ( empty( $items ) ) {
		return;
	}
	$total = wcpti_net_total_quote();

	$mode = wcpti_net_label_mode();
	$order->update_meta_data( '_wcpti_has_net_tradein', 'yes' );
	$order->update_meta_data(
		'_wcpti_net_tradeins',
		array(
			'label_mode' => $mode,
			'items'      => array_values( $items ),
		) 
	);

	// Audit note for the merchant — one line per device + the total.
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );
	$lines    = array();
	foreach ( $items as $it ) {
		$lines[] = $it['label']
			. ( ! empty( $it['condition'] ) ? ' / ' . $it['condition'] : '' )
			. ' (−' . $currency . wc_format_decimal( $it['quote'], '' ) . ')';
	}
	$order->add_order_note(
		sprintf(
			/* translators: 1: device list, 2: total credit with symbol */
			_n(
				'Trade-in credit applied (%2$s): %1$s. Customer returns this device.',
				'Trade-in credit applied (total −%2$s): %1$s. Customer returns these devices.',
				count( $items ),
				'gyta-buyback'
			),
			implode( '; ', $lines ),
			$currency . wc_format_decimal( $total, '' )
		)
	);

	// Excess credit: the fixed_cart coupon caps at the cart total, so trade-ins
	// worth more than the purchase would silently lose the difference. Optionally
	// issue a coupon for the leftover.
	// What the PURCHASE can actually absorb — not its subtotal. get_subtotal() is
	// pre-discount, so if the customer also used a promo code the trade-in credit
	// had less room than this suggested and the leftover coupon was under-issued
	// by exactly that discount: a $200 device against a $100 order with $50 off
	// paid out $100 of excess credit instead of $150. The customer silently lost
	// the difference, with nothing on the order to show it.
	$other_discounts = 0.0;
	$net_code        = function_exists( 'wcpti_net_coupon_code' ) ? strtolower( wcpti_net_coupon_code() ) : '';
	foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
		if ( $coupon_item instanceof WC_Order_Item_Coupon && strtolower( $coupon_item->get_code() ) !== $net_code ) {
			$other_discounts += (float) $coupon_item->get_discount();
		}
	}
	$purchase_subtotal = max( 0, (float) $order->get_subtotal() - $other_discounts );
	$remainder         = round( $total - $purchase_subtotal, wc_get_price_decimals() );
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

		WCPTI_EasyPost::createLabel(
			array(
				'orderObj' => $order,
				'order_id' => $order->get_id(),
			) 
		);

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

add_action( 'woocommerce_email_after_order_table', 'wcpti_net_email_block', 22, 3 );

/**
 * Show the trade-in + return instructions on customer emails (samsung mode shows
 * the label link; apple mode tells them it's in the box).
 *
 * @param WC_Order $order         Order the email is about.
 * @param bool     $sent_to_admin Whether this email goes to the admin.
 * @param bool     $plain_text    Whether the email renders as plain text.
 * @return void
 */
function wcpti_net_email_block( $order, $sent_to_admin, $plain_text ) {
	if ( $sent_to_admin || ! $order instanceof WC_Order || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) ) {
		return;
	}
	$items = wcpti_net_order_items( $order );
	if ( empty( $items ) ) {
		return;
	}
	$mode     = wcpti_net_order_label_mode( $order );
	$days     = wcpti_net_return_days();
	$label    = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );

	$heading      = esc_html( _n( 'Your trade-in', 'Your trade-ins', count( $items ), 'gyta-buyback' ) );
	$device_lines = array();
	$credit_total = 0.0;
	foreach ( $items as $it ) {
		$device_lines[] = ( isset( $it['label'] ) ? $it['label'] : '' )
			. ( ! empty( $it['condition'] ) ? ' (' . $it['condition'] . ')' : '' )
			. ( isset( $it['quote'] ) ? ' — ' . $currency . wc_format_decimal( $it['quote'], '' ) : '' );
		$credit_total  += (float) ( isset( $it['quote'] ) ? $it['quote'] : 0 );
	}
	$device = implode( '; ', wp_list_pluck( $items, 'label' ) );
	$credit = $currency . wc_format_decimal( $credit_total, '' );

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
		echo "\n==========\n" . esc_html( $heading ) . "\n==========\n";
		foreach ( $device_lines as $dl ) {
			echo esc_html( $dl ) . "\n";
		}
		if ( count( $items ) > 1 ) {
			echo esc_html__( 'Total credit:', 'gyta-buyback' ) . ' ' . esc_html( $credit ) . "\n";
		}
		echo esc_html( wp_strip_all_tags( $instr ) ) . "\n";
		if ( 'samsung' === $mode && $label ) {
			echo esc_html__( 'Return label:', 'gyta-buyback' ) . ' ' . esc_url( $label ) . "\n";
		}
		echo "\n";
		return;
	}
	?>
	<div style="margin-bottom:30px;padding:15px;background:#f0f6fc;border-left:4px solid #2271b1;border-radius:4px;">
		<h3 style="margin:0 0 8px;font-size:16px;color:#333;"><?php echo esc_html( $heading ); ?></h3>
		<?php foreach ( $device_lines as $dl ) : ?>
			<p style="margin:4px 0;"><strong><?php echo esc_html( $dl ); ?></strong></p>
		<?php endforeach; ?>
		<?php if ( count( $items ) > 1 ) : ?>
			<p style="margin:4px 0;"><strong><?php esc_html_e( 'Total credit:', 'gyta-buyback' ); ?></strong> <?php echo esc_html( $credit ); ?></p>
		<?php endif; ?>
		<p style="margin:4px 0;color:#444;"><?php echo esc_html( $instr ); ?></p>
		<?php if ( 'samsung' === $mode && $label ) : ?>
			<p style="margin:8px 0 0;"><a href="<?php echo esc_url( $label ); ?>" target="_blank" style="color:#2271b1;"><?php esc_html_e( 'Download / print return label', 'gyta-buyback' ); ?></a></p>
		<?php endif; ?>
	</div>
	<?php
}

add_action( 'woocommerce_thankyou', 'wcpti_net_thankyou', 8, 1 );

/**
 * Thank-you page summary of the traded-in device(s) and return instructions.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function wcpti_net_thankyou( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) ) {
		return;
	}
	$items = wcpti_net_order_items( $order );
	if ( empty( $items ) ) {
		return;
	}
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );
	echo '<section class="wcpti-net-thankyou wcpti-box ' . esc_attr( wcpti_style_class() ) . '">';
	echo '<h3 style="margin:0 0 6px;">' . esc_html( _n( 'Your trade-in', 'Your trade-ins', count( $items ), 'gyta-buyback' ) ) . '</h3>';
	$total = 0.0;
	foreach ( $items as $t ) {
		$total += (float) ( isset( $t['quote'] ) ? $t['quote'] : 0 );
		echo '<p style="margin:4px 0;"><strong>' . esc_html( isset( $t['label'] ) ? $t['label'] : '' ) . '</strong>'
			. ( ! empty( $t['condition'] ) ? ' <span style="color:#646970;">(' . esc_html( $t['condition'] ) . ')</span>' : '' )
			. ( isset( $t['quote'] ) ? ' — ' . esc_html__( 'credit', 'gyta-buyback' ) . ' ' . esc_html( $currency . wc_format_decimal( $t['quote'], '' ) ) : '' )
			. '</p>';
	}
	if ( count( $items ) > 1 ) {
		echo '<p style="margin:4px 0;"><strong>' . esc_html__( 'Total credit:', 'gyta-buyback' ) . '</strong> ' . esc_html( $currency . wc_format_decimal( $total, '' ) ) . '</p>';
	}
	echo '<p style="margin:4px 0;color:#444;">' . esc_html( wcpti_net_return_instructions_text() ) . '</p>';
	echo '</section>';
}

/* ───────────────────────────── Admin order panel ───────────────────────────── */

add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_net_admin_display' );

/**
 * Admin order screen: traded-in devices, credit given, and label handling notes.
 *
 * @param WC_Order $order Order being edited.
 * @return void
 */
function wcpti_net_admin_display( $order ) {
	if ( ! $order instanceof WC_Order || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) ) {
		return;
	}
	$items = wcpti_net_order_items( $order );
	if ( empty( $items ) ) {
		return;
	}
	$currency = get_woocommerce_currency_symbol( $order->get_currency() );
	$mode     = wcpti_net_order_label_mode( $order );
	$label    = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );

	echo '<div class="wcpti-net-tradein" style="clear:both;margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:4px;">';
	echo '<h3 style="margin-top:0;">' . esc_html__( 'Trade-In Credit Applied', 'gyta-buyback' ) . '</h3>';
	$total = 0.0;
	foreach ( $items as $t ) {
		$total += (float) ( isset( $t['quote'] ) ? $t['quote'] : 0 );
		echo '<p style="margin:4px 0;"><strong>' . esc_html( isset( $t['label'] ) ? $t['label'] : '' ) . '</strong>'
			. ( ! empty( $t['condition'] ) ? ' — ' . esc_html( $t['condition'] ) : '' )
			. ( ! empty( $t['imei'] ) ? ' — ' . esc_html__( 'IMEI:', 'gyta-buyback' ) . ' ' . esc_html( $t['imei'] ) : '' )
			. ( isset( $t['quote'] ) ? ' — <span class="wcpti-credit-amount">−' . esc_html( $currency . wc_format_decimal( $t['quote'], '' ) ) . '</span>' : '' )
			. '</p>';
	}
	echo '<p style="margin:4px 0;"><strong>' . esc_html__( 'Credit given:', 'gyta-buyback' ) . '</strong> ' . esc_html( $currency . wc_format_decimal( $total, '' ) ) . '</p>';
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
