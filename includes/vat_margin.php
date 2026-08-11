<?php // phpcs:ignore WordPress.Files.FileName -- legacy filename predates WPCS adoption; renaming breaks require paths in shipped zips.
/**
 * VAT margin-scheme flagging (Pro).
 *
 * EU/UK second-hand dealers often sell trade-ins under the VAT margin scheme
 * (VAT due on the MARGIN, invoices must not show deductible VAT). This module
 * FLAGS and SURFACES — a per-product checkbox plus flagged categories, a
 * customer-visible note on checkout lines / emails / thank-you, an admin
 * indicator, and columns in the margin report + accounting CSV. It deliberately
 * does NOT touch WooCommerce tax calculation: rates stay whatever the merchant
 * configured; this is the paper trail their accountant needs.
 *
 * The resale converter auto-flags products it creates when the scheme is on
 * (trade-ins bought from consumers are the textbook margin-scheme case).
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

// phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x — renaming breaks backwards compatibility.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether margin-scheme flagging is enabled (Pro + setting on).
 *
 * @return bool
 */
function wcpti_vat_margin_enabled() {
	if ( ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->can_use_premium_code__premium_only() ) {
		return false;
	}
	return 'yes' === get_option( 'wcpti_settings_vat_margin_enabled', 'no' );
}

/**
 * The customer-facing margin-scheme note (merchant-editable, translatable default).
 *
 * @return string
 */
function wcpti_vat_margin_note() {
	$note = trim( (string) get_option( 'wcpti_settings_vat_margin_note', '' ) );
	if ( '' !== $note ) {
		return $note;
	}
	return __( 'Margin scheme — used goods. VAT is not shown separately and cannot be deducted (Art. 313 ff. EU VAT Directive / VAT margin scheme for second-hand goods).', 'gyta-buyback' );
}

/**
 * Is a product sold under the margin scheme? (Product flag OR flagged category;
 * variations inherit from the parent.)
 *
 * @param int|WC_Product $product Product or id.
 * @return bool
 */
function wcpti_product_is_margin_scheme( $product ) {
	if ( ! wcpti_vat_margin_enabled() ) {
		return false;
	}
	$product = $product instanceof WC_Product ? $product : wc_get_product( $product );
	if ( ! $product ) {
		return false;
	}
	$check = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
	if ( ! $check ) {
		return false;
	}
	if ( 'yes' === $check->get_meta( '_wcpti_vat_margin_scheme' ) ) {
		return true;
	}
	$cats = array_map( 'intval', (array) get_option( 'wcpti_settings_vat_margin_categories', array() ) );
	if ( ! empty( $cats ) && has_term( $cats, 'product_cat', $check->get_id() ) ) {
		return true;
	}
	return false;
}

/**
 * Whether the order has at least one stamped margin-scheme line item.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function wcpti_order_has_margin_lines( $order ) {
	foreach ( $order->get_items() as $item ) {
		if ( 'yes' === $item->get_meta( '_wcpti_vat_margin' ) ) {
			return true;
		}
	}
	return false;
}

/* ───────────────────────── Product edit checkbox ───────────────────────── */

add_action( 'woocommerce_product_options_general_product_data', 'wcpti_vat_margin_product_field' );
/**
 * Render the "VAT margin scheme" checkbox on the product edit screen.
 */
function wcpti_vat_margin_product_field() {
	if ( ! wcpti_vat_margin_enabled() ) {
		return;
	}
	global $post;
	woocommerce_wp_checkbox(
		array(
			'id'          => '_wcpti_vat_margin_scheme',
			'label'       => __( 'VAT margin scheme', 'gyta-buyback' ),
			'description' => __( 'Sold as second-hand goods under the margin scheme (adds the note to checkout, emails, and exports).', 'gyta-buyback' ),
			'value'       => get_post_meta( $post->ID, '_wcpti_vat_margin_scheme', true ),
		) 
	);
}

add_action( 'woocommerce_process_product_meta', 'wcpti_vat_margin_save_product_field' );
/**
 * Save the "VAT margin scheme" checkbox on product save.
 *
 * @param int $post_id Product post ID.
 */
