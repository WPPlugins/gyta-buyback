<?php

/**
 * Payouts dashboard tab (Pro) — queue UI, batch send, retry, accounting CSV.
 *
 * Rendered from admin/dashboard.php under the 'payouts' tab (premium branch;
 * the free plan gets a locked preview there). The payout SETTINGS section on
 * the same tab is settings-driven (settings.php + $tab_sections) and renders
 * above this queue.
 *
 * Order queries are paginated (20/page here, 100/page in the CSV loop) —
 * never `limit => -1`.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Renders the payouts queue UI and handles its batch-send, retry, and CSV-export requests.
 */
class WCPTI_Payouts_Queue {
    const PER_PAGE = 20;

    /**
     * Register the admin-post handlers for batch send, single retry, and CSV export.
     */
    public static function init() {
        add_action( 'admin_post_wcpti_payouts_send', array(__CLASS__, 'handle_batch_send') );
        add_action( 'admin_post_wcpti_payout_retry', array(__CLASS__, 'handle_retry') );
        add_action( 'admin_post_wcpti_export_payouts_csv', array(__CLASS__, 'handle_csv_export') );
    }

    /* ────────────────────────────── Queries ────────────────────────────── */
    /**
     * Orders a provider could pay that haven't been paid yet (paged).
     *
     * ONE query across both payment methods, with every exclusion pushed into
     * the SQL. The old version ran a per-method query and then filtered the
     * *page* in PHP: once a store had 20+ already-paid orders, page 1 filtered
     * down to nothing and the still-payable older orders became unreachable —
     * no page ever showed them.
     *
     * @param int $page 1-based page.
     * @return array{orders: WC_Order[], pages: int}
     */
    public static function get_payable_orders( $page = 1 ) {
        // Only ask for methods whose provider is actually configured; an
        // unconfigured one can never resolve a provider below.
        $methods = array();
        $paypal = new WCPTI_PayPal_Payouts_Client();
        if ( $paypal->is_configured() ) {
            $methods[] = 'wcpti_paypal';
        }
        $wise = new WCPTI_Wise_Client();
        if ( $wise->is_configured() ) {
            $methods[] = 'wcpti_uk_bank_transfer';
        }
        if ( empty( $methods ) ) {
            return array(
                'orders' => array(),
                'pages'  => 0,
            );
        }
        $result = wc_get_orders( array(
            'limit'          => self::PER_PAGE,
            'paged'          => max( 1, (int) $page ),
            'paginate'       => true,
            'type'           => 'shop_order',
            'payment_method' => $methods,
            'status'         => array(
                'wc-on-hold',
                'wc-processing',
                'wc-cust-approved',
                'wc-completed'
            ),
            'orderby'        => 'date',
            'order'          => 'DESC',
            'meta_query'     => array(
                'relation' => 'AND',
                array(
                    'relation' => 'OR',
                    array(
                        'key'     => '_wcpti_payout_status',
                        'compare' => 'NOT EXISTS',
                    ),
                    array(
                        'key'     => '_wcpti_payout_status',
                        'value'   => array(
                            'queued',
                            'processing',
                            'success',
                            'unclaimed'
                        ),
                        'compare' => 'NOT IN',
                    ),
                ),
                array(
                    'relation' => 'OR',
                    array(
                        'key'     => '_wcpti_payout_needs_review',
                        'compare' => 'NOT EXISTS',
                    ),
                    array(
                        'key'     => '_wcpti_payout_needs_review',
                        'value'   => 'yes',
                        'compare' => '!=',
                    ),
                ),
            ),
        ) );
        $orders = array();
        foreach ( $result->orders as $order ) {
            // Residual per-order check: the destination details (PayPal address /
            // Wise recipient) still have to be present and valid.
            if ( '' === WCPTI_Payouts::provider_for_order( $order ) ) {
                continue;
            }
            $orders[] = $order;
        }
        return array(
            'orders' => $orders,
            'pages'  => (int) $result->max_num_pages,
        );
    }

    /**
     * Orders with any payout history (paged).
     *
     * @param int $page 1-based page.
     * @return array{orders: WC_Order[], pages: int}
     */
    public static function get_recent_payouts( $page = 1 ) {
        $result = wc_get_orders( array(
            'limit'      => self::PER_PAGE,
            'paged'      => max( 1, (int) $page ),
            'paginate'   => true,
            'type'       => 'shop_order',
            'orderby'    => 'date',
            'order'      => 'DESC',
            'meta_query' => array(
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                array(
                    'key'     => '_wcpti_payout_status',
                    'compare' => 'EXISTS',
                ),
            ),
        ) );
        return array(
            'orders' => $result->orders,
            'pages'  => (int) $result->max_num_pages,
        );
    }

