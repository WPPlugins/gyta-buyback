<?php
/**
 * Abandoned quote email (plain text).
 *
 * @package GytaBuyBack
 * @var array    $snapshot { email, name?, items: [ { label, quote? } … ] }
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

if ( ! empty( $snapshot['name'] ) ) {
	/* translators: %s: customer first name */
	printf( esc_html__( 'Hi %s,', 'gyta-buyback' ), esc_html( $snapshot['name'] ) );
} else {
	esc_html_e( 'Hi,', 'gyta-buyback' );
}
echo "\n\n";
echo esc_html__( 'You checked what your device is worth — and your quote is still good. Finish your trade-in whenever you\'re ready:', 'gyta-buyback' ) . "\n\n";

if ( ! empty( $snapshot['items'] ) ) {
	foreach ( (array) $snapshot['items'] as $item ) {
		echo '- ' . esc_html( isset( $item['label'] ) ? $item['label'] : '' );
		if ( ! empty( $item['quote'] ) ) {
			echo ' — ' . esc_html( wp_strip_all_tags( wc_price( (float) $item['quote'] ) ) );
		}
		echo "\n";
	}
	echo "\n";
}

echo esc_html__( 'Finish my trade-in:', 'gyta-buyback' ) . ' ' . esc_url( function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url() ) . "\n\n";
echo esc_html__( 'Prices for used devices change over time, so quotes can move — locking yours in only takes a minute.', 'gyta-buyback' ) . "\n\n";

// Merchant's "Additional content" from the email settings screen.
if ( ! empty( $additional_content ) ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
	echo "----------------------------------------\n\n";
}

echo esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
