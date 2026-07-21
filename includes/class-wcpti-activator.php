<?php
/**
 * Plugin Activator - runs on plugin activation.
 *
 * Handles first-time setup and version migrations.
 * Never deletes user data or requires reconfiguration.
 *
 * @package GytaBuyBack
 * @since 1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_Activator {

    /**
     * Run activation tasks.
     *
     * @param bool $network_wide Whether the plugin is being network-activated.
     */
    public static function activate( $network_wide = false ) {
        // Store activation timestamp (only on first activation)
        if ( ! get_option( 'wcpti_activated_at' ) ) {
            update_option( 'wcpti_activated_at', current_time( 'mysql' ) );
        }

        // One-shot redirect to the Gyta dashboard (welcome + checklist) on the
        // next admin load — consumed in wcpti_maybe_activation_redirect(),
        // which also skips bulk/AJAX activations. Not for network activation.
        if ( ! $network_wide ) {
            set_transient( 'wcpti_activation_redirect', get_current_user_id(), 60 );
        }

        // Run any pending migrations
        require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-migrator.php';
        WCPTI_Migrator::run();
    }
}
