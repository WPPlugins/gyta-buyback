<?php

/**
 * P1-B — Post-inspection re-quote / counter-offer.
 *
 * The defining buyback interaction: a device arrives in a different condition
 * than declared, the merchant revises the payout, and the customer must consent.
 *
 * This reuses the EXISTING customer-approval state machine rather than building
 * a new one: sending a revised offer updates the order total to the new amount
 * and moves the order to "Waiting for customer approval" (wc-wait-cust-app).
 * The customer then sees the approve/decline buttons already rendered on their
 * order page (the approve button shows get_total(), now the revised amount) and
 * the existing controller in gyta-buyback.php handles their response.
 *
 * Requires the "Customer Order Approval" feature to be enabled — that's where
 * the custom statuses + controller are registered. Premium.
 *
 * Follow-up (not yet built): auto-create a return shipping label on decline
 * (needs a reverse to/from mode in WCPTI_EasyPost::createLabel).
 *
 * @package GytaBuyBack
 * @since   1.6.0
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Is re-quote usable? Premium + the approval state machine must be enabled.
 *
 * @return bool
 */
function wcpti_requote_available() {
    return wcpti_fs()->can_use_premium_code__premium_only() && 'yes' === get_option( 'wcpti_customer_order_approval_required' );
}

/**
 * Render the re-quote panel on the order edit screen (legacy + HPOS).
 *
 * @param WC_Order $order Order being edited.
 */
add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_render_requote_panel' );
function wcpti_render_requote_panel(  $order  ) {
    wcpti_render_requote_panel_locked( $order );
    return;
    if ( !wcpti_order_is_tradein( $order ) ) {
        return;
    }
    $currency = get_woocommerce_currency_symbol( $order->get_currency() );
    $current = $order->get_total();
    $original = $order->get_meta( '_wcpti_original_payout' );
    $revised = $order->get_meta( '_wcpti_revised_payout' );
    echo '<div class="wcpti-requote" style="clear:both;margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:4px;">';
    echo '<h3 style="margin-top:0;">' . esc_html__( 'Trade-In Re-Quote', 'gyta-buyback' ) . '</h3>';
    if ( '' !== $original ) {
        echo '<p style="margin:4px 0;">' . esc_html__( 'Original payout:', 'gyta-buyback' ) . ' ' . esc_html( $currency . $original ) . '</p>';
    }
    if ( '' !== $revised ) {
        echo '<p style="margin:4px 0;">' . esc_html__( 'Last revised offer:', 'gyta-buyback' ) . ' <strong>' . esc_html( $currency . $revised ) . '</strong></p>';
    }
    if ( !wcpti_requote_available() ) {
        echo '<p style="color:#646970;">' . esc_html__( 'Enable "Customer Order Approval" (Gyta Buyback → Checkout) to send a revised offer the customer can approve or decline.', 'gyta-buyback' ) . '</p>';
        echo '</div>';
        return;
    }
    ?>
	<form method="post" action="<?php 
    echo esc_url( admin_url( 'admin-post.php' ) );
    ?>">
		<input type="hidden" name="action" value="wcpti_send_revised_offer">
		<input type="hidden" name="order_id" value="<?php 
    echo esc_attr( $order->get_id() );
    ?>">
		<?php 
    wp_nonce_field( 'wcpti_send_revised_offer_' . $order->get_id(), 'wcpti_requote_nonce' );
    ?>
		<p style="margin:8px 0 4px;">
			<label for="wcpti_revised_amount"><strong><?php 
    esc_html_e( 'Revised payout amount', 'gyta-buyback' );
    ?></strong></label><br>
			<input type="number" step="0.01" min="0" name="wcpti_revised_amount" id="wcpti_revised_amount" value="<?php 
    echo esc_attr( $current );
    ?>" style="width:140px;">
		</p>
		<p style="margin:8px 0 4px;">
			<label for="wcpti_revised_reason"><?php 
    esc_html_e( 'Reason / note to customer (optional)', 'gyta-buyback' );
    ?></label><br>
			<textarea name="wcpti_revised_reason" id="wcpti_revised_reason" rows="2" style="width:100%;"></textarea>
		</p>
		<button type="submit" class="button button-primary"><?php 
    esc_html_e( 'Send revised offer to customer', 'gyta-buyback' );
    ?></button>
	</form>
	<?php 
    echo '</div>';
}

