<?php
/**
 * Resale loop (Pro) — turn received trade-ins into sellable stock.
 *
 * Order action "Convert to resale stock" walks the received devices and either
 * RESTOCKS an existing resale product (same source product + condition:
 * stock += qty, weighted-average cost) or CREATES a DRAFT simple product
 * ("{device} — {condition}", stock managed, no price — the merchant prices it
 * before publishing; IMEI kept as meta, never as SKU).
 *
 * Cost basis:
 *  - buyback/dual: the order's line totals, scaled by order-total ÷ line-sum
 *    (re-quotes change the ORDER total, not the lines);
 *  - net: the per-device quotes from wcpti_net_order_items(), scaled by the
 *    reconciled actual value when reconciliation ran.
 *
 * COGS: `_wcpti_cost` (per-unit) + `_wcpti_cost_history` always; WooCommerce's
 * native Cost of Goods Sold (`set_cogs_value`, WC ≥ 9.5 + feature enabled)
 * when available. At SALE time the unit cost is snapshotted onto the sold
 * line item (`_wcpti_cost`) so margins survive later cost changes.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The units of resale stock an order yields.
 *
 * @param WC_Order $order Trade-in order.
 * @return array[] [ { product_id, variation_id, label, condition, imei, unit_cost, qty }, … ]
 */
function wcpti_resale_units( $order ) {
	$units = array();

	// Net orders: the traded devices live in the trade-in entries, not the
	// (purchased) line items.
	if ( 'yes' === $order->get_meta( '_wcpti_has_net_tradein' ) && function_exists( 'wcpti_net_order_items' ) ) {
		$items = wcpti_net_order_items( $order );
		$total = 0.0;
		foreach ( $items as $it ) {
			$total += (float) ( isset( $it['quote'] ) ? $it['quote'] : 0 );
		}
		// Reconciled? Scale every quote by actual ÷ quoted (v1 reconciles the
		// bundle, so the per-device split is proportional).
		$actual = (float) $order->get_meta( '_wcpti_net_actual_value' );
		$scale  = ( $order->get_meta( '_wcpti_net_reconciled' ) && $total > 0 && $actual > 0 ) ? $actual / $total : 1.0;
		foreach ( $items as $it ) {
			$units[] = array(
				'product_id'   => (int) ( isset( $it['product_id'] ) ? $it['product_id'] : 0 ),
				'variation_id' => (int) ( isset( $it['variation_id'] ) ? $it['variation_id'] : 0 ),
				'label'        => (string) ( isset( $it['label'] ) ? $it['label'] : '' ),
				'condition'    => (string) ( isset( $it['condition'] ) ? $it['condition'] : '' ),
				'imei'         => (string) ( isset( $it['imei'] ) ? $it['imei'] : '' ),
				'unit_cost'    => round( (float) ( isset( $it['quote'] ) ? $it['quote'] : 0 ) * $scale, wc_get_price_decimals() ),
				'qty'          => 1,
				'item_id'      => 0,
			);
		}
		return $units;
	}

	// Buyback/dual: every product line item IS a received device. Re-quotes
	// adjust the ORDER total only, so scale the line costs to match it.
	$line_sum = 0.0;
	foreach ( $order->get_items() as $item ) {
		$line_sum += (float) $item->get_total();
	}
	$scale = ( $line_sum > 0 && (float) $order->get_total() > 0 ) ? (float) $order->get_total() / $line_sum : 1.0;

	foreach ( $order->get_items() as $item_id => $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			continue;
		}
		$qty = max( 1, (int) $item->get_quantity() );
		// Condition record: device-details select, else the quiz summary.
		// Stable key first, then the pre-1.6.1 translated keys (see
		// wcpti_item_device_meta), then the quiz's own condition snapshot.
		$condition = wcpti_item_device_meta( $item, 'condition' );
		if ( '' === $condition ) {
			$condition = (string) $item->get_meta( __( 'Condition assessment', 'gyta-buyback' ) );
		}
		$imei    = wcpti_item_device_meta( $item, 'imei' );
		$units[] = array(
			'product_id'   => (int) $item->get_product_id(),
			'variation_id' => (int) $item->get_variation_id(),
			'label'        => $item->get_name(),
			'condition'    => $condition,
			'imei'         => $imei,
			'unit_cost'    => round( ( (float) $item->get_total() * $scale ) / $qty, wc_get_price_decimals() ),
			'qty'          => $qty,
			'item_id'      => (int) $item_id,
		);
	}
	return $units;
}

