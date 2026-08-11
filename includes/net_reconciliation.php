<?php

// phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
/**
 * Net settlement — post-inspection reconciliation (Pro).
 *
 * When the traded-in device(s) arrive, the merchant records the ACTUAL value.
 * The difference against the credit given at checkout settles payment-link
 * first (works with every gateway):
 *
 *   graded LOWER  → (1) claw back the unused excess-credit coupon, then
 *                   (2) a pending "difference" order for the remainder,
 *                   (3) best-effort saved-token auto-charge (never promised),
 *                   (4) Customer Invoice email with the pay link;
 *   graded HIGHER → store-credit coupon for the difference (default) or a
 *                   manual note, per wcpti_settings_net_reconcile_higher;
 *   matches       → a confirmation note.
 *
 * v1 reconciles the ORDER total (the whole trade-in bundle, not per device —
 * the panel copy says so). Idempotent via _wcpti_net_reconciled. The panel
 * follows the order-screen hard rule: NO nested <form>, no input named
 * 'action' — the submit builds a detached form on document.body (requote
 * pattern).
 *
 * @package GytaBuyback
 * @since   1.6.1
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Total trade-in credit the customer received on a net order:
 * the virtual-coupon discount actually applied + any excess-credit coupon.
 *
 * Reads the COUPON LINE (not the item array), so 1.6.0 single-item orders and
 * 1.6.1 multi-item orders both reconcile correctly.
 *
 * @param WC_Order $order Order.
 * @return float
 */
function wcpti_net_credit_given(  $order  ) {
    $credit = 0.0;
    foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
        if ( $coupon_item instanceof WC_Order_Item_Coupon && wcpti_net_coupon_code() === $coupon_item->get_code() ) {
            $credit += (float) $coupon_item->get_discount() + (float) $coupon_item->get_discount_tax();
        }
    }
    $credit += (float) $order->get_meta( '_wcpti_net_excess_credit_amount' );
    return round( $credit, wc_get_price_decimals() );
}

/**
 * Read the merchant's higher-grade settlement preference.
 *
 * @return string 'coupon' (default) or 'manual' — how to settle a higher grade.
 */
function wcpti_net_reconcile_higher_mode() {
    $m = get_option( 'wcpti_settings_net_reconcile_higher', 'coupon' );
    return ( in_array( $m, array('coupon', 'manual'), true ) ? $m : 'coupon' );
}

/* ─────────────────────────── Admin panel (prio 15) ─────────────────────────── */
add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_net_reconcile_panel', 15 );
/**
 * Render the reconciliation panel on the admin order screen.
 *
 * Shows a locked preview on the free plan, a display-only summary once
 * reconciled, or the actual-value form (detached-form submit, no nested form).
 *
 * @param WC_Order $order Order being edited.
 * @return void
 */
