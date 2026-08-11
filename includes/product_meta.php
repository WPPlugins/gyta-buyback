<?php

// phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
/**
 * Phase 2 — Per-product capability (Dual store mode).
 *
 * In dual mode each product can be sell-only, trade-in-only, or both. This file
 * stores that choice (`_wcpti_product_capability`) and exposes the helpers the
 * button layer and cart layer use to decide what to show and what to honor.
 *
 * In buyback / net store modes these helpers are not consulted for button
 * rendering (the button layer no-ops), preserving legacy behavior.
 *
 * @package GytaBuyback
 * @since   1.6.0
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Read a product's capability: 'sell' | 'buyback' | 'both' | '' (inherit).
 *
 * @param WC_Product|int $product Product or ID.
 * @return string
 */
function wcpti_get_product_capability(  $product  ) {
    if ( !$product instanceof WC_Product ) {
        $product = wc_get_product( $product );
    }
    if ( !$product ) {
        return '';
    }
    $cap = $product->get_meta( '_wcpti_product_capability' );
    return ( in_array( $cap, array('sell', 'buyback', 'both'), true ) ? $cap : '' );
}

/* ─────────────── Mode-agnostic product roles (site-wide) ─────────────── */
/**
 * Product-category IDs designated as the trade-in catalog (site-wide default).
 * New products dropped into these categories automatically become trade-in
 * devices in Dual / Net mode — no per-product tagging required.
 *
 * @return int[]
 */
function wcpti_tradein_category_ids() {
    // Memoized: called once per product on archive/purchasability checks; the
    // option can't change mid-request (settings saves render from a fresh one).
    static $memo = null;
    if ( null !== $memo ) {
        return $memo;
    }
    $ids = get_option( 'wcpti_settings_tradein_categories', array() );
    if ( !is_array( $ids ) ) {
        $ids = ( '' === $ids || null === $ids ? array() : array($ids) );
    }
    $memo = array_values( array_filter( array_map( 'absint', $ids ) ) );
    return $memo;
}

/**
 * Whether trade-in-category devices are also offered for sale.
 *
 * @return bool
 */
function wcpti_tradein_devices_sellable() {
    return 'yes' === get_option( 'wcpti_settings_tradein_devices_sellable', 'no' );
}

/**
 * Is the product (or its parent / a parent category) assigned to a designated
 * trade-in category? Matches the assigned terms and their ancestors, so tagging
 * a parent category covers products filed under its sub-categories.
 *
 * @param WC_Product|int $product Product or ID.
 * @return bool
 */
function wcpti_product_in_tradein_category(  $product  ) {
    $cats = wcpti_tradein_category_ids();
    if ( empty( $cats ) ) {
        return false;
    }
    if ( !$product instanceof WC_Product ) {
        $product = wc_get_product( $product );
    }
    if ( !$product ) {
        return false;
    }
    $pid = ( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() );
    $term_ids = wc_get_product_term_ids( $pid, 'product_cat' );
    if ( empty( $term_ids ) ) {
        return false;
    }
    $all = $term_ids;
    foreach ( $term_ids as $tid ) {
        $all = array_merge( $all, get_ancestors( $tid, 'product_cat' ) );
    }
    return (bool) array_intersect( $cats, array_map( 'absint', $all ) );
}

/**
 * Resolve a product's two stable roles — mode-agnostic, configured once
 * site-wide and read identically by every store mode (so switching modes needs
 * no re-tagging). An explicit per-product capability override always wins;
 * otherwise the role resolves from the trade-in categories.
 *
 * Roles:
 *   sellable  — can be bought normally (Add to Cart / purchasable).
 *   tradeable — can be traded in (Dual "Trade in" button / Net credit selector).
 *
 * @param WC_Product|int $product Product or ID (variations resolve from parent).
 * @return array{sellable:bool,tradeable:bool}
 */
function wcpti_product_roles(  $product  ) {
    static $cache = array();
    if ( !$product instanceof WC_Product ) {
        $product = wc_get_product( $product );
    }
    if ( !$product ) {
        return array(
            'sellable'  => true,
            'tradeable' => false,
        );
    }
    $source = ( $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product );
    if ( !$source ) {
        $source = $product;
    }
    $key = $source->get_id();
    if ( isset( $cache[$key] ) ) {
        return $cache[$key];
    }
    switch ( wcpti_get_product_capability( $source ) ) {
        case 'sell':
            $roles = array(
                'sellable'  => true,
                'tradeable' => false,
            );
            break;
        case 'buyback':
            $roles = array(
                'sellable'  => false,
                'tradeable' => true,
            );
            break;
        case 'both':
            $roles = array(
                'sellable'  => true,
                'tradeable' => true,
            );
            break;
        default:
            // inherit → site default by trade-in category.
            $tradeable = wcpti_product_in_tradein_category( $source );
            $roles = array(
                'sellable'  => ( $tradeable ? wcpti_tradein_devices_sellable() : true ),
                'tradeable' => $tradeable,
            );
    }
    $cache[$key] = $roles;
    return $roles;
}

