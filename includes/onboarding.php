<?php
/**
 * First-run onboarding: activation redirect, getting-started checklist,
 * one-click sample product, and the payout-methods overview card.
 *
 * FREE-BUILD VISIBILITY: no __premium_only markers here — the checklist serves
 * free AND premium merchants; only the CTAs are free-plan-gated at runtime.
 * Loaded inside the WooCommerce-active block (uses WC CRUD).
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ───────────────────────── Activation redirect ───────────────────────── */

/**
 * One-shot redirect to the Gyta dashboard after single-plugin activation.
 * The transient is set in WCPTI_Activator::activate(); bulk activation
 * (activate-multi), AJAX, network admin, and low-cap users all skip it.
 */
add_action( 'admin_init', 'wcpti_maybe_activation_redirect' );

/**
 * Consume the activation transient and redirect to the welcome dashboard.
 *
 * The transient is deleted before the guards run, so the redirect can only
 * ever fire once even when a guard aborts it.
 *
 * @return void
 */
function wcpti_maybe_activation_redirect() {
	if ( ! get_transient( 'wcpti_activation_redirect' ) ) {
		return;
	}
	delete_transient( 'wcpti_activation_redirect' );
	if ( wp_doing_ajax() || is_network_admin()
		|| isset( $_GET['activate-multi'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		|| ! current_user_can( 'manage_options' ) ) {
		return;
	}
	wp_safe_redirect( admin_url( 'admin.php?page=wcpti-menu&wcpti-welcome=1' ) );
	exit;
}

/* ─────────────────────── Getting-started checklist ─────────────────────── */

/**
 * Enabled-state map for the plugin's payout gateways, from their settings
 * options directly (cheaper than booting the gateway registry, and correct
 * about defaults: Check and PayPal ship enabled).
 *
 * @return array gateway_id => bool enabled
 */
function wcpti_payout_gateway_enabled_map() {
	$gateway_defaults = array(
		'wcpti_check'            => 'yes',
		'wcpti_paypal'           => 'yes',
		'wcpti_amazon_giftcard'  => 'no',
		'wcpti_store_credit'     => 'no',
		'wcpti_zelle'            => 'no',
		'wcpti_venmo'            => 'no',
		'wcpti_interac'          => 'no',
		'wcpti_ach_no_input'     => 'no',
		'wcpti_uk_bank_transfer' => 'no',
		'wcpti_crypto'           => 'no',
	);
	$map              = array();
	foreach ( $gateway_defaults as $id => $default ) {
		$s          = get_option( 'woocommerce_' . $id . '_settings', array() );
		$map[ $id ] = 'yes' === ( isset( $s['enabled'] ) ? $s['enabled'] : $default );
	}
	return $map;
}

/**
 * The five checklist booleans, transient-cached for 5 minutes; once every check
 * passes, a permanent option short-circuits to zero queries forever.
 *
 * @return array|null address/api_key/product/gateway/order booleans, or null when complete.
 */
function wcpti_checklist_state() {
	if ( get_option( 'wcpti_checklist_done' ) ) {
		return null;
	}
	$state = get_transient( 'wcpti_checklist_cache' );
	if ( ! is_array( $state ) ) {
		$state = array(
			// The plugin option, NOT the Woo store address — labels read only
			// wcpti_settings_* (the Woo value is placeholder-prefill on the tab).
			'address' => '' !== (string) get_option( 'wcpti_settings_address_1', '' ),
			'api_key' => '' !== (string) get_option( 'wcpti_settings_easypost_api_key', '' ),
			'product' => (bool) wc_get_products(
				array(
					'limit'  => 1,
					'status' => 'publish',
					'return' => 'ids',
				) 
			),
			'gateway' => in_array( true, wcpti_payout_gateway_enabled_map(), true ),
			'order'   => (bool) wc_get_orders(
				array(
					'limit'  => 1,
					'return' => 'ids',
				) 
			),
		);
		set_transient( 'wcpti_checklist_cache', $state, 5 * MINUTE_IN_SECONDS );
	}
	if ( ! in_array( false, $state, true ) ) {
		update_option( 'wcpti_checklist_done', time(), false );
	}
	return $state;
}

/**
 * Render the getting-started checklist panel on the Gyta dashboard (between the
 * mode banner and the nav tabs — OUTSIDE the settings <form>).
 */
function wcpti_render_onboarding_checklist() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	// One-time success note after sample-product creation.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag on our own admin page.
	if ( isset( $_GET['wcpti_sample_created'] ) ) {
		echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Sample trade-in product created!', 'gyta-buyback' ) . '</strong> ' . esc_html__( 'View it on your storefront, or edit its conditions and payout prices.', 'gyta-buyback' ) . '</p></div>';
	}

	if ( get_option( 'wcpti_dismissed_wcpti_checklist' ) ) {
		return;
	}
	$state = wcpti_checklist_state();
	if ( null === $state ) {
		return; // complete forever.
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only heading variant.
	$welcome = isset( $_GET['wcpti-welcome'] );
	$done    = count( array_filter( $state ) );

	$sample_id  = absint( get_option( 'wcpti_sample_product_id', 0 ) );
	$sample     = $sample_id ? wc_get_product( $sample_id ) : false;
	$has_sample = $sample && 'trash' !== $sample->get_status();
	$sample_url = $has_sample
		? admin_url( 'post.php?post=' . $sample_id . '&action=edit' )
		: wp_nonce_url( admin_url( 'admin-post.php?action=wcpti_create_sample_product' ), 'wcpti_create_sample_product' );

	$rows = array(
		'address' => array(
			'label' => __( 'Set your mailing address (where trade-ins are shipped)', 'gyta-buyback' ),
			'link'  => admin_url( 'admin.php?page=wcpti-menu&tab=general' ),
			'cta'   => __( 'Set address', 'gyta-buyback' ),
		),
		'api_key' => array(
			'label' => __( 'Connect EasyPost for prepaid shipping labels', 'gyta-buyback' ),
			'link'  => admin_url( 'admin.php?page=wcpti-menu&tab=shipping' ),
			'cta'   => __( 'Add API key', 'gyta-buyback' ),
		),
		'product' => array(
			'label' => __( 'Create your first buyback product (the price is what you pay the customer)', 'gyta-buyback' ),
			'link'  => $sample_url,
			'cta'   => $has_sample ? __( 'View sample product', 'gyta-buyback' ) : __( 'Create a sample product', 'gyta-buyback' ),
		),
		'gateway' => array(
			'label' => __( 'Enable a payout method (how customers get paid)', 'gyta-buyback' ),
			'link'  => admin_url( 'admin.php?page=wc-settings&tab=checkout' ),
			'cta'   => __( 'Manage payments', 'gyta-buyback' ),
		),
		'order'   => array(
			'label' => __( 'Receive your first trade-in order', 'gyta-buyback' ),
			'link'  => home_url( '/' ),
			'cta'   => __( 'Visit your store', 'gyta-buyback' ),
		),
	);

	echo '<div class="postbox wcpti-checklist" style="margin-top:16px;">';
	echo '<div class="postbox-header"><h2 class="hndle" style="padding:8px 12px;">';
	echo $welcome
		? esc_html__( 'Welcome to Gyta Buyback — let\'s get your first trade-in', 'gyta-buyback' )
		: esc_html__( 'Getting started', 'gyta-buyback' );
	/* translators: 1: completed step count, 2: total step count */
	echo ' <span style="font-weight:400;color:#646970;">' . esc_html( sprintf( __( '(%1$d of %2$d done)', 'gyta-buyback' ), $done, count( $rows ) ) ) . '</span>';
	echo '</h2></div>';
	echo '<div class="inside">';
	echo '<ul style="margin:4px 0 8px;">';
	foreach ( $rows as $key => $row ) {
		$ok = ! empty( $state[ $key ] );
		echo '<li style="display:flex;align-items:center;gap:8px;margin:6px 0;">';
		echo $ok
			? '<span class="dashicons dashicons-yes-alt" style="color:#00a32a;"></span>'
			: '<span class="dashicons dashicons-marker" style="color:#c3c4c7;"></span>';
		echo '<span' . ( $ok ? ' style="color:#646970;"' : '' ) . '>' . esc_html( $row['label'] ) . '</span>';
		if ( ! $ok || ( 'product' === $key && $has_sample ) ) {
			echo ' <a href="' . esc_url( $row['link'] ) . '">' . esc_html( $row['cta'] ) . '</a>';
		}
		echo '</li>';
	}
	echo '</ul>';
	if ( function_exists( 'wcpti_fs' ) && wcpti_fs()->is_free_plan() ) {
		echo '<p style="margin:8px 0 2px;"><a href="' . esc_url( wcpti_upgrade_url() ) . '" class="button button-primary">' . esc_html( wcpti_upgrade_cta_text() ) . '</a> ';
		echo '<span style="color:#646970;">' . esc_html__( 'Pro adds Zelle/Venmo payouts, re-quotes, live tracking, batch labels and more.', 'gyta-buyback' ) . '</span></p>';
	}
	echo '<p style="margin:8px 0 2px;"><a href="#" id="wcpti-checklist-dismiss" style="color:#646970;">' . esc_html__( 'Hide this checklist', 'gyta-buyback' ) . '</a></p>';
	echo '</div></div>';
	// Reuses the existing wcpti_dismiss_notice AJAX endpoint (notice id: wcpti_checklist).
	?>
	<script>
	jQuery(function($) {
		$('#wcpti-checklist-dismiss').on('click', function(e) {
			e.preventDefault();
			$('.wcpti-checklist').slideUp(150);
			$.post(ajaxurl, {
				action: 'wcpti_dismiss_notice',
				notice: 'wcpti_checklist',
				nonce: '<?php echo esc_js( wp_create_nonce( 'wcpti_dismiss_wcpti_checklist' ) ); ?>'
			});
		});
	});
	</script>
	<?php
}

/* ───────────────────────── One-click sample product ───────────────────────── */

/**
 * Create a variable sample product (Condition: Like New / Good / Fair at
 * 120/90/60) so a fresh store can experience a working trade-in checkout in
 * one click. Idempotent: a surviving sample redirects to its edit screen.
 */
add_action( 'admin_post_wcpti_create_sample_product', 'wcpti_handle_create_sample_product' );

/**
 * Admin-post handler that creates the variable sample trade-in product and
 * redirects to its edit screen (or to the existing sample when one survives).
 *
 * @return void
 */
function wcpti_handle_create_sample_product() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'gyta-buyback' ) );
	}
	check_admin_referer( 'wcpti_create_sample_product' );

	$existing = wc_get_product( absint( get_option( 'wcpti_sample_product_id', 0 ) ) );
	if ( $existing && 'trash' !== $existing->get_status() ) {
		wp_safe_redirect( admin_url( 'post.php?post=' . $existing->get_id() . '&action=edit' ) );
		exit;
	}

	$conditions = array(
		__( 'Like New', 'gyta-buyback' ) => '120',
		__( 'Good', 'gyta-buyback' )     => '90',
		__( 'Fair', 'gyta-buyback' )     => '60',
	);

	$attr = new WC_Product_Attribute();
	$attr->set_name( __( 'Condition', 'gyta-buyback' ) );
	$attr->set_options( array_keys( $conditions ) );
	$attr->set_visible( true );
	$attr->set_variation( true );

	$product = new WC_Product_Variable();
	$product->set_name( __( 'Sample Trade-In — Smartphone', 'gyta-buyback' ) );
	$product->set_status( 'publish' );
	$product->set_description( __( 'Sample device created by Gyta Buyback. The price is what you pay the customer for each condition. Edit or delete freely.', 'gyta-buyback' ) );
	$product->set_attributes( array( $attr ) );
	$product->set_weight( '1' ); // gives EasyPost label creation a real weight.
	// Trade-in role for Dual/Net (premium); inert in Buyback mode and on free.
	$product->update_meta_data( '_wcpti_product_capability', 'buyback' );
	$parent_id = $product->save();

	// Custom (non-taxonomy) attribute: the variation attribute KEY must be the
	// sanitize_title() of the attribute name or WC shows "Any Condition".
	$attr_key = sanitize_title( __( 'Condition', 'gyta-buyback' ) );
	foreach ( $conditions as $condition => $price ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_attributes( array( $attr_key => $condition ) );
		$variation->set_regular_price( $price );
		$variation->set_weight( '1' );
		$variation->save();
	}
	WC_Product_Variable::sync( $parent_id );

	update_option( 'wcpti_sample_product_id', $parent_id, false );
	delete_transient( 'wcpti_checklist_cache' );
	wp_safe_redirect( admin_url( 'admin.php?page=wcpti-menu&wcpti_sample_created=1' ) );
	exit;
}