function wcpti_net_reconcile_panel(  $order  ) {
    if ( !$order instanceof WC_Order || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) ) {
        return;
    }
    // Free plan: locked preview so the feature is discoverable.
    echo '<div class="wcpti-net-reconcile" style="margin-top:12px;padding:10px 12px;border:1px dashed #c3c4c7;border-radius:6px;background:#f6f7f7;">';
    echo '<strong>' . esc_html__( 'Trade-in reconciliation', 'gyta-buyback' ) . '</strong> <span class="wcpti-pro-badge">PRO</span><br>';
    echo '<span style="color:#646970;">' . esc_html__( 'Record the inspected value and settle the difference automatically — pay-link invoice or store credit.', 'gyta-buyback' ) . '</span> ';
    echo '<a href="' . esc_url( wcpti_upgrade_url() ) . '">' . esc_html( wcpti_upgrade_cta_text() ) . '</a>';
    echo '</div>';
    return;
    $credited = wcpti_net_credit_given( $order );
    $decimals = wc_get_price_decimals();
    // Already reconciled → display-only summary.
    if ( $order->get_meta( '_wcpti_net_reconciled' ) ) {
        $actual = (float) $order->get_meta( '_wcpti_net_actual_value' );
        $delta = (float) $order->get_meta( '_wcpti_net_reconcile_delta' );
        echo '<div class="wcpti-net-reconcile" style="margin-top:12px;padding:10px 12px;border:1px solid #c3c4c7;border-radius:6px;background:#f6f7f7;">';
        echo '<strong>' . esc_html__( 'Trade-in reconciled', 'gyta-buyback' ) . '</strong> ✓<br>';
        echo esc_html__( 'Credited', 'gyta-buyback' ) . ': ' . wp_kses_post( wc_price( $credited, array(
            'currency' => $order->get_currency(),
        ) ) );
        echo ' · ' . esc_html__( 'Actual', 'gyta-buyback' ) . ': ' . wp_kses_post( wc_price( $actual, array(
            'currency' => $order->get_currency(),
        ) ) );
        $adjustment_id = (int) $order->get_meta( '_wcpti_adjustment_order' );
        if ( $adjustment_id ) {
            $adjustment = wc_get_order( $adjustment_id );
            if ( $adjustment ) {
                echo '<br>' . esc_html__( 'Difference order', 'gyta-buyback' ) . ': <a href="' . esc_url( $adjustment->get_edit_order_url() ) . '">#' . esc_html( $adjustment->get_order_number() ) . '</a> — ' . esc_html( wc_get_order_status_name( $adjustment->get_status() ) );
            }
        }
        $credit_code = (string) $order->get_meta( '_wcpti_reconcile_credit_code' );
        if ( '' !== $credit_code ) {
            echo '<br>' . esc_html__( 'Extra credit issued', 'gyta-buyback' ) . ': <code>' . esc_html( $credit_code ) . '</code> (' . wp_kses_post( wc_price( abs( $delta ), array(
                'currency' => $order->get_currency(),
            ) ) ) . ')';
        }
        echo '</div>';
        return;
    }
    if ( $credited <= 0 ) {
        return;
        // nothing was credited — nothing to reconcile.
    }
    $nonce = wp_create_nonce( 'wcpti_net_reconcile_' . $order->get_id() );
    ?>
	<div class="wcpti-net-reconcile" style="margin-top:12px;padding:10px 12px;border:1px solid #c3c4c7;border-radius:6px;">
		<strong><?php 
    esc_html_e( 'Trade-in reconciliation', 'gyta-buyback' );
    ?></strong><br>
		<span style="color:#646970;">
			<?php 
    echo esc_html( sprintf( 
        /* translators: %s: amount credited at checkout */
        __( 'Credit given at checkout: %s. After inspecting the device(s), enter what the trade-in bundle is actually worth — the difference settles automatically.', 'gyta-buyback' ),
        wp_strip_all_tags( wc_price( $credited, array(
            'currency' => $order->get_currency(),
        ) ) )
     ) );
    ?>
		</span>
		<p style="margin:8px 0 6px;">
			<label style="display:block;font-size:12px;margin-bottom:2px;"><?php 
    esc_html_e( 'Actual value (whole trade-in bundle)', 'gyta-buyback' );
    ?></label>
			<input type="number" id="wcpti_net_actual_value" step="<?php 
    echo esc_attr( (string) (1 / pow( 10, $decimals )) );
    ?>" min="0" value="<?php 
    echo esc_attr( number_format(
        $credited,
        $decimals,
        '.',
        ''
    ) );
    ?>" style="width:120px;">
		</p>
		<p style="margin:0 0 8px;">
			<label style="display:block;font-size:12px;margin-bottom:2px;"><?php 
    esc_html_e( 'Reason (shared with the customer)', 'gyta-buyback' );
    ?></label>
			<textarea id="wcpti_net_reconcile_reason" rows="2" style="width:100%;max-width:400px;"></textarea>
		</p>
		<button type="button" class="button button-primary" id="wcpti_net_reconcile_btn"
			data-url="<?php 
    echo esc_url( admin_url( 'admin-post.php' ) );
    ?>"
			data-order="<?php 
    echo esc_attr( (string) $order->get_id() );
    ?>"
			data-nonce="<?php 
    echo esc_attr( $nonce );
    ?>">
			<?php 
    esc_html_e( 'Reconcile', 'gyta-buyback' );
    ?>
		</button>
		<script>
		/*
		 * Order-screen hard rule: never nest a form element (or an input named
		 * "action") inside #post — it hijacks every order save. Build a
		 * detached form on document.body instead (requote pattern).
		 */
		( function () {
			var btn = document.getElementById( 'wcpti_net_reconcile_btn' );
			if ( ! btn ) { return; }
			btn.addEventListener( 'click', function () {
				var form    = document.createElement( 'form' );
				form.method = 'post';
				form.action = btn.getAttribute( 'data-url' );
				form.style.display = 'none';
				var add = function ( name, value ) {
					var input   = document.createElement( 'input' );
					input.type  = 'hidden';
					input.name  = name;
					input.value = value;
					form.appendChild( input );
				};
				add( 'action', 'wcpti_net_reconcile' );
				add( 'order_id', btn.getAttribute( 'data-order' ) );
				add( 'wcpti_reconcile_nonce', btn.getAttribute( 'data-nonce' ) );
				add( 'wcpti_actual_value', document.getElementById( 'wcpti_net_actual_value' ).value );
				add( 'wcpti_reconcile_reason', document.getElementById( 'wcpti_net_reconcile_reason' ).value );
				document.body.appendChild( form );
				form.submit();
			} );
		} )();
		</script>
	</div>
	<?php 
}

