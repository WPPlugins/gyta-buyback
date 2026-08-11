<?php
/**
 * Plugin Migrator - handles version-specific data migrations on upgrade.
 * 
 * Ensures backward compatibility by running one-time migrations
 * when the plugin version is updated. Migrations are idempotent
 * and never delete user data.
 *
 * @package GytaBuyback
 * @since 1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs one-time, idempotent data migrations keyed by plugin version.
 */
class WCPTI_Migrator {

	/**
	 * Registry of migrations keyed by target version.
	 * Each value is a method name on this class.
	 *
	 * @var array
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
	 * Migration for v2.0.0 — intentionally a no-op.
	 *
	 * A previous version of this migration rewrote wcpti_settings_country from
	 * 'AT' to 'AU' on the false premise that "AT was Australia". 'AT' is the
	 * correct ISO 3166-1 code for AUSTRIA and a valid, first-class choice in the
	 * country dropdown, so that rewrite silently corrupted legitimate Austrian
	 * store config — wrong EasyPost ship-from origin, wrong VAT/margin — with no
	 * notice and no way to undo it. It is removed here. The registry entry is
	 * kept so the wcpti_db_version marker still advances to 2.0.0 on existing
	 * installs; there is simply no data change to perform. Do NOT re-add any
	 * country rewrite here.
	 */
	private static function migrate_200() {
		// No-op. See docblock: never silently rewrite a valid country code.
	}
}