function wcpti_vat_margin_save_product_field( $post_id ) {
	if ( ! wcpti_vat_margin_enabled() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's product-save request (its own nonce already verified).
	update_post_meta( $post_id, '_wcpti_vat_margin_scheme', isset( $_POST['_wcpti_vat_margin_scheme'] ) ? 'yes' : 'no' );
}

/* ───────────────────────── Checkout / order surfaces ───────────────────────── */

// Stamp the flag onto sold lines (the CSV + margin report read this).
add_action( 'woocommerce_checkout_create_order_line_item', 'wcpti_vat_margin_stamp_line', 26, 1 );
/**
 * Stamp the margin-scheme flag onto a sold order line item.
 *
 * @param WC_Order_Item_Product $item Order line item.
 */
function wcpti_vat_margin_stamp_line( $item ) {
	$product = $item->get_product();
	if ( $product && wcpti_product_is_margin_scheme( $product ) ) {
		$item->add_meta_data( '_wcpti_vat_margin', 'yes', true );
	}
}

// Cart/checkout line rows: a small "Margin scheme" indicator.
add_filter( 'woocommerce_get_item_data', 'wcpti_vat_margin_cart_row', 20, 2 );
/**
 * Add a "Margin scheme" indicator row to cart/checkout line items.
 *
 * @param array $item_data Display rows so far.
 * @param array $cart_item Cart item.
 * @return array
 */
function wcpti_vat_margin_cart_row( $item_data, $cart_item ) {
	if ( isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product && wcpti_product_is_margin_scheme( $cart_item['data'] ) ) {
		$item_data[] = array(
			'key'   => __( 'VAT', 'gyta-buyback' ),
			'value' => __( 'Margin scheme (used goods)', 'gyta-buyback' ),
		);
	}
	return $item_data;
}

// Thank-you page note.
add_action( 'woocommerce_thankyou', 'wcpti_vat_margin_thankyou', 11 );
/**
 * Print the margin-scheme note on the thank-you page for flagged orders.
 *
 * @param int $order_id Order ID.
 */
function wcpti_vat_margin_thankyou( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || ! wcpti_vat_margin_enabled() || ! wcpti_order_has_margin_lines( $order ) ) {
		return;
	}
	echo '<p class="wcpti-vat-margin-note" style="color:#646970;font-size:13px;">' . esc_html( wcpti_vat_margin_note() ) . '</p>';
}

// Email note — prio 24 (after shipping-info 20 / expiry 21 / net 22 / photos 23).
add_action( 'woocommerce_email_after_order_table', 'wcpti_vat_margin_email_note', 24, 3 );
/**
 * Print the margin-scheme note in order emails for flagged orders.
 *
 * @param WC_Order $order         Order.
 * @param bool     $sent_to_admin Whether the email goes to the admin.
 * @param bool     $plain_text    Whether the email renders as plain text.
 */
function wcpti_vat_margin_email_note( $order, $sent_to_admin, $plain_text ) {
	if ( ! $order instanceof WC_Order || ! wcpti_vat_margin_enabled() || ! wcpti_order_has_margin_lines( $order ) ) {
		return;
	}
	if ( $plain_text ) {
		echo "\n" . esc_html( wcpti_vat_margin_note() ) . "\n";
		return;
	}
	echo '<p style="color:#646970;font-size:12px;margin:8px 0;">' . esc_html( wcpti_vat_margin_note() ) . '</p>';
}

// Admin order screen: display-only indicator (prio 16 — between reconcile 15
// and the net/preview panels at 20; NO forms, NO inputs).
add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_vat_margin_admin_line', 16 );
/**
 * Display-only margin-scheme indicator on the admin order screen (NO forms/inputs).
 *
 * @param WC_Order $order Order.
 */
function wcpti_vat_margin_admin_line( $order ) {
	if ( ! $order instanceof WC_Order || ! wcpti_vat_margin_enabled() || ! wcpti_order_has_margin_lines( $order ) ) {
		return;
	}
	echo '<p class="wcpti-vat-margin" style="margin-top:8px;"><strong>' . esc_html__( 'VAT', 'gyta-buyback' ) . ':</strong> ' . esc_html__( 'Margin-scheme lines on this order (used goods).', 'gyta-buyback' ) . '</p>';
}
