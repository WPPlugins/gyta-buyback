<?php
/**
 * Kit reminder email (HTML).
 *
 * @package GytaBuyback
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
<?php
/* translators: %s: customer first name */
printf( esc_html__( 'Hi %s,', 'gyta-buyback' ), esc_html( $order->get_billing_first_name() ) );
?>
</p>

<p><?php esc_html_e( 'Your trade-in shipping kit arrived a few days ago, but we haven\'t seen your device start its journey to us yet. No rush — just a friendly reminder that everything you need is already in your hands:', 'gyta-buyback' ); ?></p>

<ol>
	<li><?php esc_html_e( 'Put your device in the kit box.', 'gyta-buyback' ); ?></li>
	<li><?php esc_html_e( 'Attach the prepaid return label (in the box or in your email).', 'gyta-buyback' ); ?></li>
	<li><?php esc_html_e( 'Drop it off — you\'re done.', 'gyta-buyback' ); ?></li>
</ol>

<?php $label_url = (string) $order->get_meta( '_wcpti_easypost_postage_label_png_url' ); ?>
<?php if ( '' !== $label_url ) : ?>
<p><a href="<?php echo esc_url( $label_url ); ?>"><?php esc_html_e( 'Need the label again? Download it here.', 'gyta-buyback' ); ?></a></p>
<?php endif; ?>

<p>
<?php
/* translators: %s: order number */
printf( esc_html__( 'Your trade-in reference is order %s. The sooner it ships, the sooner you get paid.', 'gyta-buyback' ), esc_html( $order->get_order_number() ) );
?>
</p>

<?php
// Merchant's "Additional content" from the email settings screen.
if ( ! empty( $additional_content ) ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
?>

<?php
do_action( 'woocommerce_email_footer', $email );
