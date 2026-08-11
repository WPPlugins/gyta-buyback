<?php
/**
 * Automatic return label on offer decline (Pro).
 *
 * When a customer declines the offer (initial or re-quoted), buy a
 * store → customer label so the device goes straight back — but only when we
 * actually HAVE the device (inbound delivered, or a re-quote implies
 * inspection implies possession). Fires from the wcpti_offer_declined seam in
 * the approval controller.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wcpti_offer_declined', 'wcpti_maybe_create_return_label_on_decline', 10, 1 );

/**
 * Buy a store-to-customer return label when a trade-in offer is declined.
 *
 * @param WC_Order $order The declined order.
 */
function wcpti_maybe_create_return_label_on_decline( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	if ( ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->can_use_premium_code__premium_only() ) {
		return;
	}
	if ( 'yes' !== get_option( 'wcpti_settings_return_label_on_decline', 'no' ) ) {
		return;
	}
	if ( ! function_exists( 'wcpti_order_is_tradein' ) || ! wcpti_order_is_tradein( $order ) ) {
		return;
	}
	if ( function_exists( 'isLocalPickup' ) && isLocalPickup( $order ) ) {
		return; // they dropped it off; they can pick it up.
	}
	if ( get_option( 'wcpti_settings_vpfi_use_easypost' ) === 'no' || ! class_exists( 'WCPTI_EasyPost' ) ) {
		return;
	}
	if ( '' !== (string) $order->get_meta( '_wcpti_easypost_return_shipment_id' ) ) {
		return; // idempotent — a return label already exists.
	}

	// Only mail the device back if we actually received it: the inbound
	// shipment was delivered, or a re-quote happened (inspection = possession).
	$received = ( 'delivered' === $order->get_meta( '_wcpti_easypost_tracking_status' ) )
		|| ( '' !== (string) $order->get_meta( '_wcpti_revised_payout' ) );
	if ( ! $received ) {
		$order->add_order_note( __( 'Offer declined before the device was received — no return label needed.', 'gyta-buyback' ) );
		return;
	}

	WCPTI_EasyPost::createLabel(
		array(
			'orderObj'  => $order,
			'order_id'  => $order->get_id(),
			'direction' => 'outbound',
			'role'      => 'return',
			'options'   => array( 'print_custom_1' => 'Return of Order # ' . $order->get_id() ),
		) 
	);

	// Fresh read: createLabel saved meta on its own order instance.
	$order = wc_get_order( $order->get_id() );
	$track = $order->get_meta( '_wcpti_easypost_return_tracking' );
	$url   = is_array( $track ) && ! empty( $track['public_url'] ) ? $track['public_url'] : '';
	$error = (string) $order->get_meta( '_wcpti_easypost_return_error' );

	if ( '' !== $error ) {
		/* translators: %s: error detail */
		$order->add_order_note( sprintf( __( 'Automatic return label failed: %s — create it manually or refund via EasyPost.', 'gyta-buyback' ), $error ) );
		return;
	}

	// Customer-facing note → auto-emails via WooCommerce's Customer Note email.
	$msg = __( 'Your trade-in is on its way back to you.', 'gyta-buyback' );
	if ( '' !== $url ) {
		/* translators: %s: tracking URL */
		$msg .= ' ' . sprintf( __( 'Track the return here: %s', 'gyta-buyback' ), $url );
	}
	$order->add_order_note( $msg, true );
}
