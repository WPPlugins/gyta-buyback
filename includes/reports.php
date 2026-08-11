<?php // phpcs:ignore WordPress.Files.FileName -- legacy filename predates WPCS adoption; renaming breaks require paths in shipped zips.
/**
 * Phase 3 — Buyback reporting.
 *
 * Answers the operational question native WooCommerce reports can't (they treat
 * trade-in payouts as sales revenue): how much have I paid out, how much do I
 * still owe, and how many devices are received but not yet paid?
 *
 * Read-only aggregation over trade-in orders. In buyback mode every order is a
 * trade-in; in dual mode we filter by the `_wcpti_is_tradein` flag. Premium.
 *
 * @package GytaBuyback
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aggregated buyback reporting: payout totals, backlog, and resale margin.
 *
 * Pure read-side aggregation over orders and products, cached in transients;
 * rendered by the premium dashboard Reports tab and the accounting CSV export.
 */
class WCPTI_Reports {

	/** Statuses that represent money still owed (received/open, not yet paid). */
	const PENDING_STATUSES = array( 'on-hold', 'wait-cust-app', 'cust-approved', 'processing' );

	/** Statuses that mean "device is here, awaiting our action". */
	const AWAITING_STATUSES = array( 'on-hold', 'wait-cust-app' );

	/**
	 * Aggregate trade-in orders into the figures the report shows.
	 *
	 * @return array
	 */
	public static function get_stats() {
		return self::cached( 'stats', array( __CLASS__, 'compute_stats' ) );
	}

	/**
	 * Uncached aggregation (see get_stats).
	 *
	 * @return array
	 */
	public static function compute_stats() {
		$stats = array(
			'paid_total'     => 0.0,
			'paid_count'     => 0,
			'pending_total'  => 0.0,
			'pending_count'  => 0,
			'awaiting_count' => 0,
			'auto_paid'      => 0,
			'by_status'      => array(),
		);

		// Paged accumulation — never load every order into memory at once.
		$page = 1;
		do {
			$args = array(
				'limit'   => 100,
				'paged'   => $page,
				'type'    => 'shop_order',
				// Stable sort. Paging by date alone has no deterministic order for
				// rows sharing a created-at second, so across LIMIT/OFFSET an order
				// could be counted on two pages or skipped entirely — in the very
				// figures a merchant reconciles against.
				'orderby' => 'ID',
				'order'   => 'ASC',
				// The block checkout creates a wc-checkout-draft the moment a
				// logged-in shopper opens checkout, so every abandoned checkout was
				// landing in these totals as a real money row.
				'status'  => array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
			);
			// In dual/net mode, scope to flagged trade-in orders only. In
			// buyback mode every order is a trade-in (older orders predate the
			// flag), so we count them all.
			if ( 'buyback' !== wcpti_store_mode() ) {
				$args['meta_key']   = '_wcpti_is_tradein'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				$args['meta_value'] = 'yes';               // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			}
			$orders = wc_get_orders( $args );

			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				$status = $order->get_status();
				$total  = (float) $order->get_total();

				if ( ! isset( $stats['by_status'][ $status ] ) ) {
					$stats['by_status'][ $status ] = array(
						'count' => 0,
						'total' => 0.0,
					);
				}
				++$stats['by_status'][ $status ]['count'];
				$stats['by_status'][ $status ]['total'] += $total;

				if ( 'completed' === $status ) {
					$stats['paid_total'] += $total;
					++$stats['paid_count'];
				} elseif ( in_array( $status, self::PENDING_STATUSES, true ) ) {
					$stats['pending_total'] += $total;
					++$stats['pending_count'];
				}
				if ( in_array( $status, self::AWAITING_STATUSES, true ) ) {
					++$stats['awaiting_count'];
				}
				if ( 'success' === (string) $order->get_meta( '_wcpti_payout_status' ) ) {
					++$stats['auto_paid'];
				}
			}
			++$page;
			$batch = count( $orders );
		} while ( 100 === $batch );

		return $stats;
	}

	/**
	 * Resale margin figures: inventory at cost + realized margin from the
	 * per-line cost snapshots (_wcpti_cost, written at sale time).
	 *
	 * @return array
	 */
	public static function get_margin_stats() {
		return self::cached( 'margin', array( __CLASS__, 'compute_margin_stats' ) );
	}