/* ─────────────────────────────── Handler ─────────────────────────────── */
add_action( 'admin_post_wcpti_net_reconcile', 'wcpti_handle_net_reconcile' );
/**
 * Admin-post handler: record the inspected value and settle the difference.
 *
 * Nonce- and capability-checked; idempotent via _wcpti_net_reconciled.
 *
 * @return void
 */
function wcpti_handle_net_reconcile() {
    $order_id = ( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
    if ( !current_user_can( 'edit_shop_orders' ) && !current_user_can( 'manage_woocommerce' ) ) {
        // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
        wp_die( esc_html__( 'You are not allowed to do this.', 'gyta-buyback' ) );
    }
    check_admin_referer( 'wcpti_net_reconcile_' . $order_id, 'wcpti_reconcile_nonce' );
    $order = wc_get_order( $order_id );
    $redirect_url = ( $order ? $order->get_edit_order_url() : admin_url() );
    if ( !$order || !wcpti_fs()->can_use_premium_code__premium_only() || 'yes' !== $order->get_meta( '_wcpti_has_net_tradein' ) || $order->get_meta( '_wcpti_net_reconciled' ) ) {
        wp_safe_redirect( $redirect_url );
        exit;
    }
    $actual = ( isset( $_POST['wcpti_actual_value'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['wcpti_actual_value'] ) ) ) : '' );
    $reason = ( isset( $_POST['wcpti_reconcile_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wcpti_reconcile_reason'] ) ) : '' );
    if ( '' === $actual || !is_numeric( $actual ) || (float) $actual < 0 ) {
        $order->add_order_note( __( 'Reconciliation not saved: invalid actual value.', 'gyta-buyback' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }
    $actual = (float) $actual;
    $credited = wcpti_net_credit_given( $order );
    $delta = round( $credited - $actual, wc_get_price_decimals() );
    // >0 = customer owes.
    $order->update_meta_data( '_wcpti_net_actual_value', (string) $actual );
    $order->update_meta_data( '_wcpti_net_reconcile_delta', (string) $delta );
    $order->update_meta_data( '_wcpti_net_reconciled', (string) time() );
    $order->save();
    if ( '' !== $reason ) {
        $order->add_order_note( sprintf( 
            /* translators: %s: merchant-entered reason */
            __( 'Reconciliation reason: %s', 'gyta-buyback' ),
            $reason
         ) );
    }
    if ( abs( $delta ) < 0.005 ) {
        $order->add_order_note( __( 'Trade-in reconciled: the inspected value matches the credit given. Nothing to settle.', 'gyta-buyback' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }
    if ( $delta > 0 ) {
        wcpti_net_reconcile_lower( $order, $delta, $reason );
    } else {
        wcpti_net_reconcile_higher( $order, -$delta );
    }
    wp_safe_redirect( $redirect_url );
    exit;
}

/**
 * Customer received MORE credit than the device is worth.
 *
 * @param WC_Order $order  Parent net order.
 * @param float    $delta  Amount the customer owes (positive).
 * @param string   $reason Merchant reason (goes on the invoice line).
 */
function wcpti_net_reconcile_lower(  $order, $delta, $reason  ) {
    $remaining = $delta;
    $currency = array(
        'currency' => $order->get_currency(),
    );
    // 1) Claw back the UNUSED excess-credit coupon first — cheapest settlement.
    $excess_code = (string) $order->get_meta( '_wcpti_net_excess_credit_code' );
    if ( '' !== $excess_code && $remaining > 0 ) {
        $coupon_id = wc_get_coupon_id_by_code( $excess_code );
        if ( $coupon_id ) {
            $coupon = new WC_Coupon($coupon_id);
            if ( 0 === (int) $coupon->get_usage_count() ) {
                $clawback = min( (float) $coupon->get_amount(), $remaining );
                if ( $clawback > 0 ) {
                    $new_amount = round( (float) $coupon->get_amount() - $clawback, wc_get_price_decimals() );
                    if ( $new_amount <= 0 ) {
                        $coupon->delete( true );
                        $order->add_order_note( sprintf( 
                            /* translators: 1: coupon code, 2: amount */
                            __( 'Reconciliation: unused excess-credit coupon %1$s (%2$s) cancelled.', 'gyta-buyback' ),
                            $excess_code,
                            wp_strip_all_tags( wc_price( $clawback, $currency ) )
                         ) );
                    } else {
                        $coupon->set_amount( $new_amount );
                        $coupon->save();
                        $order->add_order_note( sprintf(
                            /* translators: 1: coupon code, 2: clawed-back amount, 3: remaining coupon amount */
                            __( 'Reconciliation: excess-credit coupon %1$s reduced by %2$s (now %3$s).', 'gyta-buyback' ),
                            $excess_code,
                            wp_strip_all_tags( wc_price( $clawback, $currency ) ),
                            wp_strip_all_tags( wc_price( $new_amount, $currency ) )
                        ) );
                    }
                    $order->update_meta_data( '_wcpti_reconcile_clawback', (string) $clawback );
                    $order->save();
                    $remaining = round( $remaining - $clawback, wc_get_price_decimals() );
                }
            }
        }
    }
    if ( $remaining <= 0 ) {
        $order->add_order_note( __( 'Trade-in reconciled: the difference was fully covered by cancelling unused excess credit. Nothing further to collect.', 'gyta-buyback' ) );
        return;
    }
    // 2) Pending "difference" order for the remainder — a pay link every
    // gateway can settle.
    $adjustment = wc_create_order( array(
        'customer_id' => $order->get_customer_id(),
    ) );
    if ( is_wp_error( $adjustment ) ) {
        $order->add_order_note( __( 'Reconciliation: could not create the difference order — collect the remainder manually.', 'gyta-buyback' ) );
        return;
    }
    $fee = new WC_Order_Item_Fee();
    $fee->set_name( sprintf( 
        /* translators: %s: parent order number */
        __( 'Trade-in adjustment (order #%s)', 'gyta-buyback' ),
        $order->get_order_number()
     ) . (( '' !== $reason ? ' — ' . $reason : '' )) );
    $fee->set_amount( (string) $remaining );
    $fee->set_total( (string) $remaining );
    $adjustment->add_item( $fee );
    $adjustment->set_currency( $order->get_currency() );
    $adjustment->set_address( $order->get_address( 'billing' ), 'billing' );
    $adjustment->update_meta_data( '_wcpti_adjustment_for', (string) $order->get_id() );
    $adjustment->calculate_totals( false );
    $adjustment->update_status( 'pending' );
    $adjustment->save();
    $order->update_meta_data( '_wcpti_adjustment_order', (string) $adjustment->get_id() );
    $order->save();
    $order->add_order_note( sprintf( 
        /* translators: 1: amount owed, 2: difference-order number */
        __( 'Reconciliation: device graded lower — customer owes %1$s. Difference order #%2$s created.', 'gyta-buyback' ),
        wp_strip_all_tags( wc_price( $remaining, $currency ) ),
        $adjustment->get_order_number()
     ) );
    // 3) Best-effort saved-token auto-charge — nice when it works, never
    // promised in customer messaging. Extensible via the strategies filter.
    $paid = false;
    /**
     * Filter the ordered list of charge strategies for the difference order.
     *
     * @param callable[] $strategies Each: fn( WC_Order $adjustment, WC_Order $parent ): bool (true = paid).
     */
    $strategies = apply_filters( 'wcpti_reconcile_charge_strategies', array('wcpti_reconcile_charge_via_token') );
    foreach ( $strategies as $strategy ) {
        if ( is_callable( $strategy ) ) {
            try {
                $paid = (bool) call_user_func( $strategy, $adjustment, $order );
            } catch ( Throwable $e ) {
                $paid = false;
            }
            if ( $paid ) {
                break;
            }
        }
    }
    if ( $paid ) {
        $order->add_order_note( sprintf( 
            /* translators: %s: difference-order number */
            __( 'Difference order #%s was paid automatically with the saved payment method.', 'gyta-buyback' ),
            $adjustment->get_order_number()
         ) );
        return;
    }
    // 4) Primary path: the Customer Invoice email carries the pay link.
    $mailer = WC()->mailer();
    $emails = ( $mailer ? $mailer->get_emails() : array() );
    if ( isset( $emails['WC_Email_Customer_Invoice'] ) && $emails['WC_Email_Customer_Invoice'] instanceof WC_Email_Customer_Invoice ) {
        $emails['WC_Email_Customer_Invoice']->trigger( $adjustment->get_id(), $adjustment );
        $order->add_order_note( __( 'Payment-link invoice emailed to the customer for the difference.', 'gyta-buyback' ) );
    }
}

/**
 * Default charge strategy: pay the difference order with the customer's saved
 * token on the parent order's gateway, if the gateway supports tokenization.
 *
 * @param WC_Order $adjustment   Difference order (pending).
 * @param WC_Order $parent_order Parent net order.
 * @return bool Paid?
 */
function wcpti_reconcile_charge_via_token(  $adjustment, $parent_order  ) {
    $customer_id = $parent_order->get_customer_id();
    $gateway_id = $parent_order->get_payment_method();
    if ( !$customer_id || '' === $gateway_id ) {
        return false;
    }
    $gateways = ( WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array() );
    if ( !isset( $gateways[$gateway_id] ) || !$gateways[$gateway_id]->supports( 'tokenization' ) ) {
        return false;
    }
    $tokens = WC_Payment_Tokens::get_customer_tokens( $customer_id, $gateway_id );
    if ( empty( $tokens ) ) {
        return false;
    }
    $token = null;
    foreach ( $tokens as $t ) {
        if ( $t->is_default() ) {
            $token = $t;
            break;
        }
    }
    if ( !$token ) {
        $token = reset( $tokens );
    }
    $adjustment->set_payment_method( $gateway_id );
    $adjustment->add_payment_token( $token );
    $adjustment->save();
    $result = $gateways[$gateway_id]->process_payment( $adjustment->get_id() );
    if ( !is_array( $result ) || !isset( $result['result'] ) || 'success' !== $result['result'] ) {
        return false;
    }
    // Trust the ORDER STATE, not just the return value.
    $adjustment = wc_get_order( $adjustment->get_id() );
    return $adjustment && $adjustment->is_paid();
}

/**
 * Customer's device graded HIGHER than quoted — give the difference back.
 *
 * @param WC_Order $order Parent net order.
 * @param float    $extra Amount owed TO the customer (positive).
 */
function wcpti_net_reconcile_higher(  $order, $extra  ) {
    $currency = array(
        'currency' => $order->get_currency(),
    );
    if ( 'coupon' === wcpti_net_reconcile_higher_mode() && function_exists( 'wcpti_create_credit_coupon' ) ) {
        $code = wcpti_create_credit_coupon(
            $extra,
            $order->get_billing_email(),
            sprintf( 
                /* translators: %s: order number */
                __( 'Trade-in reconciliation credit for order #%s (device graded higher).', 'gyta-buyback' ),
                $order->get_order_number()
             ),
            'TRADE-'
        );
        if ( '' !== $code ) {
            $order->update_meta_data( '_wcpti_reconcile_credit_code', $code );
            $order->update_meta_data( '_wcpti_reconcile_credit_amount', (string) $extra );
            $order->save();
            // Customer note — auto-emailed.
            $order->add_order_note( sprintf( 
                /* translators: 1: amount, 2: coupon code */
                __( 'Good news — your device inspected better than quoted! We added %1$s extra credit: use code %2$s on your next order.', 'gyta-buyback' ),
                wp_strip_all_tags( wc_price( $extra, $currency ) ),
                $code
             ), 1 );
            return;
        }
    }
    $order->add_order_note( sprintf( 
        /* translators: %s: amount */
        __( 'Reconciliation: device graded HIGHER — customer is owed %s. Settle it manually (refund, transfer, or coupon).', 'gyta-buyback' ),
        wp_strip_all_tags( wc_price( $extra, $currency ) )
     ) );
}

/* ────────────────────── Difference-order settlement watch ────────────────────── */
add_action( 'woocommerce_order_status_processing', 'wcpti_net_adjustment_settled', 10 );
add_action( 'woocommerce_order_status_completed', 'wcpti_net_adjustment_settled', 10 );
/**
 * Note the parent net order once its difference order is paid (processing/completed).
 *
 * Idempotent via _wcpti_adjustment_settled on the difference order.
 *
 * @param int $order_id Order transitioning to processing/completed.
 * @return void
 */
function wcpti_net_adjustment_settled(  $order_id  ) {
    $adjustment = wc_get_order( $order_id );
    if ( !$adjustment ) {
        return;
    }
    $parent_id = (int) $adjustment->get_meta( '_wcpti_adjustment_for' );
    if ( !$parent_id || $adjustment->get_meta( '_wcpti_adjustment_settled' ) ) {
        return;
    }
    $adjustment->update_meta_data( '_wcpti_adjustment_settled', (string) time() );
    $adjustment->save();
    $parent = wc_get_order( $parent_id );
    if ( $parent ) {
        $parent->add_order_note( sprintf( 
            /* translators: 1: difference-order number, 2: amount */
            __( 'Trade-in difference order #%1$s has been paid (%2$s). Reconciliation settled.', 'gyta-buyback' ),
            $adjustment->get_order_number(),
            wp_strip_all_tags( wc_price( $adjustment->get_total(), array(
                'currency' => $adjustment->get_currency(),
            ) ) )
         ) );
    }
}
