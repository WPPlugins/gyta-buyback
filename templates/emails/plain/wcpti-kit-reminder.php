<?php
/**
 * Kit reminder email (plain text).
 *
 * @package GytaBuyBack
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

/* translators: %s: customer first name */
printf( esc_html__( 'Hi %s,', 'gyta-buyback' ), esc_html( $order->get_billing_first_name() ) );
echo "\n\n";
echo esc_html__( 'Your trade-in shipping kit arrived a few days ago, but we haven\'t seen your device start its journey to us yet. No rush — just a friendly reminder that everything you need is already in your hands:', 'gyta-buyback' ) . "\n\n";
echo '1. ' . esc_html__( 'Put your device in the kit box.', 'gyta-buyback' ) . "\n";
echo '2. ' . esc_html__( 'Attach the prepaid return label (in the box or in your email).', 'gyta-buyback' ) . "\n";
echo '3. ' . esc_html__( 'Drop it off — you\'re done.', 'gyta-buyback' ) . "\n\n";

$label_url = (string) $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
if ( '' !== $label_url ) {
	echo esc_html__( 'Need the label again? Download it here:', 'gyta-buyback' ) . ' ' . esc_url( $label_url ) . "\n\n";
}

/* translators: %s: order number */
printf( esc_html__( 'Your trade-in reference is order %s. The sooner it ships, the sooner you get paid.', 'gyta-buyback' ), esc_html( $order->get_order_number() ) );
echo "\n\n";

// Merchant's "Additional content" from the email settings screen.
if ( ! empty( $additional_content ) ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
	echo "----------------------------------------\n\n";
}

echo esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