/**
 * Find the existing resale product for a source device + condition.
 *
 * @param string $source    "pid:vid" identity of the traded-in product.
 * @param string $condition Condition label.
 * @return WC_Product|null
 */
function wcpti_resale_find_product( $source, $condition ) {
	$ids = get_posts( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- single-id lookup (posts_per_page=1), admin-side conversion flow.
		array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			array(
		'key'   => '_wcpti_resale_source',
		'value' => $source,
			),
			array(
			'key'   => '_wcpti_condition',
			'value' => $condition,
			),
			),
		) 
	);
	if ( empty( $ids ) ) {
		return null;
	}
	$product = wc_get_product( $ids[0] );
	return $product ? $product : null;
}

/**
 * Write the unit cost onto a product: plugin meta always, native COGS when the
 * WooCommerce feature exists and is enabled.
 *
 * @param WC_Product $product   Product (caller saves).
 * @param float      $cost      Per-unit cost.
 * @param int        $order_id  Source order (history rows).
 */
function wcpti_resale_set_cost( $product, $cost, $order_id ) {
	$product->update_meta_data( '_wcpti_cost', $cost );
	$history   = $product->get_meta( '_wcpti_cost_history' );
	$history   = is_array( $history ) ? $history : array();
	$history[] = array(
		'cost'  => $cost,
		'order' => (int) $order_id,
		'time'  => time(),
	);
	$product->update_meta_data( '_wcpti_cost_history', $history );

	if ( method_exists( $product, 'set_cogs_value' )
		&& 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' ) ) {
		$product->set_cogs_value( (float) $cost );
	}
}

/* ─────────────────────────── Order action ─────────────────────────── */

add_action( 'woocommerce_order_actions', 'wcpti_resale_register_action' );
/**
 * Offer the "Convert trade-in to resale stock" order action (Pro only).
 *
 * @param array $actions Registered order actions.
 * @return array Actions, with the convert action added when eligible.
 */
function wcpti_resale_register_action( $actions ) {
	global $theorder;
	if ( $theorder instanceof WC_Order
		&& wcpti_fs()->can_use_premium_code__premium_only()
		&& ! $theorder->get_meta( '_wcpti_resale_converted' )
		&& ( wcpti_order_is_tradein( $theorder ) || 'yes' === $theorder->get_meta( '_wcpti_has_net_tradein' ) ) ) {
		$actions['wcpti_convert_resale'] = __( '* Convert trade-in to resale stock', 'gyta-buyback' );
	}
	return $actions;
}

add_action( 'woocommerce_order_action_wcpti_convert_resale', 'wcpti_handle_convert_resale' );
/**
 * Convert a received trade-in order into resale product stock (Pro only).
 *
 * Idempotent: an order is converted at most once.
 *
 * @param WC_Order $order The order being acted on.
 * @return void
 */
