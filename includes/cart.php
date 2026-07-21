<?php
/**
 * Phase 2 — Cart flow separation (Dual store mode).
 *
 * Flags trade-in cart items, keeps a cart from mixing purchases and trade-ins,
 * shows the distinction, persists it to the order, and applies the per-mode
 * commerce rules a trade-in (payout) cart needs: no stock reduction, no coupons,
 * no tax. All of this is scoped to dual mode — buyback/net stores are unchanged
 * (the trade-in/buy state there is governed entirely by wcpti_store_mode()).
 *
 * SECURITY: the client-supplied `wcpti_tradein` flag is only honored after
 * re-checking server-side (wcpti_product_allows_tradein) that the product is
 * actually trade-in-eligible — a tampered flag can't turn a sale into a payout.
 *
 * @package GytaBuyBack
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Flag a cart item as a trade-in when added via a trade-in affordance.
 *
 * @param array $cart_item_data Cart item data.
 * @param int   $product_id     Product ID.
 * @param int   $variation_id   Variation ID.
 * @return array
 */
add_filter( 'woocommerce_add_cart_item_data', 'wcpti_flag_tradein_cart_item', 10, 3 );

function wcpti_flag_tradein_cart_item( $cart_item_data, $product_id, $variation_id ) {
	if ( 'dual' !== wcpti_store_mode() ) {
		return $cart_item_data; // buyback handled by the predicate; net is future.
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's own add-to-cart request; we re-validate eligibility server-side below.
	$wants_tradein = ! empty( $_REQUEST['wcpti_tradein'] );
	if ( $wants_tradein && wcpti_product_allows_tradein( $product_id ) ) {
		$cart_item_data['_wcpti_is_tradein'] = 'yes';
	}
	return $cart_item_data;
}

/**
 * Dual mode: a trade-in-only product must not be purchasable as a normal sale.
 * The UI already hides the buy button, but a hand-typed `?add-to-cart=ID` (or a
 * Store API add) still slips through — wcpti_net_filter_purchasable() only
 * guards Net mode. We deliberately do NOT filter `woocommerce_is_purchasable`
 * here: dual trade-in adds go through the NATIVE add-to-cart machinery (flagged
 * via `wcpti_tradein`), and WC_Cart::check_cart_items() would purge
 * non-purchasable items already in the cart. Blocking at validation time lets
 * the flagged trade-in path through untouched. Priority 9: before exclusivity.
 *
 * @param bool $passed     Whether validation passed so far.
 * @param int  $product_id Product being added.
 * @param int  $quantity   Quantity.
 * @return bool
 */
add_filter( 'woocommerce_add_to_cart_validation', 'wcpti_dual_block_tradein_only_purchase', 9, 3 );

function wcpti_dual_block_tradein_only_purchase( $passed, $product_id, $quantity ) {
	if ( 'dual' !== wcpti_store_mode() ) {
		return $passed;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart request; eligibility re-checked server-side.
	if ( ! empty( $_REQUEST['wcpti_tradein'] ) && wcpti_product_allows_tradein( $product_id ) ) {
		return $passed; // legit trade-in add — never block.
	}
	$roles = wcpti_product_roles( $product_id );
	if ( empty( $roles['sellable'] ) ) {
		wc_add_notice( __( 'This item is available for trade-in only and cannot be purchased.', 'gyta-buyback' ), 'error' );
		return false;
	}
	return $passed;
}

/**
 * Keep a cart homogeneous: a cart is either all-buy or all-trade-in, never both.
 *
 * @param bool $passed     Whether validation passed so far.
 * @param int  $product_id Product being added.
 * @param int  $quantity   Quantity.
 * @return bool
 */
add_filter( 'woocommerce_add_to_cart_validation', 'wcpti_enforce_cart_exclusivity', 10, 3 );

function wcpti_enforce_cart_exclusivity( $passed, $product_id, $quantity ) {
	if ( 'dual' !== wcpti_store_mode() || ! function_exists( 'WC' ) || ! WC()->cart ) {
		return $passed;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart request.
	$incoming_tradein = ! empty( $_REQUEST['wcpti_tradein'] ) && wcpti_product_allows_tradein( $product_id );

	$cart_has_tradein = false;
	$cart_has_buy     = false;
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( ! empty( $item['_wcpti_is_tradein'] ) ) {
			$cart_has_tradein = true;
		} else {
			$cart_has_buy = true;
		}
	}

	if ( $incoming_tradein && $cart_has_buy ) {
		wc_add_notice( __( 'Your cart contains items to buy. Please check out or empty your cart before starting a trade-in.', 'gyta-buyback' ), 'error' );
		return false;
	}
	if ( ! $incoming_tradein && $cart_has_tradein ) {
		wc_add_notice( __( 'Your cart contains a trade-in. Please complete or empty it before adding items to buy.', 'gyta-buyback' ), 'error' );
		return false;
	}
	return $passed;
}

/**
 * Show a "Trade-in" badge on flagged cart/checkout line items.
 *
 * @param array $item_data Display data.
 * @param array $cart_item Cart item.
 * @return array
 */
add_filter( 'woocommerce_get_item_data', 'wcpti_cart_item_tradein_badge', 10, 2 );

function wcpti_cart_item_tradein_badge( $item_data, $cart_item ) {
	if ( ! empty( $cart_item['_wcpti_is_tradein'] ) ) {
		$item_data[] = array(
			'key'   => __( 'Type', 'gyta-buyback' ),
			'value' => __( 'Trade-in', 'gyta-buyback' ),
		);
	}
	return $item_data;
}

/**
 * Persist the trade-in flag onto the order line item (hidden meta).
 *
 * @param WC_Order_Item_Product $item          Line item.
 * @param string                $cart_item_key Cart item key.
 * @param array                 $values        Cart item values.
 * @param WC_Order              $order         Order.
 */
add_action( 'woocommerce_checkout_create_order_line_item', 'wcpti_save_tradein_line_meta', 10, 4 );

function wcpti_save_tradein_line_meta( $item, $cart_item_key, $values, $order ) {
	if ( ! empty( $values['_wcpti_is_tradein'] ) ) {
		$item->add_meta_data( '_wcpti_is_tradein', 'yes', true );
	}
}

/* ───────────────── Per-mode commerce rules (dual only) ───────────────── */

/**
 * Never reduce stock for a trade-in (the customer is selling TO us).
 *
 * @param bool     $reduce Whether to reduce.
 * @param WC_Order $order  Order.
 * @return bool
 */
add_filter( 'woocommerce_can_reduce_order_stock', 'wcpti_no_stock_for_tradein', 10, 2 );

function wcpti_no_stock_for_tradein( $reduce, $order ) {
	if ( 'buyback' === wcpti_store_mode() ) {
		return $reduce; // preserve legacy behavior exactly.
	}
	return wcpti_order_is_tradein( $order ) ? false : $reduce;
}

/**
 * Disallow coupons on a trade-in (payout) cart — a discount on a payout is
 * nonsensical and a fraud vector.
 *
 * @param bool      $valid  Whether the coupon is valid.
 * @param WC_Coupon $coupon Coupon.
 * @param object    $disc   Discounts object.
 * @return bool
 */
add_filter( 'woocommerce_coupon_is_valid', 'wcpti_no_coupons_for_tradein', 10, 3 );

function wcpti_no_coupons_for_tradein( $valid, $coupon = null, $disc = null ) {
	// Net mode is the one mode where a coupon is legitimate on a cart containing
	// a trade-in: the cart also holds the PURCHASE the credit is applied against,
	// and a promo code should still discount that purchase.
	//
	// Everywhere else the cart is a pure payout. This used to skip unless the mode
	// was 'dual', which left the guard inert in Buyback — the DEFAULT mode, where
	// every cart is a payout, and where the plugin's own store-credit email tells
	// the customer to spend their coupon "on your next purchase". Following that
	// on a buyback store reduced the payout they were owed.
	if ( 'net' === wcpti_store_mode() ) {
		return $valid;
	}
	return wcpti_cart_is_tradein() ? false : $valid;
}

/**
 * Zero-rate tax on trade-in line items (cart-scoped: we set the status on the
 * cart's product instance, not the global product).
 *
 * @param WC_Cart $cart Cart.
 */
add_action( 'woocommerce_before_calculate_totals', 'wcpti_no_tax_for_tradein', 10, 1 );

function wcpti_no_tax_for_tradein( $cart ) {
	if ( 'dual' !== wcpti_store_mode() ) {
		return;
	}
	foreach ( $cart->get_cart() as $item ) {
		if ( ! empty( $item['_wcpti_is_tradein'] ) && isset( $item['data'] ) && is_object( $item['data'] ) ) {
			$item['data']->set_tax_status( 'none' );
		}
	}
}

/**
 * Make the selling intent unmistakable on the checkout for trade-in carts.
 * Classic checkout: a WooCommerce notice. Block checkout: a server-rendered
 * banner prepended to the checkout block — accurate because dual carts are
 * homogeneous (all-buy or all-trade-in, enforced above), so the trade-in
 * state cannot change client-side once the checkout page renders.
 */
add_action( 'woocommerce_before_checkout_form', 'wcpti_tradein_checkout_banner', 5 );

function wcpti_tradein_checkout_banner() {
	if ( 'dual' !== wcpti_store_mode() || ! wcpti_cart_is_tradein() ) {
		return;
	}
	wc_print_notice( esc_html__( 'You are selling these items to us — you will be paid after we receive and inspect them.', 'gyta-buyback' ), 'notice' );
}

add_filter( 'render_block_woocommerce/checkout', 'wcpti_tradein_block_checkout_banner', 10, 1 );

function wcpti_tradein_block_checkout_banner( $content ) {
	if ( 'dual' !== wcpti_store_mode() || ! function_exists( 'wcpti_cart_is_tradein' ) || ! wcpti_cart_is_tradein() ) {
		return $content;
	}
	$notice = '<div class="wc-block-components-notice-banner is-info wcpti-tradein-banner" role="status">'
		. '<div class="wc-block-components-notice-banner__content">'
		. esc_html__( 'You are selling these items to us — you will be paid after we receive and inspect them.', 'gyta-buyback' )
		. '</div></div>';
	return $notice . $content;
}