/* ──────────────────────── Payout-methods overview card ──────────────────────── */

/**
 * Free plan only: show what payout rails exist — the 3 free ones with live
 * enabled/disabled state, and the 7 Pro rails as locked rows. Display only;
 * nothing is registered.
 */
function wcpti_render_payout_methods_card() {
	if ( ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->is_free_plan() ) {
		return;
	}
	$enabled = wcpti_payout_gateway_enabled_map();

	$free_rows = array(
		'wcpti_check'           => __( 'Check', 'gyta-buyback' ),
		'wcpti_paypal'          => __( 'PayPal', 'gyta-buyback' ),
		'wcpti_amazon_giftcard' => __( 'Amazon Gift Card', 'gyta-buyback' ),
	);
	$pro_rows  = array(
		__( 'Store Credit (with bonus %)', 'gyta-buyback' ),
		__( 'Zelle', 'gyta-buyback' ),
		__( 'Venmo', 'gyta-buyback' ),
		__( 'Interac e-Transfer', 'gyta-buyback' ),
		__( 'UK Bank Transfer', 'gyta-buyback' ),
		__( 'ACH Transfer', 'gyta-buyback' ),
		__( 'Crypto / Stablecoin', 'gyta-buyback' ),
	);

	echo '<div class="postbox wcpti-payout-card" style="margin-top:20px;">';
	echo '<div class="postbox-header"><h2 class="hndle" style="padding:8px 12px;">' . esc_html__( 'Payout methods', 'gyta-buyback' ) . '</h2></div>';
	echo '<div class="inside">';
	echo '<table>';
	foreach ( $free_rows as $id => $label ) {
		$on = ! empty( $enabled[ $id ] );
		echo '<tr><td>' . esc_html( $label ) . '</td>';
		echo '<td><span class="wcpti-status-pill ' . ( $on ? 'enabled' : 'disabled' ) . '">' . ( $on ? esc_html__( 'Enabled', 'gyta-buyback' ) : esc_html__( 'Disabled', 'gyta-buyback' ) ) . '</span></td>';
		echo '<td><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $id ) ) . '">' . esc_html__( 'Manage', 'gyta-buyback' ) . '</a></td></tr>';
	}
	foreach ( $pro_rows as $label ) {
		echo '<tr class="wcpti-payout-row-locked"><td>' . esc_html( $label ) . '</td>';
		echo '<td><span class="wcpti-pro-badge">PRO</span></td><td></td></tr>';
	}
	echo '</table>';
	echo '<p style="margin:10px 0 2px;"><a href="' . esc_url( wcpti_upgrade_url() ) . '" class="button button-primary">' . esc_html( wcpti_upgrade_cta_text() ) . '</a> ';
	echo '<span style="color:#646970;">' . esc_html__( 'Give customers their favorite way to get paid — more payout choices convert more trade-ins.', 'gyta-buyback' ) . '</span></p>';
	echo '</div></div>';
}
