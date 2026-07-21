<?php
/**
 * Plugin Deactivator - runs on plugin deactivation.
 *
 * Cleans up transients and scheduled events.
 * NEVER deletes settings or order meta - user data is preserved.
 *
 * @package GytaBuyBack
 * @since 1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_Deactivator {

    /**
     * Run deactivation tasks.
     */
    public static function deactivate() {
        // The RECURRING Action Scheduler job has to be cancelled here — it is
        // the only scheduled action that re-arms itself. Action Scheduler
        // reschedules a recurring action even when the run throws, so one left
        // behind on a deactivated plugin fails and reschedules every hour,
        // forever.
        if ( function_exists( 'as_unschedule_all_actions' ) && class_exists( 'WCPTI_Payouts' ) ) {
            as_unschedule_all_actions( WCPTI_Payouts::HOOK_SWEEP, array(), 'gyta-buyback' );
        }

        // Deliberately NOT a group-wide sweep. as_unschedule_all_actions( '',
        // array(), 'gyta-buyback' ) would also cancel pending SINGLE actions —
        // kit reminders, abandoned-quote recovery, label retries, queued batch
        // labels, and in-flight payout processing/polling — none of which have
        // a re-arm path, so those customer emails would simply never send.
        // Each of them fails at most once after a reactivation. The uninstall
        // cleanup does sweep the whole group, which is right there: the data is
        // going away regardless.

        // Transients the plugin actually writes. The two names cleared here
        // previously ('wcpti_daily_maintenance', 'wcpti_easypost_service_levels')
        // appear nowhere else in the codebase — they cleaned up nothing.
        delete_transient( 'wcpti_checklist_cache' );
        delete_transient( 'wcpti_activation_redirect' );
        delete_transient( 'wcpti_store_mode_blocked' );
        delete_transient( 'wcpti_paypal_token' );

        if ( class_exists( 'WCPTI_Reports' ) ) {
            WCPTI_Reports::flush_cache();
        }
        if ( function_exists( 'wcpti_net_flush_catalog_cache' ) ) {
            wcpti_net_flush_catalog_cache();
        }
    }
}
