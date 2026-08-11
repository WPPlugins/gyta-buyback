<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
/**
 * Quote expiry — "your offer is locked for N days" (Pro).
 *
 * Stamps every trade-in order with a lock deadline at checkout, shows it to
 * the customer (thank-you, order emails, net selector) and the merchant
 * (order screen), and refuses customer approvals on lapsed offers via the
 * wcpti_customer_can_approve seam so the merchant re-quotes first. Sending a
 * revised offer re-locks for a fresh window.
 *
 * Free-build visibility: runtime-gated only (wcpti_quote_expiry_days() is 0
 * on the free plan, so every hook no-ops) — no __premium_only markers.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The configured quote-lock window.
 *
 * @return int Lock window in days; 0 = feature off (free plan or unset).
 */
function wcpti_quote_expiry_days() {
	if ( ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->can_use_premium_code__premium_only() ) {
		return 0;
	}
	$days = (int) get_option( 'wcpti_settings_quote_expiry_days', 0 );
	return $days > 0 ? $days : 0;
}

/**
 * Read the order's lock deadline.
 *
 * @param WC_Order $order Order.
 * @return int Unix timestamp the quote is locked until, 0 when unstamped.
 */
function wcpti_quote_locked_until( $order ) {
	return $order instanceof WC_Order ? (int) $order->get_meta( '_wcpti_quote_locked_until' ) : 0;
}

/**
 * Has the order's quote lock lapsed?
 *
 * @param WC_Order $order Order.
 * @return bool True when a lock exists and has lapsed.
 */
function wcpti_quote_is_expired( $order ) {
	// 0 means the feature is OFF, and it has to be a real kill switch. Stamping
	// already stops at 0, but without this check every order stamped while the
	// setting was >0 stays blocked forever — so a merchant who trials quote
	// expiry and turns it back off cannot unblock their in-flight orders.
	// This also covers a Pro -> free downgrade, where the days helper returns 0.
	if ( wcpti_quote_expiry_days() <= 0 ) {
		return false;
	}
	$until = wcpti_quote_locked_until( $order );
	return $until > 0 && time() > $until;
}

/**
 * Stamp (or re-stamp) the lock deadline on a trade-in order.
 *
 * @param WC_Order|int $order Order or ID.
 */
function wcpti_quote_stamp_order( $order ) {
	$days = wcpti_quote_expiry_days();
	if ( $days <= 0 ) {
		return;
	}
	if ( ! $order instanceof WC_Order ) {
		$order = wc_get_order( $order );
	}
	if ( ! $order || ! function_exists( 'wcpti_order_is_tradein' ) || ! wcpti_order_is_tradein( $order ) ) {
		return;
	}
	$order->update_meta_data( '_wcpti_quote_locked_until', time() + ( $days * DAY_IN_SECONDS ) );
	$order->save();
}

// Stamp at checkout — classic + Store API (net_settlement precedent).
add_action( 'woocommerce_checkout_order_processed', 'wcpti_quote_stamp_order', 25, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'wcpti_quote_stamp_order', 25, 1 );

/**
 * Customer-facing lock line, or '' when not applicable.
 *
 * @param WC_Order $order Order.
 * @return string
 */
function wcpti_quote_expiry_customer_line( $order ) {
	$until = wcpti_quote_locked_until( $order );
	if ( ! $until ) {
		return '';
	}
	$date = date_i18n( get_option( 'date_format' ), $until );
	if ( wcpti_quote_is_expired( $order ) ) {
		/* translators: %s: expiry date */
		return sprintf( __( 'This offer expired on %s — we will send you an updated offer.', 'gyta-buyback' ), $date );
	}
	/* translators: 1: offer amount with currency symbol, 2: lock-until date */
	return sprintf(
		/* translators: 1: offer amount with currency symbol, 2: expiry date */
		__( 'Your offer of %1$s is locked until %2$s.', 'gyta-buyback' ),
		get_woocommerce_currency_symbol( $order->get_currency() ) . $order->get_total(),
		$date
	);
}

// Thank-you / View-Order line (prio 9: above the label/approval UI at 10).
add_action( 'woocommerce_thankyou', 'wcpti_quote_expiry_thankyou', 9, 1 );
add_action( 'woocommerce_view_order', 'wcpti_quote_expiry_thankyou', 9, 1 );

/**
 * Print the customer-facing lock/expiry line on the thank-you and view-order pages.
 *
 * @param int $order_id Order id the page is rendering.
 */
function wcpti_quote_expiry_thankyou( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	$line = wcpti_quote_expiry_customer_line( $order );
	if ( '' === $line ) {
		return;
	}
	$style = function_exists( 'wcpti_style_class' ) ? wcpti_style_class() : '';
	echo '<div class="wcpti-quote-expiry wcpti-box ' . esc_attr( $style ) . '"><p style="margin:0;">⏳ ' . esc_html( $line ) . '</p></div>';
}

