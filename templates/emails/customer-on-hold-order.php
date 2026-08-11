<?php
/**
 * Customer on-hold order email
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/customer-on-hold-order.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates\Emails
 * @version 10.4.0
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

$email_improvements_enabled = FeaturesUtil::feature_is_enabled( 'email_improvements' );

/*
 * @hooked WC_Emails::email_header() Output the email header
 */
do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php echo $email_improvements_enabled ? '<div class="email-introduction">' : ''; ?>
<p>
<?php
if ( ! empty( $order->get_billing_first_name() ) ) {
	/* translators: %s: Customer first name */
	printf( esc_html__( 'Hi %s,', 'gyta-buyback' ), esc_html( $order->get_billing_first_name() ) );
} else {
	printf( esc_html__( 'Hi,', 'gyta-buyback' ) );
}
?>
</p>
<?php
// Gyta Buyback: on a trade-in the customer is SENDING us an item, so the core
// "on hold until we confirm your payment" copy is backwards. Tell them what to
// do next instead: print the prepaid label, drop it off, or contact us.
$wcpti_label_url = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
if ( '' !== $wcpti_label_url ) {
	printf(
		/* translators: 1: opening link tag to the shipping label, 2: closing link tag */
		'<p>' . esc_html__( 'Thanks for your order. Please %1$sprint your shipping label%2$s and package your item(s) below carefully!', 'gyta-buyback' ) . '</p>',
		'<a href="' . esc_url( $wcpti_label_url ) . '">',
		'</a>'
	);
} elseif ( function_exists( 'isLocalPickup' ) && isLocalPickup( $order ) ) {
	$wcpti_dropoff = get_option( 'wcpti_settings_order_placed_local_drop_off' );
	if ( '' === $wcpti_dropoff ) {
		$wcpti_dropoff = __( 'Thanks for your order. Please drop off your item(s) during our normal business hours.', 'gyta-buyback' );
	}
	echo '<p>' . esc_html( $wcpti_dropoff ) . '</p>';
} elseif ( 'no' !== get_option( 'wcpti_settings_vpfi_use_easypost' ) ) {
	$wcpti_label_error = $order->get_meta( '_wcpti_easypost_error' );
	$wcpti_msg         = __( 'Thanks for your order. Something went wrong with your shipping label.', 'gyta-buyback' );
	if ( '' !== $wcpti_label_error ) {
		/* translators: %s: error message from the shipping provider */
		$wcpti_msg .= ' ' . sprintf( __( 'The error was: %s', 'gyta-buyback' ), $wcpti_label_error );
	}
	$wcpti_msg .= ' ' . __( 'Please contact us to get a copy of your shipping label.', 'gyta-buyback' );
	echo '<p>' . esc_html( $wcpti_msg ) . '</p>';
}
if ( $email_improvements_enabled ) :
	?>
	<p><?php esc_html_e( 'Here’s a reminder of what you’ve ordered:', 'gyta-buyback' ); ?></p>
<?php endif; ?>
<?php echo $email_improvements_enabled ? '</div>' : ''; ?>

<?php
/*
 * @hooked WC_Emails::order_details() Shows the order details table.
 * @hooked WC_Structured_Data::generate_order_data() Generates structured data.
 * @hooked WC_Structured_Data::output_structured_data() Outputs structured data.
 * @since 2.5.0
 */
do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

/*
 * @hooked WC_Emails::order_meta() Shows order meta data.
 */
do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );

/*
 * @hooked WC_Emails::customer_details() Shows customer details
 * @hooked WC_Emails::email_address() Shows email address
 */
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo $email_improvements_enabled ? '<table border="0" cellpadding="0" cellspacing="0" width="100%" role="presentation"><tr><td class="email-additional-content">' : '';
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
	echo $email_improvements_enabled ? '</td></tr></table>' : '';
}

/*
 * @hooked WC_Emails::email_footer() Output the email footer
 */
do_action( 'woocommerce_email_footer', $email );
