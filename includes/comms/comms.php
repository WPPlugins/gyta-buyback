<?php

/**
 * Comms bootstrap (Pro) — SMS events, kit reminder, abandoned-quote email.
 *
 * All background work runs through Action Scheduler group 'gyta-buyback':
 *   wcpti_send_sms [order_id, event]   — async, so Twilio never blocks a
 *                                        webhook or checkout;
 *   wcpti_send_kit_reminder [order_id] — scheduled when the kit is DELIVERED,
 *                                        unscheduled the moment the device
 *                                        starts moving / order goes terminal;
 *   wcpti_send_abandoned_quote [id]    — debounced single pending job per
 *                                        identity; ONE email, no drip.
 * Every callback REVALIDATES at runtime — scheduled state is a hint, never
 * a decision. Emails are native WC_Email classes (WooCommerce → Emails).
 *
 * Abandoned-quote identity: logged-in user id, else the checkout-captured
 * email. Guests who never type an email are OUT OF SCOPE by design (no
 * address to write to). Snapshots live in user meta / a TTL'd transient,
 * are deleted on send/convert/expiry, and are wired into WP's privacy
 * export + erase tooling.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
require_once __DIR__ . '/class-wcpti-twilio-client.php';
define( 'WCPTI_COMMS_GROUP', 'gyta-buyback' );
/* ───────────────────────── Email registration ───────────────────────── */
add_filter( 'woocommerce_email_classes', 'wcpti_comms_register_emails' );
/**
 * Register the Pro email classes (kit reminder, abandoned quote) with WooCommerce.
 *
 * @param array $emails WooCommerce email classes keyed by class name.
 * @return array
 */
function wcpti_comms_register_emails(  $emails  ) {
    if ( !function_exists( 'wcpti_fs' ) || !wcpti_fs()->can_use_premium_code__premium_only() ) {
        return $emails;
    }
    require_once __DIR__ . '/class-wcpti-email-kit-reminder.php';
    require_once __DIR__ . '/class-wcpti-email-abandoned-quote.php';
    $emails['WCPTI_Email_Kit_Reminder'] = new WCPTI_Email_Kit_Reminder();
    $emails['WCPTI_Email_Abandoned_Quote'] = new WCPTI_Email_Abandoned_Quote();
    return $emails;
}

/* ─────────────────────────────── SMS ─────────────────────────────── */
/**
 * Whether SMS is active for an event (Pro + Twilio configured + toggle on).
 *
 * @param string $event Event key: 'label' | 'received' | 'paid'.
 * @return bool
 */
function wcpti_sms_enabled(  $event  ) {
    return false;
    $toggles = array(
        'label'    => 'wcpti_settings_sms_on_label',
        'received' => 'wcpti_settings_sms_on_received',
        'paid'     => 'wcpti_settings_sms_on_paid',
    );
    if ( !isset( $toggles[$event] ) || 'yes' !== get_option( $toggles[$event], 'no' ) ) {
        return false;
    }
    $client = new WCPTI_Twilio_Client();
    return $client->is_configured();
}

/**
 * Best-effort E.164 from the billing phone + country. Silent '' if unusable.
 *
 * @param WC_Order $order Order.
 * @return string
 */
function wcpti_sms_phone(  $order  ) {
    $raw = trim( (string) $order->get_billing_phone() );
    if ( '' === $raw ) {
        return '';
    }
    if ( 0 === strpos( $raw, '+' ) ) {
        return '+' . preg_replace( '/[^0-9]/', '', $raw );
    }
    $digits = preg_replace( '/[^0-9]/', '', $raw );
    if ( strlen( $digits ) < 7 ) {
        return '';
    }
    $country = $order->get_billing_country();
    $calling = ( $country && function_exists( 'WC' ) && WC()->countries && method_exists( WC()->countries, 'get_country_calling_code' ) ? WC()->countries->get_country_calling_code( $country ) : '' );
    $calling = ( is_array( $calling ) ? reset( $calling ) : $calling );
    if ( !$calling ) {
        return '';
        // no country context — better silent than wrong.
    }
    // The customer may already have typed their country code without a "+"
    // ("1-555-123-4567" is a very common US habit). Prepending it again produced
    // +115551234567 — an invalid number Twilio rejects, so the label / received /
    // payout texts we promised simply never arrived.
    $cc = ltrim( (string) $calling, '+' );
    if ( '' !== $cc && 0 === strpos( $digits, $cc ) && strlen( $digits ) > strlen( $cc ) + 6 ) {
        return '+' . $digits;
    }
    return $calling . ltrim( $digits, '0' );
}

