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
     * Is the current admin screen one where our advisory notices belong?
     *
     * Our own pages, WooCommerce's pages and order screens, plus Dashboard and
     * Plugins — where an admin actually looks after installing something.
     *
     * @return bool
     */
    private static function is_relevant_screen() {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return true; // too early to tell — do not hide a notice by accident.
        }
        $screen = get_current_screen();
        if ( ! $screen || empty( $screen->id ) ) {
            return true;
        }
        $id = (string) $screen->id;
        if ( in_array( $id, array( 'dashboard', 'plugins', 'plugins-network' ), true ) ) {
            return true;
        }
        foreach ( array( 'wcpti', 'woocommerce', 'shop_order', 'wc-orders', 'product' ) as $needle ) {
            if ( false !== strpos( $id, $needle ) ) {
                return true;
            }
        }
        return false;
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

        // Everything BELOW this point is advisory — setup hints and one upgrade
        // CTA. Those belong on our own screens, WooCommerce's, and the two
        // places an admin looks after installing something (Dashboard,
        // Plugins). Rendering them on Posts, Media, Users and other plugins'
        // pages is the "advertising outside your own pages" pattern reviewers
        // flag, and it also ran an uncached wc_get_products() + wc_get_orders()
        // pair on screens that would never show the result.
        //
        // The two hard-requirement notices above stay global on purpose: if
        // WooCommerce is missing or too old, the admin needs to know wherever
        // they are.
        if ( ! self::is_relevant_screen() ) {
            return;
        }

        // Upgrade grace window: this store was receiving UNSIGNED EasyPost
        // webhooks before 1.6.1 and they are still being accepted, but not for
        // much longer. Say so once, briefly, and let them dismiss it with the
        // standard X. The final-days warning uses its own id so dismissing the
        // first one does not hide the last call.
        if ( class_exists( 'WCPTI_EasyPost_Webhooks' ) && WCPTI_EasyPost_Webhooks::in_grace_period() ) {
            $ends      = WCPTI_EasyPost_Webhooks::grace_ends_at();
            $days_left = max( 0, (int) ceil( ( $ends - time() ) / DAY_IN_SECONDS ) );
            $final     = $days_left <= 3;
            $notice_id = $final ? 'wcpti_webhook_secret_final' : 'wcpti_webhook_secret';

            if ( ! self::is_dismissed( $notice_id ) ) {
                self::render_notice(
                    $notice_id,
                    $final ? 'error' : 'warning',
                    sprintf(
                        /* translators: 1: number of days remaining, 2: settings page URL */
                        _n(
                            '<strong>Gyta BuyBack</strong> — EasyPost webhooks now need a signing secret. Tracking updates keep working for %1$d more day. <a href="%2$s">Copy your secret</a> into your EasyPost webhook settings.',
                            '<strong>Gyta BuyBack</strong> — EasyPost webhooks now need a signing secret. Tracking updates keep working for %1$d more days. <a href="%2$s">Copy your secret</a> into your EasyPost webhook settings.',
                            $days_left,
                            'gyta-buyback'
                        ),
                        $days_left,
                        esc_url( admin_url( 'admin.php?page=wcpti-menu&tab=shipping' ) )
                    )
                );
            }
        } elseif ( class_exists( 'WCPTI_EasyPost_Webhooks' )
            && WCPTI_EasyPost_Webhooks::grace_ends_at() > 0
            && ! self::is_dismissed( 'wcpti_webhook_secret_lapsed' ) ) {
            // The window EXISTS but is no longer open, and end_grace_period() never
            // cleared it — meaning no signed webhook ever arrived. Enforcement is
            // now live and EasyPost's unsigned POSTs are being rejected, so
            // tracking has silently stopped: no delivery updates, no
            // auto-complete-on-delivery, and no payout that hangs off completion.
            // Without this the merchant got a countdown and then nothing at all.
            self::render_notice(
                'wcpti_webhook_secret_lapsed',
                'error',
                sprintf(
                    /* translators: %s: settings page URL */
                    __( '<strong>Gyta BuyBack</strong> — EasyPost tracking updates are being rejected because the webhook signing secret was never added at EasyPost. Trade-ins will stop advancing until you fix it. <a href="%s">Copy your secret</a> into your EasyPost webhook settings.', 'gyta-buyback' ),
                    esc_url( admin_url( 'admin.php?page=wcpti-menu&tab=shipping' ) )
                )
            );
        }

        // 1.6.0 read the insurance toggle from an option key that settings.php
        // never wrote (…_insurance_enabled vs …_enable_insurance), so the
        // feature was inert no matter what the checkbox said. 1.6.1 reads the
        // right key — which means a store that ticked this box at any point
        // silently starts paying EasyPost an insurance premium on every label.
        // Tell them once, let them dismiss it.
        if ( 'yes' === get_option( 'wcpti_settings_easypost_enable_insurance' )
            && ! self::is_dismissed( 'wcpti_insurance_now_live' ) ) {
            $mode   = get_option( 'wcpti_settings_easypost_insurance_amount', 'order_total' );
            $amount = ( 'custom' === $mode )
                ? wc_price( (float) get_option( 'wcpti_settings_easypost_insurance_custom_amount', '100' ) )
                : __( 'the order total', 'gyta-buyback' );
            self::render_notice(
                'wcpti_insurance_now_live',
                'warning',
                sprintf(
                    /* translators: 1: insured value, 2: settings page URL */
                    __( '<strong>Gyta BuyBack</strong> — shipping insurance now works (it never applied before this update). New labels are insured for %1$s and EasyPost bills the premium. <a href="%2$s">Change or switch it off</a>.', 'gyta-buyback' ),
                    $amount,
                    esc_url( admin_url( 'admin.php?page=wcpti-menu&tab=shipping' ) )
                )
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

        // Onboarding nudges — driven by the (transient-cached) checklist state;
        // null means the checklist completed and both nudges retire for good.
        // One nag at a time: products first, then payout method.
        $checklist = function_exists( 'wcpti_checklist_state' ) ? wcpti_checklist_state() : null;
        if ( is_array( $checklist ) ) {
            if ( empty( $checklist['product'] ) && ! self::is_dismissed( 'wcpti_no_products' ) ) {
                self::render_notice(
                    'wcpti_no_products',
                    'info',
                    sprintf(
                        /* translators: 1: Gyta dashboard URL (sample-product button), 2: new-product URL */
                        __( '<strong>Gyta BuyBack</strong> — No buyback products yet, so there is nothing customers can trade in. <a href="%1$s">Create a sample product in one click</a> or <a href="%2$s">add your own</a> — the product price is what you pay the customer.', 'gyta-buyback' ),
                        admin_url( 'admin.php?page=wcpti-menu' ),
                        admin_url( 'post-new.php?post_type=product' )
                    ),
                    true
                );
            } elseif ( empty( $checklist['gateway'] ) && ! self::is_dismissed( 'wcpti_no_payout_method' ) ) {
                self::render_notice(
                    'wcpti_no_payout_method',
                    'info',
                    sprintf(
                        /* translators: %s: WooCommerce payments settings URL */
                        __( '<strong>Gyta BuyBack</strong> — No payout method is enabled, so customers can\'t choose how to get paid. <a href="%s">Enable Check or PayPal</a> to start accepting trade-ins.', 'gyta-buyback' ),
                        admin_url( 'admin.php?page=wc-settings&tab=checkout' )
                    ),
                    true
                );
            }
        }

        // One-time celebration after the first label — lands the Pro nudge right
        // at the aha moment. Free plan only; auto-expires after 30 days.
        $first_label = (int) get_option( 'wcpti_first_label_created' );
        if ( $first_label
            && function_exists( 'wcpti_fs' ) && wcpti_fs()->is_free_plan()
            && function_exists( 'wcpti_upgrade_url' )
            && ! self::is_dismissed( 'wcpti_first_label' )
            && ( time() - $first_label ) < 30 * DAY_IN_SECONDS ) {
            self::render_notice(
                'wcpti_first_label',
                'success',
                sprintf(
                    /* translators: 1: upgrade/trial URL, 2: upgrade/trial CTA text */
                    __( '<strong>First shipping label created 🎉</strong> — your customer already has their prepaid label. See what Pro adds: live tracking, re-quotes, and batch labels. <a href="%1$s">%2$s</a>', 'gyta-buyback' ),
                    esc_url( wcpti_upgrade_url() ),
                    esc_html( wcpti_upgrade_cta_text() )
                ),
                true
            );
        }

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