    /* ─────────────────────────────── Page ──────────────────────────────── */
    /**
     * Render the full payouts tab body: result/sandbox banners, then the
     * "Ready to pay", "Recent payouts", and accounting-export sections.
     */
    public static function render_page() {
        $paypal = new WCPTI_PayPal_Payouts_Client();
        $wise = new WCPTI_Wise_Client();
        // Result banner after a batch send / retry redirect.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only counters from our own redirect.
        if ( isset( $_GET['wcpti_payouts_queued'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html( sprintf( 
                /* translators: 1: queued count, 2: skipped count */
                __( '%1$d payout(s) queued, %2$d skipped.', 'gyta-buyback' ),
                (int) $_GET['wcpti_payouts_queued'],
                ( isset( $_GET['wcpti_payouts_skipped'] ) ? (int) $_GET['wcpti_payouts_skipped'] : 0 )
             ) ) . '</strong> ' . esc_html__( 'Queued payouts are sent by the background scheduler within a minute.', 'gyta-buyback' ) . '</p></div>';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        // Sandbox banners.
        if ( $paypal->is_configured() && $paypal->is_sandbox() ) {
            echo '<div class="notice notice-warning inline"><p><strong>⚠️ ' . esc_html__( 'PayPal SANDBOX mode', 'gyta-buyback' ) . '</strong> — ' . esc_html__( 'payouts are test transactions. Switch off Sandbox below for real money.', 'gyta-buyback' ) . '</p></div>';
        }
        if ( $wise->is_configured() && $wise->is_sandbox() ) {
            echo '<div class="notice notice-warning inline"><p><strong>⚠️ ' . esc_html__( 'Wise SANDBOX mode', 'gyta-buyback' ) . '</strong> — ' . esc_html__( 'payouts are test transactions. Switch off Sandbox below for real money.', 'gyta-buyback' ) . '</p></div>';
        }
        if ( !$paypal->is_configured() && !$wise->is_configured() ) {
            echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Connect PayPal Payouts or Wise in the settings above, and eligible orders will appear here ready to pay in one click.', 'gyta-buyback' ) . '</p></div>';
        }
        self::render_ready_table();
        self::render_recent_table();
        self::render_export_form();
    }

    /**
     * Prev/next pager links for a queue table.
     *
     * @param string $param GET param name ('pp' payable / 'rp' recent).
     * @param int    $page  Current page.
     * @param int    $pages Total pages (from the paginated query).
     */
    private static function render_pager( $param, $page, $pages ) {
        if ( $page <= 1 && $pages <= 1 ) {
            return;
        }
        $more = $page < $pages;
        $base = admin_url( 'admin.php?page=wcpti-menu&tab=payouts' );
        echo '<p class="wcpti-payouts-pager">';
        if ( $page > 1 ) {
            echo '<a class="button button-small" href="' . esc_url( add_query_arg( $param, $page - 1, $base ) ) . '">&larr; ' . esc_html__( 'Newer', 'gyta-buyback' ) . '</a> ';
        }
        if ( $more ) {
            echo '<a class="button button-small" href="' . esc_url( add_query_arg( $param, $page + 1, $base ) ) . '">' . esc_html__( 'Older', 'gyta-buyback' ) . ' &rarr;</a>';
        }
        echo '</p>';
    }

    /** "Ready to pay" — checkbox rows + batch send. */
    private static function render_ready_table() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging.
        $page = ( isset( $_GET['pp'] ) ? max( 1, (int) $_GET['pp'] ) : 1 );
        $result = self::get_payable_orders( $page );
        $orders = $result['orders'];
        $pages = $result['pages'];
        echo '<h2 style="margin-top:24px;">' . esc_html__( 'Ready to pay', 'gyta-buyback' ) . '</h2>';
        if ( empty( $orders ) ) {
            echo '<p style="color:#646970;">' . esc_html__( 'No orders are waiting for a payout right now.', 'gyta-buyback' ) . '</p>';
            self::render_pager( 'pp', $page, $pages );
            return;
        }
        ?>
		<form method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>"
			onsubmit="var n=this.querySelectorAll('input[name=\'order_ids[]\']:checked').length; if(!n){alert('<?php 
        echo esc_js( __( 'Select at least one order.', 'gyta-buyback' ) );
        ?>');return false;} var t=0; this.querySelectorAll('input[name=\'order_ids[]\']:checked').forEach(function(c){t+=parseFloat(c.dataset.amount||0);}); return confirm('<?php 
        echo esc_js( __( 'Send REAL money for the selected orders?', 'gyta-buyback' ) );
        ?>\n' + n + ' <?php 
        echo esc_js( __( 'payout(s), total', 'gyta-buyback' ) );
        ?> ' + t.toFixed(2));">
			<?php 
        wp_nonce_field( 'wcpti_payouts_send', 'wcpti_payouts_nonce' );
        ?>
			<input type="hidden" name="action" value="wcpti_payouts_send">
			<table class="widefat striped">
				<thead><tr>
					<th style="width:28px;"><input type="checkbox" onclick="this.closest('table').querySelectorAll('tbody input[type=checkbox]').forEach(c=>c.checked=this.checked);"></th>
					<th><?php 
        esc_html_e( 'Order', 'gyta-buyback' );
        ?></th>
					<th><?php 
        esc_html_e( 'Date', 'gyta-buyback' );
        ?></th>
					<th><?php 
        esc_html_e( 'Status', 'gyta-buyback' );
        ?></th>
					<th><?php 
        esc_html_e( 'Customer', 'gyta-buyback' );
        ?></th>
					<th><?php 
        esc_html_e( 'Provider', 'gyta-buyback' );
        ?></th>
					<th><?php 
        esc_html_e( 'Destination', 'gyta-buyback' );
        ?></th>
					<th><?php 
        esc_html_e( 'Payout', 'gyta-buyback' );
        ?></th>
				</tr></thead>
				<tbody>
				<?php 
        foreach ( $orders as $order ) {
            $amount = WCPTI_Payouts::payout_amount( $order );
            $state = WCPTI_Payouts::status( $order );
            ?>
					<tr>
						<td><input type="checkbox" name="order_ids[]" value="<?php 
            echo esc_attr( (string) $order->get_id() );
            ?>" data-amount="<?php 
            echo esc_attr( number_format(
                $amount,
                2,
                '.',
                ''
            ) );
            ?>"></td>
						<td><a href="<?php 
            echo esc_url( $order->get_edit_order_url() );
            ?>">#<?php 
            echo esc_html( $order->get_order_number() );
            ?></a>
							<?php 
            if ( 'failed' === $state ) {
                ?>
								<span style="color:#d63638;font-size:11px;font-weight:600;"><?php 
                esc_html_e( 'FAILED — resending re-keys', 'gyta-buyback' );
                ?></span>
							<?php 
            }
            ?>
						</td>
						<td><?php 
            echo esc_html( ( $order->get_date_created() ? $order->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '—' ) );
            ?></td>
						<td><?php 
            echo esc_html( wc_get_order_status_name( $order->get_status() ) );
            ?></td>
						<td><?php 
            echo esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) );
            ?></td>
						<td><?php 
            echo esc_html( WCPTI_Payouts::provider_label( WCPTI_Payouts::provider_for_order( $order ) ) );
            ?></td>
						<td><?php 
            echo esc_html( WCPTI_Payouts::masked_destination( $order ) );
            ?></td>
						<td><strong><?php 
            echo wp_kses_post( wc_price( $amount, array(
                'currency' => $order->get_currency(),
            ) ) );
            ?></strong></td>
					</tr>
				<?php 
        }
        ?>
				</tbody>
			</table>
			<p class="submit">
				<button type="submit" class="button button-primary"><?php 
        esc_html_e( 'Send selected payouts', 'gyta-buyback' );
        ?></button>
			</p>
		</form>
		<?php 
        self::render_pager( 'pp', $page, $pages );
    }

    /** "Recent payouts" — status history + retry. */
    private static function render_recent_table() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging.
        $page = ( isset( $_GET['rp'] ) ? max( 1, (int) $_GET['rp'] ) : 1 );
        $result = self::get_recent_payouts( $page );
        $orders = $result['orders'];
        $pages = $result['pages'];
        if ( empty( $orders ) && 1 === $page ) {
            return;
        }
        echo '<h2 style="margin-top:8px;">' . esc_html__( 'Recent payouts', 'gyta-buyback' ) . '</h2>';
        $labels = array(
            'queued'     => __( 'Queued', 'gyta-buyback' ),
            'processing' => __( 'Processing', 'gyta-buyback' ),
            'success'    => __( 'Paid', 'gyta-buyback' ),
            'unclaimed'  => __( 'Unclaimed', 'gyta-buyback' ),
            'failed'     => __( 'Failed', 'gyta-buyback' ),
        );
        ?>
		<table class="widefat striped">
			<thead><tr>
				<th><?php 
        esc_html_e( 'Order', 'gyta-buyback' );
        ?></th>
				<th><?php 
        esc_html_e( 'Provider', 'gyta-buyback' );
        ?></th>
				<th><?php 
        esc_html_e( 'Destination', 'gyta-buyback' );
        ?></th>
				<th><?php 
        esc_html_e( 'Amount', 'gyta-buyback' );
        ?></th>
				<th><?php 
        esc_html_e( 'Status', 'gyta-buyback' );
        ?></th>
				<th><?php 
        esc_html_e( 'Transaction', 'gyta-buyback' );
        ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php 
        foreach ( $orders as $order ) {
            $state = WCPTI_Payouts::status( $order );
            $color = ( 'success' === $state ? '#00a32a' : (( 'failed' === $state ? '#d63638' : '#646970' )) );
            ?>
				<tr>
					<td><a href="<?php 
            echo esc_url( $order->get_edit_order_url() );
            ?>">#<?php 
            echo esc_html( $order->get_order_number() );
            ?></a></td>
					<td><?php 
            echo esc_html( WCPTI_Payouts::provider_label( (string) $order->get_meta( '_wcpti_payout_provider' ) ) );
            ?></td>
					<td><?php 
            echo esc_html( WCPTI_Payouts::masked_destination( $order ) );
            ?></td>
					<td><?php 
            echo wp_kses_post( wc_price( (float) $order->get_meta( '_wcpti_payout_amount' ), array(
                'currency' => $order->get_currency(),
            ) ) );
            ?></td>
					<td><span style="color:<?php 
            echo esc_attr( $color );
            ?>;font-weight:600;"><?php 
            echo esc_html( ( isset( $labels[$state] ) ? $labels[$state] : $state ) );
            ?></span></td>
					<td><?php 
            echo esc_html( (string) $order->get_meta( '_wcpti_payout_txn_id' ) );
            ?></td>
					<td>
						<?php 
            if ( in_array( $state, array('failed', 'unclaimed'), true ) ) {
                $needs_review = 'yes' === (string) $order->get_meta( '_wcpti_payout_needs_review' );
                $retry_args = array(
                    'action'   => 'wcpti_payout_retry',
                    'order_id' => $order->get_id(),
                );
                if ( $needs_review ) {
                    $retry_args['force'] = 1;
                }
                if ( 'unclaimed' === $state ) {
                    $confirm = __( 'This money is CLAIMABLE at PayPal. It will be CANCELLED there first, then resent — continue?', 'gyta-buyback' );
                    $label = __( 'Cancel & resend', 'gyta-buyback' );
                } elseif ( $needs_review ) {
                    /* translators: %s: last recorded payout error */
                    $confirm = sprintf( __( 'This payout MAY ALREADY HAVE BEEN SENT: "%s". Only continue if you have verified in the provider dashboard that the money did NOT go out. Resend under a new key?', 'gyta-buyback' ), (string) $order->get_meta( '_wcpti_payout_last_error' ) );
                    $label = __( 'Verify & retry', 'gyta-buyback' );
                } else {
                    $confirm = __( 'Retry this payout under a NEW idempotency key?', 'gyta-buyback' );
                    $label = __( 'Retry', 'gyta-buyback' );
                }
                ?>
							<a class="button button-small" href="<?php 
                echo esc_url( wp_nonce_url( add_query_arg( $retry_args, admin_url( 'admin-post.php' ) ), 'wcpti_payout_retry_' . $order->get_id(), 'wcpti_retry_nonce' ) );
                ?>"
								onclick="return confirm('<?php 
                echo esc_js( $confirm );
                ?>');">
								<?php 
                echo esc_html( $label );
                ?>
							</a>
						<?php 
            }
            ?>
					</td>
				</tr>
			<?php 
        }
        ?>
			</tbody>
		</table>
		<?php 
        self::render_pager( 'rp', $page, $pages );
    }

