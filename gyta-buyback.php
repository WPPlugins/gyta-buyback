<?php

/*
Plugin Name: Gyta BuyBack
Plugin URI: https://gytabuyback.com/
Description: Complete Product Trade-In and BuyBack System.  Upgrades WooCommerce into a trade-in system so you can run a buyback site purchasing phones, electronics, or anything else.
Author: Michael Berding
Version: 1.0.16
Requires PHP: 7.0
Author URI: https://berdingconsulting.com
WC requires at least: 4.8
WC tested up to: 4.9
*/
/*
Update code to be compliant with WordPress.org
*/

if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly
}


if ( function_exists( 'wcpti_fs' ) ) {
    wcpti_fs()->set_basename( false, __FILE__ );
} else {
    // DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE `function_exists` CALL ABOVE TO PROPERLY WORK.
    
    if ( !function_exists( 'wcpti_fs' ) ) {
        // Create a helper function for easy SDK access.
        function wcpti_fs()
        {
            global  $wcpti_fs ;
            
            if ( !isset( $wcpti_fs ) ) {
                // Include Freemius SDK.
                require_once dirname( __FILE__ ) . '/freemius/start.php';
                $wcpti_fs = fs_dynamic_init( array(
                    'id'             => '7554',
                    'slug'           => 'gyta-buyback',
                    'type'           => 'plugin',
                    'public_key'     => 'pk_726b5555664b95276a1364d94fad4',
                    'is_premium'     => false,
                    'has_addons'     => false,
                    'has_paid_plans' => true,
                    'trial'          => array(
                    'days'               => 30,
                    'is_require_payment' => true,
                ),
                    'menu'           => array(
                    'slug'    => 'wcpti-menu',
                    'support' => false,
                ),
                    'is_live'        => true,
                ) );
            }
            
            return $wcpti_fs;
        }
        
        // Init Freemius.
        wcpti_fs();
        // Signal that SDK was initiated.
        do_action( 'wcpti_fs_loaded' );
    }
    
    require_once __DIR__ . '/includes/privacy.php';
    add_action( 'admin_init', 'wcpti_plugin_add_privacy_policy_content' );
    /* Start: Top-Level menu */
    add_action( 'admin_menu', 'wcpti_admin_menu_setup' );
    function wcpti_admin_menu_setup()
    {
        add_menu_page(
            'Gyta BuyBack',
            // page_title
            'Gyta',
            // menu_title
            'manage_options',
            // capability
            'wcpti-menu',
            // menu_slug
            'wcpti_menu_render'
        );
    }
    
    // submenu page that defines 'Dashboard' as the proper first sub-menu item of the parent menu
    /*
    add_submenu_page('wcpti-menu',
    				'WCPTI Dashboard',
    				'Dashboard',
    				'manage_options',
    				'wcpti-menu',
    				'wcpti_menu_render' );
    */
    function wcpti_menu_render()
    {
        if ( stripos( get_admin_page_title(), 'Gyta BuyBack' ) !== false ) {
            require plugin_dir_path( __FILE__ ) . 'admin/dashboard.php';
        }
    }
    
    /* End: Top-Level menu */
    function wcpti_show_upgrade_now_notice( $params = array() )
    {
        //echo '<section><h1>' . __('Awesome Premium Features', 'woocommerce-product-trade-in') . '</h1>';
        echo  '<a href="' . wcpti_fs()->get_upgrade_url() . '">' . __( 'Upgrade Now!', 'gyta' ) . '</a>' ;
        // echo '</section>';
    }
    
    // https://docs.woocommerce.com/document/create-a-plugin/
    /**
     * Check if WooCommerce is active
     **/
    
    if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) {
        // Put your plugin code here
        require_once __DIR__ . '/includes/payment_methods.php';
        require_once __DIR__ . '/includes/label_changes.php';
        require_once __DIR__ . '/includes/settings.php';
        require_once __DIR__ . '/includes/admin_order_modifications.php';
        require_once __DIR__ . '/includes/easypost.php';
        require_once __DIR__ . '/includes/cart_to_order_conversion.php';
        // https://stackoverflow.com/questions/46102428/get-orders-shipping-items-details-in-woocommerce-3
        function isLocalPickup( $orderObj )
        {
            foreach ( $orderObj->get_items( 'shipping' ) as $item_id => $item ) {
                if ( $item->get_method_id() == 'local_pickup' ) {
                    return true;
                }
            }
            return false;
        }
        
        function getShippingMethodLabel( $orderObj )
        {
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
        function wcpti_template_override( $template, $template_name, $template_path )
        {
            $basename = basename( $template );
            if ( $basename == 'customer-on-hold-order.php' ) {
                $template = dirname( __FILE__ ) . '/templates/emails/' . 'customer-on-hold-order.php';
            }
            if ( $basename == 'customer-completed-order.php' ) {
                $template = dirname( __FILE__ ) . '/templates/emails/' . 'customer-completed-order.php';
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
