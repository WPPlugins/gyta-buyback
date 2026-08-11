<?php
/**
 * Trial-first upgrade CTAs + the free-plan order-screen Pro preview.
 *
 * FREE-BUILD VISIBILITY: everything here must survive the Freemius free-build
 * strip, so this file carries NO __premium_only markers — gating is runtime-only
 * via wcpti_fs()->is_free_plan(), exactly like the locked panel in
 * includes/requote.php. Loaded right after the Freemius init (needs only
 * wcpti_fs(); WooCommerce-dependent pieces guard with function_exists).
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Is the 30-day free trial still available to offer this install?
 *
 * Note: this SDK copy has get_trial_url()/has_trial_plan()/is_trial_utilized()
 * but NOT is_paying_or_in_trial() — don't reach for it.
 *
 * @return bool
 */
function wcpti_trial_available() {
	if ( ! function_exists( 'wcpti_fs' ) ) {
		return false;
	}
	$fs = wcpti_fs();
	return $fs->is_free_plan() && $fs->has_trial_plan() && ! $fs->is_trial_utilized();
}

/**
 * The URL every upgrade CTA should point at: the trial flow while a trial is
 * still available, the pricing page otherwise.
 *
 * While the SDK is in ACTIVATION mode (the user has not yet opted in or
 * skipped), neither the pricing page nor the trial flow exists — the hard-coded
 * `wcpti-menu-pricing` slug lands on "Sorry, you are not allowed to access this
 * page". Send them to the opt-in screen instead, which is the actual next step.
 *
 * @return string
 */
function wcpti_upgrade_url() {
	if ( ! function_exists( 'wcpti_fs' ) ) {
		return admin_url( 'admin.php?page=wcpti-menu-pricing' );
	}
	$fs = wcpti_fs();
	if ( method_exists( $fs, 'is_activation_mode' ) && $fs->is_activation_mode() ) {
		return $fs->get_activation_url();
	}
	return wcpti_trial_available()
		? $fs->get_trial_url()
		: admin_url( 'admin.php?page=wcpti-menu-pricing' );
}

/**
 * The CTA label matching wcpti_upgrade_url().
 *
 * @return string
 */
function wcpti_upgrade_cta_text() {
	return wcpti_trial_available()
		? __( 'Start your free 30-day trial →', 'gyta-buyback' )
		: __( 'Upgrade to Pro →', 'gyta-buyback' );
}

/**
 * Free plan: one combined Pro preview on the admin order screen — the customer
 * status timeline + device details the merchant would get with Pro. Rendered at
 * priority 20 so it sits below the re-quote locked panel (same hook, prio 10).
 *
 * PURE DISPLAY MARKUP ONLY — no <form>, no <input>. This hook renders INSIDE
 * WooCommerce's order-edit form; a nested form or a stray name="action" input
 * hijacks every order save (see the 1.6.1 requote fix).
 *
 * @param WC_Order $order Order being edited.
 */
add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_render_order_pro_preview', 20 );

/**
 * Render the locked PRO status-timeline preview on free-plan trade-in orders.
 *
 * @param WC_Order $order Order being edited.
 * @return void
 */
function wcpti_render_order_pro_preview( $order ) {
	if ( ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->is_free_plan() ) {
		return;
	}
	if ( ! function_exists( 'wcpti_order_is_tradein' ) || ! wcpti_order_is_tradein( $order ) ) {
		return;
	}

	// Same msgids as the live timeline (includes/status_timeline.php) so the
	// preview shares its translations.
	$steps = array(
		array(
			'label' => __( 'Order placed', 'gyta-buyback' ),
			'state' => 'done',
		),
		array(
			'label' => __( 'Prepaid label sent', 'gyta-buyback' ),
			'state' => 'done',
		),
		array(
			'label' => __( 'On its way to us', 'gyta-buyback' ),
			'state' => 'current',
		),
		array(
			'label' => __( 'Received & inspected', 'gyta-buyback' ),
			'state' => 'todo',
		),
		array(
			'label' => __( 'Offer approved', 'gyta-buyback' ),
			'state' => 'todo',
		),
		array(
			'label' => __( 'Payment sent', 'gyta-buyback' ),
			'state' => 'todo',
		),
	);

	echo '<div class="wcpti-order-pro-preview wcpti-locked" style="clear:both;margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:4px;opacity:.85;">';
	echo '<h3 style="margin-top:0;">' . esc_html__( 'Trade-In Tracking & Device Details', 'gyta-buyback' ) . ' <span class="wcpti-pro-badge">PRO</span></h3>';

	echo '<ol style="list-style:none;margin:0 0 4px;padding:0;opacity:.65;">';
	foreach ( $steps as $step ) {
		if ( 'done' === $step['state'] ) {
			$dot  = '#46b450';
			$mark = '✓';
		} elseif ( 'current' === $step['state'] ) {
			$dot  = '#2271b1';
			$mark = '●';
		} else {
			$dot  = '#c3c4c7';
			$mark = '○';
		}
		echo '<li style="display:flex;align-items:center;gap:10px;padding:3px 0;">';
		echo '<span aria-hidden="true" style="display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:50%;background:' . esc_attr( $dot ) . ';color:#fff;font-size:12px;line-height:1;">' . esc_html( $mark ) . '</span>';
		echo '<span>' . esc_html( $step['label'] ) . '</span>';
		echo '</li>';
	}
	echo '</ol>';
	echo '<p style="margin:2px 0 10px;color:#646970;font-size:12px;">' . esc_html__( 'Preview — your customers see this live tracker on their order page with Pro.', 'gyta-buyback' ) . '</p>';

	echo '<div style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:8px 10px;margin:0 0 4px;opacity:.65;">';
	echo esc_html__( 'Condition:', 'gyta-buyback' ) . ' ' . esc_html__( 'Good', 'gyta-buyback' ) . ' · ' . esc_html__( 'IMEI / Serial:', 'gyta-buyback' ) . ' •••• 4821 · ' . esc_html__( 'Notes:', 'gyta-buyback' ) . ' —';
	echo '</div>';
	echo '<p style="margin:2px 0 10px;color:#646970;font-size:12px;">' . esc_html__( 'Collect condition, IMEI / serial and notes per device with Pro.', 'gyta-buyback' ) . '</p>';

	echo '<p style="margin:8px 0 0;"><a href="' . esc_url( wcpti_upgrade_url() ) . '" class="button">' . esc_html( wcpti_upgrade_cta_text() ) . '</a></p>';
	echo '</div>';
}
