<?php

/**
 * Plugin Name: Gyta BuyBack (Premium)
 * Plugin URI: https://gytabuyback.com/
 * Description: Complete Product Trade-In and BuyBack System. Upgrades WooCommerce into a trade-in system so you can run a buyback site purchasing phones, electronics, or anything else.
 * Author: Gaucho Plugins
 * Version: 1.6.0
 * Requires PHP: 8.0
 * Author URI: https://gauchoplugins.com
 * WC requires at least: 4.8
 * WC tested up to: 9.8
 * WC-HPOS: true
 * Text Domain: gyta-buyback
 * Domain Path: /languages
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly
}
// Plugin constants
define( 'WCPTI_VERSION', '1.6.0' );
define( 'WCPTI_PLUGIN_FILE', __FILE__ );
define( 'WCPTI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCPTI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WCPTI_MINIMUM_WC_VERSION', '7.0' );
define( 'WCPTI_MINIMUM_PHP_VERSION', '8.0' );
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
    function wcpti_extend_approval_nonce_life(  $life  ) {
        return 30 * DAY_IN_SECONDS;
    }

}
// Load infrastructure classes
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-logger.php';
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-activator.php';
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-deactivator.php';
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-migrator.php';
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-admin-notices.php';
// Load Composer autoloader (for EasyPost SDK + dependencies)
$wcpti_autoloader = WCPTI_PLUGIN_DIR . 'vendor/autoload.php';
if ( file_exists( $wcpti_autoloader ) ) {
    require_once $wcpti_autoloader;
}
// Load EasyPost SDK wrapper (works with or without the SDK)
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-easypost-client.php';
// Load email shipping info hook (adds label + tracking to customer emails)
require_once WCPTI_PLUGIN_DIR . 'includes/email-shipping-info.php';
// Load webhook handler (REST endpoint for EasyPost tracking events)
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-easypost-webhooks.php';
// Load WooCommerce Block checkout support (payment gateway integration)
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-blocks-support.php';
WCPTI_EasyPost_Webhooks::init();
// Load batch shipping (admin page + bulk action for multi-order label creation)
require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-batch-shipping.php';
WCPTI_Batch_Shipping::init();
// Admin-post handler for batch label creation
add_action( 'admin_post_wcpti_batch_create_labels', 'wcpti_handle_batch_create_labels' );
function wcpti_handle_batch_create_labels() {
    if ( !current_user_can( 'manage_options' ) || !check_admin_referer( 'wcpti_batch_create', 'wcpti_batch_nonce' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
    }
    $order_ids = ( isset( $_POST['order_ids'] ) ? array_map( 'intval', (array) $_POST['order_ids'] ) : array() );
    $results = WCPTI_Batch_Shipping::create_batch_labels( $order_ids );
    wp_safe_redirect( add_query_arg( array(
        'wcpti_batch_success' => $results['success'],
        'wcpti_batch_failed'  => $results['failed'],
        'wcpti_batch_skipped' => $results['skipped'],
    ), admin_url( 'admin.php?page=wcpti-menu&tab=batch' ) ) );
    exit;
}

// Load WP-CLI commands (only when running in CLI)
if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once WCPTI_PLUGIN_DIR . 'includes/class-wcpti-cli.php';
}
/**
 * Uninstall cleanup — runs after Freemius reports the uninstall event.
 * Moved from uninstall.php so Freemius can capture user feedback first.
 * Only removes plugin settings and dismissal flags. Never removes order meta.
 */
function wcpti_fs_uninstall_cleanup() {
    $wcpti_settings = array(
        'wcpti_settings_company_name',
        'wcpti_settings_shipping_name',
        'wcpti_settings_address_1',
        'wcpti_settings_address_2',
        'wcpti_settings_city',
        'wcpti_settings_state',
        'wcpti_settings_postal_code',
        'wcpti_settings_country',
        'wcpti_settings_shipping_phone_number',
        'wcpti_settings_checkout_product_title',
        'wcpti_settings_checkout_product_title_tag',
        'wcpti_settings_show_categories_on_checkout_page',
        'wcpti_customer_order_approval_required',
        'wcpti_settings_vpfi_use_easypost',
        'wcpti_settings_vpfi_field_title',
        'wcpti_settings_vpfi_field_description',
        'wcpti_settings_vpfi_field_type',
        'wcpti_settings_easypost_api_key',
        'wcpti_settings_easypost_compound_carrier_service',
        'wcpti_settings_easypost_royal_mail_predefined_package_size',
        'wcpti_settings_order_placed_local_drop_off',
        'wcpti_settings_order_complete_email_content',
        'wcpti_settings_easypost_enable_insurance',
        'wcpti_settings_easypost_insurance_amount',
        'wcpti_settings_easypost_label_format',
        'wcpti_settings_easypost_webhook_secret',
        'wcpti_settings_easypost_auto_complete_on_delivery',
        'wcpti_db_version',
        '_wcpti_settings_activation_date',
        'wcpti_dismissed_wcpti_no_api_key',
        'wcpti_dismissed_wcpti_test_mode'
    );
    foreach ( $wcpti_settings as $option ) {
        delete_option( $option );
    }
}

