<?php

/**
 * "My Trade-ins" account tab (Pro).
 *
 * A dedicated My-Account endpoint listing the customer's trade-ins with
 * status chips, label/QR buttons, and inline approve/decline for revised
 * offers — so returning customers never hunt through generic order history.
 *
 * Rewrite plumbing: the endpoint registers on init, and a stored
 * `wcpti_rewrite_version` is compared against WCPTI_VERSION to flush rewrite
 * rules exactly once per upgrade (activation-only flushing misses updates,
 * which ship new endpoints like this one).
 *
 * Free plan: the tab appears only for shop managers, as a locked preview —
 * customers never see upsells.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
const WCPTI_ACCOUNT_ENDPOINT = 'trade-ins';
add_action( 'init', 'wcpti_account_register_endpoint' );
/**
 * Register the My-Account "trade-ins" rewrite endpoint, flushing rewrite
 * rules once per plugin version so upgrades that ship new endpoints work.
 *
 * @return void
 */
function wcpti_account_register_endpoint() {
    add_rewrite_endpoint( WCPTI_ACCOUNT_ENDPOINT, EP_ROOT | EP_PAGES );
    // Upgrade-safe flush: once per plugin version (covers activation too).
    if ( get_option( 'wcpti_rewrite_version' ) !== WCPTI_VERSION ) {
        flush_rewrite_rules( false );
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- one-time, version-gated flush on endpoint registration.
        update_option( 'wcpti_rewrite_version', WCPTI_VERSION, false );
    }
}

add_filter( 'query_vars', 'wcpti_account_query_var' );
/**
 * Expose the trade-ins endpoint as a public query var.
 *
 * @param array $vars Registered query vars.
 * @return array Query vars including the trade-ins endpoint.
 */
function wcpti_account_query_var(  $vars  ) {
    $vars[] = WCPTI_ACCOUNT_ENDPOINT;
    return $vars;
}

// Menu item right after Orders.
add_filter( 'woocommerce_account_menu_items', 'wcpti_account_menu_item' );
/**
 * Insert the "My Trade-ins" item into the My-Account menu, right after
 * Orders. On the free plan only shop managers see it (locked preview).
 *
 * @param array $items My-Account menu items (endpoint => label).
 * @return array Menu items with the trade-ins entry added.
 */
function wcpti_account_menu_item(  $items  ) {
    if ( !wcpti_fs()->can_use_premium_code__premium_only() && !current_user_can( 'manage_woocommerce' ) ) {
        return $items;
        // free plan: customers never see the (locked) tab.
    }
    $out = array();
    foreach ( $items as $key => $label ) {
        $out[$key] = $label;
        if ( 'orders' === $key ) {
            $out[WCPTI_ACCOUNT_ENDPOINT] = __( 'My Trade-ins', 'gyta-buyback' );
        }
    }
    if ( !isset( $out[WCPTI_ACCOUNT_ENDPOINT] ) ) {
        $out[WCPTI_ACCOUNT_ENDPOINT] = __( 'My Trade-ins', 'gyta-buyback' );
    }
    return $out;
}

/* ─────────────────────────── Shared render helpers ─────────────────────────── */
/**
 * Colored status chip for a trade-in order.
 *
 * @param WC_Order $order Order.
 * @return string HTML (escaped).
 */
function wcpti_status_chip(  $order  ) {
    $status = $order->get_status();
    $map = array(
        'on-hold'          => array(__( 'Awaiting device', 'gyta-buyback' ), '#996800'),
        'kit-sent'         => array(__( 'Kit on the way', 'gyta-buyback' ), '#996800'),
        'wait-cust-app'    => array(__( 'Action needed: review offer', 'gyta-buyback' ), '#b32d2e'),
        'cust-approved'    => array(__( 'Offer approved', 'gyta-buyback' ), '#00753d'),
        'cust-disapproved' => array(__( 'Offer declined', 'gyta-buyback' ), '#646970'),
        'processing'       => array(__( 'Processing', 'gyta-buyback' ), '#996800'),
        'completed'        => array(__( 'Paid', 'gyta-buyback' ), '#00753d'),
        'cancelled'        => array(__( 'Cancelled', 'gyta-buyback' ), '#646970'),
    );
    $label = ( isset( $map[$status] ) ? $map[$status][0] : wc_get_order_status_name( $status ) );
    $color = ( isset( $map[$status] ) ? $map[$status][1] : '#646970' );
    return '<span class="wcpti-status-chip" style="display:inline-block;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;color:#fff;background:' . esc_attr( $color ) . ';">' . esc_html( $label ) . '</span>';
}

/**
 * Label / tracking / QR buttons for an order (inbound label surfaces).
 *
 * @param WC_Order $order Order.
 */