    /** Accounting CSV export form. */
    private static function render_export_form() {
        ?>
		<h2 style="margin-top:24px;"><?php 
        esc_html_e( 'Accounting export', 'gyta-buyback' );
        ?></h2>
		<p style="color:#646970;margin-top:0;"><?php 
        esc_html_e( 'Download payout history as a QuickBooks-friendly CSV for your bookkeeper.', 'gyta-buyback' );
        ?></p>
		<form method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
			<?php 
        wp_nonce_field( 'wcpti_export_payouts', 'wcpti_export_nonce' );
        ?>
			<input type="hidden" name="action" value="wcpti_export_payouts_csv">
			<label><?php 
        esc_html_e( 'From', 'gyta-buyback' );
        ?> <input type="date" name="date_from"></label>
			<label><?php 
        esc_html_e( 'To', 'gyta-buyback' );
        ?> <input type="date" name="date_to"></label>
			<label><input type="checkbox" name="paid_only" value="1" checked> <?php 
        esc_html_e( 'Paid only', 'gyta-buyback' );
        ?></label>
			<button type="submit" class="button"><?php 
        esc_html_e( 'Download CSV', 'gyta-buyback' );
        ?></button>
			<span style="flex-basis:100%;color:#646970;font-size:12px;">
				<?php 
        esc_html_e( 'With "Paid only" ticked the dates filter on the payout date — the same date the CSV\'s Date column shows. Untick it and they filter on the order date instead, since unpaid rows have no payout date yet.', 'gyta-buyback' );
        ?>
			</span>
		</form>
		<?php 
    }