// Email line (prio 21 — between shipping-info at 20 and the net block at 22).
add_action( 'woocommerce_email_after_order_table', 'wcpti_quote_expiry_email_line', 21, 3 );

/**
 * Print the lock/expiry line in customer order emails.
 *
 * @param WC_Order|mixed $order         Order the email is about.
 * @param bool           $sent_to_admin Whether this email goes to the admin.
 * @param bool           $plain_text    Whether the email renders as plain text.
 */
function wcpti_quote_expiry_email_line( $order, $sent_to_admin = false, $plain_text = false ) {
	if ( $sent_to_admin || ! $order instanceof WC_Order ) {
		return;
	}
	$line = wcpti_quote_expiry_customer_line( $order );
	if ( '' === $line ) {
		return;
	}
	if ( $plain_text ) {
		echo "\n" . esc_html( $line ) . "\n";
		return;
	}
	echo '<p style="margin:12px 0;color:#444;">⏳ ' . esc_html( $line ) . '</p>';
}

// Merchant view on the order screen (prio 12 — under the requote panel).
// DISPLAY-ONLY markup: no <form>, no inputs (order-save hijack rule).
add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_quote_expiry_admin_line', 12 );

/**
 * Show the merchant the lock state on the order-edit screen.
 *
 * @param WC_Order $order Order being edited.
 */
function wcpti_quote_expiry_admin_line( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$until = wcpti_quote_locked_until( $order );
	if ( ! $until ) {
		return;
	}
	$date = date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until );
	if ( wcpti_quote_is_expired( $order ) ) {
		/* translators: %s: expiry date/time */
		echo '<p class="wcpti-quote-expiry-admin" style="clear:both;margin:8px 0 0;color:#b32d2e;">⚠ ' . esc_html( sprintf( __( 'Quote expired %s — customer approval is blocked until you send a revised offer.', 'gyta-buyback' ), $date ) ) . '</p>';
	} else {
		/* translators: %s: lock-until date/time */
		echo '<p class="wcpti-quote-expiry-admin" style="clear:both;margin:8px 0 0;color:#646970;">⏳ ' . esc_html( sprintf( __( 'Quote locked until %s.', 'gyta-buyback' ), $date ) ) . '</p>';
	}
}

// Refuse approvals on lapsed offers (seam in wcpti_customer_approval_controller).
add_filter( 'wcpti_customer_can_approve', 'wcpti_quote_expiry_block_approval', 10, 2 );

/**
 * Block customer approval once the quote lock has lapsed, alerting the merchant once.
 *
 * @param bool     $can_approve Whether the approval may proceed so far.
 * @param WC_Order $order       Order being approved.
 * @return bool False when the quote has expired; otherwise the incoming value.
 */
function wcpti_quote_expiry_block_approval( $can_approve, $order ) {
	if ( ! $can_approve || ! wcpti_quote_is_expired( $order ) ) {
		return $can_approve;
	}
	if ( function_exists( 'wc_add_notice' ) ) {
		wc_add_notice( wcpti_quote_expiry_customer_line( $order ), 'error' );
	}
	// One-time alert to the merchant per expiry (meta-guarded).
	if ( ! $order->get_meta( '_wcpti_quote_expired_notified' ) ) {
		$order->update_meta_data( '_wcpti_quote_expired_notified', time() );
		$order->save();
		$order->add_order_note( __( 'Customer tried to approve after the quote expired — approval blocked. Send a revised offer to unlock.', 'gyta-buyback' ) );
		wp_mail( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- one-time transactional merchant alert, meta-guarded against repeats.
			get_option( 'admin_email' ),
			/* translators: %d: order ID */
			sprintf( __( 'Order %d: approval blocked — quote expired', 'gyta-buyback' ), $order->get_id() ),
			/* translators: 1: order ID, 2: order edit URL */
			sprintf( __( "The customer tried to approve order %1\$d but the quote lock has lapsed. Send a revised offer to re-lock the price.\n\nOrder link: %2\$s\n\n--\nGyta Buyback Plugin", 'gyta-buyback' ), $order->get_id(), $order->get_edit_order_url() )
		);
	}
	return false;
}

// A revised offer re-locks the price for a fresh window (and clears the
// expired-notified guard so a future lapse alerts again).
add_action( 'wcpti_revised_offer_sent', 'wcpti_quote_expiry_restamp', 10, 1 );

/**
 * Re-lock the price for a fresh window after a revised offer is sent.
 *
 * @param WC_Order|int $order Re-quoted order (or its id).
 */
function wcpti_quote_expiry_restamp( $order ) {
	if ( $order instanceof WC_Order ) {
		$order->delete_meta_data( '_wcpti_quote_expired_notified' );
		$order->save();
	}
	wcpti_quote_stamp_order( $order );
}
