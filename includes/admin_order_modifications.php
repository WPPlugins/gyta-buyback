<?php

if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly
}

/**
 * Start: Modify the admin orders view interface
 **/

if ( is_admin() ) {
    add_action(
        'woocommerce_admin_order_data_after_order_details',
        'wcpti_admin_order_data_after_order_details',
        10,
        1
    );
    add_action(
        'woocommerce_admin_order_data_after_billing_address',
        'wcpti_admin_order_data_after_billing_address',
        10,
        1
    );
    add_action(
        'woocommerce_admin_order_data_after_shipping_address',
        'wcpti_admin_order_data_after_shipping_address',
        10,
        1
    );
    function wcpti_admin_order_data_after_order_details( $order )
    {
        // placeholder
    }
    
    function wcpti_admin_order_data_after_billing_address( $order )
    {
        echo  "<div class='address'>" ;
        $payment_method = get_post_meta( $order->get_id(), '_payment_method', true );
        if ( $payment_method == 'wcpti_paypal' ) {
            echo  '<p><strong>PayPal Address:</strong> ' . esc_html( get_post_meta( $order->get_id(), '_wcpti_paypal_address', true ) ) . '</p>' ;
        }
        echo  "</div>" ;
    }
    
    function wcpti_admin_order_data_after_shipping_address( $order )
    {
        echo  "<div class='address'>" ;
        //echo '<p><strong>Order Weight:</strong> ' . get_post_meta( $order->get_id(), '_cart_weight', true ) . get_option( 'woocommerce_weight_unit' ) . '</p>';
        
        if ( isLocalPickup( $order ) ) {
            echo  '<p>' ;
            echo  '<strong>Shipping Label:</strong>' ;
            echo  "No Label Needed: " . getShippingMethodLabel( $order ) ;
            echo  '</p>' ;
        } else {
            $tracking_data = get_post_meta( $order->get_id(), '_wcpti_easypost_tracking' );
            
            if ( $tracking_data ) {
                $tracking_data = $tracking_data[0];
                
                if ( is_array( $tracking_data ) && count( $tracking_data ) > 0 ) {
                    echo  '<p>' ;
                    // https://freemius.com/help/documentation/wordpress-sdk/software-licensing/
                    echo  '<strong>Shipping Label:</strong>' ;
                    if ( wcpti_fs()->is_free_plan() ) {
                        wcpti_show_upgrade_now_notice();
                    }
                    isLocalPickup( $order );
                    echo  '</p>' ;
                    echo  '<p>' ;
                    echo  '<strong>Tracking Number:</strong>' ;
                    if ( wcpti_fs()->is_free_plan() ) {
                        wcpti_show_upgrade_now_notice();
                    }
                    echo  '</p>' ;
                }
            
            } else {
                $wcpti_easypost_error = get_post_meta( $order->get_id(), '_wcpti_easypost_error', true );
                
                if ( $wcpti_easypost_error != '' ) {
                    echo  '<p>' ;
                    echo  '<strong>Shipping Label Error</strong>' ;
                    echo  esc_html( $wcpti_easypost_error ) ;
                    echo  '</p>' ;
                }
            
            }
        
        }
        
        echo  '<p><strong>Order Weight:</strong> ' . esc_html( get_post_meta( $order->get_id(), '_cart_weight', true ) ) . ' ' . esc_html( get_option( 'woocommerce_weight_unit' ) ) . '</p>' ;
        echo  "</div>" ;
    }

}

/**
 * End: Modify the admin orders view interface
 **/
/**
 * Start: Add actions to the 'order actions' admin order details screen
 **/

if ( is_admin() ) {
    add_action( 'woocommerce_order_actions', 'wcpti_woo_order_actions' );
    function wcpti_woo_order_actions( $actions )
    {
        $actions['resend_order_created_email'] = '* Send "Order Created" Email';
        $actions['resend_order_processing_email'] = '* Send "Order Received" Email';
        // aka, "Order Processing"
        $actions['resend_order_completed_email'] = '* Send "Order Completed" Email';
        // aka, "Order Processing"
        return $actions;
    }
    
    add_action( 'woocommerce_order_action_resend_order_processing_email', 'wcpti_woo_resend_order_processing_email' );
    add_action( 'woocommerce_order_action_resend_order_created_email', 'wcpti_woo_resend_order_created_email' );
    add_action( 'woocommerce_order_action_resend_order_completed_email', 'wcpti_woo_resend_order_completed_email' );
    function wcpti_woo_resend_order_processing_email( $order )
    {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        $email = $allmails['WC_Email_Customer_Processing_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( '"Order Processing" Email Sent' );
    }
    
    function wcpti_woo_resend_order_created_email( $order )
    {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        $email = $allmails['WC_Email_Customer_On_Hold_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( '"Order Created" Email Resent' );
    }
    
    function wcpti_woo_resend_order_completed_email( $order )
    {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        $email = $allmails['WC_Email_Customer_Completed_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( '"Order Created" Email Sent' );
    }

}

/**
 * End: Add actions to the 'order actions' admin order details screen
 **/