/**
 * Free plan: a grayed-out preview of the re-quote panel with an upgrade link, so
 * the feature is discoverable on the order screen rather than silently absent.
 * Only shown on trade-in orders (which is every order in Buyback mode).
 *
 * @param WC_Order $order Order being edited.
 */
function wcpti_render_requote_panel_locked(  $order  ) {
    if ( !function_exists( 'wcpti_fs' ) || !wcpti_fs()->is_free_plan() ) {
        return;
    }
    if ( !wcpti_order_is_tradein( $order ) ) {
        return;
    }
    $upgrade_url = admin_url( 'admin.php?page=wcpti-menu-pricing' );
    echo '<div class="wcpti-requote wcpti-locked" style="clear:both;margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:4px;opacity:.85;">';
    echo '<h3 style="margin-top:0;">' . esc_html__( 'Trade-In Re-Quote', 'gyta-buyback' ) . ' <span class="wcpti-pro-badge">PRO</span></h3>';
    echo '<p style="margin:4px 0;color:#646970;">' . esc_html__( 'Revise the payout after inspection and send the customer a new offer they can approve or decline — right from the order screen.', 'gyta-buyback' ) . '</p>';
    echo '<p style="margin:8px 0 0;"><a href="' . esc_url( $upgrade_url ) . '" class="button">' . esc_html__( 'Upgrade to Pro →', 'gyta-buyback' ) . '</a></p>';
    echo '</div>';
}

/**
 * Handle the revised-offer submission.
 */
add_action( 'admin_post_wcpti_send_revised_offer', 'wcpti_handle_send_revised_offer' );
function wcpti_handle_send_revised_offer() {
    $order_id = ( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
    if ( !current_user_can( 'edit_shop_orders' ) && !current_user_can( 'manage_woocommerce' ) ) {
        wp_die( esc_html__( 'You are not allowed to do this.', 'gyta-buyback' ) );
    }
    check_admin_referer( 'wcpti_send_revised_offer_' . $order_id, 'wcpti_requote_nonce' );
    $order = wc_get_order( $order_id );
    $redirect_url = ( $order ? $order->get_edit_order_url() : admin_url() );
    if ( !$order || !wcpti_requote_available() ) {
        wp_safe_redirect( $redirect_url );
        exit;
    }
    $amount = ( isset( $_POST['wcpti_revised_amount'] ) ? wc_format_decimal( wp_unslash( $_POST['wcpti_revised_amount'] ) ) : '' );
    $reason = ( isset( $_POST['wcpti_revised_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wcpti_revised_reason'] ) ) : '' );
    if ( '' === $amount || !is_numeric( $amount ) || (float) $amount < 0 ) {
        $order->add_order_note( __( 'Revised offer not sent: invalid amount.', 'gyta-buyback' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }
    $currency = get_woocommerce_currency_symbol( $order->get_currency() );
    $old_total = $order->get_total();
    // Preserve the original payout the first time we revise.
    if ( '' === $order->get_meta( '_wcpti_original_payout' ) ) {
        $order->update_meta_data( '_wcpti_original_payout', $old_total );
    }
    $order->update_meta_data( '_wcpti_revised_payout', $amount );
    $order->set_total( (float) $amount );
    // Internal audit note.
    $order->add_order_note( sprintf( 
        /* translators: 1: previous amount, 2: revised amount (both already include the currency symbol) */
        __( 'Revised offer sent to customer: %1$s → %2$s', 'gyta-buyback' ),
        $currency . $old_total,
        $currency . $amount
     ) );
    // Persist total + status (update_status saves the order, including the new
    // total and meta) so the customer's approve button shows the revised amount.
    $order->update_status( 'wc-wait-cust-app', __( 'Gyta Re-Quote: awaiting customer approval of revised offer.', 'gyta-buyback' ) );
    // Customer-facing note. Adding a customer note fires WooCommerce's
    // "Customer note" email automatically (woocommerce_new_customer_note), so we
    // do not trigger it a second time.
    $customer_msg = ( '' !== $reason ? sprintf( 
        /* translators: 1: revised amount with currency symbol, 2: merchant's reason */
        __( 'We have revised your offer to %1$s. %2$s Please review and approve or decline it on your order page.', 'gyta-buyback' ),
        $currency . $amount,
        $reason
     ) : sprintf( 
        /* translators: %s: revised amount with currency symbol */
        __( 'We have revised your offer to %s. Please review and approve or decline it on your order page.', 'gyta-buyback' ),
        $currency . $amount
     ) );
    $order->add_order_note( $customer_msg, true );
    wp_safe_redirect( $redirect_url );
    exit;
}