	/**
	 * Uncached margin aggregation (see get_margin_stats).
	 *
	 * @return array
	 */
	public static function compute_margin_stats() {
		$stats = array(
			'inventory_cost'  => 0.0,
			'inventory_units' => 0,
			'realized_rev'    => 0.0,
			'realized_cost'   => 0.0,
			'by_product'      => array(), // pid => { name, condition, cost, stock, sold, revenue, margin, vat }.
		);

		// Inventory: every product carrying a trade-in cost basis.
		$page = 1;
		do {
			$ids = get_posts( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- admin-side report aggregation; paginated, id-only, cached in a transient.
				array(
					'post_type'      => 'product',
					'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
					'posts_per_page' => 100,
					'paged'          => $page,
					'fields'         => 'ids',
					'meta_key'       => '_wcpti_cost', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				) 
			);
			foreach ( $ids as $pid ) {
				$product = wc_get_product( $pid );
				if ( ! $product ) {
					continue;
				}
				$cost                        = (float) $product->get_meta( '_wcpti_cost' );
				$stock                       = max( 0, (int) $product->get_stock_quantity() );
				$stats['inventory_cost']    += $cost * $stock;
				$stats['inventory_units']   += $stock;
				$stats['by_product'][ $pid ] = array(
					'name'      => $product->get_name(),
					'condition' => (string) $product->get_meta( '_wcpti_condition' ),
					'cost'      => $cost,
					'stock'     => $stock,
					'sold'      => 0,
					'revenue'   => 0.0,
					'margin'    => 0.0,
					'vat'       => 'yes' === $product->get_meta( '_wcpti_vat_margin_scheme' ),
				);
			}
			++$page;
			$batch = count( $ids );
		} while ( 100 === $batch );

		// Realized margin: paid sales whose lines carry a cost snapshot.
		$page = 1;
		do {
			$orders = wc_get_orders(
				array(
					'limit'        => 100,
					'paged'        => $page,
					'type'         => 'shop_order',
					'status'       => array( 'wc-processing', 'wc-completed' ),
					// Bounded window — without it this walks EVERY paid order the
					// store has ever taken, which on an established shop means
					// thousands of order + item-meta reads per report render.
					'date_created' => '>=' . gmdate( 'Y-m-d', time() - self::margin_window_days() * DAY_IN_SECONDS ),
				) 
			);
			foreach ( $orders as $order ) {
				foreach ( $order->get_items() as $item ) {
					$cost = $item->get_meta( '_wcpti_cost' );
					if ( '' === $cost || null === $cost || false === $cost ) {
						continue;
					}
					$qty = max( 1, (int) $item->get_quantity() );
					// Net of refunds. get_total() is what was CHARGED, so a resale that
					// was refunded still counted as earned and inflated the one figure a
					// merchant uses to decide what a device is worth buying.
					// get_total_refunded_for_item() returns a positive amount.
					$revenue                 = (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item->get_id() );
					$lcost                   = (float) $cost * $qty;
					$stats['realized_rev']  += $revenue;
					$stats['realized_cost'] += $lcost;
					$pid                     = (int) $item->get_product_id();
					if ( isset( $stats['by_product'][ $pid ] ) ) {
						$stats['by_product'][ $pid ]['sold']    += $qty;
						$stats['by_product'][ $pid ]['revenue'] += $revenue;
						$stats['by_product'][ $pid ]['margin']  += $revenue - $lcost;
					}
				}
			}
			++$page;
			$batch = count( $orders );
		} while ( 100 === $batch );

		return $stats;
	}

	/* ───────────────────────────── Caching ───────────────────────────── */

	/** Cache lifetime for both report aggregates. */
	const CACHE_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Realized-margin lookback window.
	 *
	 * @return int How far back realized margin is computed, in days.
	 */
	public static function margin_window_days() {
		/**
		 * Filter the realized-margin lookback window.
		 *
		 * @param int $days Days (default 365).
		 */
		return max( 1, (int) apply_filters( 'wcpti_margin_window_days', 365 ) );
	}

