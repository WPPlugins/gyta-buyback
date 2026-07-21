<?php
/**
 * Generic WooCommerce Block Payment Method Type
 *
 * A reusable class that bridges any WCPTI_generic_gateway subclass into the
 * block-based checkout.  One instance is registered per gateway ID.
 *
 * @package GytaBuyBack
 * @since   1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class WCPTI_Block_Payment_Method extends AbstractPaymentMethodType {

    /**
     * Gateway instance (classic WC_Payment_Gateway).
     *
     * @var WC_Payment_Gateway|null
     */
    private $gateway = null;

    /**
     * @param string $gateway_id  The WC gateway ID, e.g. 'wcpti_check'.
     */
    public function __construct( $gateway_id ) {
        $this->name = $gateway_id;
    }

    /**
     * Resolve the classic gateway instance from WooCommerce's registry.
     */
    private function get_gateway() {
        if ( null === $this->gateway ) {
            $gateways      = WC()->payment_gateways()->payment_gateways();
            $this->gateway = isset( $gateways[ $this->name ] ) ? $gateways[ $this->name ] : false;
        }
        return $this->gateway;
    }

    /**
     * Initialize settings from the classic gateway.
     */
    public function initialize() {
        $gateway = $this->get_gateway();
        if ( $gateway ) {
            $this->settings = $gateway->settings;
        }
    }

    /**
     * Whether this gateway is active.
     *
     * @return bool
     */
    public function is_active() {
        $gateway = $this->get_gateway();
        return $gateway ? ( $gateway->enabled === 'yes' ) : false;
    }

    /**
     * Register & return the script handles needed on the front-end.
     *
     * @return string[]
     */
    public function get_payment_method_script_handles() {
        $handle = 'wcpti-blocks-payment-' . $this->name;

        wp_register_script(
            $handle,
            WCPTI_PLUGIN_URL . 'assets/js/block-payment-methods.js',
            array( 'wc-blocks-registry', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
            WCPTI_VERSION,
            true
        );

        // Enable JS translations for this handle. Gateway titles/descriptions/
        // field labels are localized server-side (see get_payment_method_data()),
        // but this wires up @wordpress/i18n so any literal JS strings — and the
        // bundled /languages JSON files — load for the block checkout.
        if ( function_exists( 'wp_set_script_translations' ) ) {
            wp_set_script_translations( $handle, 'gyta-buyback', WCPTI_PLUGIN_DIR . 'languages' );
        }

        return array( $handle );
    }

    /**
     * Data passed to the JS payment method via `getSetting( '{name}_data' )`.
     *
     * @return array
     */
    public function get_payment_method_data() {
        $gateway = $this->get_gateway();
        if ( ! $gateway ) {
            return array();
        }

        // Build the list of custom fields for checkout rendering.
        $fields = array();
        if ( property_exists( $gateway, 'payment_fields_config' ) ) {
            // payment_fields_config is protected; use reflection to get it.
            $reflection = new ReflectionProperty( get_class( $gateway ), 'payment_fields_config' );
            $reflection->setAccessible( true );
            $fields = $reflection->getValue( $gateway );
        }

        // Translate the field labels server-side, mirroring the classic path
        // (payment_methods.php renders them through esc_html__()). Without this
        // the block checkout showed the English literals on translated stores.
        if ( is_array( $fields ) ) {
            foreach ( $fields as &$field_def ) {
                if ( isset( $field_def['label'] ) ) {
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- literals registered in wcpti_register_gateway_i18n_strings().
                    $field_def['label'] = __( $field_def['label'], 'gyta-buyback' );
                }
            }
            unset( $field_def );
        }

        // Use the raw title/description (not get_title()/get_description()) so the
        // classic-checkout badge/description filters don't inject HTML that the
        // block would render as literal text. The store-credit bonus badge is
        // passed as structured data for the block JS to render instead.
        $data = array(
            'title'       => $gateway->title,
            'description' => $gateway->description,
            'supports'    => $gateway->supports,
            'fields'      => $fields,
        );

        if ( 'wcpti_store_credit' === $this->name && function_exists( 'wcpti_store_credit_badge_text' ) ) {
            $badge = wcpti_store_credit_badge_text();
            if ( '' !== $badge ) {
                $data['badge_text']  = $badge;
                $data['badge_color'] = wcpti_store_credit_badge_color();
            }
        }

        return $data;
    }
}