function wcpti_render_label_buttons(  $order  ) {
    $label_url = (string) $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
    if ( '' !== $label_url ) {
        echo '<button type="button" class="wcpti-btn" onclick="window.open(\'' . esc_js( esc_url( $label_url ) ) . '\')">' . esc_html__( 'Print label', 'gyta-buyback' ) . '</button> ';
    }
    // Single-value read. get_meta( $key, false ) returns WC_Meta_Data OBJECTS
    // keyed by internal meta index (NOT 0), so [0] is undefined and the guard
    // below could never pass — that silently hid the Track button.
    $tracking = $order->get_meta( '_wcpti_easypost_tracking' );
    if ( is_array( $tracking ) && !empty( $tracking['public_url'] ) ) {
        echo '<button type="button" class="wcpti-btn-outline" onclick="window.open(\'' . esc_js( esc_url( $tracking['public_url'] ) ) . '\')">' . esc_html__( 'Track', 'gyta-buyback' ) . '</button> ';
    }
    $qr = ( function_exists( 'wcpti_qr_url' ) ? wcpti_qr_url( $order ) : '' );
    if ( '' !== $qr ) {
        echo '<button type="button" class="wcpti-btn-outline" onclick="window.open(\'' . esc_js( esc_url( $qr ) ) . '\')">' . esc_html__( 'QR code', 'gyta-buyback' ) . '</button>';
    }
}

/**
 * Inline approve/decline forms for a revised offer awaiting the customer.
 *
 * Mirrors the thank-you approval forms (same command/nonce contract handled
 * by wcpti_customer_approval_controller), including the 30-day nonce-life
 * dance and the order-object order key.
 *
 * @param WC_Order $order Order.
 */
function wcpti_render_approval_forms(  $order  ) {
    if ( !$order->has_status( 'wait-cust-app' ) || 'yes' !== get_option( 'wcpti_customer_order_approval_required' ) ) {
        return;
    }
    $order_id = $order->get_id();
    $order_key = $order->get_order_key();
    // never $_REQUEST['key'] — the Ben Toyne lesson.
    add_filter( 'nonce_life', 'wcpti_extend_approval_nonce_life' );
    ?>
	<form method="post" action="<?php 
    echo esc_url( $order->get_checkout_order_received_url() );
    ?>" style="display:inline;">
		<?php 
    wp_nonce_field( 'wcpti_customer_approval_' . $order_id, 'wcpti_approval_nonce' );
    ?>
		<input type="hidden" name="command" value="customer order approval">
		<input type="hidden" name="approval" value="true">
		<input type="hidden" name="key" value="<?php 
    echo esc_attr( $order_key );
    ?>">
		<input type="submit" class="wcpti-btn" value="<?php 
    echo esc_attr( sprintf( 
        /* translators: %s: order total with currency symbol */
        __( 'Approve %s', 'gyta-buyback' ),
        get_woocommerce_currency_symbol( $order->get_currency() ) . $order->get_total()
     ) );
    ?>">
	</form>
	<form method="post" action="<?php 
    echo esc_url( $order->get_checkout_order_received_url() );
    ?>" style="display:inline;">
		<?php 
    wp_nonce_field( 'wcpti_customer_approval_' . $order_id, 'wcpti_approval_nonce' );
    ?>
		<input type="hidden" name="command" value="customer order approval">
		<input type="hidden" name="approval" value="false">
		<input type="hidden" name="key" value="<?php 
    echo esc_attr( $order_key );
    ?>">
		<input type="submit" class="wcpti-btn-outline-danger" value="<?php 
    esc_attr_e( 'Decline', 'gyta-buyback' );
    ?>">
	</form>
	<?php 
    remove_filter( 'nonce_life', 'wcpti_extend_approval_nonce_life' );
}

/* ────────────────────────────── The endpoint ────────────────────────────── */
add_action( 'woocommerce_account_' . WCPTI_ACCOUNT_ENDPOINT . '_endpoint', 'wcpti_account_render_tradeins' );
/**
 * Render the endpoint content: the customer's paginated trade-in list with
 * status chips, label buttons, and inline approve/decline forms. Free plan
 * renders a locked upsell preview (only shop managers can reach it).
 *
 * @param string $page Endpoint value from the URL — the page number.
 * @return void
 */
