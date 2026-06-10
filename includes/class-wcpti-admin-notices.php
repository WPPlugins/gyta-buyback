<?php
/**
 * Admin Notices
 *
 * Displays persistent, dismissible admin notices for plugin states.
 *
 * @package GytaBuyBack
 * @since   2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_Admin_Notices {

    /**
     * Register hooks.
     */
    public static function init() {
        add_action( 'admin_notices', array( __CLASS__, 'display_notices' ) );
        add_action( 'wp_ajax_wcpti_dismiss_notice', array( __CLASS__, 'dismiss_notice' ) );
    }

    /**
     * Display admin notices based on plugin state.
     */
    public static function display_notices() {
        // Only show to admins
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // WooCommerce not active
        if ( ! function_exists( 'WC' ) ) {
            self::render_notice(
                'wcpti_wc_missing',
                'error',
                __( '<strong>Gyta BuyBack</strong> requires WooCommerce to be installed and activated.', 'gyta-buyback' ),
                false // Not dismissible
            );
            return;
        }

        // WooCommerce version too old
        if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, WCPTI_MINIMUM_WC_VERSION, '<' ) ) {
            self::render_notice(
                'wcpti_wc_version',
                'warning',
                sprintf(
                    /* translators: 1: required WooCommerce version, 2: current WooCommerce version */
                    __( '<strong>Gyta BuyBack</strong> requires WooCommerce %1$s or later. You are running %2$s.', 'gyta-buyback' ),
                    WCPTI_MINIMUM_WC_VERSION,
                    WC_VERSION
                ),
                false
            );
        }

        // Missing EasyPost API key
        $api_key = get_option( 'wcpti_settings_easypost_api_key', '' );
        if ( empty( $api_key ) && ! self::is_dismissed( 'wcpti_no_api_key' ) ) {
            self::render_notice(
                'wcpti_no_api_key',
                'info',
                sprintf(
                    /* translators: %s: Gyta BuyBack settings page URL */
                    __( '<strong>Gyta BuyBack</strong> — No EasyPost API key configured. <a href="%s">Add your API key</a> to enable shipping labels.', 'gyta-buyback' ),
                    admin_url( 'admin.php?page=wcpti-menu' )
                ),
                true
            );
        }


        // EasyPost test mode: handled via inline notice on the Gyta dashboard page.

    }

    /**
     * Render a single notice.
     *
     * @param string $id          Unique notice identifier.
     * @param string $type        Notice type: error, warning, info, success.
     * @param string $message     HTML message content.
     * @param bool   $dismissible Whether the notice can be dismissed.
     */
    private static function render_notice( $id, $type, $message, $dismissible = true ) {
        $class = "notice notice-{$type}";
        if ( $dismissible ) {
            $class .= ' is-dismissible';
        }
        printf(
            '<div id="%s" class="%s" data-wcpti-notice="%s"><p>%s</p></div>',
            esc_attr( $id ),
            esc_attr( $class ),
            esc_attr( $id ),
            wp_kses_post( $message )
        );

        if ( $dismissible ) {
            ?>
            <script>
            jQuery(function($) {
                $('#<?php echo esc_js( $id ); ?>').on('click', '.notice-dismiss', function() {
                    $.post(ajaxurl, {
                        action: 'wcpti_dismiss_notice',
                        notice: '<?php echo esc_js( $id ); ?>',
                        nonce: '<?php echo esc_js( wp_create_nonce( 'wcpti_dismiss_' . $id ) ); ?>'
                    });
                });
            });
            </script>
            <?php
        }
    }

    /**
     * AJAX handler to dismiss a notice.
     */
    public static function dismiss_notice() {
        $notice = isset( $_POST['notice'] ) ? sanitize_text_field( wp_unslash( $_POST['notice'] ) ) : '';
        $nonce  = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

        if ( ! wp_verify_nonce( $nonce, 'wcpti_dismiss_' . $notice ) ) {
            wp_die( esc_html__( 'Invalid nonce', 'gyta-buyback' ), 403 );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
        }

        update_option( 'wcpti_dismissed_' . $notice, true );
        wp_die();
    }

    /**
     * Check if a notice has been dismissed.
     *
     * @param string $notice_id Notice identifier.
     * @return bool
     */
    private static function is_dismissed( $notice_id ) {
        return (bool) get_option( 'wcpti_dismissed_' . $notice_id, false );
    }
}
