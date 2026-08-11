<?php

// phpcs:ignore WordPress.Files.FileName -- legacy filename predates WPCS adoption; renaming breaks require paths in shipped zips.
/**
 * P1-C — Store-credit payout via an auto-generated WooCommerce coupon.
 *
 * When a trade-in order paid via the "Store Credit" method is completed, we
 * generate a single-use, email-restricted fixed_cart coupon for the payout
 * amount (plus an optional bonus %) and deliver the code to the customer.
 *
 * This is the only payout method the plugin can fully automate — every other
 * method just records a destination the merchant pays manually. Premium.
 *
 * The code is delivered via a customer-facing order note (which sends
 * WooCommerce's "Customer note" email) rather than depending on the completed-
 * order template firing woocommerce_email_after_order_table (it does not).
 *
 * @package GytaBuyback
 * @since   1.6.0
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Issue store credit when a store-credit order is completed.
 *
 * Priority 5 so it runs before WooCommerce sends the completed-order email.
 *
 * @param int $order_id Order ID.
 */
add_action(
    'woocommerce_order_status_completed',
    'wcpti_maybe_issue_store_credit',
    5,
    1
);
/**
 * Issue the store-credit coupon when a store-credit trade-in completes (Pro only).
 *
 * Runs once per order: generates the coupon (including any configured bonus
 * percentage), stamps its code on the order, and emails the customer.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function wcpti_maybe_issue_store_credit(  $order_id  ) {
    return;
    $order = wc_get_order( $order_id );
    if ( !$order || 'wcpti_store_credit' !== $order->get_payment_method() ) {
        return;
    }
    if ( '' !== $order->get_meta( '_wcpti_store_credit_code' ) ) {
        return;
        // already issued — don't double-issue on re-completion.
    }
    $base = (float) $order->get_total();
    if ( $base <= 0 ) {
        return;
    }
    $bonus_pct = (float) get_option( 'wcpti_settings_store_credit_bonus_percent', 0 );
    $amount = round( $base * (1 + $bonus_pct / 100), wc_get_price_decimals() );
    /* translators: %d: order ID */
    $code = wcpti_create_credit_coupon( $amount, $order->get_billing_email(), sprintf( __( 'Trade-in store credit for order #%d', 'gyta-buyback' ), $order->get_id() ) );
    if ( '' === $code ) {
        return;
    }
    $order->update_meta_data( '_wcpti_store_credit_code', $code );
    $order->update_meta_data( '_wcpti_store_credit_amount', $amount );
    $order->save();
    $currency = get_woocommerce_currency_symbol( $order->get_currency() );
    // Internal audit note.
    $order->add_order_note( sprintf( 
        /* translators: 1: coupon code, 2: amount with currency symbol */
        __( 'Store credit issued: code %1$s worth %2$s', 'gyta-buyback' ),
        $code,
        $currency . $amount
     ) );
    // Customer-facing note → emails the code to the customer.
    $order->add_order_note( sprintf( 
        /* translators: 1: amount with currency symbol, 2: coupon code */
        __( 'Your store credit is ready: %1$s. Use code %2$s at checkout on your next purchase. (Single use; tied to your email address.)', 'gyta-buyback' ),
        $currency . $amount,
        $code
     ), true );
}

/**
 * Create a single-use, email-restricted fixed_cart coupon for a credit amount.
 * Reused by the Store Credit payout and the Net "coupon for the difference".
 *
 * @param float  $amount      Coupon amount.
 * @param string $email       Billing email to restrict to (optional).
 * @param string $description Coupon description (optional).
 * @param string $prefix      Code prefix.
 * @return string Generated coupon code, or '' if the amount is not positive.
 */
function wcpti_create_credit_coupon(
    $amount,
    $email = '',
    $description = '',
    $prefix = 'TRADEIN-'
) {
    $amount = round( (float) $amount, wc_get_price_decimals() );
    if ( $amount <= 0 ) {
        return '';
    }
    $code = $prefix . strtoupper( wp_generate_password( 8, false, false ) );
    $coupon = new WC_Coupon();
    $coupon->set_code( $code );
    $coupon->set_discount_type( 'fixed_cart' );
    $coupon->set_amount( $amount );
    $coupon->set_individual_use( false );
    $coupon->set_usage_limit( 1 );
    if ( $email ) {
        $coupon->set_email_restrictions( array($email) );
    }
    if ( $description ) {
        $coupon->set_description( $description );
    }
    $coupon->save();
    return $code;
}

