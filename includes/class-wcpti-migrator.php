<?php
/**
 * Plugin Migrator - handles version-specific data migrations on upgrade.
 * 
 * Ensures backward compatibility by running one-time migrations
 * when the plugin version is updated. Migrations are idempotent
 * and never delete user data.
 *
 * @package GytaBuyBack
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_Migrator {

    /**
     * Registry of migrations keyed by target version.
     * Each value is a method name on this class.
     */
    private static $migrations = array(
        '2.0.0' => 'migrate_200',
    );

    /**
     * Run any pending migrations.
     * Compares stored db_version against registered migration versions.
     */
    public static function run() {
        $current_version = get_option( 'wcpti_db_version', '1.0.0' );

        foreach ( self::$migrations as $version => $method ) {
            if ( version_compare( $current_version, $version, '<' ) ) {
                if ( method_exists( __CLASS__, $method ) ) {
                    self::$method();
                }
                update_option( 'wcpti_db_version', $version );
            }
        }
    }

    /**
     * Migration for v2.0.0:
     * - Fix Australia country code (AT was Austria, not Australia)
     *   Users who selected 'AT' thinking it was Australia get auto-migrated to 'AU'.
     *   No reconfiguration needed by the user.
     */
    private static function migrate_200() {
        $country = get_option( 'wcpti_settings_country' );
        if ( $country === 'AT' ) {
            update_option( 'wcpti_settings_country', 'AU' );
        }
    }
}
