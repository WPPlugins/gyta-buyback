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
    function wcpti_admin_order_data_after_order_details(  $order  ) {
        // placeholder
    }

    function wcpti_admin_order_data_after_billing_address(  $order  ) {
        echo "<div class='address'>";
        $payment_method = $order->get_payment_method();
        if ( $payment_method == 'wcpti_paypal' ) {
            echo '<p><strong>PayPal Address:</strong> ' . esc_html( $order->get_meta( '_wcpti_paypal_address' ) ) . '</p>';
        }
        if ( $payment_method == 'wcpti_amazon_gift_card' ) {
            echo '<p><strong>Amazon Gift Card Address:</strong> ' . esc_html( $order->get_meta( '_wcpti_amazon-gift-card-address' ) ) . '</p>';
        }
        echo "</div>";
    }

    function wcpti_admin_order_data_after_shipping_address(  $order  ) {
        echo "<div class='address'>";
        if ( isLocalPickup( $order ) ) {
            echo '<p>';
            echo '<strong>Shipping Label:</strong>';
            echo "No Label Needed: " . getShippingMethodLabel( $order );
            echo '</p>';
        } else {
            $tracking_data = $order->get_meta( '_wcpti_easypost_tracking' );
            if ( is_array( $tracking_data ) && !empty( $tracking_data ) ) {
                $label_url = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
                $tracking_code = ( isset( $tracking_data['tracking_code'] ) ? $tracking_data['tracking_code'] : $order->get_meta( '_wcpti_easypost_tracking_code' ) );
                $public_url = ( isset( $tracking_data['public_url'] ) ? $tracking_data['public_url'] : '' );
                $shipment_id = $order->get_meta( '_wcpti_easypost_shipment_id' );
                echo '<p>';
                echo '<strong>Shipping Label:</strong> ';
                if ( wcpti_fs()->can_use_premium_code__premium_only() && $label_url ) {
                    echo '<a href="' . esc_url( $label_url ) . '" target="_blank">View / Download</a>';
                }
                if ( wcpti_fs()->is_free_plan() ) {
                    wcpti_show_upgrade_now_notice( array(
                        'message' => 'View and download shipping labels with Pro.',
                    ) );
                }
                echo '</p>';
                echo '<p>';
                echo '<strong>Tracking Number:</strong> ';
                if ( wcpti_fs()->can_use_premium_code__premium_only() && $tracking_code ) {
                    if ( $public_url ) {
                        echo '<a href="' . esc_url( $public_url ) . '" target="_blank">' . esc_html( $tracking_code ) . '</a>';
                    } else {
                        echo esc_html( $tracking_code );
                    }
                }
                if ( wcpti_fs()->is_free_plan() ) {
                    wcpti_show_upgrade_now_notice( array(
                        'message' => 'See tracking numbers and links with Pro.',
                    ) );
                }
                echo '</p>';
                if ( $shipment_id ) {
                    echo '<p><strong>Shipment ID:</strong> <code>' . esc_html( $shipment_id ) . '</code></p>';
                }
            } else {
                $wcpti_easypost_error = $order->get_meta( '_wcpti_easypost_error' );
                if ( $wcpti_easypost_error != '' ) {
                    echo '<p>';
                    echo '<strong>Shipping Label Error</strong>';
                    echo esc_html( $wcpti_easypost_error );
                    echo '</p>';
                }
            }
        }
        echo '<p><strong>Order Weight:</strong> ' . esc_html( $order->get_meta( '_cart_weight' ) ) . ' ' . esc_html( get_option( 'woocommerce_weight_unit' ) ) . '</p>';
        echo "</div>";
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
    function wcpti_woo_order_actions(  $actions  ) {
        $actions['resend_order_created_email'] = '* Send "Order Created" Email';
        $actions['resend_order_processing_email'] = '* Send "Order Received" Email';
        // aka, "Order Processing"
        $actions['resend_order_completed_email'] = '* Send "Order Completed" Email';
        // aka, "Order Processing"
        $customer_order_approval_required = get_option( 'wcpti_customer_order_approval_required' );
        if ( $customer_order_approval_required == 'yes' ) {
            $actions['resend_order_pending_review_approval_email'] = '* Send "Payment Pending Customer Approval" Email';
            // aka, "Order Note"
        }
        $actions['wcpti_refund_shipping_label'] = '* Refund Shipping Label (EasyPost)';
        return $actions;
    }

    add_action( 'woocommerce_order_action_resend_order_processing_email', 'wcpti_woo_resend_order_processing_email' );
    add_action( 'woocommerce_order_action_resend_order_created_email', 'wcpti_woo_resend_order_created_email' );
    add_action( 'woocommerce_order_action_resend_order_completed_email', 'wcpti_woo_resend_order_completed_email' );
    add_action( 'woocommerce_order_action_resend_order_pending_review_approval_email', 'wcpti_woo_resend_order_pending_review_approval_email' );
    function wcpti_woo_resend_order_processing_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        $email = $allmails['WC_Email_Customer_Processing_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( '"Order Processing" Email Sent' );
    }

    function wcpti_woo_resend_order_created_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        $email = $allmails['WC_Email_Customer_On_Hold_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( '"Order Created" Email Resent' );
    }

    function wcpti_woo_resend_order_completed_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        $email = $allmails['WC_Email_Customer_Completed_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( '"Order Completed" Email Sent' );
    }

    function wcpti_woo_resend_order_pending_review_approval_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        $email = $allmails['WC_Email_Customer_Note'];
        $order->add_order_note( 'Your order is ready for review.  Please click the order number below.', true );
        // note for the customer
        $order->update_status( 'wc-wait-cust-app', 'Gyta Automatic Status Handling:' );
        $email->trigger( $order_id );
        $order->add_order_note( '"Order Pending Review Approval" Email Sent' );
    }

    add_action( 'woocommerce_order_action_wcpti_refund_shipping_label', 'wcpti_woo_refund_shipping_label' );
    function wcpti_woo_refund_shipping_label(  $order  ) {
        $shipment_id = $order->get_meta( '_wcpti_easypost_shipment_id' );
        if ( empty( $shipment_id ) ) {
            $order->add_order_note( 'Shipping label refund failed: No shipment ID found.' );
            return;
        }
        $client = new WCPTI_EasyPost_Client();
        $result = $client->refund_shipment( $shipment_id );
        if ( $result['success'] ) {
            $order->update_meta_data( '_wcpti_easypost_refund_status', $result['status'] );
            $order->save();
            $order->add_order_note( 'Shipping label refund requested. Status: ' . $result['status'] . ' (Shipment: ' . $shipment_id . ')' );
        } else {
            $order->add_order_note( 'Shipping label refund failed: ' . $result['error'] );
        }
    }

}
/**
 * End: Add actions to the 'order actions' admin order details screen
 **/