    /* ────────────────────────────── Handlers ───────────────────────────── */
    /** Batch send: queue each selected order. */
    public static function handle_batch_send() {
        if ( !current_user_can( 'manage_options' ) || !check_admin_referer( 'wcpti_payouts_send', 'wcpti_payouts_nonce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
        }
        wp_die( esc_html__( 'Payouts are a Pro feature.', 'gyta-buyback' ), 403 );
        $order_ids = ( isset( $_POST['order_ids'] ) ? array_map( 'intval', (array) $_POST['order_ids'] ) : array() );
        $queued = 0;
        $skipped = 0;
        foreach ( $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( !$order ) {
                ++$skipped;
                continue;
            }
            $result = ( in_array( WCPTI_Payouts::status( $order ), array('failed', 'unclaimed'), true ) ? WCPTI_Payouts::retry_payout( $order ) : WCPTI_Payouts::queue_payout( $order, 'batch' ) );
            if ( is_wp_error( $result ) ) {
                ++$skipped;
            } else {
                ++$queued;
            }
        }
        wp_safe_redirect( add_query_arg( array(
            'wcpti_payouts_queued'  => $queued,
            'wcpti_payouts_skipped' => $skipped,
        ), admin_url( 'admin.php?page=wcpti-menu&tab=payouts' ) ) );
        exit;
    }

    /** Single-order retry (from the Recent payouts table). */
    public static function handle_retry() {
        $order_id = ( isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0 );
        if ( !current_user_can( 'manage_options' ) || !check_admin_referer( 'wcpti_payout_retry_' . $order_id, 'wcpti_retry_nonce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
        }
        wp_die( esc_html__( 'Payouts are a Pro feature.', 'gyta-buyback' ), 403 );
        // force=1 only comes from the "Verify & retry" link, whose confirm makes
        // the admin attest they verified the money was NOT sent.
        $force = !empty( $_GET['force'] );
        $order = wc_get_order( $order_id );
        $queued = 0;
        if ( $order && !is_wp_error( WCPTI_Payouts::retry_payout( $order, $force ) ) ) {
            $queued = 1;
        }
        wp_safe_redirect( add_query_arg( array(
            'wcpti_payouts_queued'  => $queued,
            'wcpti_payouts_skipped' => 1 - $queued,
        ), admin_url( 'admin.php?page=wcpti-menu&tab=payouts' ) ) );
        exit;
    }

    /**
     * Guard a CSV cell against formula injection (Excel/Sheets execute cells
     * starting with = + - @) by prefixing a single quote.
     *
     * @param mixed $value Cell value.
     * @return string
     */
    public static function csv_safe( $value ) {
        $value = (string) $value;
        if ( '' !== $value && in_array( $value[0], array(
            '=',
            '+',
            '-',
            '@'
        ), true ) ) {
            return "'" . $value;
        }
        return $value;
    }

    /** Stream the accounting CSV. */
    public static function handle_csv_export() {
        if ( !current_user_can( 'manage_options' ) || !check_admin_referer( 'wcpti_export_payouts', 'wcpti_export_nonce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
        }
        wp_die( esc_html__( 'Payouts are a Pro feature.', 'gyta-buyback' ), 403 );
        $date_from = ( isset( $_POST['date_from'] ) ? sanitize_text_field( wp_unslash( $_POST['date_from'] ) ) : '' );
        $date_to = ( isset( $_POST['date_to'] ) ? sanitize_text_field( wp_unslash( $_POST['date_to'] ) ) : '' );
        $paid_only = !empty( $_POST['paid_only'] );
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=trade-in-payouts.csv' );
        $out = fopen( 'php://output', 'w' );
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- streaming CSV to php://output, not a filesystem write.
        fputcsv(
            $out,
            array(
                'Date',
                'RefNumber',
                'Payee',
                'Account',
                'Method',
                'Destination',
                'Amount',
                'Currency',
                'Status',
                'TransactionID',
                'Memo',
                'VATMarginScheme'
            ),
            ',',
            '"',
            '\\'
        );
        $page = 1;
        do {
            $args = array(
                'limit'      => 100,
                'paged'      => $page,
                'type'       => 'shop_order',
                'orderby'    => 'ID',
                'order'      => 'ASC',
                'meta_query' => array(
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    ( $paid_only ? array(
                        'key'   => '_wcpti_payout_status',
                        'value' => 'success',
                    ) : array(
                        'key'     => '_wcpti_payout_status',
                        'compare' => 'EXISTS',
                    ) ),
                ),
            );
            if ( $date_from || $date_to ) {
                // Filter on the SAME date the Date column prints. For paid rows that
                // is _wcpti_payout_completed_at, and a trade-in is ordered days or
                // weeks before it is paid — so filtering on date_created returned a
                // month's ORDERS, not a month's PAYOUTS: rows dated outside the range
                // were included and payouts actually made inside it were missed.
                // Unpaid rows have no payout timestamp, so they keep using date_created.
                if ( $paid_only ) {
                    $from_ts = ( $date_from ? strtotime( $date_from . ' 00:00:00' ) : 0 );
                    $to_ts = ( $date_to ? strtotime( $date_to . ' 23:59:59' ) : time() );
                    $args['meta_query'][] = array(
                        'key'     => '_wcpti_payout_completed_at',
                        'value'   => array($from_ts, $to_ts),
                        'compare' => 'BETWEEN',
                        'type'    => 'NUMERIC',
                    );
                } else {
                    $args['date_created'] = (( $date_from ? $date_from : '1970-01-01' )) . '...' . (( $date_to ? $date_to : gmdate( 'Y-m-d' ) ));
                }
            }
            $orders = wc_get_orders( $args );
            $order_count = count( $orders );
            foreach ( $orders as $order ) {
                $items = array();
                $vat = '';
                foreach ( $order->get_items() as $item ) {
                    $line = $item->get_name();
                    // Stable key with a fallback to the pre-1.6.1 translated keys.
                    $cond = ( function_exists( 'wcpti_item_device_meta' ) ? wcpti_item_device_meta( $item, 'condition' ) : '' );
                    if ( !$cond ) {
                        $cond = $item->get_meta( __( 'Condition assessment', 'gyta-buyback' ) );
                    }
                    if ( $cond ) {
                        $line .= ' (' . $cond . ')';
                    }
                    $items[] = $line;
                    if ( '' === $vat && $item->get_meta( '_wcpti_vat_margin' ) ) {
                        $vat = 'yes';
                    }
                }
                $paid_at = (int) $order->get_meta( '_wcpti_payout_completed_at' );
                $date = ( $paid_at ? gmdate( 'Y-m-d', $paid_at ) : (( $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : '' )) );
                // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- streaming CSV to php://output, not a filesystem write.
                fputcsv(
                    $out,
                    array_map( array(__CLASS__, 'csv_safe'), array(
                        $date,
                        $order->get_order_number(),
                        trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
                        'Trade-in Purchases',
                        WCPTI_Payouts::provider_label( (string) $order->get_meta( '_wcpti_payout_provider' ) ),
                        WCPTI_Payouts::masked_destination( $order ),
                        number_format(
                            (float) $order->get_meta( '_wcpti_payout_amount' ),
                            2,
                            '.',
                            ''
                        ),
                        $order->get_currency(),
                        (string) $order->get_meta( '_wcpti_payout_status' ),
                        (string) $order->get_meta( '_wcpti_payout_txn_id' ),
                        implode( '; ', $items ),
                        $vat
                    ) ),
                    ',',
                    '"',
                    '\\'
                );
            }
            ++$page;
        } while ( 100 === $order_count );
        fclose( $out );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

}
