<?php

/**
 * Payout execution orchestrator (Pro).
 *
 * Sends real money to trade-in customers via PayPal Payouts or Wise, driven by
 * a meta-based state machine (NO new order statuses):
 *
 *   ''  →  queued  →  processing  →  success | unclaimed | failed
 *
 * Triple double-send proofing:
 *   1. state-machine guard — queue refuses orders already queued/processing/paid;
 *   2. one Action Scheduler job per order (unschedule-before-schedule);
 *   3. provider idempotency keys — PayPal sender_batch_id `wcpti-{order}-a{n}`,
 *      Wise customerTransactionId persisted BEFORE the transfer call.
 * A retry re-keys (attempt+1, fresh ctid) ONLY from a confirmed-dead state
 * (failed/unclaimed); ambiguous timeouts keep the SAME keys and poll.
 *
 * Sending on order-complete is opt-in (default OFF — real money defaults to
 * manual); the "Send payout now" order action and the Payouts tab are always
 * available. Jobs run in Action Scheduler group 'gyta-buyback' with a
 * 2m→10m→30m→2h→6h→daily poll backoff and a 30-day hard stop.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Orchestrates payout execution: queueing, provider calls, polling, and the admin surface.
 */
class WCPTI_Payouts {
    const GROUP = 'gyta-buyback';

    const HOOK_PROCESS = 'wcpti_process_payout';

    const HOOK_POLL = 'wcpti_poll_payout';

    const HOOK_SWEEP = 'wcpti_sweep_payouts';

    /** Poll backoff (seconds); past the end = daily. */
    const BACKOFF = array(
        120,
        600,
        1800,
        7200,
        21600
    );

    /** Hard stop: give up polling 30 days after queueing. */
    const MAX_AGE = 2592000;