/**
 * Queue an SMS for an order event (deduped per order+event, async).
 *
 * @param WC_Order $order Order.
 * @param string   $event 'label' | 'received' | 'paid'.
 */
function wcpti_sms_queue(  $order, $event  ) {
    if ( !$order instanceof WC_Order || !wcpti_sms_enabled( $event ) ) {
        return;
    }
    // Any non-empty marker means queued-or-sent, so a re-fired hook never
    // double-texts. The marker is 'queued' until Twilio actually accepts the
    // message (wcpti_send_sms_cb), so a provider failure stays visible and
    // recoverable instead of being permanently recorded as "sent".
    if ( '' !== (string) $order->get_meta( '_wcpti_sms_sent_' . $event ) ) {
        return;
    }
    if ( '' === wcpti_sms_phone( $order ) ) {
        return;
        // no usable number — silent skip by design.
    }
    $order->update_meta_data( '_wcpti_sms_sent_' . $event, 'queued' );
    $order->save();
    if ( function_exists( 'as_enqueue_async_action' ) ) {
        as_enqueue_async_action( 'wcpti_send_sms', array($order->get_id(), $event), WCPTI_COMMS_GROUP );
    } else {
        wcpti_send_sms_cb( $order->get_id(), $event );
    }
}

add_action(
    'wcpti_send_sms',
    'wcpti_send_sms_cb',
    10,
    2
);
/**
 * Action Scheduler callback: compose and send the SMS for an order event.
 *
 * @param int    $order_id Order ID.
 * @param string $event    Event key: 'label' | 'received' | 'paid'.
 */
function wcpti_send_sms_cb(  $order_id, $event  ) {
    if ( !wcpti_sms_enabled( $event ) ) {
        return;
        // toggles/credentials may have changed since queueing.
    }
    $order = wc_get_order( $order_id );
    if ( !$order ) {
        return;
    }
    // Idempotency belongs HERE, not only in wcpti_sms_queue(). Action Scheduler
    // re-runs an action whose process timed out, and a duplicate action can be
    // enqueued if two hooks fire before the first marker is written — either way
    // this callback runs twice for one event. 'queued' means this run owns the
    // send; any other non-empty marker is a SID (or 'yes') from a send that
    // already happened, so bail rather than text the customer a second time.
    $marker = (string) $order->get_meta( '_wcpti_sms_sent_' . $event );
    if ( '' !== $marker && 'queued' !== $marker ) {
        return;
    }
    $phone = wcpti_sms_phone( $order );
    if ( '' === $phone ) {
        return;
    }
    $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
    switch ( $event ) {
        case 'label':
            $message = ( function_exists( 'wcpti_order_is_kit' ) && wcpti_order_is_kit( $order ) ? sprintf( __( '%s: your trade-in shipping kit is on its way — everything you need is in the box.', 'gyta-buyback' ), $site ) : sprintf( __( '%s: your prepaid shipping label is ready — check your email to send in your device.', 'gyta-buyback' ), $site ) );
            break;
        case 'received':
            /* translators: %s: store name */
            $message = sprintf( __( '%s: we received your device! We\'ll inspect it and be in touch shortly.', 'gyta-buyback' ), $site );
            break;
        case 'paid':
            /* translators: 1: store name, 2: order number */
            $message = sprintf( __( '%1$s: your trade-in payout for order %2$s has been sent. Thanks for trading with us!', 'gyta-buyback' ), $site, $order->get_order_number() );
            break;
        default:
            return;
    }
    /**
     * Filter the SMS text before sending.
     *
     * @param string   $message Message.
     * @param string   $event   Event key.
     * @param WC_Order $order   Order.
     */
    $message = apply_filters(
        'wcpti_sms_message',
        $message,
        $event,
        $order
    );
    /**
     * Provider seam — return a truthy handled-result to replace Twilio.
     *
     * @param null     $handled Null = use Twilio.
     * @param string   $phone   E.164 destination.
     * @param string   $message Message.
     * @param WC_Order $order   Order.
     */
    $handled = apply_filters(
        'wcpti_send_sms_provider',
        null,
        $phone,
        $message,
        $order
    );
    if ( null !== $handled ) {
        $order->update_meta_data( '_wcpti_sms_sent_' . $event, 'yes' );
        $order->save();
        return;
    }
    $client = new WCPTI_Twilio_Client();
    $result = $client->send( $phone, $message );
    // Only now is it genuinely sent. Recording success up-front (at queue time)
    // meant a Twilio outage silently dropped the message forever, with nothing
    // on the order to show a customer was never told.
    if ( !empty( $result['success'] ) ) {
        $order->update_meta_data( '_wcpti_sms_sent_' . $event, ( !empty( $result['sid'] ) ? $result['sid'] : 'yes' ) );
        $order->save();
        return;
    }
    $order->delete_meta_data( '_wcpti_sms_sent_' . $event );
    $order->save();
    $order->add_order_note( sprintf( 
        /* translators: 1: SMS event name, 2: provider error */
        __( 'SMS notification (%1$s) could not be sent: %2$s', 'gyta-buyback' ),
        $event,
        ( isset( $result['error'] ) ? $result['error'] : __( 'unknown error', 'gyta-buyback' ) )
     ) );
}

