<?php

// phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x; renaming breaks backwards compatibility.
/**
 * Admin order screen additions: payout destination details, shipping label
 * info, and manual order actions (resend emails, refund the EasyPost label).
 *
 * @package GytaBuyback
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly.
}
/**
 * Start: Modify the admin orders view interface
 */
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
    /**
     * Placeholder for content after the admin order details block.
     *
     * @param WC_Order $order The order being viewed.
     */
    function wcpti_admin_order_data_after_order_details(  $order  ) {
        // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- hook signature.
        // Intentionally empty for now.
    }

    /**
     * Print the customer's payout destination (Zelle, Venmo, PayPal, etc.)
     * under the billing address on the admin order screen.
     *
     * @param WC_Order $order The order being viewed.
     */
    function wcpti_admin_order_data_after_billing_address(  $order  ) {
        echo "<div class='address'>";
        $payment_method = $order->get_payment_method();
        if ( 'wcpti_paypal' === $payment_method ) {
            echo '<p><strong>' . esc_html__( 'PayPal Address:', 'gyta-buyback' ) . '</strong> ' . esc_html( $order->get_meta( '_wcpti_paypal_address' ) ) . '</p>';
        }
        // Gateway id is 'wcpti_amazon_giftcard' (see WCPTI_AmazonGiftCard); the
        // old 'wcpti_amazon_gift_card' never matched, so this block never showed.
        if ( 'wcpti_amazon_giftcard' === $payment_method ) {
            echo '<p><strong>' . esc_html__( 'Amazon Gift Card Address:', 'gyta-buyback' ) . '</strong> ' . esc_html( $order->get_meta( '_wcpti_amazon-gift-card-address' ) ) . '</p>';
        }
        echo '</div>';
    }

    /**
     * Print shipping label, tracking, shipment ID and order weight under the
     * shipping address on the admin order screen.
     *
     * @param WC_Order $order The order being viewed.
     */
    function wcpti_admin_order_data_after_shipping_address(  $order  ) {
        echo "<div class='address'>";
        if ( isLocalPickup( $order ) ) {
            echo '<p>';
            echo '<strong>' . esc_html__( 'Shipping Label:', 'gyta-buyback' ) . '</strong>';
            echo esc_html__( 'No Label Needed:', 'gyta-buyback' ) . ' ' . esc_html( getShippingMethodLabel( $order ) );
            echo '</p>';
        } else {
            $tracking_data = $order->get_meta( '_wcpti_easypost_tracking' );
            if ( is_array( $tracking_data ) && !empty( $tracking_data ) ) {
                $label_url = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
                $tracking_code = ( isset( $tracking_data['tracking_code'] ) ? $tracking_data['tracking_code'] : $order->get_meta( '_wcpti_easypost_tracking_code' ) );
                $public_url = ( isset( $tracking_data['public_url'] ) ? $tracking_data['public_url'] : '' );
                $shipment_id = $order->get_meta( '_wcpti_easypost_shipment_id' );
                echo '<p>';
                echo '<strong>' . esc_html__( 'Shipping Label:', 'gyta-buyback' ) . '</strong> ';
                if ( wcpti_fs()->can_use_premium_code__premium_only() && $label_url ) {
                    echo '<a href="' . esc_url( $label_url ) . '" target="_blank">' . esc_html__( 'View / Download', 'gyta-buyback' ) . '</a>';
                }
                if ( wcpti_fs()->is_free_plan() ) {
                    // Honest state: the free build DID generate this label and the
                    // customer can already print/download it — only admin-side
                    // management is Pro. Saying otherwise reads as a broken feature.
                    echo esc_html__( 'Created — your customer already has their prepaid label (order page + email).', 'gyta-buyback' ) . ' ';
                    wcpti_show_upgrade_now_notice( array(
                        'message' => __( 'View, download and batch-print labels here with Pro.', 'gyta-buyback' ),
                    ) );
                }
                echo '</p>';
                echo '<p>';
                echo '<strong>' . esc_html__( 'Tracking Number:', 'gyta-buyback' ) . '</strong> ';
                if ( wcpti_fs()->can_use_premium_code__premium_only() && $tracking_code ) {
                    if ( $public_url ) {
                        echo '<a href="' . esc_url( $public_url ) . '" target="_blank">' . esc_html( $tracking_code ) . '</a>';
                    } else {
                        echo esc_html( $tracking_code );
                    }
                }
                if ( wcpti_fs()->is_free_plan() ) {
                    echo esc_html__( 'Active for this shipment.', 'gyta-buyback' ) . ' ';
                    wcpti_show_upgrade_now_notice( array(
                        'message' => __( 'See the tracking number and live status here with Pro.', 'gyta-buyback' ),
                    ) );
                }
                echo '</p>';
                if ( $shipment_id ) {
                    echo '<p><strong>' . esc_html__( 'Shipment ID:', 'gyta-buyback' ) . '</strong> <code>' . esc_html( $shipment_id ) . '</code></p>';
                }
            } else {
                $wcpti_easypost_error = $order->get_meta( '_wcpti_easypost_error' );
                // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- mixed-type meta value, loose intentional.
                if ( '' != $wcpti_easypost_error ) {
                    echo '<p>';
                    echo '<strong>' . esc_html__( 'Shipping Label Error', 'gyta-buyback' ) . '</strong>';
                    echo esc_html( $wcpti_easypost_error );
                    echo '</p>';
                }
            }
        }
        echo '<p><strong>' . esc_html__( 'Order Weight:', 'gyta-buyback' ) . '</strong> ' . esc_html( $order->get_meta( '_cart_weight' ) ) . ' ' . esc_html( get_option( 'woocommerce_weight_unit' ) ) . '</p>';
        echo '</div>';
    }

}
/**
 * End: Modify the admin orders view interface
 */
