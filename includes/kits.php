<?php

/**
 * Shipping kits (Pro) — send the customer an empty box first.
 *
 * Lifecycle: checkout buys an OUTBOUND kit label (namespaced meta, W2
 * pipeline) instead of the usual inbound label → merchant packs a box and
 * runs "Mark kit sent" → status `wc-kit-sent` buys the INBOUND label in the
 * LEGACY namespace (so every existing label surface just works, later) and
 * delivers it per the kit_inbound_label setting (printed in the box, or
 * emailed) → the webhook role-router tracks the kit separately and NEVER
 * auto-completes on kit delivery (W2 invariant).
 *
 * Buyback/dual modes only; the Net flow keeps its own label logic untouched.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Whether the shipping-kit flow is active.
 *
 * @return bool Kit flow active? (Pro + enabled + buyback/dual mode.)
 */
function wcpti_kits_enabled() {
    if ( !function_exists( 'wcpti_fs' ) || !wcpti_fs()->can_use_premium_code__premium_only() ) {
        return false;
    }
    if ( 'yes' !== get_option( 'wcpti_settings_kit_enabled', 'no' ) ) {
        return false;
    }
    return in_array( wcpti_store_mode(), array('buyback', 'dual'), true );
}

/**
 * How the inbound (device-return) label reaches the customer.
 *
 * @return string 'in_box' (default) or 'email'.
 */
function wcpti_kit_inbound_label_mode() {
    $m = get_option( 'wcpti_settings_kit_inbound_label', 'in_box' );
    return ( in_array( $m, array('in_box', 'email'), true ) ? $m : 'in_box' );
}

/**
 * Whether an order runs the shipping-kit flow.
 *
 * @param WC_Order $order Order.
 * @return bool This order runs the kit flow?
 */
function wcpti_order_is_kit(  $order  ) {
    return $order instanceof WC_Order && '' !== (string) $order->get_meta( '_wcpti_easypost_kit_shipment_id' );
}

/* ───────────────────────── Status: wc-kit-sent ───────────────────────── */
add_action( 'init', 'wcpti_register_kit_status' );
/**
 * Register the wc-kit-sent post status (always, so existing orders survive).
 *
 * @return void
 */
function wcpti_register_kit_status() {
    // Registered UNCONDITIONALLY. Gating registration on the feature toggle
    // meant that switching kits off made every live wc-kit-sent order vanish
    // from the admin order list and silently reset to "Pending payment" on the
    // next save. Registration is free; only the kit WORKFLOW (order action,
    // label purchase, reminders) stays behind wcpti_kits_enabled().
    register_post_status( 'wc-kit-sent', array(
        'label'                     => __( 'Kit sent', 'gyta-buyback' ),
        'public'                    => true,
        'exclude_from_search'       => false,
        'show_in_admin_all_list'    => true,
        'show_in_admin_status_list' => true,
        'label_count'               => _n_noop( 'Kit sent (%s)', 'Kit sent (%s)', 'gyta-buyback' ),
    ) );
}

add_filter( 'wc_order_statuses', 'wcpti_add_kit_status' );
/**
 * Add "Kit sent" to the order-status list, right after On hold.
 *
 * @param array $statuses Registered order statuses.
 * @return array Statuses including wc-kit-sent.
 */
function wcpti_add_kit_status(  $statuses  ) {
    // Also unconditional — otherwise an existing kit-sent order renders as a raw
    // slug (or disappears from the status filter) the moment kits are disabled.
    // Insert right after on-hold (the kit ships while the order waits there).
    $out = array();
    foreach ( $statuses as $key => $label ) {
        $out[$key] = $label;
        if ( 'wc-on-hold' === $key ) {
            $out['wc-kit-sent'] = __( 'Kit sent', 'gyta-buyback' );
        }
    }
    if ( !isset( $out['wc-kit-sent'] ) ) {
        $out['wc-kit-sent'] = __( 'Kit sent', 'gyta-buyback' );
    }
    return $out;
}

/* ─────────────────────────── Order action ─────────────────────────── */
add_action( 'woocommerce_order_actions', 'wcpti_kit_register_action' );
/**
 * Offer the "Mark kit sent" order action while the kit is still unshipped.
 *
 * @param array $actions Registered order actions.
 * @return array Actions, with the kit action added when eligible.
 */
function wcpti_kit_register_action(  $actions  ) {
    global $theorder;
    if ( $theorder instanceof WC_Order && wcpti_fs()->can_use_premium_code__premium_only() && wcpti_order_is_kit( $theorder ) && !$theorder->has_status( 'kit-sent' ) && '' === (string) $theorder->get_meta( '_wcpti_easypost_shipment_id' ) ) {
        $actions['wcpti_mark_kit_sent'] = __( '* Mark kit sent (buys the return label)', 'gyta-buyback' );
    }
    return $actions;
}

add_action( 'woocommerce_order_action_wcpti_mark_kit_sent', 'wcpti_handle_mark_kit_sent' );
/**
 * Handle the "Mark kit sent" order action: move the order to kit-sent.
 *
 * @param WC_Order $order The order being acted on.
 * @return void
 */
function wcpti_handle_mark_kit_sent(  $order  ) {
    if ( !wcpti_fs()->can_use_premium_code__premium_only() || !wcpti_order_is_kit( $order ) ) {
        return;
    }
    $order->update_status( 'kit-sent', __( 'Shipping kit handed to the carrier.', 'gyta-buyback' ) );
}