// Event: label/kit ready (seam fired from the createLabel success choke point).
add_action(
    'wcpti_label_created',
    'wcpti_sms_on_label',
    10,
    2
);
/**
 * Queue the 'label' SMS when an outbound/inbound label is created.
 *
 * @param WC_Order $order Order.
 * @param string   $role  Label role ('return' labels are skipped).
 */
function wcpti_sms_on_label(  $order, $role  ) {
    if ( 'return' === $role ) {
        return;
        // decline-return labels are their own (email) conversation.
    }
    wcpti_sms_queue( $order, 'label' );
}

// Event: device received / kit delivered (webhook role-router seam from W2).
add_action(
    'wcpti_shipment_tracker_event',
    'wcpti_comms_on_tracker_event',
    10,
    3
);
/**
 * React to EasyPost tracker events: queue the 'received' SMS and manage the kit reminder schedule.
 *
 * @param WC_Order $order           Order.
 * @param string   $role            Shipment role: 'inbound' | 'kit' | other.
 * @param string   $tracking_status Normalized tracking status.
 */
function wcpti_comms_on_tracker_event(  $order, $role, $tracking_status  ) {
    if ( !$order instanceof WC_Order ) {
        return;
    }
    if ( 'inbound' === $role ) {
        if ( 'delivered' === $tracking_status ) {
            wcpti_sms_queue( $order, 'received' );
        }
        // The device is moving — the kit reminder's job is done.
        if ( !in_array( $tracking_status, array('', 'pre_transit', 'unknown'), true ) && function_exists( 'as_unschedule_action' ) ) {
            as_unschedule_action( 'wcpti_send_kit_reminder', array($order->get_id()), WCPTI_COMMS_GROUP );
        }
        return;
    }
    if ( 'kit' === $role && 'delivered' === $tracking_status ) {
        if ( !$order->get_meta( '_wcpti_kit_delivered_at' ) ) {
            $order->update_meta_data( '_wcpti_kit_delivered_at', (string) time() );
            $order->save();
        }
        $days = max( 1, (int) get_option( 'wcpti_settings_kit_reminder_days', 3 ) );
        if ( function_exists( 'as_schedule_single_action' ) ) {
            as_unschedule_action( 'wcpti_send_kit_reminder', array($order->get_id()), WCPTI_COMMS_GROUP );
            as_schedule_single_action(
                time() + $days * DAY_IN_SECONDS,
                'wcpti_send_kit_reminder',
                array($order->get_id()),
                WCPTI_COMMS_GROUP
            );
        }
    }
}

// Event: paid (prio 20 — well after store-credit at 5 and payouts at 6).
add_action( 'woocommerce_order_status_completed', 'wcpti_sms_on_completed', 20 );
/**
 * Queue the 'paid' SMS when a trade-in (or net trade-in) order completes.
 *
 * @param int $order_id Order ID.
 */
function wcpti_sms_on_completed(  $order_id  ) {
    $order = wc_get_order( $order_id );
    if ( $order && (wcpti_order_is_tradein( $order ) || 'yes' === $order->get_meta( '_wcpti_has_net_tradein' )) ) {
        wcpti_sms_queue( $order, 'paid' );
    }
}