/**
 * Which buttons a product should show in DUAL mode.
 *
 * @param WC_Product|int $product Product or ID.
 * @return array{sell:bool,tradein:bool}
 */
function wcpti_button_plan(  $product  ) {
    $roles = wcpti_product_roles( $product );
    return array(
        'sell'    => $roles['sellable'],
        'tradein' => $roles['tradeable'],
    );
}

/**
 * May this product be traded in? Server-authoritative — the cart layer uses this
 * to decide whether to honor a client-supplied trade-in flag (never trust the
 * flag alone for a money decision).
 *
 * @param WC_Product|int $product Product or ID.
 * @return bool
 */
function wcpti_product_allows_tradein(  $product  ) {
    $mode = wcpti_store_mode();
    if ( 'buyback' === $mode ) {
        return true;
        // whole store is a trade-in.
    }
    if ( 'dual' !== $mode ) {
        return false;
        // net settlement is handled separately (future).
    }
    $roles = wcpti_product_roles( $product );
    return $roles['tradeable'];
}

/**
 * The (translatable, merchant-configurable) trade-in button label.
 *
 * @return string
 */
function wcpti_tradein_button_label() {
    $label = trim( (string) get_option( 'wcpti_settings_tradein_button_label', '' ) );
    return ( '' !== $label ? $label : __( 'Trade in / Sell to us', 'gyta-buyback' ) );
}

/**
 * The (translatable, merchant-configurable) product button label for Buyback
 * mode, where the whole store is a trade-in so every "Add to cart" is a sell.
 *
 * Defaults to the same wording as the dual-mode trade-in button for
 * cross-mode consistency. Empty option → default → auto-applies.
 *
 * @return string
 */
function wcpti_buyback_button_label() {
    $label = trim( (string) get_option( 'wcpti_settings_buyback_button_label', '' ) );
    return ( '' !== $label ? $label : __( 'Trade in / Sell to us', 'gyta-buyback' ) );
}

/**
 * The (translatable, merchant-configurable) checkout "Place order" button label
 * for Buyback mode.
 *
 * @return string
 */
function wcpti_buyback_checkout_button_label() {
    $label = trim( (string) get_option( 'wcpti_settings_buyback_checkout_button_label', '' ) );
    return ( '' !== $label ? $label : __( 'Get my offer', 'gyta-buyback' ) );
}

/* ───────────────────────── Product admin UI ───────────────────────── */
add_action( 'woocommerce_product_options_general_product_data', 'wcpti_render_product_capability_field' );
/**
 * Render the capability selector on the product "General" tab (premium only —
 * it only matters in dual mode, which is premium).
 */
function wcpti_render_product_capability_field() {
    // Free plan: show the same selector disabled, with a Pro upsell, so the
    // feature is discoverable rather than silently absent. The disabled control
    // submits nothing, and the save handler is premium-gated separately.
    $upgrade = ' <span class="wcpti-pro-badge">PRO</span> <a href="' . esc_url( wcpti_upgrade_url() ) . '" class="wcpti-pro-link">' . esc_html( wcpti_upgrade_cta_text() ) . '</a>';
    woocommerce_wp_select( array(
        'id'                => '_wcpti_product_capability',
        'label'             => __( 'Gyta: Buy / Trade-in', 'gyta-buyback' ),
        'description'       => __( 'Set a product\'s role for Dual / Net store modes (buy, trade-in, or both).', 'gyta-buyback' ) . $upgrade,
        'options'           => wcpti_capability_options(),
        'custom_attributes' => array(
            'disabled' => 'disabled',
        ),
        'wrapper_class'     => 'wcpti-locked',
    ) );
}

/**
 * Option labels for the capability selector (single product, Quick Edit, Bulk
 * Edit). The empty value means "inherit the store/category default" — distinct
 * from the explicit "Both" override (these two used to read identically).
 *
 * @param bool $bulk Include a "— No change —" sentinel for Bulk Edit.
 * @return array
 */
function wcpti_capability_options(  $bulk = false  ) {
    if ( $bulk ) {
        return array(
            ''        => __( '— No change —', 'gyta-buyback' ),
            'inherit' => __( 'Store default', 'gyta-buyback' ),
            'sell'    => __( 'Sell only', 'gyta-buyback' ),
            'buyback' => __( 'Trade-in only', 'gyta-buyback' ),
            'both'    => __( 'Both buy & trade-in', 'gyta-buyback' ),
        );
    }
    return array(
        ''        => __( 'Store default (by mode / trade-in category)', 'gyta-buyback' ),
        'sell'    => __( 'Sell only (Add to Cart)', 'gyta-buyback' ),
        'buyback' => __( 'Trade-in only', 'gyta-buyback' ),
        'both'    => __( 'Both buy & trade-in', 'gyta-buyback' ),
    );
}

add_action( 'woocommerce_admin_process_product_object', 'wcpti_save_product_capability' );
/**
 * Persist the capability (HPOS-safe via the product object).
 *
 * @param WC_Product $product Product being saved.
 */
