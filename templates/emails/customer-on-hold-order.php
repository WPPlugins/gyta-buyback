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
$wcpti_label_url = (string) $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
// 1.6.7: a kit order has no inbound label yet by design (it is bought when the
// kit ships), and a label whose checkout purchase timed out is retried in the
// background and emailed when it exists. Both used to fall through to "Something
// went wrong with your shipping label. Please contact us".
$wcpti_is_kit_order = function_exists( 'wcpti_order_is_kit' ) && wcpti_order_is_kit( $order );
$wcpti_label_retry  = false;
if ( function_exists( 'wcpti_label_still_coming' ) ) {
	// A queued retry, or a label waiting for the shop address (includes/easypost.php).
	$wcpti_label_retry = wcpti_label_still_coming( $order );
} elseif ( function_exists( 'as_next_scheduled_action' ) ) {
	foreach ( array( false, true ) as $wcpti_retry_is_kit ) {
		if ( false !== as_next_scheduled_action( 'wcpti_retry_label', array( (int) $order->get_id(), $wcpti_retry_is_kit ), 'gyta-buyback' ) ) {
			$wcpti_label_retry = true;
		}
	}
}
if ( '' !== $wcpti_label_url ) {
	printf(
		/* translators: 1: opening link tag to the shipping label, 2: closing link tag */
		'<p>' . esc_html__( 'Thanks for your order. Please %1$sprint your shipping label%2$s and package your item(s) below carefully!', 'gyta-buyback' ) . '</p>',
		'<a href="' . esc_url( $wcpti_label_url ) . '">',
		'</a>'
	);
} elseif ( $wcpti_is_kit_order ) {
	// Same sentences as the thank-you page's kit box, so existing translations apply.
	echo '<p>' . esc_html__( 'We\'ll send you a prepaid shipping kit — a box with everything you need. No printer, no packaging, no cost.', 'gyta-buyback' ) . '</p>';
	if ( function_exists( 'wcpti_kit_inbound_label_mode' ) && 'email' === wcpti_kit_inbound_label_mode() ) {
		echo '<p>' . esc_html__( 'We\'ll email your prepaid return label when the kit ships.', 'gyta-buyback' ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'The prepaid return label is inside the box — attach it and drop the package off.', 'gyta-buyback' ) . '</p>';
	}
} elseif ( function_exists( 'isLocalPickup' ) && isLocalPickup( $order ) ) {
	$wcpti_dropoff = (string) get_option( 'wcpti_settings_order_placed_local_drop_off', '' );
	if ( '' === $wcpti_dropoff ) {
		$wcpti_dropoff = __( 'Thanks for your order. Please drop off your item(s) during our normal business hours.', 'gyta-buyback' );
	}
	echo '<p>' . esc_html( $wcpti_dropoff ) . '</p>';
} elseif ( $wcpti_label_retry ) {
	echo '<p>' . esc_html__( 'Thanks for your order. Your prepaid shipping label is still being created. We\'ll email it to you as soon as it\'s ready.', 'gyta-buyback' ) . '</p>';
} elseif ( 'no' !== get_option( 'wcpti_settings_vpfi_use_easypost' ) ) {
	// The stored label error (EasyPost's raw text or a note for the store
	// owner) is not quoted to the customer.
	$wcpti_msg  = __( 'Thanks for your order. Something went wrong with your shipping label.', 'gyta-buyback' );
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