/* ────────────── Kit sent → buy the inbound label (legacy ns) ────────────── */
add_action( 'woocommerce_order_status_kit-sent', 'wcpti_kit_on_sent', 10 );
/**
 * On kit-sent: buy the inbound return label so it travels in the box.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function wcpti_kit_on_sent(  $order_id  ) {
    return;
    $order = wc_get_order( $order_id );
    if ( !$order || !wcpti_order_is_kit( $order ) ) {
        return;
    }
    if ( '' !== (string) $order->get_meta( '_wcpti_easypost_shipment_id' ) ) {
        return;
        // inbound label already bought — idempotent.
    }
    // The INBOUND label lands in the LEGACY namespace on purpose: every
    // existing surface (thank-you buttons, tracking, webhooks, auto-complete)
    // works untouched — it just happens later than in the plain flow.
    WCPTI_EasyPost::createLabel( array(
        'orderObj' => $order,
        'order_id' => $order_id,
    ) );
    $order = wc_get_order( $order_id );
    $label_url = (string) $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
    if ( '' === $label_url ) {
        $error = (string) $order->get_meta( '_wcpti_easypost_error' );
        $order->add_order_note( sprintf( 
            /* translators: %s: error message */
            __( 'Kit sent, but the inbound return label could not be created: %s', 'gyta-buyback' ),
            ( '' !== $error ? $error : __( 'unknown error', 'gyta-buyback' ) )
         ) );
        return;
    }
    if ( 'in_box' === wcpti_kit_inbound_label_mode() ) {
        $order->update_meta_data( '_wcpti_kit_label_include_in_box', 'yes' );
        $order->save();
        $order->add_order_note( sprintf( 
            /* translators: %s: label URL */
            __( 'Return label created — PRINT IT AND PUT IT IN THE KIT BOX: %s', 'gyta-buyback' ),
            $label_url
         ) );
    } else {
        // Customer note — auto-emailed with the label link.
        $order->add_order_note( sprintf( 
            /* translators: %s: label URL */
            __( 'Your shipping kit is on the way! When your device is packed, use this prepaid return label: %s', 'gyta-buyback' ),
            $label_url
         ), 1 );
    }
    // Kit tracking link for the customer (auto-emailed note).
    $kit_tracking = $order->get_meta( '_wcpti_easypost_kit_tracking' );
    if ( is_array( $kit_tracking ) && !empty( $kit_tracking['public_url'] ) ) {
        $order->add_order_note( sprintf( 
            /* translators: %s: tracking URL */
            __( 'Track your shipping kit here: %s', 'gyta-buyback' ),
            $kit_tracking['public_url']
         ), 1 );
    }
    /**
     * Fires after the kit ships and the inbound label exists (SMS/comms seam).
     *
     * @param WC_Order $order Order.
     */
    do_action( 'wcpti_kit_sent', $order );
}

/* ───────────────────── Thank-you / account kit block ───────────────────── */
// Prio 9: above the timeline (5)…label UI (10) sandwich? No — timeline is 5,
// label UI 10. The kit box renders at 9 so it sits directly above the label
// area, which for a fresh kit order is empty (the inbound label comes later).
add_action( 'woocommerce_thankyou', 'wcpti_kit_thankyou', 9 );
add_action( 'woocommerce_view_order', 'wcpti_kit_thankyou', 9 );
/**
 * Explain the kit flow on the thank-you / view-order screens.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function wcpti_kit_thankyou(  $order_id  ) {
    $order = wc_get_order( $order_id );
    if ( !$order || !wcpti_order_is_kit( $order ) || !wcpti_fs()->can_use_premium_code__premium_only() ) {
        return;
    }
    $sent = $order->has_status( array('kit-sent') ) || '' !== (string) $order->get_meta( '_wcpti_easypost_shipment_id' );
    echo '<div class="wcpti-kit-info wcpti-box ' . esc_attr( ( function_exists( 'wcpti_style_class' ) ? wcpti_style_class() : '' ) ) . '">';
    echo '<h3 style="margin:0 0 8px;">📦 ' . esc_html__( 'Your shipping kit', 'gyta-buyback' ) . '</h3>';
    if ( $sent ) {
        echo '<p style="margin:0 0 8px;">' . esc_html__( 'Your prepaid shipping kit is on the way. Pack your device when it arrives.', 'gyta-buyback' ) . '</p>';
    } else {
        echo '<p style="margin:0 0 8px;">' . esc_html__( 'We\'ll send you a prepaid shipping kit — a box with everything you need. No printer, no packaging, no cost.', 'gyta-buyback' ) . '</p>';
    }
    if ( 'in_box' === wcpti_kit_inbound_label_mode() ) {
        echo '<p style="margin:0;color:#646970;font-size:13px;">' . esc_html__( 'The prepaid return label is inside the box — attach it and drop the package off.', 'gyta-buyback' ) . '</p>';
    } else {
        echo '<p style="margin:0;color:#646970;font-size:13px;">' . esc_html__( 'We\'ll email your prepaid return label when the kit ships.', 'gyta-buyback' ) . '</p>';
    }
    $kit_tracking = $order->get_meta( '_wcpti_easypost_kit_tracking' );
    if ( is_array( $kit_tracking ) && !empty( $kit_tracking['public_url'] ) ) {
        echo '<p style="margin:8px 0 0;"><button type="button" class="wcpti-btn-outline" onclick="window.open(\'' . esc_js( esc_url( $kit_tracking['public_url'] ) ) . '\')">' . esc_html__( 'Track your kit', 'gyta-buyback' ) . '</button></p>';
    }
    echo '</div>';
}