function wcpti_handle_convert_resale( $order ) {
	if ( ! wcpti_fs()->can_use_premium_code__premium_only() || ! $order instanceof WC_Order ) {
		return;
	}
	if ( $order->get_meta( '_wcpti_resale_converted' ) ) {
		return; // idempotent — never double-stock.
	}
	$units = wcpti_resale_units( $order );
	if ( empty( $units ) ) {
		$order->add_order_note( __( 'Resale conversion: no received devices found on this order.', 'gyta-buyback' ) );
		return;
	}

	$vat_auto    = function_exists( 'wcpti_vat_margin_enabled' ) && wcpti_vat_margin_enabled();
	$product_ids = array();
	$notes       = array();

	foreach ( $units as $unit ) {
		$source   = $unit['product_id'] . ':' . $unit['variation_id'];
		$existing = wcpti_resale_find_product( $source, $unit['condition'] );

		if ( $existing ) {
			// RESTOCK: weighted-average the cost across old stock + new units.
			$old_stock = max( 0, (int) $existing->get_stock_quantity() );
			$old_cost  = (float) $existing->get_meta( '_wcpti_cost' );
			$new_stock = $old_stock + $unit['qty'];
			$avg_cost  = $old_stock > 0
				? round( ( ( $old_cost * $old_stock ) + ( $unit['unit_cost'] * $unit['qty'] ) ) / $new_stock, wc_get_price_decimals() )
				: $unit['unit_cost'];
			$existing->set_manage_stock( true );
			$existing->set_stock_quantity( $new_stock );
			wcpti_resale_set_cost( $existing, $avg_cost, $order->get_id() );
			$sources   = $existing->get_meta( '_wcpti_resale_source_orders' );
			$sources   = is_array( $sources ) ? $sources : array();
			$sources[] = $order->get_id();
			$existing->update_meta_data( '_wcpti_resale_source_orders', array_values( array_unique( $sources ) ) );
			if ( '' !== $unit['imei'] ) {
				$existing->update_meta_data( '_wcpti_imei', $unit['imei'] );
			}
			$existing->save();
			$product_ids[] = $existing->get_id();
			$notes[]       = sprintf(
				/* translators: 1: product name, 2: quantity, 3: new stock level */
				__( 'restocked "%1$s" +%2$d (now %3$d)', 'gyta-buyback' ),
				$existing->get_name(),
				$unit['qty'],
				$new_stock
			);
			continue;
		}

		// CREATE a draft resale product — merchant prices it before publishing.
		$product = new WC_Product_Simple();
		$product->set_name( '' !== $unit['condition'] ? $unit['label'] . ' — ' . $unit['condition'] : $unit['label'] );
		$product->set_status( 'draft' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $unit['qty'] );
		$product->update_meta_data( '_wcpti_resale_source', $source );
		$product->update_meta_data( '_wcpti_condition', $unit['condition'] );
		$product->update_meta_data( '_wcpti_resale_source_orders', array( $order->get_id() ) );
		if ( '' !== $unit['imei'] ) {
			$product->update_meta_data( '_wcpti_imei', $unit['imei'] );
		}
		if ( $vat_auto ) {
			// Second-hand goods bought from consumers → margin-scheme candidates.
			$product->update_meta_data( '_wcpti_vat_margin_scheme', 'yes' );
		}
		wcpti_resale_set_cost( $product, $unit['unit_cost'], $order->get_id() );
		$product->save();
		$product_ids[] = $product->get_id();
		$notes[]       = sprintf(
			/* translators: %s: product name */
			__( 'created draft "%s"', 'gyta-buyback' ),
			$product->get_name()
		);

		// Line-item back-link (buyback/dual path).
		if ( ! empty( $unit['item_id'] ) ) {
			wc_update_order_item_meta( $unit['item_id'], '_wcpti_resale_product_id', $product->get_id() );
		}
	}

	$order->update_meta_data( '_wcpti_resale_converted', time() );
	$order->update_meta_data( '_wcpti_resale_product_ids', array_values( array_unique( $product_ids ) ) );
	$order->save();
	$order->add_order_note(
		sprintf(
		/* translators: %s: comma-separated list of created/restocked products */
			__( 'Converted to resale stock: %s. Draft products need a price before publishing.', 'gyta-buyback' ),
			implode( '; ', $notes )
		) 
	);
}

/* ──────────────────── Margin snapshot at SALE time ──────────────────── */

// When a resale product sells, freeze its unit cost onto the sold line — the
// margin report reads this snapshot, immune to later cost changes.
add_action( 'woocommerce_checkout_create_order_line_item', 'wcpti_resale_snapshot_cost', 25, 4 );
/**
 * Freeze the product's trade-in cost basis onto the sold line item.
 *
 * The margin report reads this snapshot, immune to later cost edits.
 *
 * @param WC_Order_Item_Product $item          Line item being created.
 * @param string                $cart_item_key Cart item key (unused).
 * @param array                 $values        Cart item values (unused).
 * @param WC_Order              $order         Order being created (unused).
 * @return void
 */
function wcpti_resale_snapshot_cost( $item, $cart_item_key, $values, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- hook signature.
	$product = $item->get_product();
	if ( ! $product ) {
		return;
	}
	$cost = $product->get_meta( '_wcpti_cost' );
	if ( '' === $cost || null === $cost ) {
		return;
	}
	$item->add_meta_data( '_wcpti_cost', (float) $cost, true );
}
