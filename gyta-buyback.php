<?php

/**
 * Plugin Name: Gyta Buyback
 * Plugin URI: https://gytabuyback.com/
 * Description: Complete Product Trade-In and Buyback System. Upgrades WooCommerce into a trade-in system so you can run a buyback site purchasing phones, electronics, or anything else.
 * Author: ionNebula
 * Version: 1.6.7
 * Requires at least: 5.9
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Author URI: https://ionnebula.com
 * WC requires at least: 7.0
 * WC tested up to: 10.7
 * WC-HPOS: true
 * Text Domain: gyta-buyback
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package GytaBuyback
 */
// phpcs:disable WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly.
}
/*
 * Freemius free/premium coexistence guard — and the reason the ENTIRE body of
 * this file lives inside the else below.
 *
 * The premium build installs to gyta-buyback-premium/ and the WordPress.org
 * free build to gyta-buyback/, so a free user who starts a trial ends up with
 * BOTH folders. PHP early-binds unconditional top-level function and class
 * declarations at COMPILE time, so a second copy fatals with "Cannot redeclare"
 * before a single statement of this file runs — an early return here would not
 * help, and neither does the ABSPATH exit above. Declarations have to be
 * syntactically conditional, which is what the else buys us.
 *
 * Do not lift anything out of the else. plugins/gb/unit/FreemiusCoexistenceTest
 * fails the build if you do.
 */
