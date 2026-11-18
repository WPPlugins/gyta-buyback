<?php
/**
 * Suggested privacy policy text (WordPress → Settings → Privacy).
 *
 * The strings were written against the text domain 'wcpti' — which this plugin
 * has never used — so none of them were ever extracted into the POT and none
 * of them ever translated. Fixed in 1.6.1, along with the stray line breaks
 * and double spaces that had been baked into the msgids.
 *
 * @package GytaBuyback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}


/**
 * Adds a privacy policy statement.
 */
function wcpti_plugin_add_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content  = '<h2>' . __( 'Customer (Public) Privacy Information', 'gyta-buyback' ) . '</h2>';
	$content .= '<p class="privacy-policy-tutorial">' . __( 'This information is for your public privacy page and concerns customer data.', 'gyta-buyback' ) . '</p>';
	$content .= '<p>' . sprintf(
		/* translators: %s: EasyPost privacy policy URL */
		__( 'Your mailing address is used by EasyPost to create shipping labels. We also use EasyPost to validate the deliverability of your address. Their privacy policy is <a href="%s" target="_blank">here</a>.', 'gyta-buyback' ),
		'https://www.easypost.com/privacy'
	) . '</p>';

	$content .= '<p class="privacy-policy-tutorial">' . __( 'You may wish to edit the statement below to more clearly identify where your order data privacy policy exists in your document.', 'gyta-buyback' ) . '</p>';
	$content .= '<p>' . __( 'Your payment address information (such as PayPal, Venmo, Interac, or Zelle contact information) is stored in your order data. This data is used according to the WooCommerce policy sections in this document.', 'gyta-buyback' ) . '</p>';

	$content .= '<h2>' . __( 'WordPress Administrator (Private) Privacy Information', 'gyta-buyback' ) . '</h2>';
	$content .= '<p class="privacy-policy-tutorial">' . __( 'This information is for your internal use and may not be necessary for your public privacy page.', 'gyta-buyback' ) . '</p>';

	$content .= '<p>' . sprintf(
		/* translators: %s: Gyta Buyback privacy policy URL */
		__( 'Gyta Buyback documentation and version history is stored on an external website. Their privacy policy is <a href="%s" target="_blank">here</a>.', 'gyta-buyback' ),
		'https://gytabuyback.com/privacy-policy/'
	) . '</p>';
	$content .= '<p>' . sprintf(
		/* translators: %s: Freemius privacy policy URL */
		__( 'Gyta Buyback uses Freemius to track basic plugin usage statistics and to handle premium plugin accounts and account management. Their privacy policy is <a href="%s" target="_blank">here</a>.', 'gyta-buyback' ),
		'https://freemius.com/privacy/'
	) . '</p>';
	$content .= '<p>' . sprintf(
		/* translators: %s: EasyPost privacy policy URL */
		__( 'Gyta Buyback uses EasyPost to create shipping labels and verify addresses. Your account with their system is subject to their privacy policy. Their privacy policy is <a href="%s" target="_blank">here</a>.', 'gyta-buyback' ),
		'https://www.easypost.com/privacy'
	) . '</p>';
	$content .= '<p>' . sprintf(
		/* translators: %s: ionNebula privacy policy URL */
		__( 'Only if an administrator opted in to error reports: Gyta Buyback sends ionNebula short error reports and a daily check-in with a random site id and software versions. No customer data is included. Their privacy policy is <a href="%s" target="_blank">here</a>.', 'gyta-buyback' ),
		'https://ionnebula.com/privacy/#error-reports'
	) . '</p>';

	wp_add_privacy_policy_content( 'Gyta Buyback', wp_kses_post( wpautop( $content, false ) ) );
}
