<?php
/**
 * Plugin Activator - runs on plugin activation.
 *
 * Handles first-time setup and version migrations.
 * Never deletes user data or requires reconfiguration.
 *
 * @package GytaBuyBack
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_Activator {

    /**
     * Run activation tasks.
     */
    public static function activate() {
        // Store activation timestamp (only on first activation)
        if ( ! get_option( 'wcpti_activated_at' ) ) {
            update_option( 'wcpti_activated_at', current_time( 'mysql' ) );
        }

        // Run any pending migrations
        require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-migrator.php';
        WCPTI_Migrator::run();
    }
}
