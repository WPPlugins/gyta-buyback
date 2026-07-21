<?php
/**
 * Plugin Logger - wraps WooCommerce's built-in logging system.
 *
 * All logs appear under WooCommerce → Status → Logs with source 'gyta-buyback'.
 * Debug messages are only logged when WP_DEBUG is true.
 *
 * @package GytaBuyBack
 * @since 1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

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
     * @param string $message The error message.
     */
    public static function error( $message ) {
        self::log( $message, 'error' );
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
