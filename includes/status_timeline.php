<?php

// phpcs:ignore WordPress.Files.FileName -- legacy filename predates WPCS adoption; renaming breaks require paths in shipped zips.
/**
 * P1-D — Customer-facing trade-in status timeline.
 *
 * Renders a simple progress timeline on the order-received (thank-you) and
 * My-Account "View order" pages so customers can see where their trade-in is:
 * placed → label sent → on its way → received/inspected → (approved) → paid.
 *
 * Pure presentation, driven by signals already on the order (status, EasyPost
 * label/tracking meta, approval status). Premium; trade-in orders only.
 *
 * @package GytaBuyback
 * @since   1.6.0
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Render the timeline. Priority 5 so it appears above the label/approval UI
 * rendered by wcpti_content_thankyou() at priority 10.
 */
add_action(
    'woocommerce_thankyou',
    'wcpti_render_status_timeline',
    5,
    1
);
add_action(
    'woocommerce_view_order',
    'wcpti_render_status_timeline',
    5,
    1
);
/**
 * Render the visual trade-in status timeline for an order (Pro only).
 *
 * Maps the order status plus label/tracking meta onto the customer-facing
 * step sequence (placed, label ready, in transit, received, paid).
 *
 * @param int $order_id Order ID.
 * @return void
 */
function wcpti_render_status_timeline(  $order_id  ) {
    return;
    $order = wc_get_order( $order_id );
    if ( !$order || !wcpti_order_is_tradein( $order ) ) {
        return;
    }
    $status = $order->get_status();
    $has_label = '' !== $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
    $has_tracking = '' !== $order->get_meta( '_wcpti_easypost_tracking_code' );
    $approval_enabled = 'yes' === get_option( 'wcpti_customer_order_approval_required' );
    // Kit orders: step 2 is the KIT going out, and step 3 must key off the
    // inbound tracking STATUS — the inbound label (and its tracker) is created
    // when the kit ships, long before the device actually moves, so bare
    // code-presence would show "on its way" while the box is still empty.
    $is_kit = function_exists( 'wcpti_order_is_kit' ) && wcpti_order_is_kit( $order );
    if ( $is_kit ) {
        $has_label = '' !== $order->get_meta( '_wcpti_easypost_kit_postage_label_png_url' );
        $tracking_status = (string) $order->get_meta( '_wcpti_easypost_tracking_status' );
        $has_tracking = '' !== $tracking_status && !in_array( $tracking_status, array('pre_transit', 'unknown'), true );
    }
    $is_completed = 'completed' === $status;
    $is_approved = 'cust-approved' === $status;
    $is_declined = 'cust-disapproved' === $status;
    $under_review = 'wait-cust-app' === $status;
    $received = $under_review || $is_approved || $is_declined || $is_completed;
    // Linear progress level (higher = further along).
    $progress = 1;
    // placed.
    if ( $has_label ) {
        $progress = 2;
    }
    if ( $has_tracking ) {
        $progress = 3;
    }
    if ( $received ) {
        $progress = 4;
    }
    if ( $approval_enabled && ($is_approved || $is_completed) ) {
        $progress = 5;
    }
    if ( $is_completed ) {
        $progress = ( $approval_enabled ? 6 : 5 );
    }
    // Build the ordered step list (label + level).
    $steps = array(
        array(
            'level' => 1,
            'label' => __( 'Order placed', 'gyta-buyback' ),
        ),
        array(
            'level' => 2,
            'label' => ( $is_kit ? __( 'Shipping kit sent', 'gyta-buyback' ) : __( 'Prepaid label sent', 'gyta-buyback' ) ),
        ),
        array(
            'level' => 3,
            'label' => ( $is_kit ? __( 'Device on its way to us', 'gyta-buyback' ) : __( 'On its way to us', 'gyta-buyback' ) ),
        ),
        array(
            'level' => 4,
            'label' => __( 'Received & inspected', 'gyta-buyback' ),
        )
    );
    if ( $approval_enabled ) {
        $steps[] = array(
            'level' => 5,
            'label' => ( $is_declined ? __( 'Offer declined', 'gyta-buyback' ) : __( 'Offer approved', 'gyta-buyback' ) ),
        );
    }
    $steps[] = array(
        'level' => ( $approval_enabled ? 6 : 5 ),
        'label' => __( 'Payment sent', 'gyta-buyback' ),
    );
    echo '<div class="wcpti-timeline wcpti-box ' . esc_attr( wcpti_style_class() ) . '">';
    echo '<h3 style="margin:0 0 12px;">' . esc_html__( 'Your trade-in status', 'gyta-buyback' ) . '</h3>';
    echo '<ol style="list-style:none;margin:0;padding:0;">';
    foreach ( $steps as $step ) {
        $declined_step = $approval_enabled && 5 === $step['level'] && $is_declined;
        if ( $declined_step ) {
            $state = 'declined';
        } elseif ( $step['level'] < $progress || $is_completed ) {
            $state = 'done';
        } elseif ( $step['level'] === $progress ) {
            $state = 'current';
        } else {
            $state = 'todo';
        }
        switch ( $state ) {
            case 'done':
                $dot = 'var(--wcpti-accent, #46b450)';
                $mark = '✓';
                $text_color = '#1d2327';
                $weight = '400';
                break;
            case 'current':
                $dot = '#2271b1';
                $mark = '●';
                $text_color = '#1d2327';
                $weight = '700';
                break;
            case 'declined':
                $dot = '#d63638';
                $mark = '✕';
                $text_color = '#d63638';
                $weight = '700';
                break;
            default:
                $dot = '#c3c4c7';
                $mark = '○';
                $text_color = '#8c8f94';
                $weight = '400';
                break;
        }
        echo '<li style="display:flex;align-items:center;gap:10px;padding:6px 0;">';
        echo '<span aria-hidden="true" style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:50%;background:' . esc_attr( $dot ) . ';color:#fff;font-size:13px;line-height:1;">' . esc_html( $mark ) . '</span>';
        echo '<span style="color:' . esc_attr( $text_color ) . ';font-weight:' . esc_attr( $weight ) . ';">' . esc_html( $step['label'] ) . '</span>';
        echo '</li>';
    }
    echo '</ol>';
    echo '</div>';
}