// Register activation/deactivation hooks
register_activation_hook( __FILE__, array('WCPTI_Activator', 'activate') );
register_deactivation_hook( __FILE__, array('WCPTI_Deactivator', 'deactivate') );
// Run migrations on plugins_loaded (for users who update without deactivating)
add_action( 'plugins_loaded', array('WCPTI_Migrator', 'run'), 5 );
// Init admin notices
WCPTI_Admin_Notices::init();
// Enqueue admin styles + the settings-page JS (dynamic per-mode visibility + color picker).
add_action( 'admin_enqueue_scripts', 'wcpti_enqueue_admin_assets' );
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
        'pricing'   => esc_url_raw( admin_url( 'admin.php?page=wcpti-menu-pricing' ) ),
    ) );
}

if ( function_exists( 'wcpti_fs' ) ) {
    wcpti_fs()->set_basename( false, __FILE__ );
} else {
    // DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE `function_exists` CALL ABOVE TO PROPERLY WORK.
    if ( !function_exists( 'wcpti_fs' ) ) {
        // Create a helper function for easy SDK access.
        function wcpti_fs() {
            global $wcpti_fs;
            if ( !isset( $wcpti_fs ) ) {
                // Include Freemius SDK.
                require_once dirname( __FILE__ ) . '/freemius/start.php';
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
        }
    } );
    require_once __DIR__ . '/includes/privacy.php';
    add_action( 'admin_init', 'wcpti_plugin_add_privacy_policy_content' );
    /* Start: Top-Level menu */
    add_action( 'admin_menu', 'wcpti_admin_menu_setup' );
    function wcpti_admin_menu_setup() {
        add_menu_page(
            'Gyta Buyback',
            // page_title
            'Gyta Buyback',
            // menu_title
            'manage_options',
            // capability
            'wcpti-menu',
            // menu_slug
            'wcpti_menu_render',
            // function
            'dashicons-store',
            // icon_url
            56
        );
        // Rename the auto-generated first submenu from "Gyta BuyBack" to "Dashboard & Settings"
        add_submenu_page(
            'wcpti-menu',
            'Settings',
            'Settings',
            'manage_options',
            'wcpti-menu',
            // same slug as parent = replaces auto-generated item
            'wcpti_menu_render'
        );
    }

    function wcpti_menu_render() {
        require plugin_dir_path( __FILE__ ) . 'admin/dashboard.php';
    }

    /* End: Top-Level menu */
    $customer_order_approval_required = get_option( 'wcpti_customer_order_approval_required' );
    // https://jilt.com/blog/woocommerce-custom-order-status-2/
    if ( $customer_order_approval_required == 'yes' ) {
        // Register new status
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
    }
    function wcpti_isWooCommerceActivated() {
        if ( is_multisite() ) {
            // this plugin is network activated - Woo must be network activated
            if ( is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
                return is_plugin_active_for_network( 'woocommerce/woocommerce.php' );
            } else {
                // this plugin is locally activated - Woo can be network or locally activated
                return is_plugin_active( 'woocommerce/woocommerce.php' );
            }
        } else {
            return is_plugin_active( 'woocommerce/woocommerce.php' );
        }
    }

    function wcpti_show_upgrade_now_notice(  $params = array()  ) {
        $message = ( isset( $params['message'] ) ? $params['message'] : '' );
        $upgrade_url = admin_url( 'admin.php?page=wcpti-menu-pricing' );
        echo '<span class="wcpti-upgrade-inline" style="display:inline-flex;align-items:center;gap:6px;color:#646970;font-style:italic;">';
        echo '<span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;color:#a7aaad;"></span>';
        if ( $message ) {
            echo esc_html( $message ) . ' ';
        }
        echo '<a href="' . esc_url( $upgrade_url ) . '" style="font-style:normal;">' . esc_html__( 'Upgrade to Pro →', 'gyta-buyback' ) . '</a>';
        echo '</span>';
    }

    // https://docs.woocommerce.com/document/create-a-plugin/
    /**
     * Check if WooCommerce is active
     **/
    // if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) {
    if ( wcpti_isWooCommerceActivated() ) {
        require_once __DIR__ . '/includes/mode.php';
        require_once __DIR__ . '/includes/product_meta.php';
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
        require_once __DIR__ . '/includes/store_credit.php';
        require_once __DIR__ . '/includes/net_settlement.php';
        require_once __DIR__ . '/includes/net-blocks.php';
        require_once __DIR__ . '/includes/reports.php';
        // https://jilt.com/blog/woocommerce-custom-order-status-2/
        // Add to list of WC Order statuses
        /*
        add_action( 'save_post', 'wcpti_save_coupon_meta_amount', 100, 3 );
        function wcpti_save_coupon_meta_amount($post_ID, $post, $update) {
        	//die('post_ID = '.$post_ID);
        }
        
        add_action('woocommerce_coupon_object_updated_props', 'wcpti_update_coupon_props', 100, 2);
        
        function wcpti_update_coupon_props($coupon, $updated_props) {
        	//die('updated_props!');
        	// this happens on update, not on display
        }
        */
        if ( $customer_order_approval_required == 'yes' ) {
            // Customer approval: 30-day nonce TTL is applied only around the specific
            // generate / verify calls (see wcpti_extend_approval_nonce_life at file scope).
            add_action( 'wp', 'wcpti_customer_approval_controller' );
            function wcpti_customer_approval_controller() {
                $command = ( isset( $_REQUEST['command'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['command'] ) ) : '' );
                if ( $command === 'customer order approval' ) {
                    $key = ( isset( $_REQUEST['key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['key'] ) ) : '' );
                    if ( $key !== '' ) {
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
                            $orderObj = new WC_Order($order_id);
                            $admin_email = get_option( 'admin_email' );
                            $approval = ( isset( $_REQUEST['approval'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['approval'] ) ) : '' );
                            if ( $approval === 'true' ) {
                                $orderObj->update_status( 'wc-cust-approved' );
                                wp_mail( $admin_email, sprintf( 
                                    /* translators: %d: order ID */
                                    __( 'Order %d Approved by Customer', 'gyta-buyback' ),
                                    $order_id
                                 ), sprintf( 
                                    /* translators: 1: order ID, 2: order edit URL */
                                    __( "Congrats!  Order %1\$d has been APPROVED and should now be paid and closed out.\n\nOrder link: %2\$s\n\n--\nGyta BuyBack Plugin", 'gyta-buyback' ),
                                    $order_id,
                                    $orderObj->get_edit_order_url()
                                 ) );
                            } elseif ( $approval === 'false' ) {
                                $orderObj->update_status( 'wc-cust-disapproved' );
                                wp_mail( $admin_email, sprintf( 
                                    /* translators: %d: order ID */
                                    __( 'Order %d Disapproved by Customer', 'gyta-buyback' ),
                                    $order_id
                                 ), sprintf( 
                                    /* translators: 1: order ID, 2: order edit URL */
                                    __( "Sorry!  Order %1\$d has been DISAPPROVED and should now be sent back to the customer.\n\nOrder link: %2\$s\n\n--\nGyta BuyBack Plugin", 'gyta-buyback' ),
                                    $order_id,
                                    $orderObj->get_edit_order_url()
                                 ) );
                            }
                        }
                    }
                }
            }

            function wcpti_add_customer_approval_statuses(  $order_statuses  ) {
                $new_order_statuses = array();
                // add new order status after processing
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
        }
        // https://stackoverflow.com/questions/46102428/get-orders-shipping-items-details-in-woocommerce-3
        function isLocalPickup(  $orderObj  ) {
            foreach ( $orderObj->get_items( 'shipping' ) as $item_id => $item ) {
                if ( $item->get_method_id() == 'local_pickup' ) {
                    return true;
                }
            }
            return false;
        }

        function getShippingMethodLabel(  $orderObj  ) {
            foreach ( $orderObj->get_items( 'shipping' ) as $item_id => $item ) {
                if ( $item->get_method_id() == 'local_pickup' ) {
                    // return 'name: '.$item->get_name().', type: '.$item->get_type().', get_method_title: '.$item->get_method_title();
                    return $item->get_name();
                }
            }
            return false;
        }

        /**
         * Start: Override Templates as needed
         **/
        // https://pluginrepublic.com/override-woocommerce-template-plugin/
        function wcpti_template_override(  $template, $template_name, $template_path  ) {
            $basename = basename( $template );
            if ( $basename == 'customer-on-hold-order.php' ) {
                $template = dirname( __FILE__ ) . '/templates/emails/' . 'customer-on-hold-order.php';
            }
            if ( $basename == 'customer-completed-order.php' ) {
                $template = dirname( __FILE__ ) . '/templates/emails/' . 'customer-completed-order.php';
            }
            if ( $basename == 'email-order-details.php' ) {
                $template = dirname( __FILE__ ) . '/templates/emails/' . 'email-order-details.php';
            }
            return $template;
        }

        add_filter(
            'woocommerce_locate_template',
            'wcpti_template_override',
            10,
            3
        );
    }
}
wcpti_fs()->add_action( 'after_uninstall', 'wcpti_fs_uninstall_cleanup' );