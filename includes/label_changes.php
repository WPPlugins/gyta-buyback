<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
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
 */
function wcpti_billing_field_strings( $translated_text, $text, $domain ) {
	if ( 'woocommerce' !== $domain ) {
		return $translated_text;
	}
	switch ( $text ) {
		case 'Billing details':
		case 'Billing &amp; Shipping':
			$translated_text = __( 'Contact Information', 'gyta-buyback' );
			break;
	}

	return $translated_text;
}
if(get_option( 'wcpti_settings_billing_details_display_change' )=='yes') {
	add_filter( 'gettext', 'wcpti_billing_field_strings', 20, 3 );
}


function wcpti_custom_override_checkout_fields( $fields ) {
	if(get_option( 'wcpti_settings_billing_details_remove_company_name' )=='yes') {
		unset($fields['billing']['billing_company']);
	}
	/*
	unset($fields['billing']['billing_first_name']);
	unset($fields['billing']['billing_last_name']);

	unset($fields['billing']['billing_address_1']);
	unset($fields['billing']['billing_address_2']);
	unset($fields['billing']['billing_city']);
	unset($fields['billing']['billing_postcode']);
	unset($fields['billing']['billing_country']);
	unset($fields['billing']['billing_state']);
	unset($fields['billing']['billing_phone']);
	unset($fields['order']['order_comments']);
	unset($fields['billing']['billing_address_2']);
	unset($fields['billing']['billing_postcode']);
	unset($fields['billing']['billing_company']);
	unset($fields['billing']['billing_last_name']);
	unset($fields['billing']['billing_email']);
	unset($fields['billing']['billing_city']);
	*/
	return $fields;
}
add_filter( 'woocommerce_checkout_fields' , 'wcpti_custom_override_checkout_fields' );

/**
 * End: Modify WooCommerce's checkout system to better fit what we need
 **/


/**
 * Start: Change language handling as needed
 **/

add_filter( 'gettext', 'wcpti_translate_woocommerce_strings', 999, 3 );

function wcpti_translate_woocommerce_strings( $translated, $untranslated, $domain ) {

   if ( ! is_admin() && 'woocommerce' === $domain ) {

	  // Match on the UNTRANSLATED source so these fire in every locale.
	  switch ( $untranslated ) {

		 case 'Shipping to %s.':

			$translated = '';
			break;

		 case 'Billing address':

			$translated = __( 'Contact Information', 'gyta-buyback' );
			break;

	  }

   }

   return $translated;

}
/**
 * End: Change language handling as needed
 **/
