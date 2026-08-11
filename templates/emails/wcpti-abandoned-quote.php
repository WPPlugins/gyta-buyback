<?php
/**
 * Abandoned quote email (HTML).
 *
 * @package GytaBuyback
 * @var array    $snapshot { email, name?, items: [ { label, quote? } … ] }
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
if ( ! empty( $snapshot['name'] ) ) {
	/* translators: %s: customer first name */
	printf( esc_html__( 'Hi %s,', 'gyta-buyback' ), esc_html( $snapshot['name'] ) );
} else {
	esc_html_e( 'Hi,', 'gyta-buyback' );
}
?>
</p>

<p><?php esc_html_e( 'You checked what your device is worth — and your quote is still good. Finish your trade-in whenever you\'re ready:', 'gyta-buyback' ); ?></p>

<?php if ( ! empty( $snapshot['items'] ) ) : ?>
<ul>
	<?php foreach ( (array) $snapshot['items'] as $item ) : ?>
	<li>
		<?php echo esc_html( isset( $item['label'] ) ? $item['label'] : '' ); ?>
		<?php if ( ! empty( $item['quote'] ) ) : ?>
			— <strong><?php echo wp_kses_post( wc_price( (float) $item['quote'] ) ); ?></strong>
		<?php endif; ?>
	</li>
	<?php endforeach; ?>
</ul>
<?php endif; ?>

<p style="margin:16px 0;">
	<a href="<?php echo esc_url( function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url() ); ?>" style="display:inline-block;padding:10px 18px;background:#1f7a4d;color:#fff;text-decoration:none;border-radius:4px;">
		<?php esc_html_e( 'Finish my trade-in', 'gyta-buyback' ); ?>
	</a>
</p>

<p style="color:#646970;font-size:12px;"><?php esc_html_e( 'Prices for used devices change over time, so quotes can move — locking yours in only takes a minute.', 'gyta-buyback' ); ?></p>

<?php
// Merchant's "Additional content" from the email settings screen.
if ( ! empty( $additional_content ) ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
?>

<?php
do_action( 'woocommerce_email_footer', $email );