/**
 * Start: Add actions to the 'order actions' admin order details screen
 */
if ( is_admin() ) {
    add_filter( 'woocommerce_order_actions', 'wcpti_woo_order_actions' );
    /**
     * Register Gyta entries in the admin "Order actions" dropdown.
     *
     * @param array $actions Registered order actions.
     * @return array Filtered actions.
     */
    function wcpti_woo_order_actions(  $actions  ) {
        $actions['resend_order_created_email'] = __( '* Send "Order Created" Email', 'gyta-buyback' );
        // Sent via the WooCommerce on-hold order email.
        $actions['resend_order_processing_email'] = __( '* Send "Order Received" Email', 'gyta-buyback' );
        // Sent via the WooCommerce processing order email.
        $actions['resend_order_completed_email'] = __( '* Send "Order Completed" Email', 'gyta-buyback' );
        // Sent via the WooCommerce completed order email.
        $customer_order_approval_required = get_option( 'wcpti_customer_order_approval_required' );
        // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value, mixed-type comparison, loose intentional.
        if ( 'yes' == $customer_order_approval_required ) {
            $actions['resend_order_pending_review_approval_email'] = __( '* Send "Payment Pending Customer Approval" Email', 'gyta-buyback' );
            // Sent via the WooCommerce customer note email.
        }
        $actions['wcpti_refund_shipping_label'] = __( '* Refund Shipping Label (EasyPost)', 'gyta-buyback' );
        return $actions;
    }

    add_action( 'woocommerce_order_action_resend_order_processing_email', 'wcpti_woo_resend_order_processing_email' );
    add_action( 'woocommerce_order_action_resend_order_created_email', 'wcpti_woo_resend_order_created_email' );
    add_action( 'woocommerce_order_action_resend_order_completed_email', 'wcpti_woo_resend_order_completed_email' );
    add_action( 'woocommerce_order_action_resend_order_pending_review_approval_email', 'wcpti_woo_resend_order_pending_review_approval_email' );
    /**
     * Order action: re-send the "Order Processing" (Order Received) email.
     *
     * @param WC_Order $order The order being acted on.
     */
    function wcpti_woo_resend_order_processing_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        /**
         * Processing-order email instance from the registered mailer.
         *
         * @var WC_Email_Customer_Processing_Order $email
         */
        $email = $allmails['WC_Email_Customer_Processing_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( __( '"Order Processing" Email Sent', 'gyta-buyback' ) );
    }

    /**
     * Order action: re-send the "Order Created" (on-hold) email.
     *
     * @param WC_Order $order The order being acted on.
     */
    function wcpti_woo_resend_order_created_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        /**
         * On-hold ("order created") email instance from the registered mailer.
         *
         * @var WC_Email_Customer_On_Hold_Order $email
         */
        $email = $allmails['WC_Email_Customer_On_Hold_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( __( '"Order Created" Email Resent', 'gyta-buyback' ) );
    }

    /**
     * Order action: re-send the "Order Completed" email.
     *
     * @param WC_Order $order The order being acted on.
     */
    function wcpti_woo_resend_order_completed_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        /**
         * Completed-order email instance from the registered mailer.
         *
         * @var WC_Email_Customer_Completed_Order $email
         */
        $email = $allmails['WC_Email_Customer_Completed_Order'];
        $email->trigger( $order_id );
        $order->add_order_note( __( '"Order Completed" Email Sent', 'gyta-buyback' ) );
    }

    /**
     * Order action: send the "Payment Pending Customer Approval" email and move
     * the order into the waiting-for-customer-approval status.
     *
     * @param WC_Order $order The order being acted on.
     */
    function wcpti_woo_resend_order_pending_review_approval_email(  $order  ) {
        $order_id = $order->get_id();
        $allmails = WC()->mailer()->emails;
        /**
         * Customer-note email instance from the registered mailer.
         *
         * @var WC_Email_Customer_Note $email
         */
        $email = $allmails['WC_Email_Customer_Note'];
        $order->add_order_note( __( 'Your order is ready for review.  Please click the order number below.', 'gyta-buyback' ), 1 );
        // The flag makes this a customer-facing note.
        $order->update_status( 'wc-wait-cust-app', 'Gyta Automatic Status Handling:' );
        $email->trigger( $order_id );
        $order->add_order_note( __( '"Order Pending Review Approval" Email Sent', 'gyta-buyback' ) );
    }

    add_action( 'woocommerce_order_action_wcpti_refund_shipping_label', 'wcpti_woo_refund_shipping_label' );
    /**
     * Order action: request an EasyPost refund for the order's shipping label.
     *
     * @param WC_Order $order The order being acted on.
     */
    function wcpti_woo_refund_shipping_label(  $order  ) {
        $shipment_id = $order->get_meta( '_wcpti_easypost_shipment_id' );
        if ( empty( $shipment_id ) ) {
            $order->add_order_note( __( 'Shipping label refund failed: No shipment ID found.', 'gyta-buyback' ) );
            return;
        }
        $client = new WCPTI_EasyPost_Client();
        $result = $client->refund_shipment( $shipment_id );
        if ( $result['success'] ) {
            $order->update_meta_data( '_wcpti_easypost_refund_status', $result['status'] );
            $order->save();
            /* translators: 1: refund status, 2: EasyPost shipment ID */
            $order->add_order_note( sprintf( __( 'Shipping label refund requested. Status: %1$s (Shipment: %2$s)', 'gyta-buyback' ), $result['status'], $shipment_id ) );
        } else {
            /* translators: %s: refund error detail */
            $order->add_order_note( sprintf( __( 'Shipping label refund failed: %s', 'gyta-buyback' ), $result['error'] ) );
        }
    }

}
/**
 * End: Add actions to the 'order actions' admin order details screen
 */