/* ───────────────────────── Kit reminder send ───────────────────────── */
add_action( 'wcpti_send_kit_reminder', 'wcpti_send_kit_reminder_cb' );
/**
 * Action Scheduler callback: send the kit reminder email if the device still has not shipped.
 *
 * @param int $order_id Order ID.
 */
function wcpti_send_kit_reminder_cb(  $order_id  ) {
    return;
    $order = wc_get_order( $order_id );
    // Revalidate EVERYTHING: the schedule is a hint, not a decision.
    if ( !$order || !function_exists( 'wcpti_order_is_kit' ) || !wcpti_order_is_kit( $order ) ) {
        return;
    }
    if ( !$order->has_status( array('on-hold', 'kit-sent') ) ) {
        return;
        // moved on (received/paid/cancelled) — no nagging.
    }
    $tracking_status = (string) $order->get_meta( '_wcpti_easypost_tracking_status' );
    if ( '' !== $tracking_status && !in_array( $tracking_status, array('pre_transit', 'unknown'), true ) ) {
        return;
        // the device is already moving.
    }
    $mailer = WC()->mailer();
    $emails = ( $mailer ? $mailer->get_emails() : array() );
    if ( isset( $emails['WCPTI_Email_Kit_Reminder'] ) ) {
        /**
         * Kit-reminder email, registered under this exact key in wcpti_comms_register_emails().
         *
         * @var WCPTI_Email_Kit_Reminder $reminder_email
         */
        $reminder_email = $emails['WCPTI_Email_Kit_Reminder'];
        $reminder_email->trigger( $order->get_id() );
        $order->add_order_note( __( 'Kit reminder email sent (device not shipped yet).', 'gyta-buyback' ) );
    }
}

/* ──────────────── Terminal statuses / deletion: unschedule ──────────────── */
add_action(
    'woocommerce_order_status_changed',
    'wcpti_comms_terminal_unschedule',
    10,
    3
);
/**
 * Unschedule the kit reminder when an order reaches a terminal status.
 *
 * @param int    $order_id Order ID.
 * @param string $from     Previous status slug.
 * @param string $to       New status slug.
 */
function wcpti_comms_terminal_unschedule(  $order_id, $from, $to  ) {
    if ( in_array( $to, array(
        'completed',
        'cancelled',
        'refunded',
        'failed',
        'cust-disapproved'
    ), true ) && function_exists( 'as_unschedule_action' ) ) {
        as_unschedule_action( 'wcpti_send_kit_reminder', array((int) $order_id), WCPTI_COMMS_GROUP );
    }
}

add_action( 'woocommerce_before_delete_order', 'wcpti_comms_delete_unschedule' );
add_action( 'before_delete_post', 'wcpti_comms_delete_unschedule' );
/**
 * Unschedule the kit reminder when an order is deleted.
 *
 * @param int $order_id Order (post) ID.
 */
function wcpti_comms_delete_unschedule(  $order_id  ) {
    if ( function_exists( 'as_unschedule_action' ) ) {
        as_unschedule_action( 'wcpti_send_kit_reminder', array((int) $order_id), WCPTI_COMMS_GROUP );
    }
}

/* ───────────────────────── Abandoned quote ───────────────────────── */
/**
 * Whether the abandoned-quote capture pipeline is active (Pro + setting on).
 *
 * @return bool
 */
function wcpti_aq_enabled() {
    return wcpti_fs()->can_use_premium_code__premium_only() && 'yes' === get_option( 'wcpti_settings_abandoned_quote_enabled', 'no' );
}

/**
 * Delay before the abandoned-quote follow-up email, in seconds.
 *
 * @return int
 */
function wcpti_aq_delay() {
    return max( 1, (int) get_option( 'wcpti_settings_abandoned_quote_hours', 4 ) ) * HOUR_IN_SECONDS;
}

/**
 * Identity for the current visitor: 'u{id}' logged-in, 'e{md5}' by email.
 *
 * @param string $email Checkout-captured email (guests).
 * @return string '' when neither exists.
 */
function wcpti_aq_identity(  $email = ''  ) {
    $user_id = get_current_user_id();
    if ( $user_id ) {
        return 'u' . $user_id;
    }
    $email = sanitize_email( $email );
    return ( $email ? 'e' . md5( strtolower( $email ) ) : '' );
}

