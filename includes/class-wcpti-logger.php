<?php
/**
 * Plugin Logger - wraps WooCommerce's built-in logging system.
 *
 * All logs appear under WooCommerce → Status → Logs with source 'gyta-buyback'.
 * Debug messages are only logged when WP_DEBUG is true.
 *
 * @package GytaBuyback
 * @since 1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around WooCommerce's logger; all entries use source 'gyta-buyback'.
 */
class WCPTI_Logger {

	/**
	 * Log a message at the specified level.
	 *
	 * @param string $message The log message.
	 * @param string $level   Log level: 'emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'.
	 */
	public static function log( $message, $level = 'info' ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$logger = wc_get_logger();
		$logger->log( $level, $message, array( 'source' => 'gyta-buyback' ) );
	}

	/**
	 * Log an error message.
	 *
	 * Passing $report also counts it in the opt-in error reports (1.7.0), under
	 * that name only: the message itself stays on this site, because it can
	 * hold order numbers, addresses or provider text.
	 *
	 * @param string $message The error message.
	 * @param string $report  Optional report name, lowercase_with_underscores.
	 * @param string $code    Optional short code, e.g. an HTTP status.
	 */
	public static function error( $message, $report = '', $code = '' ) {
		self::log( $message, 'error' );
		if ( '' !== $report && class_exists( 'WCPTI_Error_Reports' ) ) {
			WCPTI_Error_Reports::record( 'error', (string) $report, (string) $code );
		}
	}

	/**
	 * Log a warning message.
	 *
	 * @param string $message The warning message.
	 */
	public static function warning( $message ) {
		self::log( $message, 'warning' );
	}

	/**
	 * Log an informational message.
	 *
	 * @param string $message The info message.
	 */
	public static function info( $message ) {
		self::log( $message, 'info' );
	}

	/**
	 * Log a debug message (only when WP_DEBUG is enabled).
	 *
	 * @param string $message The debug message.
	 */
	public static function debug( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			self::log( $message, 'debug' );
		}
	}
}