function wcpti_account_render_tradeins(  $page  ) {
    // Shop-manager locked preview (customers never reach here — no menu item).
    echo '<div class="wcpti-box"><h3 style="margin:0 0 8px;">' . esc_html__( 'My Trade-ins is a Pro feature', 'gyta-buyback' ) . '</h3>';
    echo '<p>' . esc_html__( 'Give customers a dedicated trade-in dashboard: live status, labels, tracking, and one-click offer approval.', 'gyta-buyback' ) . '</p>';
    echo '<a class="button" href="' . esc_url( wcpti_upgrade_url() ) . '">' . esc_html( wcpti_upgrade_cta_text() ) . '</a></div>';
    return;
    $customer_id = get_current_user_id();
    if ( !$customer_id ) {
        return;
    }
    $page = max( 1, (int) $page );
    $per_page = 10;
    $args = array(
        'limit'       => $per_page,
        'paged'       => $page,
        'type'        => 'shop_order',
        'customer_id' => $customer_id,
        'orderby'     => 'ID',
        'order'       => 'DESC',
        'status'      => array_diff( array_keys( wc_get_order_statuses() ), array('wc-checkout-draft') ),
    );
    // Buyback mode: every order is a trade-in (older orders predate the flag).
    // Dual/net: scope to flagged orders.
    if ( 'buyback' !== wcpti_store_mode() ) {
        $args['meta_query'] = array(
            'relation' => 'OR',
            array(
                'key'   => '_wcpti_is_tradein',
                'value' => 'yes',
            ),
            array(
                'key'   => '_wcpti_has_net_tradein',
                'value' => 'yes',
            ),
        );
    }
    $orders = wc_get_orders( $args );
    if ( empty( $orders ) && 1 === $page ) {
        echo '<p>' . esc_html__( 'No trade-ins yet. When you send us a device, you\'ll see its progress here.', 'gyta-buyback' ) . '</p>';
        return;
    }
    echo '<div class="wcpti-tradeins-list">';
    foreach ( $orders as $order ) {
        $devices = array();
        foreach ( $order->get_items() as $item ) {
            $devices[] = $item->get_name();
        }
        if ( function_exists( 'wcpti_net_order_items' ) && 'yes' === $order->get_meta( '_wcpti_has_net_tradein' ) ) {
            foreach ( wcpti_net_order_items( $order ) as $entry ) {
                if ( !empty( $entry['label'] ) ) {
                    $devices[] = $entry['label'];
                }
            }
        }
        echo '<div class="wcpti-tradein-card wcpti-box ' . esc_attr( ( function_exists( 'wcpti_style_class' ) ? wcpti_style_class() : '' ) ) . '" style="margin-bottom:14px;">';
        echo '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">';
        echo '<div><a href="' . esc_url( $order->get_view_order_url() ) . '"><strong>#' . esc_html( $order->get_order_number() ) . '</strong></a>';
        echo ' <span style="color:#646970;font-size:13px;">' . esc_html( ( $order->get_date_created() ? $order->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '' ) ) . '</span></div>';
        echo wp_kses_post( wcpti_status_chip( $order ) );
        echo '</div>';
        if ( !empty( $devices ) ) {
            echo '<p style="margin:6px 0;color:#646970;font-size:13px;">' . esc_html( implode( ', ', array_slice( $devices, 0, 4 ) ) ) . '</p>';
        }
        echo '<p style="margin:6px 0;"><strong>' . wp_kses_post( wc_price( $order->get_total(), array(
            'currency' => $order->get_currency(),
        ) ) ) . '</strong></p>';
        if ( function_exists( 'wcpti_quote_expiry_customer_line' ) ) {
            echo wp_kses_post( wcpti_quote_expiry_customer_line( $order ) );
        }
        echo '<div class="wcpti-tradein-card-actions" style="margin-top:6px;">';
        wcpti_render_label_buttons( $order );
        wcpti_render_approval_forms( $order );
        echo '</div>';
        echo '</div>';
    }
    echo '</div>';
    // Pager: the endpoint value is the page number.
    $base = wc_get_account_endpoint_url( WCPTI_ACCOUNT_ENDPOINT );
    echo '<div class="wcpti-tradeins-pager" style="display:flex;gap:8px;">';
    if ( $page > 1 ) {
        echo '<a class="button" href="' . esc_url( trailingslashit( $base ) . ($page - 1) ) . '">&larr; ' . esc_html__( 'Newer', 'gyta-buyback' ) . '</a>';
    }
    if ( count( $orders ) === $per_page ) {
        echo '<a class="button" href="' . esc_url( trailingslashit( $base ) . ($page + 1) ) . '">' . esc_html__( 'Older', 'gyta-buyback' ) . ' &rarr;</a>';
    }
    echo '</div>';
}

// Endpoint title.
add_filter( 'woocommerce_endpoint_' . WCPTI_ACCOUNT_ENDPOINT . '_title', 'wcpti_account_endpoint_title' );
/**
 * Page title for the trade-ins My-Account endpoint.
 *
 * @return string Translated endpoint title.
 */
function wcpti_account_endpoint_title() {
    return __( 'My Trade-ins', 'gyta-buyback' );
}