/* ───────────── Store-credit bonus badge (checkout) ───────────── */
/**
 * Read the configured store-credit bonus percentage.
 *
 * @return float Store-credit bonus percentage (0 = none).
 */
function wcpti_store_credit_bonus_pct() {
    return (float) get_option( 'wcpti_settings_store_credit_bonus_percent', 0 );
}

/**
 * Read the configured badge color for the store-credit bonus badge.
 *
 * @return string Admin-configured badge color (hex).
 */
function wcpti_store_credit_badge_color() {
    $c = trim( (string) get_option( 'wcpti_settings_store_credit_badge_color', '' ) );
    return ( '' !== $c ? $c : '#2e7d32' );
}

/**
 * Build the human-readable bonus badge text.
 *
 * @return string The bonus shown as "+10% bonus" (or "+10.5%" etc.), no markup.
 */
function wcpti_store_credit_badge_text() {
    $pct = wcpti_store_credit_bonus_pct();
    if ( $pct <= 0 ) {
        return '';
    }
    $num = rtrim( rtrim( number_format(
        $pct,
        2,
        '.',
        ''
    ), '0' ), '.' );
    /* translators: %s: bonus percentage */
    return sprintf( __( '+%s%% bonus', 'gyta-buyback' ), $num );
}

// Classic checkout: append the badge to the Store Credit gateway title.
add_filter(
    'woocommerce_gateway_title',
    'wcpti_store_credit_gateway_title',
    10,
    2
);
/**
 * Append the bonus badge to the Store Credit gateway title at checkout.
 *
 * @param string $title Gateway title.
 * @param string $id    Gateway id.
 * @return string Possibly badge-suffixed title.
 */
function wcpti_store_credit_gateway_title(  $title, $id  ) {
    if ( 'wcpti_store_credit' !== $id || is_admin() ) {
        return $title;
    }
    $text = wcpti_store_credit_badge_text();
    if ( '' === $text ) {
        return $title;
    }
    $title .= ' <span class="wcpti-sc-badge" style="display:inline-block;background:' . esc_attr( wcpti_store_credit_badge_color() ) . ';color:#fff;font-size:11px;font-weight:700;padding:1px 6px;border-radius:3px;vertical-align:middle;">' . esc_html( $text ) . '</span>';
    return $title;
}

// Classic checkout: show the bonus-inclusive amount in the gateway description.
add_filter(
    'woocommerce_gateway_description',
    'wcpti_store_credit_gateway_desc',
    10,
    2
);
/**
 * Show the bonus-inclusive payout amount in the gateway description.
 *
 * @param string $desc Gateway description.
 * @param string $id   Gateway id.
 * @return string Description with the computed bonus total when applicable.
 */
function wcpti_store_credit_gateway_desc(  $desc, $id  ) {
    if ( 'wcpti_store_credit' !== $id || is_admin() || !function_exists( 'WC' ) || !WC()->cart ) {
        return $desc;
    }
    $pct = wcpti_store_credit_bonus_pct();
    if ( $pct <= 0 ) {
        return $desc;
    }
    $total = (float) WC()->cart->get_total( 'edit' );
    if ( $total <= 0 ) {
        return $desc;
    }
    $bonus_total = $total * (1 + $pct / 100);
    $num = rtrim( rtrim( number_format(
        $pct,
        2,
        '.',
        ''
    ), '0' ), '.' );
    $desc .= '<br><strong>' . sprintf( 
        /* translators: 1: amount, 2: bonus percentage */
        esc_html__( 'You will receive %1$s in store credit (incl. %2$s%% bonus).', 'gyta-buyback' ),
        wp_strip_all_tags( wc_price( $bonus_total ) ),
        esc_html( $num )
     ) . '</strong>';
    return $desc;
}