/**
 * Minimal quote snapshot from the current session (labels + quotes only).
 *
 * @param string $email Fallback email for guests.
 * @param string $name  Optional first name.
 * @return array|null Null when there is nothing quotable.
 */
function wcpti_aq_snapshot(  $email = '', $name = ''  ) {
    $items = array();
    // Net selector entries.
    if ( function_exists( 'wcpti_net_get_items' ) && function_exists( 'wcpti_net_active' ) && wcpti_net_active() ) {
        foreach ( wcpti_net_get_items() as $it ) {
            $items[] = array(
                'label' => ( isset( $it['label'] ) ? (string) $it['label'] : '' ),
                'quote' => ( isset( $it['quote'] ) ? (float) $it['quote'] : 0 ),
            );
        }
    }
    // Trade-in cart lines (buyback: every line; dual: flagged lines).
    if ( function_exists( 'WC' ) && WC()->cart ) {
        $mode = wcpti_store_mode();
        foreach ( WC()->cart->get_cart() as $cart_item ) {
            $is_tradein = 'buyback' === $mode || !empty( $cart_item['_wcpti_is_tradein'] );
            if ( !$is_tradein || empty( $cart_item['data'] ) || !is_object( $cart_item['data'] ) ) {
                continue;
            }
            $items[] = array(
                'label' => $cart_item['data']->get_name(),
                'quote' => (float) $cart_item['data']->get_price(),
            );
        }
    }
    if ( empty( $items ) ) {
        return null;
    }
    $user = wp_get_current_user();
    if ( $user && $user->exists() ) {
        $email = ( $email ? $email : $user->user_email );
        $name = ( $name ? $name : $user->first_name );
    }
    $email = sanitize_email( $email );
    if ( !$email ) {
        return null;
    }
    return array(
        'email' => $email,
        'name'  => sanitize_text_field( $name ),
        'items' => array_slice( $items, 0, 10 ),
        'time'  => time(),
    );
}

/**
 * Capture (or refresh) the abandoned-quote snapshot + debounce the send.
 *
 * @param string $email Checkout-captured email (guests).
 * @param string $name  Optional first name.
 */
function wcpti_aq_capture(  $email = '', $name = ''  ) {
    if ( !wcpti_aq_enabled() ) {
        return;
    }
    $identity = wcpti_aq_identity( $email );
    if ( '' === $identity ) {
        return;
        // guests without an email are out of scope by design.
    }
    $snapshot = wcpti_aq_snapshot( $email, $name );
    if ( null === $snapshot ) {
        return;
    }
    if ( 0 === strpos( $identity, 'u' ) ) {
        update_user_meta( (int) substr( $identity, 1 ), '_wcpti_abandoned_quote', $snapshot );
    } else {
        set_transient( 'wcpti_aq_' . substr( $identity, 1 ), $snapshot, wcpti_aq_delay() + 7 * DAY_IN_SECONDS );
    }
    // Debounce: ONE pending job per identity, clock restarts on activity.
    if ( function_exists( 'as_schedule_single_action' ) ) {
        as_unschedule_action( 'wcpti_send_abandoned_quote', array($identity), WCPTI_COMMS_GROUP );
        as_schedule_single_action(
            time() + wcpti_aq_delay(),
            'wcpti_send_abandoned_quote',
            array($identity),
            WCPTI_COMMS_GROUP
        );
    }
}

/**
 * Fetch a stored snapshot for an identity.
 *
 * @param string $identity Identity key ('u{id}' or 'e{md5}').
 * @return array|null
 */
function wcpti_aq_get(  $identity  ) {
    if ( 0 === strpos( $identity, 'u' ) ) {
        $snapshot = get_user_meta( (int) substr( $identity, 1 ), '_wcpti_abandoned_quote', true );
    } else {
        $snapshot = get_transient( 'wcpti_aq_' . substr( $identity, 1 ) );
    }
    return ( is_array( $snapshot ) ? $snapshot : null );
}

/**
 * Delete a stored snapshot (+ pending job) for an identity.
 *
 * @param string $identity Identity key ('u{id}' or 'e{md5}').
 */
