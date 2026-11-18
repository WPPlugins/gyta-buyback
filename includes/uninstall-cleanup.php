<?php
/**
 * Gyta Buyback — uninstall cleanup (single source of truth).
 *
 * NOT a WordPress `uninstall.php`, deliberately. Freemius's uploader REJECTS
 * any plugin ZIP containing one:
 *
 *   "Your plugin's main folder include the uninstall.php script. Since Freemius
 *    tracks the uninstall event, due to WordPress limitation, the uninstall data
 *    will not be sent, including the feedback from the user."
 *
 * That limitation is real and worth understanding, because it also explains the
 * 1.6.0 bug this file exists to fix. WP core's uninstall_plugin() does:
 *
 *     if ( file_exists( .../uninstall.php ) ) { include; return; }
 *     ... otherwise call the callback registered via register_uninstall_hook()
 *
 * It RETURNS after including uninstall.php — so shipping one means the
 * registered callback never runs. Freemius registers that callback
 * (Freemius::_uninstall_plugin_hook, freemius/includes/class-freemius.php:8228)
 * and fires `after_uninstall` from it, which is where our cleanup hangs.
 *
 * So the correct arrangement is: no uninstall.php anywhere, cleanup in this
 * ordinary shipped include, invoked from the Freemius after_uninstall callback
 * in gyta-buyback.php. 1.6.0 orphaned every option because that callback
 * require()d a root uninstall.php that the release engine had stripped from the
 * artifact — a fatal, not a Freemius problem.
 *
 * Removes options and transients only. NEVER deletes orders, products (the
 * sample product survives — only its pointer option is removed), or any
 * customer data.
 *
 * Keep in sync with includes/settings.php option ids + activator/notice/
 * onboarding flags.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This file is a cleanup routine, not a standalone script — it only runs when
// the uninstall flow includes it with WCPTI_UNINSTALLING defined.
if ( ! defined( 'WCPTI_UNINSTALLING' ) ) {
	exit;
}

$wcpti_uninstall_options = array(
	// Mailing address.
	'wcpti_settings_company_name',
	'wcpti_settings_shipping_name',
	'wcpti_settings_address_1',
	'wcpti_settings_address_2',
	'wcpti_settings_city',
	'wcpti_settings_state',
	'wcpti_settings_postal_code',
	'wcpti_settings_country',
	'wcpti_settings_shipping_phone_number',
	// Store mode + trade-in catalog + buttons (1.6.0).
	'wcpti_settings_store_mode',
	'wcpti_settings_tradein_categories',
	'wcpti_settings_tradein_devices_sellable',
	'wcpti_settings_tradein_button_label',
	'wcpti_settings_buyback_button_label',
	'wcpti_settings_buyback_checkout_button_label',
	// Checkout options.
	'wcpti_settings_billing_details_display_change',
	'wcpti_settings_billing_details_remove_company_name',
	'wcpti_customer_order_approval_required',
	'wcpti_settings_checkout_product_title',
	'wcpti_settings_checkout_product_title_tag',
	'wcpti_settings_show_categories_on_checkout_page',
	// Device details (1.6.0).
	'wcpti_settings_collect_device_details',
	'wcpti_settings_device_details_placement',
	'wcpti_settings_device_conditions',
	'wcpti_settings_device_imei_required',
	// Store credit (1.6.0).
	'wcpti_settings_store_credit_bonus_percent',
	'wcpti_settings_store_credit_badge_color',
	// Net settlement (1.6.0/1.6.1).
	'wcpti_settings_net_return_label_mode',
	'wcpti_settings_net_return_days',
	'wcpti_settings_net_selector_placement',
	'wcpti_settings_net_selector_on_product',
	'wcpti_settings_net_tradein_label',
	'wcpti_settings_net_excess_handling',
	'wcpti_settings_net_reconcile_higher',
	// VAT margin scheme (1.6.1).
	'wcpti_settings_vat_margin_enabled',
	'wcpti_settings_vat_margin_categories',
	'wcpti_settings_vat_margin_note',
	// Variable product fields.
	'wcpti_settings_vpfi_image',
	'wcpti_settings_vpfi_sku',
	'wcpti_settings_vpfi_stock_status',
	'wcpti_settings_vpfi_weight',
	'wcpti_settings_vpfi_dimensions',
	'wcpti_settings_vpfi_description',
	'wcpti_settings_vpfi_use_easypost',
	'wcpti_settings_vpfi_field_title',
	'wcpti_settings_vpfi_field_description',
	'wcpti_settings_vpfi_field_type',
	// EasyPost.
	'wcpti_settings_easypost_api_key',
	'wcpti_settings_easypost_compound_carrier_service',
	'wcpti_settings_easypost_royal_mail_predefined_package_size',
	'wcpti_settings_easypost_skip_address_validation',
	'wcpti_settings_easypost_enable_insurance',
	'wcpti_settings_easypost_insurance_amount',
	'wcpti_settings_easypost_insurance_custom_amount',
	'wcpti_settings_easypost_label_format',
	'wcpti_settings_easypost_webhook_secret',
	'wcpti_settings_easypost_auto_complete_on_delivery',
	'wcpti_settings_easypost_pre_checkout_address_validation',
	'wcpti_settings_easypost_mode',
	// Emails.
	'wcpti_settings_order_placed_local_drop_off',
	'wcpti_settings_order_complete_email_content',
	// Legacy (pre-1.6 installs).
	'wcpti_settings_remove_ship_to',
	'wcpti_settings_remove_shipping_to_and_address',
	// Versioning / activation.
	'wcpti_db_version',
	'wcpti_activated_at',
	'_wcpti_settings_activation_date',
	'wcpti_rewrite_version',
	// Design (1.6.1).
	'wcpti_settings_customer_style',
	'wcpti_settings_accent_color',
	// Quote expiry + condition quiz (1.6.1).
	'wcpti_settings_quote_expiry_days',
	'wcpti_settings_quiz_enabled',
	'wcpti_settings_quiz_questions',
	// Return labels (1.6.1).
	'wcpti_settings_return_label_on_decline',
	// Kits + QR drop-off (1.6.1).
	'wcpti_settings_kit_enabled',
	'wcpti_settings_kit_inbound_label',
	'wcpti_settings_kit_weight_oz',
	'wcpti_settings_easypost_qr_dropoff',
	// Notifications (1.6.1). twilio_token is a SECRET — must always be here.
	'wcpti_settings_abandoned_quote_enabled',
	'wcpti_settings_abandoned_quote_hours',
	'wcpti_settings_kit_reminder_days',
	'wcpti_settings_twilio_sid',
	'wcpti_settings_twilio_token',
	'wcpti_settings_twilio_from',
	'wcpti_settings_sms_on_label',
	'wcpti_settings_sms_on_received',
	'wcpti_settings_sms_on_paid',
	// Payouts (1.6.1).
	'wcpti_settings_paypal_payouts_enabled',
	'wcpti_settings_paypal_client_id',
	'wcpti_settings_paypal_client_secret',
	'wcpti_settings_paypal_sandbox',
	'wcpti_settings_wise_enabled',
	'wcpti_settings_wise_api_token',
	'wcpti_settings_wise_profile_id',
	'wcpti_settings_wise_sandbox',
	'wcpti_settings_payouts_send_on_complete',
	'wcpti_settings_payouts_complete_on_success',
	// Onboarding / upsell state (1.6.1).
	'wcpti_checklist_done',
	'wcpti_sample_product_id',
	'wcpti_first_label_created',
	// Variable-product-field preview rows (free plan, 1.5.4-1.6.1). Written by
	// WC_Admin_Settings before is_option=false was set; existing installs have
	// them.
	'wcpti_settings_vpfi_disabled_image',
	'wcpti_settings_vpfi_disabled_sku',
	'wcpti_settings_vpfi_disabled_stockstatus',
	'wcpti_settings_vpfi_disabled_description',
	'wcpti_settings_vpfi_disabled_useeasypost',
	// WooCommerce settings-API rows. Every WC_Email subclass and every payment
	// gateway we register stores its own settings under woocommerce_<id>_settings.
	// Enumerated rather than swept with LIKE, and never premium-gated: a
	// premium -> free downgrade would otherwise orphan them permanently, and
	// delete_option() on a missing row is a no-op.
	'woocommerce_wcpti_abandoned_quote_settings',
	'woocommerce_wcpti_kit_reminder_settings',
	'woocommerce_wcpti_paypal_settings',
	'woocommerce_wcpti_check_settings',
	'woocommerce_wcpti_amazon_giftcard_settings',
	'woocommerce_wcpti_store_credit_settings',
	'woocommerce_wcpti_zelle_settings',
	'woocommerce_wcpti_venmo_settings',
	'woocommerce_wcpti_interac_settings',
	'woocommerce_wcpti_uk_bank_transfer_settings',
	'woocommerce_wcpti_ach_no_input_settings',
	'woocommerce_wcpti_crypto_settings',
	// Notice dismissal flags.
	'wcpti_dismissed_wcpti_no_api_key',
	'wcpti_dismissed_wcpti_test_mode',
	'wcpti_dismissed_wcpti_wc_missing',
	'wcpti_dismissed_wcpti_wc_version',
	'wcpti_dismissed_wcpti_checklist',
	'wcpti_dismissed_wcpti_no_products',
	'wcpti_dismissed_wcpti_no_payout_method',
	'wcpti_dismissed_wcpti_first_label',
	'wcpti_dismissed_wcpti_insurance_now_live',
	'wcpti_dismissed_wcpti_webhook_secret',
	'wcpti_dismissed_wcpti_webhook_secret_final',
	// Post-upgrade webhook signature grace window (1.6.1).
	'wcpti_easypost_webhook_grace_until',
	// Opt-in error reports (1.7.0, includes/class-wcpti-error-reports.php): the
	// yes/no answer, the random report id, the unsent queue, heartbeat time.
	'wcpti_error_reports_consent',
	'wcpti_error_reports_install_id',
	'wcpti_error_reports_queue',
	'wcpti_error_reports_heartbeat',
	'wcpti_error_reports_lock',
);

/**
 * Delete every option/transient/meta this plugin owns on the CURRENT site.
 *
 * Split out of the file body so a multisite network can run it once per site —
 * options are per-blog, so a network uninstall that only cleaned the site the
 * admin happened to be on left every other site's settings orphaned forever.
 *
 * Guarded with function_exists: gyta-buyback.php's Freemius after_uninstall
 * callback `require`s this file (not require_once), so both paths firing in one
 * request must not fatal on a redeclaration.
 */