function wcpti_save_product_capability(  $product  ) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- runs inside WooCommerce's product save (its own nonce).
    $val = ( isset( $_POST['_wcpti_product_capability'] ) ? sanitize_text_field( wp_unslash( $_POST['_wcpti_product_capability'] ) ) : '' );
    if ( !in_array( $val, array('sell', 'buyback', 'both'), true ) ) {
        $val = '';
    }
    $product->update_meta_data( '_wcpti_product_capability', $val );
}

/* ─────────────── Products list: Quick Edit + Bulk Edit ─────────────── */
add_filter( 'manage_edit-product_columns', 'wcpti_product_cap_column' );
/**
 * Hidden column carrying each product's capability so the Quick-Edit JS can
 * pre-select the dropdown. Rendered invisibly (CSS hides .column-wcpti_cap).
 *
 * @param array $columns Products-list columns.
 * @return array Columns with the hidden capability column appended.
 */
function wcpti_product_cap_column(  $columns  ) {
    return $columns;
}

add_action(
    'manage_product_posts_custom_column',
    'wcpti_product_cap_column_value',
    10,
    2
);
/**
 * Print the product's capability value inside the hidden column cell.
 *
 * @param string $column  Current column key.
 * @param int    $post_id Product post id.
 */
function wcpti_product_cap_column_value(  $column, $post_id  ) {
    if ( 'wcpti_cap' !== $column ) {
        return;
    }
    echo '<span class="wcpti-cap-value" style="display:none;">' . esc_html( get_post_meta( $post_id, '_wcpti_product_capability', true ) ) . '</span>';
}

add_action( 'woocommerce_product_quick_edit_end', 'wcpti_quick_edit_capability_field' );
/**
 * Render the capability selector in the products-list Quick Edit panel.
 */
function wcpti_quick_edit_capability_field() {
    return;
    ?>
	<label class="alignleft wcpti-quick-cap">
		<span class="title"><?php 
    esc_html_e( 'Gyta: Buy / Trade-in', 'gyta-buyback' );
    ?></span>
		<span class="input-text-wrap">
			<select name="_wcpti_product_capability">
				<?php 
    foreach ( wcpti_capability_options() as $val => $label ) {
        ?>
					<option value="<?php 
        echo esc_attr( $val );
        ?>"><?php 
        echo esc_html( $label );
        ?></option>
				<?php 
    }
    ?>
			</select>
		</span>
	</label>
	<?php 
}

add_action( 'woocommerce_product_bulk_edit_end', 'wcpti_bulk_edit_capability_field' );
/**
 * Render the capability selector in the products-list Bulk Edit panel.
 */
function wcpti_bulk_edit_capability_field() {
    return;
    ?>
	<label class="alignleft wcpti-bulk-cap">
		<span class="title"><?php 
    esc_html_e( 'Gyta: Buy / Trade-in', 'gyta-buyback' );
    ?></span>
		<span class="input-text-wrap">
			<select name="_wcpti_product_capability_bulk">
				<?php 
    foreach ( wcpti_capability_options( true ) as $val => $label ) {
        ?>
					<option value="<?php 
        echo esc_attr( $val );
        ?>"><?php 
        echo esc_html( $label );
        ?></option>
				<?php 
    }
    ?>
			</select>
		</span>
	</label>
	<?php 
}

add_action( 'woocommerce_product_quick_edit_save', 'wcpti_quick_edit_capability_save' );
/**
 * Save the Quick Edit capability (WooCommerce persists $product after this action).
 *
 * @param WC_Product $product Product being quick-edited.
 */
function wcpti_quick_edit_capability_save(  $product  ) {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- inside WooCommerce's quick-edit save (its own nonce).
    if ( !wcpti_fs()->can_use_premium_code__premium_only() || !isset( $_REQUEST['_wcpti_product_capability'] ) ) {
        return;
    }
    $val = sanitize_text_field( wp_unslash( $_REQUEST['_wcpti_product_capability'] ) );
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if ( !in_array( $val, array('sell', 'buyback', 'both'), true ) ) {
        $val = '';
    }
    $product->update_meta_data( '_wcpti_product_capability', $val );
}

add_action( 'woocommerce_product_bulk_edit_save', 'wcpti_bulk_edit_capability_save' );
/**
 * Save the Bulk Edit capability ('' = no change; 'inherit' = clear to store default).
 *
 * @param WC_Product $product Product being bulk-edited.
 */
function wcpti_bulk_edit_capability_save(  $product  ) {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- inside WooCommerce's bulk-edit save (its own nonce).
    if ( !wcpti_fs()->can_use_premium_code__premium_only() || !isset( $_REQUEST['_wcpti_product_capability_bulk'] ) ) {
        return;
    }
    $val = sanitize_text_field( wp_unslash( $_REQUEST['_wcpti_product_capability_bulk'] ) );
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if ( '' === $val ) {
        return;
        // No change.
    }
    if ( 'inherit' === $val ) {
        $val = '';
    } elseif ( !in_array( $val, array('sell', 'buyback', 'both'), true ) ) {
        return;
    }
    $product->update_meta_data( '_wcpti_product_capability', $val );
}
