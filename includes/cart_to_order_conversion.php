<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}


add_action( 'woocommerce_thankyou', 'wcpti_content_thankyou', 10, 1 );
add_action( 'woocommerce_view_order', 'wcpti_content_thankyou', 10, 1 );
function wcpti_content_thankyou( $order_id ) {
	$wcpti_easypost_postage_label_png_url = get_post_meta( $order_id, '_wcpti_easypost_postage_label_png_url', true );
	if($wcpti_easypost_postage_label_png_url=='') {
		// WCPTI_EasyPost::createLabel(array('orderObj'=>$orderObj, 'order_id'=>$order_id));
		$wcpti_easypost_error = get_post_meta( $order_id, '_wcpti_easypost_error', true );
		if($wcpti_easypost_error!='') {
			echo "<p>Error obtaining shipping label: ".$wcpti_easypost_error.'</p>';
		}
		
	}
	
	if($wcpti_easypost_postage_label_png_url!='') {
		?>
			<button class='wcpti_shipping_label_print' type='button' onclick="window.open('<?php echo $wcpti_easypost_postage_label_png_url; ?>')">Print Shipping Label</button>
		<?php
	}
	//echo '<br>wcpti_settings_easypost_pre_checkout_address_validation = '.get_option( 'wcpti_settings_easypost_pre_checkout_address_validation' );
	
	
}


 
/**
 * Start: Store the cart weight into the order
 **/

// From: https://www.businessbloomer.com/woocommerce-save-display-order-total-weight/
add_action( 'woocommerce_checkout_update_order_meta', 'wcpti_save_weight_order' );

function wcpti_save_weight_order( $order_id ) {
	$weight = WC()->cart->get_cart_contents_weight();
	update_post_meta( $order_id, '_cart_weight', sanitize_text_field($weight) );
}

/**
 * End: Store the cart weight into the order
 **/
 
 
/**
 * Start: Validate the address before checking out
 **/

add_action('woocommerce_checkout_process', 'wcpti_validate_address_pre_checkout');
 
function wcpti_validate_address_pre_checkout() {
 	
 	$easypost_api_key = get_option( 'wcpti_settings_easypost_api_key' );
 	if($easypost_api_key=='') {
 		// If no key is on file, skip this check because it won't work anyways
 		return;
 	}
 	
	// you can add any custom validations here
	
	$params = array();
	$params['billing_address_1'] = sanitize_text_field($_POST['billing_address_1']);
	$params['billing_address_2'] = sanitize_text_field($_POST['billing_address_2']);
	$params['billing_city'] = sanitize_text_field($_POST['billing_city']);
	$params['billing_state'] = sanitize_text_field($_POST['billing_state']);
	$params['billing_postcode'] = sanitize_text_field($_POST['billing_postcode']);
	$params['billing_phone'] = sanitize_text_field($_POST['billing_phone']);
	$params['billing_country'] = sanitize_text_field($_POST['billing_country']);
	
	$address_validation_result = WCPTI_EasyPost::validateAddress($params);
	/*
	echo "<pre>";
		print_r($_POST,true);
	echo "</pre>";
	*/
	if($address_validation_result['success']===true) {
		// do nothing
	} else {
		$message = $address_validation_result['message'];
		
		if(is_array($message)) {
			$message = implode(', ',$message);
		}
		
		// wc_add_notice( $address_validation_result['response'], 'error' );
		wc_add_notice( 'Shipping Validation Error: '.$message, 'error' ); // apparently, by adding a 'notice', that stops the checkout process
	}
	/*
	if ( empty( $_POST['contactmethod'] ) ) {
		wc_add_notice( 'Please select your preferred contact method.', 'error' );
	}
	*/
 
}

/**
 * End: Validate the address before checking out
 **/
 