if ( ! function_exists( 'wcpti_uninstall_site' ) ) :
	/**
	 * Delete every option, transient, and meta row this plugin owns on the current site.
	 *
	 * @param string[] $wcpti_uninstall_options Option names to delete.
	 * @return void
	 */
	function wcpti_uninstall_site( $wcpti_uninstall_options ) {
		foreach ( $wcpti_uninstall_options as $wcpti_uninstall_option ) {
			delete_option( $wcpti_uninstall_option );
		}

		delete_transient( 'wcpti_checklist_cache' );
		delete_transient( 'wcpti_activation_redirect' );
		delete_transient( 'wcpti_store_mode_blocked' );
		delete_transient( 'wcpti_paypal_token' );

		// Cancel every pending background job in the plugin's Action Scheduler group
		// (payout processing/polling, reminders). Guarded — AS ships with WooCommerce,
		// which may already be gone during uninstall.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'gyta-buyback' );
		}

		// Per-order payout mutex options (wcpti_payout_lock_{id}) — normally deleted on
		// release, but a crashed run can leave one behind; sweep them by prefix. Guest
		// abandoned-quote snapshots (transient wcpti_aq_{hash}) are swept the same way.
		global $wpdb;
		if ( isset( $wpdb ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup of dynamic option names.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'wcpti_payout_lock_' ) . '%' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_wcpti_aq_' ) . '%', $wpdb->esc_like( '_transient_timeout_wcpti_aq_' ) . '%' ) );
			// Per-user catalog-import reports (transient wcpti_catalog_import_report_{uid}).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_wcpti_catalog_import_report_' ) . '%', $wpdb->esc_like( '_transient_timeout_wcpti_catalog_import_report_' ) . '%' ) );
			// Report aggregates (wcpti_report_{slug}_{mode}) and the Net tradeable
			// catalog (wcpti_net_catalog_{hash}) — both have dynamic names (1.6.1).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_wcpti_report_' ) . '%', $wpdb->esc_like( '_transient_timeout_wcpti_report_' ) . '%', $wpdb->esc_like( '_transient_wcpti_net_catalog_' ) . '%', $wpdb->esc_like( '_transient_timeout_wcpti_net_catalog_' ) . '%' ) );
		}

		// Abandoned-quote snapshots stored in USER meta (logged-in customers).
		if ( isset( $wpdb ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s", '_wcpti_abandoned_quote' ) );

			// The prefix sweeps above bypass the options/meta APIs, so anything still
			// cached would read as "not deleted" for the rest of this request.
			wp_cache_flush();
		}
	}
endif;

if ( is_multisite() ) {
	// Network uninstall: WordPress fires uninstall.php ONCE, not per site.
	$wcpti_uninstall_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0, // every site; the loop is delete-only and idempotent.
		) 
	);
	foreach ( $wcpti_uninstall_sites as $wcpti_uninstall_site_id ) {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- delete-only DB context switch during network uninstall; no hooks from the target site are needed.
		switch_to_blog( (int) $wcpti_uninstall_site_id );
		wcpti_uninstall_site( $wcpti_uninstall_options );
		restore_current_blog();
	}
} else {
	wcpti_uninstall_site( $wcpti_uninstall_options );
}