    /**
     * Wire up Action Scheduler callbacks, the hourly sweep, and admin hooks.
     */
    public static function init() {
        add_action( self::HOOK_PROCESS, array(__CLASS__, 'process_payout') );
        add_action( self::HOOK_POLL, array(__CLASS__, 'poll_payout') );
        // Safety net: an hourly sweep re-arms any payout left in a non-terminal
        // state with no pending job (host restart, crashed worker, AS purge).
        // Without it such an order is invisible and unrecoverable from the UI —
        // queue_payout() refuses it, retry_payout() refuses it and the order
        // action is hidden.
        add_action( self::HOOK_SWEEP, array(__CLASS__, 'sweep_stuck_payouts') );
        if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) && !as_has_scheduled_action( self::HOOK_SWEEP, array(), self::GROUP ) ) {
            as_schedule_recurring_action(
                time() + HOUR_IN_SECONDS,
                HOUR_IN_SECONDS,
                self::HOOK_SWEEP,
                array(),
                self::GROUP
            );
        }
        // Optional auto-send when an order completes. Prio 6: after the
        // store-credit issuer (5), before the completed email (10).
        add_action( 'woocommerce_order_status_completed', array(__CLASS__, 'maybe_send_on_complete'), 6 );
        if ( is_admin() ) {
            add_action( 'woocommerce_order_actions', array(__CLASS__, 'register_order_action') );
            add_action( 'woocommerce_order_action_wcpti_send_payout', array(__CLASS__, 'handle_order_action') );
            // Display-only status line (the no-forms-in-order-screen rule).
            add_action( 'woocommerce_admin_order_data_after_billing_address', array(__CLASS__, 'render_status_line'), 20 );
        }
    }

    /**
     * Hourly sweep: re-arm payouts stranded in a non-terminal state.
     *
     * The process_payout() step marks an order 'processing' BEFORE the provider call, so
     * a fatal, host restart or purged Action Scheduler table can leave the order
     * with no pending job. Every UI path then refuses it (queue_payout and
     * retry_payout both reject non-terminal states, and the order action hides),
     * meaning real money could be in flight with no way to find out. This finds
     * those orders and reschedules the poll, which resolves them either way.
     */
    public static function sweep_stuck_payouts() {
        if ( !wcpti_fs()->can_use_premium_code__premium_only() || !function_exists( 'as_next_scheduled_action' ) ) {
            return;
        }
        $orders = wc_get_orders( array(
            'limit'      => 50,
            'type'       => 'shop_order',
            'orderby'    => 'date',
            'order'      => 'DESC',
            'meta_query' => array(
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                array(
                    'key'     => '_wcpti_payout_status',
                    'value'   => array('queued', 'processing'),
                    'compare' => 'IN',
                ),
            ),
        ) );
        foreach ( $orders as $order ) {
            $id = $order->get_id();
            $queued = false !== as_next_scheduled_action( self::HOOK_PROCESS, array($id), self::GROUP );
            $polled = false !== as_next_scheduled_action( self::HOOK_POLL, array($id), self::GROUP );
            if ( $queued || $polled ) {
                continue;
            }
            WCPTI_Logger::warning( 'Payout for order #' . $id . ' was stranded with no pending job — rescheduling.' );
            $order->add_order_note( __( 'Payout had no pending background job — automatically rescheduled for a status check.', 'gyta-buyback' ) );
            // Poll (not process): if the provider already has it, polling resolves
            // it; if it never left, poll_payout()'s own guards handle that safely.
            self::schedule( ( 'queued' === self::status( $order ) ? self::HOOK_PROCESS : self::HOOK_POLL ), $id, 0 );
        }
    }

    /* ─────────────────────────── Introspection ─────────────────────────── */
    /**
     * Which payout provider can pay this order?
     *
     * @param WC_Order $order Order.
     * @return string 'paypal' | 'wise' | ''
     */
    public static function provider_for_order( $order ) {
        $provider = '';
        $method = $order->get_payment_method();
        if ( 'wcpti_paypal' === $method ) {
            $client = new WCPTI_PayPal_Payouts_Client();
            if ( $client->is_configured() && '' !== (string) $order->get_meta( '_wcpti_paypal_address' ) ) {
                $provider = 'paypal';
            }
        } elseif ( 'wcpti_uk_bank_transfer' === $method ) {
            $client = new WCPTI_Wise_Client();
            if ( $client->is_configured() && !is_wp_error( $client->recipient_details( $order ) ) ) {
                $provider = 'wise';
            }
        }
        /**
         * Filter the payout provider resolved for an order.
         *
         * @param string   $provider 'paypal' | 'wise' | ''.
         * @param WC_Order $order    Order.
         */
        return apply_filters( 'wcpti_payout_provider', $provider, $order );
    }

    /**
     * Payout amount for an order (the order total — re-quotes update it).
     *
     * @param WC_Order $order Order.
     * @return float
     */
    public static function payout_amount( $order ) {
        /**
         * Filter the payout amount for an order (order currency).
         *
         * @param float    $amount Amount.
         * @param WC_Order $order  Order.
         */
        return (float) apply_filters( 'wcpti_payout_amount', (float) $order->get_total(), $order );
    }

    /**
     * Current payout state for an order.
     *
     * @param WC_Order $order Order.
     * @return string '' | queued | processing | success | unclaimed | failed
     */
    public static function status( $order ) {
        return (string) $order->get_meta( '_wcpti_payout_status' );
    }

    /**
     * Masked payout destination for admin display / CSV.
     *
     * @param WC_Order $order Order.
     * @return string e.g. "b•••@gmail.com" or "••••6789".
     */
    public static function masked_destination( $order ) {
        $method = $order->get_payment_method();
        if ( 'wcpti_paypal' === $method ) {
            $email = (string) $order->get_meta( '_wcpti_paypal_address' );
            if ( false !== strpos( $email, '@' ) ) {
                list( $local, $domain ) = explode( '@', $email, 2 );
                return substr( $local, 0, 1 ) . '•••@' . $domain;
            }
            // Not an email (phone-number payouts etc.) — still mask, never raw.
            return ( '' !== $email ? substr( $email, 0, 1 ) . '•••' : '' );
        }
        if ( 'wcpti_uk_bank_transfer' === $method ) {
            $account = (string) $order->get_meta( '_uk-bank-transfer-account-number' );
            return ( '' !== $account ? '••••' . substr( preg_replace( '/\\s+/', '', $account ), -4 ) : '' );
        }
        return '';
    }

    /* ────────────────────────────── Queueing ───────────────────────────── */
    /**
     * Queue a payout for an order.
     *
     * @param WC_Order $order  Order.
     * @param string   $source Short label for the note ('manual', 'auto', 'batch', 'retry').
     * @return true|WP_Error
     */
    public static function queue_payout( $order, $source = 'manual' ) {
        return new WP_Error('wcpti_payout_premium', __( 'Payouts are a Pro feature.', 'gyta-buyback' ));
        $status = self::status( $order );
        if ( in_array( $status, array('queued', 'processing', 'success'), true ) ) {
            return new WP_Error('wcpti_payout_state', __( 'A payout for this order is already queued, in flight, or paid.', 'gyta-buyback' ));
        }
        if ( 'unclaimed' === $status ) {
            // Real money is sitting claimable at the provider — only the
            // cancel-first Retry flow may resend.
            return new WP_Error('wcpti_payout_state', __( 'This payout is UNCLAIMED at the provider — use Retry on the Payouts tab, which cancels it before resending.', 'gyta-buyback' ));
        }
        if ( 'yes' === (string) $order->get_meta( '_wcpti_payout_needs_review' ) ) {
            return new WP_Error('wcpti_payout_review', __( 'This payout may already have been sent — verify it in the provider dashboard, then use "Verify & retry" on the Payouts tab.', 'gyta-buyback' ));
        }
        $amount = self::payout_amount( $order );
        if ( $amount <= 0 ) {
            return new WP_Error('wcpti_payout_amount', __( 'The payout amount is zero.', 'gyta-buyback' ));
        }
        $provider = self::provider_for_order( $order );
        if ( '' === $provider ) {
            return new WP_Error('wcpti_payout_provider', __( 'No payout provider can pay this order — check the Payouts settings and the order\'s payout details.', 'gyta-buyback' ));
        }
        $order->update_meta_data( '_wcpti_payout_status', 'queued' );
        $order->update_meta_data( '_wcpti_payout_provider', $provider );
        $order->update_meta_data( '_wcpti_payout_amount', $amount );
        $order->update_meta_data( '_wcpti_payout_queued_at', time() );
        $order->update_meta_data( '_wcpti_payout_poll_count', 0 );
        $order->delete_meta_data( '_wcpti_payout_last_error' );
        if ( !(int) $order->get_meta( '_wcpti_payout_attempt' ) ) {
            $order->update_meta_data( '_wcpti_payout_attempt', 1 );
        }
        $order->save();
        $order->add_order_note( sprintf(
            /* translators: 1: amount, 2: provider name, 3: trigger source */
            __( 'Payout queued: %1$s via %2$s (%3$s).', 'gyta-buyback' ),
            wp_strip_all_tags( wc_price( $amount, array(
                'currency' => $order->get_currency(),
            ) ) ),
            self::provider_label( $provider ),
            $source
        ) );
        self::schedule( self::HOOK_PROCESS, $order->get_id(), 0 );
        // Safety net: if the process job dies before it can schedule its own
        // polls, this poll finds the order stuck in queued/processing and heals
        // (reschedules the process job, or flags the ambiguity for review).
        self::schedule( self::HOOK_POLL, $order->get_id(), 900 );
        return true;
    }

    /**
     * Re-key and re-queue after a confirmed-dead payout (failed/unclaimed).
     *
     * Guard rails against double-pay:
     *  - ambiguous "maybe sent" failures (`_wcpti_payout_needs_review`) refuse
     *    to re-key unless $force — the admin must first verify at the provider
     *    that the money did NOT go out ("Verify & retry" on the Payouts tab);
     *  - an UNCLAIMED PayPal payout is real, claimable money — it is CANCELLED
     *    at PayPal first, and the retry aborts if the cancel isn't confirmed.
     *
     * @param WC_Order $order Order.
     * @param bool     $force Skip the needs-review guard (explicit admin confirm).
     * @return true|WP_Error
     */
    public static function retry_payout( $order, $force = false ) {
        $status = self::status( $order );
        if ( !in_array( $status, array('failed', 'unclaimed'), true ) ) {
            return new WP_Error('wcpti_payout_state', __( 'Only failed or unclaimed payouts can be retried.', 'gyta-buyback' ));
        }
        if ( !$force && 'yes' === (string) $order->get_meta( '_wcpti_payout_needs_review' ) ) {
            return new WP_Error('wcpti_payout_review', __( 'This payout may already have been sent — verify it in the provider dashboard first, then use "Verify & retry".', 'gyta-buyback' ));
        }
        // Unclaimed PayPal money must be pulled back before a re-keyed resend,
        // or the customer could eventually claim BOTH payouts.
        if ( 'unclaimed' === $status && 'paypal' === (string) $order->get_meta( '_wcpti_payout_provider' ) ) {
            $item_id = (string) $order->get_meta( '_wcpti_payout_item_id' );
            if ( '' === $item_id ) {
                return new WP_Error('wcpti_payout_cancel', __( 'No PayPal payout item id is on file to cancel — cancel the unclaimed payout in your PayPal account, then use "Verify & retry".', 'gyta-buyback' ));
            }
            $client = new WCPTI_PayPal_Payouts_Client();
            $cancel = $client->cancel_payout_item( $item_id );
            if ( empty( $cancel['success'] ) ) {
                return new WP_Error('wcpti_payout_cancel', sprintf( 
                    /* translators: %s: error message */
                    __( 'Could not cancel the unclaimed payout: %s — nothing was resent.', 'gyta-buyback' ),
                    ( isset( $cancel['error'] ) ? $cancel['error'] : '' )
                 ));
            }
            $order->add_order_note( __( 'Unclaimed PayPal payout cancelled — the money returns to your account before the resend.', 'gyta-buyback' ) );
        }
        // Stale jobs from the dead attempt must not fire into the fresh one.
        if ( function_exists( 'as_unschedule_action' ) ) {
            as_unschedule_action( self::HOOK_POLL, array($order->get_id()), self::GROUP );
            as_unschedule_action( self::HOOK_PROCESS, array($order->get_id()), self::GROUP );
        }
        // Fresh idempotency keys: attempt+1 re-keys the PayPal batch id; the
        // Wise ctid is re-minted at process time. The recipient id is dropped
        // too — the retry may follow corrected bank details. Never re-key
        // mid-flight.
        $order->update_meta_data( '_wcpti_payout_attempt', (int) $order->get_meta( '_wcpti_payout_attempt' ) + 1 );
        $order->update_meta_data( '_wcpti_payout_status', '' );
        $order->delete_meta_data( '_wcpti_payout_needs_review' );
        $order->delete_meta_data( '_wcpti_wise_ctid' );
        $order->delete_meta_data( '_wcpti_wise_transfer_id' );
        $order->delete_meta_data( '_wcpti_wise_recipient_id' );
        $order->delete_meta_data( '_wcpti_payout_batch_id' );
        $order->delete_meta_data( '_wcpti_payout_item_id' );
        $order->save();
        return self::queue_payout( $order, 'retry' );
    }

    /**
     * Auto-send on completion (opt-in; default OFF — real money stays manual).
     *
     * @param int $order_id Order ID.
     */
    public static function maybe_send_on_complete( $order_id ) {
        return;
        if ( 'yes' !== get_option( 'wcpti_settings_payouts_send_on_complete', 'no' ) ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( !$order ) {
            return;
        }
        // Loop safety: complete-on-success re-fires this hook — the state guard
        // in queue_payout() (status already 'success') makes it a no-op.
        $result = self::queue_payout( $order, 'auto' );
        if ( is_wp_error( $result ) && 'wcpti_payout_state' !== $result->get_error_code() && 'wcpti_payout_provider' !== $result->get_error_code() ) {
            $order->add_order_note( sprintf( 
                /* translators: %s: error message */
                __( 'Automatic payout not queued: %s', 'gyta-buyback' ),
                $result->get_error_message()
             ) );
        }
    }

    /* ─────────────────────────── AS callbacks ──────────────────────────── */
    /**
     * Action Scheduler callback: execute the queued payout.
     *
     * @param int $order_id Order ID.
     */
    public static function process_payout( $order_id ) {
        return;
        if ( !self::acquire_lock( $order_id ) ) {
            return;
            // another run holds this order — never race a money call.
        }
        try {
            self::process_payout_locked( $order_id );
        } finally {
            self::release_lock( $order_id );
        }
    }

    /**
     * The lock-held body of process_payout().
     *
     * @param int $order_id Order ID.
     */
    private static function process_payout_locked( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( !$order || 'queued' !== self::status( $order ) ) {
            return;
            // revalidate at runtime — the queue may be stale.
        }
        $provider = (string) $order->get_meta( '_wcpti_payout_provider' );
        $amount = (float) $order->get_meta( '_wcpti_payout_amount' );
        $attempt = max( 1, (int) $order->get_meta( '_wcpti_payout_attempt' ) );
        $order->update_meta_data( '_wcpti_payout_status', 'processing' );
        $order->save();
        // Safety net BEFORE any provider call: if this process dies mid-flight
        // (fatal/timeout), the poll finds the half-done state and resolves it
        // instead of leaving the order stuck in 'processing' forever. The
        // happy paths overwrite this with the normal backoff poll.
        self::schedule( self::HOOK_POLL, $order->get_id(), 600 );
        if ( 'paypal' === $provider ) {
            $client = new WCPTI_PayPal_Payouts_Client();
            $result = $client->create_payout( $order, $amount, $attempt );
            if ( !empty( $result['success'] ) ) {
                if ( !empty( $result['duplicate'] ) && '' === (string) $order->get_meta( '_wcpti_payout_batch_id' ) ) {
                    // PayPal has a batch under our key but we never stored its id
                    // (crashed between call and save). Needs eyes — don't re-key.
                    self::mark_failed( $order, __( 'PayPal reports this payout was already sent, but no batch id is on file. Verify it in your PayPal account before retrying.', 'gyta-buyback' ), true );
                    return;
                }
                if ( !empty( $result['batch_id'] ) ) {
                    $order->update_meta_data( '_wcpti_payout_batch_id', $result['batch_id'] );
                    $order->save();
                }
                self::schedule_poll( $order );
                return;
            }
        } elseif ( 'wise' === $provider ) {
            $client = new WCPTI_Wise_Client();
            // Persist the idempotency key BEFORE the call — a crash between
            // request and response must not be able to double-pay.
            $ctid = (string) $order->get_meta( '_wcpti_wise_ctid' );
            if ( '' === $ctid ) {
                $ctid = wp_generate_uuid4();
                $order->update_meta_data( '_wcpti_wise_ctid', $ctid );
                $order->save();
            }
            $result = $client->create_and_fund_transfer( $order, $amount, $ctid );
            if ( !empty( $result['transfer_id'] ) ) {
                $order->update_meta_data( '_wcpti_wise_transfer_id', $result['transfer_id'] );
                $order->save();
            }
            if ( !empty( $result['success'] ) ) {
                if ( !empty( $result['approval_needed'] ) && 'yes' !== (string) $order->get_meta( '_wcpti_payout_awaiting_approval' ) ) {
                    // 1.6.7: the transfer exists in Wise but the merchant has to
                    // approve it there (UK/EEA accounts). Stay 'processing' so the
                    // poller marks it Paid once Wise sends it, and never re-key.
                    $order->update_meta_data( '_wcpti_payout_awaiting_approval', 'yes' );
                    $order->save();
                    $order->add_order_note( sprintf( 
                        /* translators: %s: link to Wise */
                        __( 'Waiting for your approval in Wise: Wise needs you to approve this payout in your Wise account before it sends the money (Wise requires this for UK and EEA accounts). Approve it here: %s. This order updates to Paid by itself once Wise sends it.', 'gyta-buyback' ),
                        $client->approval_url()
                     ) );
                }
                self::schedule_poll( $order );
                return;
            }
        } else {
            $result = array(
                'error' => __( 'Unknown payout provider.', 'gyta-buyback' ),
            );
        }
        // Failure paths. Transient errors (network) keep the SAME keys and poll
        // — the payout may have gone through; never re-key an ambiguous state.
        $error = ( isset( $result['error'] ) ? $result['error'] : __( 'Unknown error.', 'gyta-buyback' ) );
        if ( !empty( $result['transient'] ) ) {
            $order->add_order_note( sprintf( 
                /* translators: %s: error message */
                __( 'Payout attempt hit a network error (%s) — checking with the provider before anything is resent.', 'gyta-buyback' ),
                $error
             ) );
            self::schedule_poll( $order );
            return;
        }
        self::mark_failed( $order, $error );
    }

    /**
     * Action Scheduler callback: poll the provider for a final state.
     *
     * @param int $order_id Order ID.
     */
    public static function poll_payout( $order_id ) {
        return;
        $order = wc_get_order( $order_id );
        if ( !$order ) {
            return;
        }
        $status = self::status( $order );
        // Self-heal: an order stuck in 'queued' means the process job died
        // before it started (or was never scheduled) — reschedule it.
        if ( 'queued' === $status ) {
            $pending = ( function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( self::HOOK_PROCESS, array($order->get_id()), self::GROUP ) : false );
            if ( false === $pending || null === $pending ) {
                $order->add_order_note( __( 'Queued payout had no pending job — rescheduled automatically.', 'gyta-buyback' ) );
                self::schedule( self::HOOK_PROCESS, $order->get_id(), 0 );
            }
            self::schedule( self::HOOK_POLL, $order->get_id(), 900 );
            // keep watching.
            return;
        }
        if ( !in_array( $status, array('processing', 'unclaimed'), true ) ) {
            return;
            // terminal already — nothing to poll.
        }
        $provider = (string) $order->get_meta( '_wcpti_payout_provider' );
        $state = null;
        if ( 'paypal' === $provider ) {
            $batch_id = (string) $order->get_meta( '_wcpti_payout_batch_id' );
            if ( '' === $batch_id ) {
                // Ambiguous create (crash/network error before an id was
                // stored): nothing to poll — flag for review, never guess.
                self::mark_failed( $order, __( 'The payout attempt did not return a PayPal batch id. Verify in your PayPal account whether it was sent before retrying.', 'gyta-buyback' ), true );
                return;
            }
            $client = new WCPTI_PayPal_Payouts_Client();
            $state = $client->get_payout_status( $batch_id );
            if ( !empty( $state['success'] ) && !empty( $state['item_id'] ) ) {
                // Needed to cancel the item if it ends up unclaimed.
                $order->update_meta_data( '_wcpti_payout_item_id', $state['item_id'] );
                $order->save();
            }
        } elseif ( 'wise' === $provider ) {
            $transfer_id = (string) $order->get_meta( '_wcpti_wise_transfer_id' );
            if ( '' === $transfer_id ) {
                self::mark_failed( $order, __( 'The payout attempt did not return a Wise transfer id. Verify in your Wise account whether it was sent before retrying.', 'gyta-buyback' ), true );
                return;
            }
            $client = new WCPTI_Wise_Client();
            $state = $client->get_transfer_status( $transfer_id );
            if ( !empty( $state['success'] ) && !empty( $state['warn'] ) && 'yes' !== (string) $order->get_meta( '_wcpti_payout_bounce_notified' ) ) {
                $order->update_meta_data( '_wcpti_payout_bounce_notified', 'yes' );
                $order->save();
                $order->add_order_note( $state['warn'] );
            }
        }
        // 30-day hard stop — checked AFTER the provider fetch, so a payout
        // that just resolved is recorded correctly instead of aged out.
        $queued_at = (int) $order->get_meta( '_wcpti_payout_queued_at' );
        $aged_out = $queued_at && time() - $queued_at > self::MAX_AGE;
        if ( empty( $state['success'] ) ) {
            if ( $aged_out ) {
                self::mark_failed( $order, __( 'Gave up checking after 30 days — verify this payout in the provider dashboard before retrying.', 'gyta-buyback' ), true );
                return;
            }
            // Lookup failed (network/API) — keep polling with backoff.
            self::schedule_poll( $order );
            return;
        }
        switch ( $state['state'] ) {
            case 'success':
                self::mark_success( $order, ( isset( $state['txn_id'] ) ? $state['txn_id'] : '' ) );
                break;
            case 'unclaimed':
                if ( 'unclaimed' !== self::status( $order ) ) {
                    $order->update_meta_data( '_wcpti_payout_status', 'unclaimed' );
                    $order->save();
                    $order->add_order_note( __( 'PayPal payout is UNCLAIMED — the customer has no PayPal account for that email. PayPal holds it for 30 days, then returns the money automatically. We keep checking daily.', 'gyta-buyback' ), 1 );
                }
                self::schedule_poll( $order );
                break;
            case 'failed':
                self::mark_failed( $order, sprintf( 
                    /* translators: %s: provider status code */
                    __( 'The provider reported a final failure state (%s). The money was not delivered.', 'gyta-buyback' ),
                    ( isset( $state['raw'] ) ? $state['raw'] : 'failed' )
                 ) );
                break;
            default:
                // still processing.
                if ( $aged_out ) {
                    self::mark_failed( $order, __( 'Still not final after 30 days — verify this payout in the provider dashboard before retrying.', 'gyta-buyback' ), true );
                    return;
                }
                self::schedule_poll( $order );
        }
    }

    /* ───────────────────────── State transitions ───────────────────────── */
    /**
     * Record a confirmed successful payout and optionally auto-complete the order.
     *
     * @param WC_Order $order  Order.
     * @param string   $txn_id Provider transaction id.
     */
    private static function mark_success( $order, $txn_id ) {
        $order->update_meta_data( '_wcpti_payout_status', 'success' );
        $order->update_meta_data( '_wcpti_payout_completed_at', time() );
        if ( '' !== $txn_id ) {
            $order->update_meta_data( '_wcpti_payout_txn_id', $txn_id );
        }
        $order->delete_meta_data( '_wcpti_payout_last_error' );
        $order->delete_meta_data( '_wcpti_payout_needs_review' );
        $order->delete_meta_data( '_wcpti_payout_awaiting_approval' );
        $order->save();
        $amount = (float) $order->get_meta( '_wcpti_payout_amount' );
        // Customer note — auto-emailed by WooCommerce.
        $order->add_order_note( sprintf( 
            /* translators: 1: amount, 2: provider name */
            __( 'Your payout of %1$s has been sent via %2$s. 🎉', 'gyta-buyback' ),
            wp_strip_all_tags( wc_price( $amount, array(
                'currency' => $order->get_currency(),
            ) ) ),
            self::provider_label( (string) $order->get_meta( '_wcpti_payout_provider' ) )
         ), 1 );
        /**
         * Fires when a payout reaches a confirmed SUCCESS state.
         *
         * @param WC_Order $order Order.
         */
        do_action( 'wcpti_payout_succeeded', $order );
        // Optional auto-complete. Loop-safe: the send-on-complete trigger
        // no-ops on orders whose payout status is already 'success'.
        if ( 'no' !== get_option( 'wcpti_settings_payouts_complete_on_success', 'yes' ) && !$order->has_status( 'completed' ) ) {
            $order->update_status( 'completed', __( 'Payout confirmed sent — order completed automatically.', 'gyta-buyback' ) );
        }
    }

    /**
     * Record a failed payout, optionally flagging it for admin review.
     *
     * @param WC_Order $order     Order.
     * @param string   $error     Reason.
     * @param bool     $ambiguous The money MAY have gone out (crash/duplicate/
     *                            timeout) — flags the order so nothing can
     *                            re-key it without explicit admin verification.
     */
    private static function mark_failed( $order, $error, $ambiguous = false ) {
        $order->update_meta_data( '_wcpti_payout_status', 'failed' );
        $order->update_meta_data( '_wcpti_payout_last_error', $error );
        $order->delete_meta_data( '_wcpti_payout_awaiting_approval' );
        if ( $ambiguous ) {
            $order->update_meta_data( '_wcpti_payout_needs_review', 'yes' );
        }
        $order->save();
        $order->add_order_note( sprintf( 
            /* translators: %s: error message */
            __( 'Payout FAILED: %s', 'gyta-buyback' ),
            $error
         ) );
        WCPTI_Logger::error( 'Payout failed for order #' . $order->get_id() . ': ' . $error, 'payout_failed' );
        /**
         * Fires when a payout reaches a FAILED state.
         *
         * @param WC_Order $order Order.
         * @param string   $error Reason.
         */
        do_action( 'wcpti_payout_failed', $order, $error );
    }

    /* ───────────────────────────── Scheduling ──────────────────────────── */
    /**
     * Per-order mutex around the money call. add_option() is INSERT-backed, so
     * a second concurrent claim fails; a crashed holder's stale lock (>10 min)
     * is taken over.
     *
     * @param int $order_id Order id.
     * @return bool Lock acquired?
     */
    private static function acquire_lock( $order_id ) {
        global $wpdb;
        $key = 'wcpti_payout_lock_' . (int) $order_id;
        // A true atomic claim. add_option() is a read-then-write: two concurrent
        // runs can both see "absent" and both proceed, which for a money call
        // means two payouts. A bare INSERT relies on the option_name UNIQUE
        // index and can only succeed once. Errors are suppressed because a
        // duplicate-key failure is the EXPECTED contended path.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $key, (string) time() ) );
        wp_cache_delete( $key, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        if ( $claimed ) {
            return true;
        }
        // Stale lock from a crashed run (>10 min): take it over, again atomically
        // — the WHERE clause means only one racer can win the takeover.
        $cutoff = time() - 600;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $took = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) < %d",
            (string) time(),
            $key,
            $cutoff
        ) );
        wp_cache_delete( $key, 'options' );
        return (bool) $took;
    }

    /**
     * Release the per-order payout lock.
     *
     * @param int $order_id Order id.
     */
    private static function release_lock( $order_id ) {
        delete_option( 'wcpti_payout_lock_' . (int) $order_id );
    }

    /**
     * Schedule (or run synchronously without Action Scheduler) a payout job.
     *
     * @param string $hook     HOOK_PROCESS or HOOK_POLL.
     * @param int    $order_id Order id.
     * @param int    $delay    Delay in seconds (0 = as soon as possible).
     */
    private static function schedule( $hook, $order_id, $delay ) {
        if ( function_exists( 'as_schedule_single_action' ) ) {
            // One pending job per order per hook.
            if ( function_exists( 'as_unschedule_action' ) ) {
                as_unschedule_action( $hook, array($order_id), self::GROUP );
            }
            as_schedule_single_action(
                time() + max( 0, (int) $delay ),
                $hook,
                array($order_id),
                self::GROUP
            );
            return;
        }
        // No Action Scheduler (shouldn't happen — WooCommerce bundles it):
        // run immediate work synchronously; delayed polls can't be scheduled.
        if ( 0 === (int) $delay ) {
            call_user_func( array(__CLASS__, ( self::HOOK_PROCESS === $hook ? 'process_payout' : 'poll_payout' )), $order_id );
        }
    }

    /**
     * Schedule the next status poll with backoff (2m→10m→30m→2h→6h→daily).
     *
     * @param WC_Order $order Order.
     */
    private static function schedule_poll( $order ) {
        $count = (int) $order->get_meta( '_wcpti_payout_poll_count' );
        $order->update_meta_data( '_wcpti_payout_poll_count', $count + 1 );
        $order->save();
        $backoff = self::BACKOFF;
        $delay = ( isset( $backoff[$count] ) ? $backoff[$count] : DAY_IN_SECONDS );
        self::schedule( self::HOOK_POLL, $order->get_id(), $delay );
    }

    /* ─────────────────────────── Admin surface ─────────────────────────── */
    /**
     * Add "Send payout now" to the order-actions dropdown (payable orders only).
     *
     * @param array $actions Registered order actions.
     * @return array
     */
    public static function register_order_action( $actions ) {
        global $theorder;
        if ( $theorder instanceof WC_Order && wcpti_fs()->can_use_premium_code__premium_only() && '' !== self::provider_for_order( $theorder ) && !in_array( self::status( $theorder ), array('queued', 'processing', 'success'), true ) ) {
            $actions['wcpti_send_payout'] = __( '* Send payout now', 'gyta-buyback' );
        }
        return $actions;
    }

    /**
     * Handle the "Send payout now" order action.
     *
     * @param WC_Order $order Order.
     */
    public static function handle_order_action( $order ) {
        if ( !wcpti_fs()->can_use_premium_code__premium_only() || !$order instanceof WC_Order ) {
            return;
        }
        // Never force from here: ambiguous "maybe sent" and unclaimed states
        // get their explicit-confirmation flows on the Payouts tab.
        $status = self::status( $order );
        $result = ( in_array( $status, array('failed', 'unclaimed'), true ) ? self::retry_payout( $order ) : self::queue_payout( $order, 'manual' ) );
        if ( is_wp_error( $result ) ) {
            $order->add_order_note( sprintf( 
                /* translators: %s: error message */
                __( 'Payout not queued: %s', 'gyta-buyback' ),
                $result->get_error_message()
             ) );
        }
    }

    /**
     * Display-only payout status line on the order screen (NO forms/inputs).
     *
     * @param WC_Order $order Order.
     */
    public static function render_status_line( $order ) {
        if ( !$order instanceof WC_Order ) {
            return;
        }
        $status = self::status( $order );
        if ( '' === $status && '' === self::provider_for_order( $order ) ) {
            return;
        }
        $colors = array(
            'success' => '#00a32a',
            'failed'  => '#d63638',
        );
        $color = ( isset( $colors[$status] ) ? $colors[$status] : '#646970' );
        $amount = ( 'success' === $status || in_array( $status, array('queued', 'processing', 'unclaimed'), true ) ? (float) $order->get_meta( '_wcpti_payout_amount' ) : self::payout_amount( $order ) );
        echo '<p class="wcpti-payout-status" style="margin-top:8px;"><strong>' . esc_html__( 'Payout', 'gyta-buyback' ) . ':</strong> ';
        echo '<span style="color:' . esc_attr( $color ) . ';font-weight:600;">' . esc_html( self::status_label( $order ) ) . '</span>';
        if ( self::is_awaiting_wise_approval( $order ) ) {
            $wise = new WCPTI_Wise_Client();
            echo ' (<a href="' . esc_url( $wise->approval_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'approve in Wise', 'gyta-buyback' ) . '</a>)';
        }
        echo ' — ' . esc_html( wp_strip_all_tags( wc_price( $amount, array(
            'currency' => $order->get_currency(),
        ) ) ) );
        $dest = self::masked_destination( $order );
        if ( '' !== $dest ) {
            echo ' → ' . esc_html( $dest );
        }
        $txn = (string) $order->get_meta( '_wcpti_payout_txn_id' );
        if ( '' !== $txn ) {
            echo '<br><span style="color:#646970;font-size:12px;">' . esc_html__( 'Transaction', 'gyta-buyback' ) . ': ' . esc_html( $txn ) . '</span>';
        }
        $err = (string) $order->get_meta( '_wcpti_payout_last_error' );
        if ( 'failed' === $status && '' !== $err ) {
            echo '<br><span style="color:#d63638;font-size:12px;">' . esc_html( $err ) . '</span>';
        }
        echo '</p>';
    }

    /**
     * Is this payout's Wise transfer waiting for the merchant to approve it in Wise?
     *
     * @param WC_Order $order Order.
     * @return bool
     */
    public static function is_awaiting_wise_approval( $order ) {
        return 'processing' === self::status( $order ) && 'yes' === (string) $order->get_meta( '_wcpti_payout_awaiting_approval' );
    }

    /**
     * Human-readable payout status, shared by the order screen and the Payouts tab.
     *
     * @param WC_Order $order Order.
     * @return string
     */
    public static function status_label( $order ) {
        if ( self::is_awaiting_wise_approval( $order ) ) {
            return __( 'Waiting for your approval in Wise', 'gyta-buyback' );
        }
        $labels = array(
            ''           => __( 'Ready to send', 'gyta-buyback' ),
            'queued'     => __( 'Queued', 'gyta-buyback' ),
            'processing' => __( 'Processing', 'gyta-buyback' ),
            'success'    => __( 'Paid', 'gyta-buyback' ),
            'unclaimed'  => __( 'Unclaimed', 'gyta-buyback' ),
            'failed'     => __( 'Failed', 'gyta-buyback' ),
        );
        $status = self::status( $order );
        return ( isset( $labels[$status] ) ? $labels[$status] : $status );
    }

    /**
     * Human-readable provider label.
     *
     * @param string $provider Provider key: 'paypal' | 'wise'.
     * @return string
     */
    public static function provider_label( $provider ) {
        $labels = array(
            'paypal' => __( 'PayPal', 'gyta-buyback' ),
            'wise'   => __( 'Wise', 'gyta-buyback' ),
        );
        return ( isset( $labels[$provider] ) ? $labels[$provider] : $provider );
    }

}
