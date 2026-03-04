<?php
/**
 * Plugin Deactivator - runs on plugin deactivation.
 *
 * Cleans up transients and scheduled events.
 * NEVER deletes settings or order meta - user data is preserved.
 *
 * @package GytaBuyBack
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_Deactivator {

    /**
     * Run deactivation tasks.
     */
    public static function deactivate() {
        // Clean up any scheduled cron events (future-proofing for webhooks)
        wp_clear_scheduled_hook( 'wcpti_daily_maintenance' );

        // Clear any transients
        delete_transient( 'wcpti_easypost_service_levels' );
    }
}
