<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase -- established file layout since 1.x — renaming breaks backwards compatibility.

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}



/**
 * Start: Modify WooCommerce's checkout system to better fit what we need
 **/

/**
 * Relabel the WooCommerce "Billing details" / "Billing & Shipping" headings to
 * "Contact Information".
 *
 * IMPORTANT: match on the UNTRANSLATED source string ($text), not the
 * already-translated text. On a non-English site (e.g. German) the translated
 * text is no longer "Billing details", so matching the translation silently
 * failed. We also return the replacement through our own text domain so it is
 * itself translatable (e.g. "Kontaktinformationen").
 *
 * @param string $translated_text The translated text.
 * @param string $text            The untranslated source string.
 * @param string $domain          The text domain.
 * @return string The (possibly relabeled) text.
 */
function wcpti_billing_field_strings( $translated_text, $text, $domain ) {
	if ( 'woocommerce' !== $domain ) {
		return $translated_text;
	}
	switch ( $text ) {
		case 'Billing details':
		case 'Billing &amp; Shipping':
			// Only relabel when the cart is actually a trade-in. In buyback mode
			// this is always true (unchanged behavior); in dual mode a normal
			// purchase keeps WooCommerce's standard "Billing details" heading.
			if ( wcpti_cart_is_tradein() ) {
				$translated_text = __( 'Contact Information', 'gyta-buyback' );
			}
			break;
	}

	return $translated_text;
}
if ( get_option( 'wcpti_settings_billing_details_display_change' ) == 'yes' ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value is mixed-type; loose intentional.
	add_filter( 'gettext', 'wcpti_billing_field_strings', 20, 3 );
}


/**
 * Adjust WooCommerce checkout fields for trade-in carts (optionally drops the
 * company-name field, per settings).
 *
 * @param array $fields WooCommerce checkout field groups.
 * @return array Filtered fields.
 */
function wcpti_custom_override_checkout_fields( $fields ) {
	// Only reshape the checkout for trade-in carts. A normal purchase in a dual
	// store keeps WooCommerce's standard fields (incl. company name).
	if ( ! wcpti_cart_is_tradein() ) {
		return $fields;
	}
	if ( get_option( 'wcpti_settings_billing_details_remove_company_name' ) == 'yes' ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value is mixed-type; loose intentional.
		unset( $fields['billing']['billing_company'] );
	}
	return $fields;
}
add_filter( 'woocommerce_checkout_fields', 'wcpti_custom_override_checkout_fields' );

/**
 * End: Modify WooCommerce's checkout system to better fit what we need
 */


/**
 * Start: Change language handling as needed
 */

add_filter( 'gettext', 'wcpti_translate_woocommerce_strings', 999, 3 );

/**
 * Front-end relabeling of specific WooCommerce strings for trade-in carts:
 * hides the "Shipping to ..." line and renames "Billing address".
 *
 * @param string $translated   The translated text.
 * @param string $untranslated The untranslated source string.
 * @param string $domain       The text domain.
 * @return string The (possibly replaced) text.
 */
function wcpti_translate_woocommerce_strings( $translated, $untranslated, $domain ) {

	if ( ! is_admin() && 'woocommerce' === $domain ) {

		// Match on the UNTRANSLATED source so these fire in every locale.
		switch ( $untranslated ) {

			case 'Shipping to %s.':
				// Hide the "Shipping to ..." line only for trade-in carts.
				if ( wcpti_cart_is_tradein() ) {
					$translated = '';
				}
				break;

			case 'Billing address':
				if ( wcpti_cart_is_tradein() ) {
					$translated = __( 'Contact Information', 'gyta-buyback' );
				}
				break;

		}    
	}

	return $translated;
}
/**
 * End: Change language handling as needed
 */
