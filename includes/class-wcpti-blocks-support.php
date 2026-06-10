<?php
/**
 * WooCommerce Block Checkout – Payment Gateway Support
 *
 * Registers the plugin's custom payment gateways with the block-based cart
 * and checkout so they appear when the merchant uses the Checkout Block.
 *
 * @package GytaBuyBack
 * @since   1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Bootstrap block-checkout support once WooCommerce Blocks is loaded.
 */
add_action( 'woocommerce_blocks_loaded', 'wcpti_register_block_payment_methods' );

function wcpti_register_block_payment_methods() {

    // Bail if the Blocks Payments API is not available.
    if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
        return;
    }

    // Include the generic block payment method class.
    require_once __DIR__ . '/class-wcpti-block-payment-method.php';

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function ( $registry ) {
            // --- Free gateways (always registered) ---
            $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_check' ) );
            $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_paypal' ) );
            $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_amazon_gift_card' ) );

            // --- Premium gateways ---
            if ( function_exists( 'wcpti_fs' ) && wcpti_fs()->can_use_premium_code__premium_only() ) {
                $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_zelle' ) );
                $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_venmo' ) );
                $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_interac' ) );
                $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_ach_no_input' ) );
                $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_uk_bank_transfer' ) );
                $registry->register( new WCPTI_Block_Payment_Method( 'wcpti_crypto' ) );
            }
        }
    );
}

/**
 * Declare compatibility with the WooCommerce cart/checkout blocks feature.
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            WCPTI_PLUGIN_DIR . 'gyta-buyback.php',
            true
        );
    }
} );
