<?php
/**
 * Store Mode — single source of truth for "is this a trade-in?"
 *
 * Historically the plugin made the ENTIRE store a buyback site implicitly:
 * every cart and every order was a trade-in, and all buyback behavior fired
 * unconditionally. To support a dual-flow store (customers can buy normally OR
 * trade in), every buyback behavior must become conditional on whether the
 * current cart / order is actually a trade-in.
 *
 * These helpers are that condition. In the default "buyback" mode they always
 * return true, so the plugin behaves exactly as it always has — existing
 * installs are unaffected with zero configuration.
 *
 * SECURITY: never trust a client-supplied trade-in flag at a money decision.
 * The cart/order trade-in state is always recomputed server-side from the
 * stored mode + cart-item / order meta.
 *
 * @package GytaBuyBack
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The configured store mode.
 *
 *   'buyback' — whole store is a trade-in site (default, legacy behavior).
 *   'dual'    — customers can buy OR start a standalone trade-in.
 *   'net'     — trade-in toward a purchase (net settlement; future).
 *
 * 'dual' and 'net' are premium-only. On the free plan we always behave as
 * 'buyback' regardless of the stored option, so the free experience can never
 * be put into an unsupported state.
 *
 * @return string One of 'buyback', 'dual', 'net'.
 */
function wcpti_store_mode() {
	/**
	 * Filter the raw, stored store mode before premium gating is applied.
	 *
	 * Lets a site override the mode at runtime (e.g. a per-visitor demo switcher,
	 * or future A/B logic). Premium gating still applies after this filter, so a
	 * free site can never be forced into 'dual'/'net'. Callbacks must NOT call
	 * wcpti_store_mode() (infinite recursion).
	 *
	 * @param string $mode One of 'buyback', 'dual', 'net'.
	 */
	$mode = apply_filters( 'wcpti_store_mode', get_option( 'wcpti_settings_store_mode', 'buyback' ) );

	if ( 'buyback' === $mode ) {
		return 'buyback';
	}

	// dual / net are premium-only; free installs always behave as buyback.
	if ( ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->can_use_premium_code__premium_only() ) {
		return 'buyback';
	}

	return in_array( $mode, array( 'dual', 'net' ), true ) ? $mode : 'buyback';
}

/**
 * Is the CURRENT cart a trade-in (rather than a normal purchase)?
 *
 * In buyback mode the whole store is a trade-in, so this is always true.
 * In dual/net mode it is true when the cart contains a trade-in line item
 * (flagged with `_wcpti_is_tradein`).
 *
 * @return bool
 */
function wcpti_cart_is_tradein() {
	if ( 'buyback' === wcpti_store_mode() ) {
		return true; // legacy: every cart is a trade-in.
	}

	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return false;
	}

	foreach ( WC()->cart->get_cart() as $cart_item ) {
		if ( ! empty( $cart_item['_wcpti_is_tradein'] ) && 'yes' === $cart_item['_wcpti_is_tradein'] ) {
			return true;
		}
	}

	return false;
}

/**
 * Is the given ORDER a trade-in (rather than a normal purchase)?
 *
 * In buyback mode every order is a trade-in. In dual/net mode it is read from
 * the `_wcpti_is_tradein` order meta written at checkout. Orders created before
 * dual mode existed have no flag, but buyback mode short-circuits to true so
 * they always render correctly.
 *
 * @param int|WC_Order $order Order ID or object.
 * @return bool
 */
function wcpti_order_is_tradein( $order ) {
	if ( 'buyback' === wcpti_store_mode() ) {
		return true; // legacy: every order is a trade-in.
	}

	if ( ! $order instanceof WC_Order ) {
		$order = wc_get_order( $order );
	}
	if ( ! $order ) {
		return false;
	}

	$flag = (string) $order->get_meta( '_wcpti_is_tradein' );
	if ( '' !== $flag ) {
		return 'yes' === $flag;
	}

	// No flag at all. Orders placed before 1.6.0 predate it, so a store that
	// has since switched to dual/net would otherwise treat its entire order
	// history as ordinary sales — trade-in emails and admin panels would
	// silently fall back to WooCommerce's stock wording. Infer from the
	// unambiguous markers a trade-in order carries.
	if ( '' !== (string) $order->get_meta( '_wcpti_easypost_shipment_id' )
		|| '' !== (string) $order->get_meta( '_wcpti_net_tradeins' )
		|| '' !== (string) $order->get_meta( '_wcpti_has_net_tradein' ) ) {
		return true;
	}

	// A Gyta payout gateway means we were paying the customer, not the reverse.
	return 0 === strpos( (string) $order->get_payment_method(), 'wcpti_' );
}