if ( function_exists( 'wcpti_fs' ) ) {
    wcpti_fs()->set_basename( false, __FILE__ );
} else {
    // Plugin constants.
    define( 'WCPTI_VERSION', '1.6.7' );
    define( 'WCPTI_PLUGIN_FILE', __FILE__ );
    define( 'WCPTI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
    define( 'WCPTI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
    define( 'WCPTI_MINIMUM_WC_VERSION', '7.0' );
    // Matches the "Requires PHP" header. The bundled vendor/ autoloader runs
    // Composer's platform_check.php, which THROWS below 8.1 (a transitive
    // dependency of the EasyPost SDK requires it) — so 8.1 is a hard floor, not a
    // preference, and WordPress must be told or it will happily install and fatal.
    define( 'WCPTI_MINIMUM_PHP_VERSION', '8.1' );
    /*
     * Hard PHP floor, checked BEFORE anything else loads.
     *
     * The plugin header stops WordPress installing or activating this on an older
     * PHP, but it does not help a site that is already running the plugin and then
     * downgrades PHP — and the very first thing below is the Composer autoloader,
     * whose platform_check.php THROWS on PHP < 8.1 (Guzzle pulls in
     * symfony/deprecation-contracts, which requires 8.1). That is a white screen,
     * with no way back in through wp-admin. Bail with a notice instead.
     */
    if ( version_compare( PHP_VERSION, WCPTI_MINIMUM_PHP_VERSION, '<' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p><strong>Gyta Buyback</strong> ';
            printf( 
                /* translators: 1: required PHP version, 2: PHP version running on this server */
                esc_html__( 'requires PHP %1$s or newer. This server is running PHP %2$s, so the plugin has stopped itself to avoid breaking your site. Ask your host to upgrade PHP.', 'gyta-buyback' ),
                esc_html( WCPTI_MINIMUM_PHP_VERSION ),
                esc_html( PHP_VERSION )
             );
            echo '</p></div>';
        } );
        return;
    }
    /**
     * Load the plugin text domain.
     *
     * Hooked on `init` (not earlier) on purpose: since WordPress 6.7 a
     * `_doing_it_wrong` notice is emitted if a text domain is loaded — or any
     * __()/_e() runs — before the `init` action. The free WordPress.org build can
     * rely on translate.wordpress.org language packs, but the Pro/Freemius build
     * ships bundled .mo/.json files in /languages, so the explicit loader is
     * required there for translations to work out of the box. One call serves both.
     */
    add_action( 'init', 'wcpti_load_textdomain' );
    /**
     * Load the plugin text domain from the bundled /languages directory.
     *
     * @return void
     */
    function wcpti_load_textdomain() {
        load_plugin_textdomain( 'gyta-buyback', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
    }

    /**
     * Prefer the plugin's own bundled translation over a translate.wordpress.org
     * language pack for our domain. This guarantees the hand-curated de_DE / de_AT
     * (and any other bundled locale) is used even if a community pack later appears
     * on .org. Only the language-pack path (inside WP_LANG_DIR) is redirected; the
     * plugin's own /languages load path is left untouched.
     */
    add_filter(
        'load_textdomain_mofile',
        'wcpti_prefer_bundled_mofile',
        10,
        2
    );
    /**
     * Redirect a language-pack .mo path to the plugin's bundled file when one exists.
     *
     * @param string $mofile Path to the .mo file WordPress is about to load.
     * @param string $domain Text domain being loaded.
     * @return string Possibly-substituted .mo path.
     */
    function wcpti_prefer_bundled_mofile(  $mofile, $domain  ) {
        if ( 'gyta-buyback' !== $domain || false === strpos( $mofile, WP_LANG_DIR ) ) {
            return $mofile;
        }
        $bundled = WCPTI_PLUGIN_DIR . 'languages/gyta-buyback-' . determine_locale() . '.mo';
        return ( file_exists( $bundled ) ? $bundled : $mofile );
    }

    /**
     * Return 30-day nonce TTL for customer trade-in approval forms (thank-you page).
     * Defined at file scope so nonce generation always matches verify logic, regardless
     * of whether admin option checks have run when the form is rendered.
     */
    if ( !function_exists( 'wcpti_extend_approval_nonce_life' ) ) {
        /**
         * Filter callback for `nonce_life`: returns the 30-day approval-nonce TTL.
         *
         * @param int $life Default nonce lifetime in seconds (unused).
         * @return int Thirty days, in seconds.
         */
        function wcpti_extend_approval_nonce_life(  $life  ) {
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found,VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- hook signature.
            return 30 * DAY_IN_SECONDS;
        }

    }
    // Load infrastructure classes.
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-logger.php';
    // 1.7.0: opt-in error reports to ionNebula. Sends nothing until an
    // administrator says yes (WordPress.org guideline 7); see the class docblock.
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-error-reports.php';
    WCPTI_Error_Reports::boot();
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-activator.php';
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-deactivator.php';
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-migrator.php';
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-admin-notices.php';
    // Load Composer autoloader (for EasyPost SDK + dependencies).
    $wcpti_autoloader = WCPTI_PLUGIN_DIR . 'vendor/autoload.php';
    if ( file_exists( $wcpti_autoloader ) ) {
        require_once $wcpti_autoloader;
    }
    // Load EasyPost SDK wrapper (works with or without the SDK).
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-easypost-client.php';
    // Load email shipping info hook (adds label + tracking to customer emails).
    require_once WCPTI_PLUGIN_DIR . 'includes/email-shipping-info.php';
    // Load webhook handler (REST endpoint for EasyPost tracking events).
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-easypost-webhooks.php';
    // Load WooCommerce Block checkout support (payment gateway integration).
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-blocks-support.php';
    WCPTI_EasyPost_Webhooks::init();
    // Load batch shipping (admin page + bulk action for multi-order label creation).
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-batch-shipping.php';
    WCPTI_Batch_Shipping::init();
    // Payout execution (Pro): PayPal Payouts + Wise clients, orchestrator, queue tab.
    // Loaded unconditionally — every execution path re-checks premium at runtime.
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-paypal-payouts-client.php';
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-wise-client.php';
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-payouts.php';
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-payouts-queue.php';
    WCPTI_Payouts::init();
    WCPTI_Payouts_Queue::init();
    // Catalog CSV import (Pro): bulk-load the trade-in device price list.
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-catalog-import.php';
    WCPTI_Catalog_Import::init();
    // Admin-post handler for batch label creation.
    add_action( 'admin_post_wcpti_batch_create_labels', 'wcpti_handle_batch_create_labels' );
    /**
     * Handle the batch label-creation form: queue labels for the selected orders,
     * then redirect back to the Batch tab with queued/skipped counters.
     *
     * @return void
     */
    function wcpti_handle_batch_create_labels() {
        if ( !current_user_can( 'manage_options' ) || !check_admin_referer( 'wcpti_batch_create', 'wcpti_batch_nonce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
        }
        $order_ids = ( isset( $_POST['order_ids'] ) ? array_map( 'intval', (array) $_POST['order_ids'] ) : array() );
        $results = WCPTI_Batch_Shipping::queue_batch_labels( $order_ids );
        wp_safe_redirect( add_query_arg( array(
            'wcpti_batch_queued'  => $results['queued'],
            'wcpti_batch_skipped' => $results['skipped'],
        ), admin_url( 'admin.php?page=wcpti-menu&tab=batch' ) ) );
        exit;
    }

    // Load WP-CLI commands (only when running in CLI).
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-cli.php';
    }
    /**
     * Uninstall cleanup, via Freemius's `after_uninstall` action.
     *
     * There is deliberately NO uninstall.php in this plugin. WordPress core's
     * uninstall_plugin() includes uninstall.php and RETURNS, which would stop
     * Freemius's own registered uninstall callback from ever running — and
     * Freemius's uploader rejects any ZIP containing one for exactly that reason.
     * The cleanup therefore lives in an ordinary shipped include and runs from
     * this callback. See includes/uninstall-cleanup.php for the full explanation.
     *
     * 1.6.0 shipped this callback pointing at a root uninstall.php that the
     * release engine stripped from the artifact, so uninstalling fataled and left
     * every option — API keys and payout credentials included — on the site. The
     * file_exists guard below makes that class of failure impossible to
     * reintroduce, whatever packaging does.
     */
    function wcpti_fs_uninstall_cleanup() {
        if ( !defined( 'WCPTI_UNINSTALLING' ) ) {
            define( 'WCPTI_UNINSTALLING', true );
        }
        $wcpti_cleanup = __DIR__ . '/includes/uninstall-cleanup.php';
        if ( file_exists( $wcpti_cleanup ) ) {
            require $wcpti_cleanup;
        }
    }

    // Register activation/deactivation hooks.
    register_activation_hook( __FILE__, array('WCPTI_Activator', 'activate') );
    register_deactivation_hook( __FILE__, array('WCPTI_Deactivator', 'deactivate') );
    // Run migrations on plugins_loaded (for users who update without deactivating).
    add_action( 'plugins_loaded', array('WCPTI_Migrator', 'run'), 5 );
    // Init admin notices.
    WCPTI_Admin_Notices::init();
    // Enqueue admin styles + the admin-settings JS (dynamic per-mode visibility + color picker).
    add_action( 'admin_enqueue_scripts', 'wcpti_enqueue_admin_assets' );
    /**
     * Enqueue admin CSS everywhere, plus screen-specific scripts on the products
     * list (Quick-Edit helper) and the plugin settings page (settings JS, color
     * picker, WooCommerce enhanced select).
     *
     * @param string $hook Current admin page hook suffix.
     * @return void
     */
    function wcpti_enqueue_admin_assets(  $hook = ''  ) {
        wp_enqueue_style(
            'wcpti-admin',
            WCPTI_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            WCPTI_VERSION
        );
        // Products list: Quick-Edit pre-select for the Buy / Trade-in role (premium).
        $is_products = 'edit.php' === $hook && isset( $_GET['post_type'] ) && 'product' === $_GET['post_type'];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( $is_products && function_exists( 'wcpti_fs' ) && wcpti_fs()->can_use_premium_code__premium_only() ) {
            wp_enqueue_script(
                'wcpti-product-admin',
                WCPTI_PLUGIN_URL . 'assets/js/product-admin.js',
                array('jquery'),
                WCPTI_VERSION,
                true
            );
        }
        // Only on the Gyta Buyback settings screen.
        $is_settings = false !== strpos( (string) $hook, 'wcpti-menu' ) || isset( $_GET['page'] ) && 'wcpti-menu' === $_GET['page'];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( !$is_settings ) {
            return;
        }
        wp_enqueue_style( 'wp-color-picker' );
        // Searchable multiselect for the trade-in categories field (WooCommerce
        // registers these in admin; WC is a hard dependency of this plugin).
        wp_enqueue_script( 'wc-enhanced-select' );
        wp_enqueue_style( 'woocommerce_admin_styles' );
        wp_enqueue_script(
            'wcpti-admin-settings',
            WCPTI_PLUGIN_URL . 'assets/js/admin-settings.js',
            array('jquery', 'wp-color-picker'),
            WCPTI_VERSION,
            true
        );
        wp_localize_script( 'wcpti-admin-settings', 'wcptiAdmin', array(
            'isPremium' => ( function_exists( 'wcpti_fs' ) && wcpti_fs()->can_use_premium_code__premium_only() ? 1 : 0 ),
            'pricing'   => esc_url_raw( ( function_exists( 'wcpti_upgrade_url' ) ? wcpti_upgrade_url() : admin_url( 'admin.php?page=wcpti-menu-pricing' ) ) ),
        ) );
    }

    // DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE `function_exists` CALL ABOVE TO PROPERLY WORK.
    if ( !function_exists( 'wcpti_fs' ) ) {
        /**
         * Helper for easy Freemius SDK access; initializes the SDK on first call.
         *
         * @return Freemius The shared Freemius SDK instance.
         */
        function wcpti_fs() {
            global $wcpti_fs;
            if ( !isset( $wcpti_fs ) ) {
                // Include Freemius SDK.
                require_once __DIR__ . '/freemius/start.php';
                $wcpti_fs = fs_dynamic_init( array(
                    'id'               => '7554',
                    'slug'             => 'gyta-buyback',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_726b5555664b95276a1364d94fad4',
                    'is_premium'       => false,
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'trial'            => array(
                        'days'               => 30,
                        'is_require_payment' => true,
                    ),
                    'has_affiliation'  => 'selected',
                    'menu'             => array(
                        'slug'        => 'wcpti-menu',
                        'support'     => false,
                        'affiliation' => false,
                    ),
                    'is_live'          => true,
                    'is_org_compliant' => true,
                ) );
            }
            return $wcpti_fs;
        }

        // Init Freemius.
        wcpti_fs();
        // Signal that SDK was initiated.
        do_action( 'wcpti_fs_loaded' );
    }
    add_action( 'before_woocommerce_init', function () {
        if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cost_of_goods_sold', __FILE__, true );
        }
    } );
    require_once __DIR__ . '/includes/privacy.php';
    // Trial-first CTA helpers + free-plan order-screen preview. Needs only
    // wcpti_fs(), so it loads before the WooCommerce-gated includes.
    require_once __DIR__ . '/includes/upsell.php';
    add_action( 'admin_init', 'wcpti_plugin_add_privacy_policy_content' );
    /* Start: Top-Level menu */
    add_action( 'admin_menu', 'wcpti_admin_menu_setup' );
    /**
     * Register the top-level Gyta Buyback admin menu and its Settings submenu.
     *
     * @return void
     */
    function wcpti_admin_menu_setup() {
        add_menu_page(
            'Gyta Buyback',
            // page_title.
            'Gyta Buyback',
            // menu_title.
            'manage_options',
            // capability.
            'wcpti-menu',
            // menu_slug.
            'wcpti_menu_render',
            // function.
            'dashicons-store',
            // icon_url.
            56
        );
        // Rename the auto-generated first submenu from "Gyta Buyback" to "Settings".
        add_submenu_page(
            'wcpti-menu',
            'Settings',
            'Settings',
            'manage_options',
            'wcpti-menu',
            // Same slug as parent = replaces auto-generated item.
            'wcpti_menu_render'
        );
    }

    /**
     * Render the plugin's dashboard/settings admin page.
     *
     * @return void
     */
    function wcpti_menu_render() {
        require plugin_dir_path( __FILE__ ) . 'admin/dashboard.php';
    }

    /* End: Top-Level menu */
    $customer_order_approval_required = get_option( 'wcpti_customer_order_approval_required' );
    /**
     * Register the three customer-approval order statuses.
     *
     * Registered UNCONDITIONALLY: registration is free, but a status that stops
     * existing takes its orders with it — they vanish from the admin list and
     * WooCommerce silently resets them to "Pending payment" on the next save.
     * Only the WORKFLOW (the approval UI/automation) is gated on the setting.
     *
     * @link https://jilt.com/blog/woocommerce-custom-order-status-2/
     * @return void
     */
    function wcpti_register_customer_approval_statuses() {
        register_post_status( 'wc-wait-cust-app', array(
            'label'                     => __( 'Waiting for customer approval', 'gyta-buyback' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            'label_count'               => _n_noop( 'Waiting for customer approval (%s)', 'Waiting for customer approval (%s)', 'gyta-buyback' ),
        ) );
        register_post_status( 'wc-cust-approved', array(
            'label'                     => __( 'Customer Approved', 'gyta-buyback' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            'label_count'               => _n_noop( 'Customer approved (%s)', 'Customer approved (%s)', 'gyta-buyback' ),
        ) );
        register_post_status( 'wc-cust-disapproved', array(
            'label'                     => __( 'Customer disapproved', 'gyta-buyback' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            'label_count'               => _n_noop( 'Customer disapproved (%s)', 'Customer disapproved (%s)', 'gyta-buyback' ),
        ) );
    }

    add_action( 'init', 'wcpti_register_customer_approval_statuses' );
    /**
     * Insert the customer-approval statuses into WooCommerce's status list.
     *
     * Also unconditional, and for the same reason as the register_post_status
     * calls above: wc_get_order_statuses() is what WC_Order::set_status()
     * validates against. Leave these out and an order that is already
     * wc-wait-cust-app silently reverts to "Pending payment" on the next save —
     * and the admin status filter shows a raw slug.
     *
     * @param array $order_statuses Registered WooCommerce order statuses.
     * @return array Statuses with the approval trio inserted after "Processing".
     */
    function wcpti_add_customer_approval_statuses(  $order_statuses  ) {
        $new_order_statuses = array();
        // Add the new order statuses right after "processing".
        foreach ( $order_statuses as $key => $status ) {
            $new_order_statuses[$key] = $status;
            if ( 'wc-processing' === $key ) {
                $new_order_statuses['wc-wait-cust-app'] = __( 'Waiting for customer approval', 'gyta-buyback' );
                $new_order_statuses['wc-cust-approved'] = __( 'Customer approved', 'gyta-buyback' );
                $new_order_statuses['wc-cust-disapproved'] = __( 'Customer disapproved', 'gyta-buyback' );
            }
        }
        return $new_order_statuses;
    }

    add_filter( 'wc_order_statuses', 'wcpti_add_customer_approval_statuses' );
    /**
     * Check whether WooCommerce is active, multisite-aware.
     *
     * @return bool True when WooCommerce is active for this plugin's activation scope.
     */
    function wcpti_isWooCommerceActivated() {
        if ( is_multisite() ) {
            // This plugin is network activated - Woo must be network activated.
            if ( is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
                return is_plugin_active_for_network( 'woocommerce/woocommerce.php' );
            } else {
                // This plugin is locally activated - Woo can be network or locally activated.
                return is_plugin_active( 'woocommerce/woocommerce.php' );
            }
        } else {
            return is_plugin_active( 'woocommerce/woocommerce.php' );
        }
    }

    /**
     * Output an inline "upgrade to Pro" lock icon + link, with optional message.
     *
     * @param array $params Optional. { 'message' => string prefix text }.
     * @return void
     */
    function wcpti_show_upgrade_now_notice(  $params = array()  ) {
        $message = ( isset( $params['message'] ) ? $params['message'] : '' );
        echo '<span class="wcpti-upgrade-inline" style="display:inline-flex;align-items:center;gap:6px;color:#646970;font-style:italic;">';
        echo '<span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;color:#a7aaad;"></span>';
        if ( $message ) {
            echo esc_html( $message ) . ' ';
        }
        echo '<a href="' . esc_url( wcpti_upgrade_url() ) . '" style="font-style:normal;">' . esc_html( wcpti_upgrade_cta_text() ) . '</a>';
        echo '</span>';
    }

    // Load the store-facing feature modules only when WooCommerce is active.
    // See https://docs.woocommerce.com/document/create-a-plugin/ for background.
    if ( wcpti_isWooCommerceActivated() ) {
        require_once __DIR__ . '/includes/mode.php';
        require_once __DIR__ . '/includes/product_meta.php';
        require_once __DIR__ . '/includes/quiz.php';
        require_once __DIR__ . '/includes/buttons.php';
        require_once __DIR__ . '/includes/cart.php';
        require_once __DIR__ . '/includes/payment_methods.php';
        require_once __DIR__ . '/includes/label_changes.php';
        require_once __DIR__ . '/includes/settings.php';
        require_once __DIR__ . '/includes/admin_order_modifications.php';
        require_once __DIR__ . '/includes/easypost.php';
        require_once __DIR__ . '/includes/cart_to_order_conversion.php';
        require_once __DIR__ . '/includes/device_details.php';
        require_once __DIR__ . '/includes/requote.php';
        require_once __DIR__ . '/includes/status_timeline.php';
        require_once __DIR__ . '/includes/quote_expiry.php';
        require_once __DIR__ . '/includes/return-labels.php';
        require_once __DIR__ . '/includes/store_credit.php';
        require_once __DIR__ . '/includes/net_settlement.php';
        require_once __DIR__ . '/includes/net-blocks.php';
        require_once __DIR__ . '/includes/net_reconciliation.php';
        require_once __DIR__ . '/includes/vat_margin.php';
        require_once __DIR__ . '/includes/resale.php';
        require_once __DIR__ . '/includes/kits.php';
        require_once __DIR__ . '/includes/qr_dropoff.php';
        require_once __DIR__ . '/includes/comms/comms.php';
        require_once __DIR__ . '/includes/account-tab.php';
        require_once __DIR__ . '/includes/reports.php';
        require_once __DIR__ . '/includes/onboarding.php';
        require_once __DIR__ . '/includes/design.php';
        if ( 'yes' == $customer_order_approval_required ) {
            // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option value, mixed-type comparison, loose intentional.
            // Customer approval: 30-day nonce TTL is applied only around the specific
            // generate / verify calls (see wcpti_extend_approval_nonce_life at file scope).
            add_action( 'wp', 'wcpti_customer_approval_controller' );
            /**
             * Front-end controller for the customer approve/decline links.
             *
             * Verifies the scoped 30-day nonce, requires the order to still be
             * awaiting a decision, then flips the status and emails the admin.
             *
             * @return void
             */
            function wcpti_customer_approval_controller() {
                $command = ( isset( $_REQUEST['command'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['command'] ) ) : '' );
                if ( 'customer order approval' === $command ) {
                    $key = ( isset( $_REQUEST['key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['key'] ) ) : '' );
                    if ( '' !== $key ) {
                        $order_id = wc_get_order_id_by_order_key( $key );
                        if ( $order_id > 0 ) {
                            // Verify nonce for CSRF protection (scoped 30-day TTL).
                            $nonce = ( isset( $_REQUEST['wcpti_approval_nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['wcpti_approval_nonce'] ) ) : '' );
                            add_filter( 'nonce_life', 'wcpti_extend_approval_nonce_life' );
                            $nonce_valid = wp_verify_nonce( $nonce, 'wcpti_customer_approval_' . $order_id );
                            remove_filter( 'nonce_life', 'wcpti_extend_approval_nonce_life' );
                            if ( !$nonce_valid ) {
                                // Surface a clear error instead of failing silently.
                                // The page that submitted this request renders the approval
                                // forms again with a fresh nonce, so the customer can retry.
                                if ( function_exists( 'wc_add_notice' ) ) {
                                    wc_add_notice( __( 'This approval link has expired. Please use the buttons below to approve or decline your order.', 'gyta-buyback' ), 'error' );
                                }
                                return;
                            }
                            $order_obj = new WC_Order($order_id);
                            $admin_email = get_option( 'admin_email' );
                            $approval = ( isset( $_REQUEST['approval'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['approval'] ) ) : '' );
                            // Only an order actually AWAITING a decision may be decided.
                            // The nonce lives 30 days, so without this a customer who
                            // approved, was paid and completed could press Back (or replay
                            // a bookmarked link) and flip the order to "Customer
                            // disapproved" — which also fires wcpti_offer_declined and
                            // mails the device back on an order the store already paid.
                            if ( !$order_obj->has_status( 'wait-cust-app' ) ) {
                                if ( function_exists( 'wc_add_notice' ) ) {
                                    wc_add_notice( __( 'This trade-in has already been decided, so no change was made.', 'gyta-buyback' ), 'notice' );
                                }
                                return;
                            }
                            if ( 'true' === $approval ) {
                                /**
                                 * Last-gate veto before a customer approval is accepted.
                                 * Quote expiry (includes/quote_expiry.php) hooks this to
                                 * refuse approvals on lapsed offers; the callback is
                                 * responsible for messaging (wc_add_notice / admin email).
                                 *
                                 * @param bool     $can_approve Whether to accept the approval.
                                 * @param WC_Order $order_obj   The order being approved.
                                 */
                                if ( !apply_filters( 'wcpti_customer_can_approve', true, $order_obj ) ) {
                                    return;
                                }
                                $order_obj->update_status( 'wc-cust-approved' );
                                wp_mail( $admin_email, sprintf( 
                                    /* translators: %d: order ID */
                                    __( 'Order %d Approved by Customer', 'gyta-buyback' ),
                                    $order_id
                                 ), sprintf( 
                                    /* translators: 1: order ID, 2: order edit URL */
                                    __( "Congrats!  Order %1\$d has been APPROVED and should now be paid and closed out.\n\nOrder link: %2\$s\n\n--\nGyta Buyback Plugin", 'gyta-buyback' ),
                                    $order_id,
                                    $order_obj->get_edit_order_url()
                                 ) );
                                // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- single transactional admin notification per approval; not bulk email.
                            } elseif ( 'false' === $approval ) {
                                $order_obj->update_status( 'wc-cust-disapproved' );
                                wp_mail( $admin_email, sprintf( 
                                    /* translators: %d: order ID */
                                    __( 'Order %d Disapproved by Customer', 'gyta-buyback' ),
                                    $order_id
                                 ), sprintf( 
                                    /* translators: 1: order ID, 2: order edit URL */
                                    __( "Sorry!  Order %1\$d has been DISAPPROVED and should now be sent back to the customer.\n\nOrder link: %2\$s\n\n--\nGyta Buyback Plugin", 'gyta-buyback' ),
                                    $order_id,
                                    $order_obj->get_edit_order_url()
                                 ) );
                                // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- single transactional admin notification per decline; not bulk email.
                                /**
                                 * The customer declined the offer (initial or re-quoted).
                                 * Return-label automation (includes/return-labels.php)
                                 * hooks this to mail the device back.
                                 *
                                 * @param WC_Order $order_obj The declined order.
                                 */
                                do_action( 'wcpti_offer_declined', $order_obj );
                            }
                        }
                    }
                }
            }

        }
        // (approval workflow gate ends above; status REGISTRATION is unconditional).
        /**
         * Whether the order uses the local-pickup shipping method.
         *
         * @link https://stackoverflow.com/questions/46102428/get-orders-shipping-items-details-in-woocommerce-3
         * @param WC_Order $order_obj Order to inspect.
         * @return bool True when any shipping line is local_pickup.
         */
        function isLocalPickup(  $order_obj  ) {
            foreach ( $order_obj->get_items( 'shipping' ) as $item ) {
                if ( $item instanceof WC_Order_Item_Shipping && 'local_pickup' === $item->get_method_id() ) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Get the display name of the order's local-pickup shipping line.
         *
         * @param WC_Order $order_obj Order to inspect.
         * @return string|false The shipping line name, or false when the order has no local_pickup line.
         */
        function getShippingMethodLabel(  $order_obj  ) {
            foreach ( $order_obj->get_items( 'shipping' ) as $item ) {
                if ( $item instanceof WC_Order_Item_Shipping && 'local_pickup' === $item->get_method_id() ) {
                    return $item->get_name();
                }
            }
            return false;
        }

        /**
         * Start: Override Templates as needed
         **/
        // Pattern: https://pluginrepublic.com/override-woocommerce-template-plugin/.
        /**
         * Swap two CORE order emails for trade-in-aware versions.
         *
         * Deliberately narrow, because this filter is sitewide and the previous
         * implementation was not:
         *   - it matched on basename(), so ANY template with that filename was
         *     caught, and it fired for EVERY order — including ordinary
         *     purchases on a Dual-mode store, whose customers then received
         *     trade-in wording;
         *   - it ran after the theme lookup and replaced the result
         *     unconditionally, silently destroying a theme's own override;
         *   - it also replaced email-order-details.php with a stale WooCommerce
         *     3.7 copy that had NO customization at all, which broke the WC 10.x
         *     `email_improvements` layout for every email on the site. That fork
         *     is deleted.
         *
         * Now: only the two emails we actually customize, only on trade-in
         * orders, and only when the theme has not already overridden them.
         *
         * @param string $template      Resolved template path.
         * @param string $template_name Relative template name.
         * @param string $template_path Theme template dir.
         * @return string
         */
        /**
         * Swap WooCommerce's on-hold / completed order email for our trade-in
         * wording — but only for trade-in orders, and never over a theme.
         *
         * Hooked to `wc_get_template`, NOT `woocommerce_locate_template`, for
         * two reasons that both matter:
         *
         *  1. Only wc_get_template receives $args, which is where WooCommerce
         *     actually puts the order. There is no global $order during email
         *     rendering — wc_get_template extract()s the order into its own
         *     local scope, and it does so AFTER wc_locate_template has already
         *     run. A guard on `global $order` is therefore always false, and
         *     every trade-in customer gets WooCommerce's stock "on hold until
         *     we can confirm your payment" copy — the exact inversion this
         *     override exists to prevent.
         *  2. wc_locate_template's result is cached in the object cache per
         *     template name. A per-ORDER decision made at that layer would be
         *     computed once and then reused for every other order in the same
         *     request, so a batch of emails would all inherit whatever the
         *     first order happened to be.
         *
         * @param string $template      Already-located absolute path.
         * @param string $template_name Relative template name.
         * @param array  $args          Template args — contains 'order'.
         * @return string
         */
        function wcpti_template_override(  $template, $template_name, $args = array()  ) {
            $ours = array('emails/customer-on-hold-order.php', 'emails/customer-completed-order.php');
            if ( !in_array( $template_name, $ours, true ) ) {
                return $template;
            }
            // A theme override already won — never stomp it.
            if ( function_exists( 'WC' ) && WC()->plugin_path() . '/templates/' . $template_name !== $template ) {
                return $template;
            }
            $order = ( is_array( $args ) && isset( $args['order'] ) ? $args['order'] : null );
            if ( !$order instanceof WC_Order || !function_exists( 'wcpti_order_is_tradein' ) || !wcpti_order_is_tradein( $order ) ) {
                return $template;
            }
            $candidate = __DIR__ . '/templates/' . $template_name;
            return ( file_exists( $candidate ) ? $candidate : $template );
        }

        add_filter(
            'wc_get_template',
            'wcpti_template_override',
            10,
            3
        );
    }
    // Registered from the effective copy only; the dormant copy above never
    // declares wcpti_fs_uninstall_cleanup().
    wcpti_fs()->add_action( 'after_uninstall', 'wcpti_fs_uninstall_cleanup' );
}