function wcpti_aq_forget(  $identity  ) {
    if ( '' === $identity ) {
        return;
    }
    if ( 0 === strpos( $identity, 'u' ) ) {
        delete_user_meta( (int) substr( $identity, 1 ), '_wcpti_abandoned_quote' );
    } else {
        delete_transient( 'wcpti_aq_' . substr( $identity, 1 ) );
    }
    if ( function_exists( 'as_unschedule_action' ) ) {
        as_unschedule_action( 'wcpti_send_abandoned_quote', array($identity), WCPTI_COMMS_GROUP );
    }
}

// Capture points.
add_action( 'woocommerce_add_to_cart', 'wcpti_aq_on_add_to_cart', 20 );
/**
 * Capture point: add-to-cart (logged-in users only — guests have no email yet).
 */
function wcpti_aq_on_add_to_cart() {
    if ( is_user_logged_in() ) {
        wcpti_aq_capture();
    }
}

// Net selector apply (seam fired from wcpti_net_apply_credit).
add_action( 'wcpti_net_credit_applied', 'wcpti_aq_on_add_to_cart' );
// Classic checkout: the email field arrives with every totals refresh.
add_action( 'woocommerce_checkout_update_order_review', 'wcpti_aq_on_checkout_review' );
/**
 * Capture point: classic checkout totals refresh (carries the typed billing email).
 *
 * @param string $post_data URL-encoded checkout form data.
 */
function wcpti_aq_on_checkout_review(  $post_data  ) {
    parse_str( (string) $post_data, $fields );
    $email = ( isset( $fields['billing_email'] ) ? sanitize_email( wp_unslash( $fields['billing_email'] ) ) : '' );
    if ( $email ) {
        wcpti_aq_capture( $email, ( isset( $fields['billing_first_name'] ) ? sanitize_text_field( wp_unslash( $fields['billing_first_name'] ) ) : '' ) );
    }
}

// Block checkout: draft-order updates carry the typed email.
add_action(
    'woocommerce_store_api_checkout_update_order_from_request',
    'wcpti_aq_on_block_checkout',
    10,
    1
);
/**
 * Capture point: block checkout draft-order update (carries the typed billing email).
 *
 * @param WC_Order $order Draft order being updated from the Store API request.
 */
function wcpti_aq_on_block_checkout(  $order  ) {
    $email = ( $order instanceof WC_Order ? $order->get_billing_email() : '' );
    if ( $email ) {
        wcpti_aq_capture( $email, $order->get_billing_first_name() );
    }
}

// Converted → forget (both checkout stacks funnel through this hook).
add_action(
    'woocommerce_checkout_order_processed',
    'wcpti_aq_on_converted',
    10,
    1
);
add_action(
    'woocommerce_store_api_checkout_order_processed',
    'wcpti_aq_on_converted',
    10,
    1
);
/**
 * Forget the snapshot once the customer converts (both checkout stacks).
 *
 * @param WC_Order|int $order Order object or ID, depending on the firing hook.
 */
function wcpti_aq_on_converted(  $order  ) {
    $order = ( $order instanceof WC_Order ? $order : wc_get_order( $order ) );
    if ( !$order ) {
        return;
    }
    if ( $order->get_customer_id() ) {
        wcpti_aq_forget( 'u' . $order->get_customer_id() );
    }
    $email = $order->get_billing_email();
    if ( $email ) {
        wcpti_aq_forget( 'e' . md5( strtolower( $email ) ) );
    }
}

// The delayed send.
add_action( 'wcpti_send_abandoned_quote', 'wcpti_send_abandoned_quote_cb' );
/**
 * Action Scheduler callback: send the single abandoned-quote email, then forget the snapshot.
 *
 * @param string $identity Identity key ('u{id}' or 'e{md5}').
 */
