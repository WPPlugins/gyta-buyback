<?php // phpcs:ignore WordPress.Files.FileName -- legacy filename predates WPCS adoption; renaming breaks require paths in shipped zips.
/**
 * QR drop-off display surfaces (Pro).
 *
 * When the inbound shipment carries a `label_qr_code` form (generated at
 * label-purchase time, includes/easypost.php → client::generate_qr_form),
 * the customer can show the QR at the carrier counter instead of printing
 * anything. These are the customer-facing surfaces; generation + the runtime
 * capability probe live in the EasyPost client.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the EasyPost QR drop-off image URL for an order (Pro only).
 *
 * @param WC_Order $order Order.
 * @return string QR image URL ('' when absent).
 */
function wcpti_qr_url( $order ) {
	if ( ! $order instanceof WC_Order || ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->can_use_premium_code__premium_only() ) {
		return '';
	}
	return (string) $order->get_meta( '_wcpti_easypost_qr_form_url' );
}

// Thank-you / view-order: inline QR beside the print buttons (label UI is prio 10).
add_action( 'woocommerce_thankyou', 'wcpti_qr_thankyou', 11 );
add_action( 'woocommerce_view_order', 'wcpti_qr_thankyou', 11 );
/**
 * Render the QR drop-off box on the thank-you / view-order screens.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function wcpti_qr_thankyou( $order_id ) {
	$order = wc_get_order( $order_id );
	$url   = $order ? wcpti_qr_url( $order ) : '';
	if ( '' === $url ) {
		return;
	}
	echo '<div class="wcpti-qr-dropoff wcpti-box ' . esc_attr( function_exists( 'wcpti_style_class' ) ? wcpti_style_class() : '' ) . '" style="text-align:center;max-width:320px;">';
	echo '<p style="margin:0 0 8px;"><strong>' . esc_html__( 'No printer? No problem.', 'gyta-buyback' ) . '</strong><br>';
	echo '<span style="color:#646970;font-size:13px;">' . esc_html__( 'Show this code at the carrier counter and they\'ll print the label for you.', 'gyta-buyback' ) . '</span></p>';
	echo '<img src="' . esc_url( $url ) . '" alt="' . esc_attr__( 'Shipping QR code', 'gyta-buyback' ) . '" style="max-width:220px;height:auto;">';
	echo '</div>';
}

// Email row — prio 25 (after shipping-info 20 / expiry 21 / net 22 / photos 23 / VAT 24).
add_action( 'woocommerce_email_after_order_table', 'wcpti_qr_email_row', 25, 4 );
/**
 * Append the QR drop-off code to customer emails (HTML and plain text).
 *
 * @param WC_Order      $order         Order.
 * @param bool          $sent_to_admin Whether this email goes to the admin.
 * @param bool          $plain_text    Whether the email is plain text.
 * @param WC_Email|null $email         Email object (unused).
 * @return void
 */
function wcpti_qr_email_row( $order, $sent_to_admin, $plain_text, $email = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- hook signature.
	if ( $sent_to_admin ) {
		return;
	}
	$url = $order instanceof WC_Order ? wcpti_qr_url( $order ) : '';
	if ( '' === $url ) {
		return;
	}
	if ( $plain_text ) {
		echo "\n" . esc_html__( 'No printer? Show this QR code at the carrier counter:', 'gyta-buyback' ) . ' ' . esc_url( $url ) . "\n";
		return;
	}
	echo '<p style="margin:8px 0;"><strong>' . esc_html__( 'No printer? No problem.', 'gyta-buyback' ) . '</strong> ';
	echo esc_html__( 'Show this QR code at the carrier counter:', 'gyta-buyback' ) . '<br>';
	echo '<img src="' . esc_url( $url ) . '" alt="' . esc_attr__( 'Shipping QR code', 'gyta-buyback' ) . '" style="max-width:180px;height:auto;margin-top:6px;"></p>';
}