	/**
	 * Memoize an aggregate in a transient.
	 *
	 * Both aggregations page through every order in the store; re-running them
	 * on each admin page load made the reports tab time out on large shops.
	 * The figures are operational, not financial-close, so a 15-minute stale
	 * window is fine — and any order status change busts it immediately.
	 *
	 * @param string   $slug    Cache slug.
	 * @param callable $compute Producer.
	 * @return array
	 */
	private static function cached( $slug, $compute ) {
		// Store mode decides which orders are counted, so it is part of the key.
		$key    = 'wcpti_report_' . $slug . '_' . wcpti_store_mode();
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$stats = call_user_func( $compute );
		set_transient( $key, $stats, self::CACHE_TTL );
		return $stats;
	}

	/** Drop both aggregates (all store modes — the mode itself can change). */
	public static function flush_cache() {
		foreach ( array( 'buyback', 'dual', 'net' ) as $mode ) {
			delete_transient( 'wcpti_report_stats_' . $mode );
			delete_transient( 'wcpti_report_margin_' . $mode );
		}
	}

	/**
	 * Render the report tab.
	 */
	public static function render_page() {
		$stats = self::get_stats();

		$paid_sub = sprintf(
			/* translators: %d: number of completed orders */
			_n( '%d completed order', '%d completed orders', $stats['paid_count'], 'gyta-buyback' ),
			$stats['paid_count']
		);
		if ( $stats['auto_paid'] > 0 ) {
			$paid_sub .= ' · ' . sprintf(
				/* translators: %d: number of payouts sent by the payout engine */
				_n( '%d sent automatically', '%d sent automatically', $stats['auto_paid'], 'gyta-buyback' ),
				$stats['auto_paid']
			);
		}
		$cards = array(
			array(
				'label' => __( 'Total paid out', 'gyta-buyback' ),
				'value' => wc_price( $stats['paid_total'] ),
				'sub'   => $paid_sub,
			),
			array(
				'label' => __( 'Pending payouts (owed)', 'gyta-buyback' ),
				'value' => wc_price( $stats['pending_total'] ),
				/* translators: %d: number of open orders */
				'sub'   => sprintf( _n( '%d open order', '%d open orders', $stats['pending_count'], 'gyta-buyback' ), $stats['pending_count'] ),
			),
			array(
				'label' => __( 'Devices awaiting action', 'gyta-buyback' ),
				'value' => esc_html( $stats['awaiting_count'] ),
				'sub'   => __( 'received / awaiting approval', 'gyta-buyback' ),
			),
		);

		echo '<h2>' . esc_html__( 'Buyback Reports', 'gyta-buyback' ) . '</h2>';
		echo '<p style="color:#646970;">' . esc_html__( 'Trade-in payouts are not sales — native WooCommerce reports count them as revenue. Use these figures instead.', 'gyta-buyback' ) . '</p>';

		echo '<div style="display:flex;gap:16px;flex-wrap:wrap;margin:16px 0;">';
		foreach ( $cards as $card ) {
			echo '<div style="flex:1;min-width:180px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;">';
			echo '<div style="color:#646970;font-size:13px;">' . esc_html( $card['label'] ) . '</div>';
			echo '<div style="font-size:24px;font-weight:600;margin:6px 0;">' . wp_kses_post( $card['value'] ) . '</div>';
			echo '<div style="color:#8c8f94;font-size:12px;">' . esc_html( $card['sub'] ) . '</div>';
			echo '</div>';
		}
		echo '</div>';

		echo '<h3>' . esc_html__( 'By status', 'gyta-buyback' ) . '</h3>';
		echo '<table class="widefat striped" style="max-width:560px;">';
		echo '<thead><tr><th>' . esc_html__( 'Status', 'gyta-buyback' ) . '</th><th>' . esc_html__( 'Orders', 'gyta-buyback' ) . '</th><th>' . esc_html__( 'Total', 'gyta-buyback' ) . '</th></tr></thead><tbody>';

		if ( empty( $stats['by_status'] ) ) {
			echo '<tr><td colspan="3" style="text-align:center;color:#999;padding:16px;">' . esc_html__( 'No trade-in orders yet.', 'gyta-buyback' ) . '</td></tr>';
		} else {
			ksort( $stats['by_status'] );
			foreach ( $stats['by_status'] as $status => $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( wc_get_order_status_name( $status ) ) . '</td>';
				echo '<td>' . esc_html( $row['count'] ) . '</td>';
				echo '<td>' . wp_kses_post( wc_price( $row['total'] ) ) . '</td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table>';

		self::render_margin_section();
	}

	/** Resale-margin cards + per-device table. */
	private static function render_margin_section() {
		$margin = self::get_margin_stats();

		echo '<h3 style="margin-top:28px;">' . esc_html__( 'Resale margin', 'gyta-buyback' ) . '</h3>';

		if ( empty( $margin['by_product'] ) ) {
			echo '<p style="color:#646970;">'
				. esc_html__( 'No resale stock yet. Open a received trade-in order and run the "Convert trade-in to resale stock" order action — cost, stock, and margins show up here.', 'gyta-buyback' )
				. '</p>';
			return;
		}

		$realized = $margin['realized_rev'] - $margin['realized_cost'];
		$cards    = array(
			array(
				'label' => __( 'Resale inventory (at cost)', 'gyta-buyback' ),
				'value' => wc_price( $margin['inventory_cost'] ),
				/* translators: %d: number of devices in stock */
				'sub'   => sprintf( _n( '%d device in stock', '%d devices in stock', $margin['inventory_units'], 'gyta-buyback' ), $margin['inventory_units'] ),
			),
			array(
				'label' => __( 'Realized resale margin', 'gyta-buyback' ),
				'value' => wc_price( $realized ),
				'sub'   => sprintf(
					/* translators: 1: revenue, 2: cost */
					__( '%1$s revenue − %2$s cost', 'gyta-buyback' ),
					wp_strip_all_tags( wc_price( $margin['realized_rev'] ) ),
					wp_strip_all_tags( wc_price( $margin['realized_cost'] ) )
				),
			),
		);
		echo '<div style="display:flex;gap:16px;flex-wrap:wrap;margin:16px 0;">';
		foreach ( $cards as $card ) {
			echo '<div style="flex:1;min-width:180px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;">';
			echo '<div style="color:#646970;font-size:13px;">' . esc_html( $card['label'] ) . '</div>';
			echo '<div style="font-size:24px;font-weight:600;margin:6px 0;">' . wp_kses_post( $card['value'] ) . '</div>';
			echo '<div style="color:#8c8f94;font-size:12px;">' . esc_html( $card['sub'] ) . '</div>';
			echo '</div>';
		}
		echo '</div>';

		echo '<table class="widefat striped" style="max-width:900px;">';
		echo '<thead><tr>'
			. '<th>' . esc_html__( 'Device', 'gyta-buyback' ) . '</th>'
			. '<th>' . esc_html__( 'Condition', 'gyta-buyback' ) . '</th>'
			. '<th>' . esc_html__( 'Unit cost', 'gyta-buyback' ) . '</th>'
			. '<th>' . esc_html__( 'In stock', 'gyta-buyback' ) . '</th>'
			. '<th>' . esc_html__( 'Sold', 'gyta-buyback' ) . '</th>'
			. '<th>' . esc_html__( 'Revenue', 'gyta-buyback' ) . '</th>'
			. '<th>' . esc_html__( 'Margin', 'gyta-buyback' ) . '</th>'
			. '<th>' . esc_html__( 'VAT', 'gyta-buyback' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $margin['by_product'] as $pid => $row ) {
			echo '<tr>';
			echo '<td><a href="' . esc_url( get_edit_post_link( $pid ) ) . '">' . esc_html( $row['name'] ) . '</a></td>';
			echo '<td>' . esc_html( $row['condition'] ) . '</td>';
			echo '<td>' . wp_kses_post( wc_price( $row['cost'] ) ) . '</td>';
			echo '<td>' . esc_html( $row['stock'] ) . '</td>';
			echo '<td>' . esc_html( $row['sold'] ) . '</td>';
			echo '<td>' . wp_kses_post( wc_price( $row['revenue'] ) ) . '</td>';
			echo '<td>' . wp_kses_post( wc_price( $row['margin'] ) ) . '</td>';
			echo '<td>' . ( $row['vat'] ? esc_html__( 'Margin scheme', 'gyta-buyback' ) : '—' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}

// Any order status change moves the paid/pending/awaiting figures, and any
// product save can move the inventory-at-cost figure — bust the cache on both
// so the reports tab is never more than one action out of date.
add_action( 'woocommerce_order_status_changed', array( 'WCPTI_Reports', 'flush_cache' ) );
add_action( 'woocommerce_update_product', array( 'WCPTI_Reports', 'flush_cache' ) );
add_action( 'woocommerce_new_product', array( 'WCPTI_Reports', 'flush_cache' ) );