function wcpti_send_abandoned_quote_cb(  $identity  ) {
    if ( !wcpti_aq_enabled() ) {
        return;
    }
    $snapshot = wcpti_aq_get( $identity );
    if ( null === $snapshot || empty( $snapshot['email'] ) ) {
        return;
    }
    // Send-time suppression: any order placed since the snapshot means they
    // converted (or bought something) — never email "come back" after that.
    $since = ( isset( $snapshot['time'] ) ? (int) $snapshot['time'] : 0 );
    $recent = wc_get_orders( array(
        'limit'         => 1,
        'type'          => 'shop_order',
        'billing_email' => $snapshot['email'],
        'date_created'  => '>' . max( 0, $since - MINUTE_IN_SECONDS ),
    ) );
    if ( !empty( $recent ) ) {
        wcpti_aq_forget( $identity );
        return;
    }
    $mailer = WC()->mailer();
    $emails = ( $mailer ? $mailer->get_emails() : array() );
    if ( isset( $emails['WCPTI_Email_Abandoned_Quote'] ) ) {
        /**
         * Abandoned-quote email, registered under this exact key in wcpti_comms_register_emails().
         *
         * @var WCPTI_Email_Abandoned_Quote $aq_email
         */
        $aq_email = $emails['WCPTI_Email_Abandoned_Quote'];
        $aq_email->trigger( $snapshot );
    }
    wcpti_aq_forget( $identity );
    // ONE email — the snapshot's job is done.
}

/* ─────────────────────────── Privacy (GDPR) ─────────────────────────── */
add_filter( 'wp_privacy_personal_data_exporters', 'wcpti_aq_register_exporter' );
/**
 * Register the abandoned-quote snapshot with WP's personal-data export tool.
 *
 * @param array $exporters Registered exporters.
 * @return array
 */
function wcpti_aq_register_exporter(  $exporters  ) {
    $exporters['wcpti-abandoned-quote'] = array(
        'exporter_friendly_name' => __( 'Gyta Buyback — saved trade-in quote', 'gyta-buyback' ),
        'callback'               => 'wcpti_aq_privacy_export',
    );
    return $exporters;
}

/**
 * Privacy exporter callback: return the stored quote snapshot for an email address.
 *
 * @param string $email Email address being exported.
 * @return array {data: array, done: bool}
 */
function wcpti_aq_privacy_export(  $email  ) {
    $data = array();
    $user = get_user_by( 'email', $email );
    $snap = ( $user ? get_user_meta( $user->ID, '_wcpti_abandoned_quote', true ) : get_transient( 'wcpti_aq_' . md5( strtolower( $email ) ) ) );
    if ( is_array( $snap ) ) {
        $labels = array();
        foreach ( (array) (( isset( $snap['items'] ) ? $snap['items'] : array() )) as $it ) {
            $labels[] = ( isset( $it['label'] ) ? $it['label'] : '' );
        }
        $data[] = array(
            'group_id'    => 'wcpti_abandoned_quote',
            'group_label' => __( 'Saved trade-in quote', 'gyta-buyback' ),
            'item_id'     => 'wcpti-aq',
            'data'        => array(array(
                'name'  => __( 'Email', 'gyta-buyback' ),
                'value' => ( isset( $snap['email'] ) ? $snap['email'] : '' ),
            ), array(
                'name'  => __( 'Devices', 'gyta-buyback' ),
                'value' => implode( ', ', array_filter( $labels ) ),
            )),
        );
    }
    return array(
        'data' => $data,
        'done' => true,
    );
}

add_filter( 'wp_privacy_personal_data_erasers', 'wcpti_aq_register_eraser' );
/**
 * Register the abandoned-quote snapshot with WP's personal-data erase tool.
 *
 * @param array $erasers Registered erasers.
 * @return array
 */
function wcpti_aq_register_eraser(  $erasers  ) {
    $erasers['wcpti-abandoned-quote'] = array(
        'eraser_friendly_name' => __( 'Gyta Buyback — saved trade-in quote', 'gyta-buyback' ),
        'callback'             => 'wcpti_aq_privacy_erase',
    );
    return $erasers;
}

/**
 * Privacy eraser callback: delete any stored quote snapshot for an email address.
 *
 * @param string $email Email address being erased.
 * @return array Standard WP eraser response.
 */
function wcpti_aq_privacy_erase(  $email  ) {
    $removed = false;
    $user = get_user_by( 'email', $email );
    if ( $user && get_user_meta( $user->ID, '_wcpti_abandoned_quote', true ) ) {
        wcpti_aq_forget( 'u' . $user->ID );
        $removed = true;
    }
    if ( get_transient( 'wcpti_aq_' . md5( strtolower( $email ) ) ) ) {
        wcpti_aq_forget( 'e' . md5( strtolower( $email ) ) );
        $removed = true;
    }
    return array(
        'items_removed'  => $removed,
        'items_retained' => false,
        'messages'       => array(),
        'done'           => true,
    );
}
