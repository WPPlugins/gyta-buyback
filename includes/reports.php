<?php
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
 * @package GytaBuyBack
 * @since   1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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
		$args = array(
			'limit'  => -1,
			'type'   => 'shop_order',
			'return' => 'objects',
		);
		// In dual/net mode, scope to flagged trade-in orders only. In buyback
		// mode every order is a trade-in (older orders predate the flag), so we
		// count them all.
		if ( 'buyback' !== wcpti_store_mode() ) {
			$args['meta_key']   = '_wcpti_is_tradein'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['meta_value'] = 'yes';               // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}

		$orders = wc_get_orders( $args );

		$stats = array(
			'paid_total'     => 0.0,
			'paid_count'     => 0,
			'pending_total'  => 0.0,
			'pending_count'  => 0,
			'awaiting_count' => 0,
			'by_status'      => array(),
		);

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$status = $order->get_status();
			$total  = (float) $order->get_total();

			if ( ! isset( $stats['by_status'][ $status ] ) ) {
				$stats['by_status'][ $status ] = array( 'count' => 0, 'total' => 0.0 );
			}
			$stats['by_status'][ $status ]['count']++;
			$stats['by_status'][ $status ]['total'] += $total;

			if ( 'completed' === $status ) {
				$stats['paid_total'] += $total;
				$stats['paid_count']++;
			} elseif ( in_array( $status, self::PENDING_STATUSES, true ) ) {
				$stats['pending_total'] += $total;
				$stats['pending_count']++;
			}
			if ( in_array( $status, self::AWAITING_STATUSES, true ) ) {
				$stats['awaiting_count']++;
			}
		}

		return $stats;
	}

	/**
	 * Render the report tab.
	 */
	public static function render_page() {
		$stats = self::get_stats();

		$cards = array(
			array(
				'label' => __( 'Total paid out', 'gyta-buyback' ),
				'value' => wc_price( $stats['paid_total'] ),
				/* translators: %d: number of completed orders */
				'sub'   => sprintf( _n( '%d completed order', '%d completed orders', $stats['paid_count'], 'gyta-buyback' ), $stats['paid_count'] ),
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
	}
}
