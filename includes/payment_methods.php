<?php

/**
 * TradeIn payment (payout) gateways for Gyta Buyback.
 *
 * @package Gyta_Buyback
 */
// phpcs:disable WordPress.Files.FileName -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- all gateway classes have shipped in this one file since 1.x — splitting breaks backwards compatibility.
// phpcs:disable PEAR.NamingConventions.ValidClassName.Invalid -- WCPTI_generic_gateway and WCPTI_ACH_no_input are established public class names since 1.x — renaming breaks backwards compatibility.
if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly.
}
/**
 * Translation string registry — NEVER executed.
 *
 * Each gateway declares its checkout title, description and field labels as
 * class property literals, which `wp i18n make-pot` cannot extract. Listing
 * those literals here as plain __() calls lets the extractor add them to the
 * POT. Runtime translation still happens via __()/esc_html__() on the property
 * values where they are displayed (init_form_fields(), payment_fields(),
 * validate_fields(), and admin_order_modifications.php). Keep in sync when a
 * gateway or field is added or renamed.
 */
function wcpti_register_gateway_i18n_strings() {
    // Gateway checkout titles.
    __( 'PayPal', 'gyta-buyback' );
    __( 'Check', 'gyta-buyback' );
    __( 'Amazon Gift Card', 'gyta-buyback' );
    __( 'Store Credit', 'gyta-buyback' );
    __( 'Zelle', 'gyta-buyback' );
    __( 'Venmo', 'gyta-buyback' );
    __( 'Interac e-Transfer', 'gyta-buyback' );
    __( 'Bank Transfer', 'gyta-buyback' );
    __( 'ACH Transfer', 'gyta-buyback' );
    __( 'Crypto / Stablecoin', 'gyta-buyback' );
    // Gateway checkout descriptions.
    __( 'Get Paid via PayPal after we receive your package.', 'gyta-buyback' );
    __( 'Receive a check payment after we receive your package.', 'gyta-buyback' );
    __( 'Receive an Amazon Gift Card after we receive your package.', 'gyta-buyback' );
    __( 'Receive store credit (a coupon code) after we receive your item.', 'gyta-buyback' );
    __( 'Receive a payment via Zelle after we receive your package.', 'gyta-buyback' );
    __( 'Receive a payment via Venmo after we receive your package.', 'gyta-buyback' );
    __( 'Receive a payment via Interac e-Transfer after we receive your package.', 'gyta-buyback' );
    __( 'Receive a payment via bank transfer after we receive your package.', 'gyta-buyback' );
    __( 'ACH Transfer for established customers', 'gyta-buyback' );
    __( 'Receive a stablecoin payment to your wallet after we receive your package.', 'gyta-buyback' );
    // Checkout field labels.
    __( 'PayPal Email Address', 'gyta-buyback' );
    __( 'Amazon Gift Card email address', 'gyta-buyback' );
    __( 'Zelle Address [email or phone]', 'gyta-buyback' );
    __( 'Venmo Address [email or phone]', 'gyta-buyback' );
    __( 'Interac e-Transfer email address', 'gyta-buyback' );
    __( 'Full Name', 'gyta-buyback' );
    __( 'Account Number', 'gyta-buyback' );
    __( 'Sort Code', 'gyta-buyback' );
    __( 'Wallet Address', 'gyta-buyback' );
    __( 'Network / Chain [e.g. Ethereum, Polygon, Solana]', 'gyta-buyback' );
}

/**
 * Start: TradeIn Payment Methods
 *
 * Refactored in v2.0.0: Shared logic lives in WCPTI_generic_gateway.
 * Each concrete gateway only declares its unique configuration via properties.
 * All meta keys, gateway IDs, and HTML field names are preserved for backward compatibility.
 */
add_action( 'plugins_loaded', 'wcpti_init_gateway_class' );
/**
 * Declare all WCPTI gateway classes.
 *
 * Runs on plugins_loaded so WooCommerce's WC_Payment_Gateway base class
 * exists before the gateway classes extending it are defined.
 */
function wcpti_init_gateway_class() {
    /**
     * Base gateway class for all WCPTI payment methods.
     *
     * Subclasses configure behavior via properties:
     *   - $payment_fields_config: array of field definitions for checkout
     *   - $gateway_default_title: default title shown at checkout
     *   - $gateway_default_description: default description shown at checkout
     *   - $gateway_default_enabled: 'yes' or 'no'
     *   - $meta_key_map: maps field key => order meta key (for backward compat)
     */
    class WCPTI_generic_gateway extends WC_Payment_Gateway {
        /**
         * Title the user sees at checkout (admin-configurable).
         *
         * @var string
         */
        public $title;

        /**
         * Description the user sees at checkout (admin-configurable).
         *
         * @var string
         */
        public $description;

        /**
         * Instructions option value (admin-configurable).
         *
         * @var string
         */
        public $instructions;

        /**
         * Configuration for checkout payment fields.
         * Each entry: ['key' => 'field-name', 'label' => 'Display Label', 'required' => true]
         *
         * @var array
         */
        protected $payment_fields_config = array();

        /**
         * Map of field key => order meta key.
         * Keys: as used in payment_fields_config 'key'
         * Values: order meta key to save (e.g., '_wcpti_paypal_address')
         * If empty, defaults to '_wcpti_' . str_replace('-', '_', $key)
         *
         * @var array
         */
        protected $meta_key_map = array();

        /**
         * Default checkout title — overridden by subclasses.
         *
         * @var string
         */
        protected $gateway_default_title = '';

        /**
         * Default checkout description — overridden by subclasses.
         *
         * @var string
         */
        protected $gateway_default_description = '';

        /**
         * Default enabled state ('yes'/'no') — overridden by subclasses.
         *
         * @var string
         */
        protected $gateway_default_enabled = 'no';

        /**
         * Filter name for payment fields — overridden by subclasses.
         *
         * @var string
         */
        protected $payment_fields_filter = '';

        /**
         * Shared constructor tail: loads settings, sets user-configured
         * title/description/instructions, and registers the settings-save hook.
         */
        public function generalSetup() {
            // Load the settings.
            $this->init_form_fields();
            $this->init_settings();
            // Define user set variables.
            $this->title = $this->get_option( 'title' );
            $this->description = $this->get_option( 'description' );
            $this->instructions = $this->get_option( 'instructions' );
            // Actions.
            add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options') );
        }

        /**
         * Shared init_form_fields — generates standard enabled/title/description fields.
         * Subclasses can override for custom fields.
         */
        public function init_form_fields() {
            $this->form_fields = array(
                'enabled'     => array(
                    'title'       => __( 'Enable/Disable', 'gyta-buyback' ),
                    'label'       => sprintf( __( 'Enable %s', 'gyta-buyback' ), $this->method_title ),
                    'type'        => 'checkbox',
                    'description' => '',
                    'default'     => $this->gateway_default_enabled,
                ),
                'title'       => array(
                    'title'       => __( 'Title', 'gyta-buyback' ),
                    'type'        => 'text',
                    'description' => __( 'This controls the title which the user sees during checkout.', 'gyta-buyback' ),
                    'default'     => ( '' !== $this->gateway_default_title ? __( $this->gateway_default_title, 'gyta-buyback' ) : '' ),
                    'desc_tip'    => true,
                ),
                'description' => array(
                    'title'       => __( 'Description', 'gyta-buyback' ),
                    'type'        => 'textarea',
                    'description' => __( 'This controls the description which the user sees during checkout.', 'gyta-buyback' ),
                    'default'     => ( '' !== $this->gateway_default_description ? __( $this->gateway_default_description, 'gyta-buyback' ) : '' ),
                ),
            );
        }

        /**
         * Shared payment_fields — generates HTML from $payment_fields_config.
         */
        public function payment_fields() {
            if ( empty( $this->payment_fields_config ) ) {
                if ( $this->description ) {
                    echo wp_kses_post( wpautop( $this->description ) );
                }
                return;
            }
            $fields = array();
            $default_fields = array();
            foreach ( $this->payment_fields_config as $field_def ) {
                $key = $field_def['key'];
                $label = $field_def['label'];
                $required_mark = ( !empty( $field_def['required'] ) ? '&nbsp;<span class="required">*</span>' : '' );
                // phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralText -- $label is a literal from $payment_fields_config, extracted from the settings form; the lookup resolves.
                $default_fields[$key] = '<p class="form-row form-row-first">
					<label for="' . esc_attr( $this->id ) . '-' . $key . '">' . esc_html__( $label, 'gyta-buyback' ) . $required_mark . '</label>
					<input id="' . esc_attr( $this->id ) . '-' . $key . '" class="input-text wcpti-form-' . $key . '" type="text" autocomplete="off" name="' . esc_attr( $this->id ) . '-' . $key . '" />
				</p>';
                // phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralText
            }
            $filter_name = ( $this->payment_fields_filter ? $this->payment_fields_filter : 'woocommerce_wcpti_' . str_replace( 'wcpti_', '', $this->id ) . '_form_fields' );
            $fields = wp_parse_args( $fields, apply_filters( $filter_name, $default_fields, $this->id ) );
            $this->outputPaymentInputFields( array(
                'fields' => $fields,
            ) );
        }

        /**
         * Shared process_payment — saves meta from $payment_fields_config,
         * then runs the standard order processing (EasyPost label, status update, cart empty).
         *
         * @param int $order_id The trade-in order being processed.
         * @return array Result and redirect URL for WooCommerce.
         */
        public function process_payment( $order_id ) {
            // Save payment-specific meta data.
            if ( !empty( $this->payment_fields_config ) ) {
                $order = wc_get_order( $order_id );
                foreach ( $this->payment_fields_config as $field_def ) {
                    $key = $field_def['key'];
                    $field_key = $this->id . '-' . $key;
                    $meta_key = $this->get_meta_key( $key );
                    $value = ( isset( $_POST[$field_key] ) ? sanitize_text_field( wp_unslash( $_POST[$field_key] ) ) : '' );
                    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- runs inside WooCommerce's checkout submit (its own nonce).
                    $order->update_meta_data( $meta_key, $value );
                }
                $order->save();
            }
            // Standard order processing — EasyPost label, status, cart.
            global $woocommerce;
            $order = wc_get_order( $order_id );
            $order_obj = new WC_Order($order_id);
            if ( !isLocalPickup( $order_obj ) ) {
                if ( get_option( 'wcpti_settings_vpfi_use_easypost' ) != 'no' ) {
                    // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- option may be unset (false) or 'no'; mixed-type comparison, loose intentional.
                    // Buying the label inline keeps it on the thank-you page, but
                    // checkout must never hang on a third party: cap the call, and
                    // if it fails or times out hand off to Action Scheduler rather
                    // than leaving the customer with no label and no recovery.
                    $wcpti_checkout_timeout = function () {
                        return (float) apply_filters( 'wcpti_checkout_easypost_timeout', 15.0 );
                    };
                    add_filter( 'wcpti_easypost_timeout', $wcpti_checkout_timeout, 99 );
                    $wcpti_is_kit = function_exists( 'wcpti_kits_enabled' ) && wcpti_kits_enabled();
                    if ( $wcpti_is_kit ) {
                        // Kit flow: ship the customer an EMPTY BOX first — an
                        // OUTBOUND label in the kit namespace. The inbound label
                        // is bought later, at "Mark kit sent" (includes/kits.php).
                        // Block checkout hits this same branch via gateway
                        // delegation; the Net flow never runs these gateways.
                        WCPTI_EasyPost::createLabel( array(
                            'orderObj'  => $order_obj,
                            'order_id'  => $order_id,
                            'direction' => 'outbound',
                            'role'      => 'kit',
                        ) );
                    } else {
                        WCPTI_EasyPost::createLabel( array(
                            'orderObj' => $order_obj,
                            'order_id' => $order_id,
                        ) );
                    }
                    remove_filter( 'wcpti_easypost_timeout', $wcpti_checkout_timeout, 99 );
                    wcpti_maybe_schedule_label_retry( $order_id, $wcpti_is_kit );
                }
            }
            $order = wc_get_order( $order_id );
            $order->update_status( 'on-hold', __( '"Order Created" email sent. Gyta Automatic Status Handling:', 'gyta-buyback' ) );
            $woocommerce->cart->empty_cart();
            return array(
                'result'   => 'success',
                'redirect' => $this->get_return_url( $order ),
            );
        }

        /**
         * Shared validate_fields — validates required fields from $payment_fields_config.
         */
        public function validate_fields() {
            foreach ( $this->payment_fields_config as $field_def ) {
                if ( empty( $field_def['required'] ) ) {
                    continue;
                }
                $field_key = $this->id . '-' . $field_def['key'];
                if ( !isset( $_POST[$field_key] ) || empty( sanitize_text_field( wp_unslash( $_POST[$field_key] ) ) ) ) {
                    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- runs inside WooCommerce's checkout submit (its own nonce).
                    // phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralText -- as above: a literal from $payment_fields_config.
                    /* translators: %s: the required checkout field's label */
                    wc_add_notice( sprintf( __( '%s is required', 'gyta-buyback' ), '<b>' . esc_html( __( $field_def['label'], 'gyta-buyback' ) ) . '</b>' ), 'error' );
                    // phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralText
                    return false;
                }
            }
            return true;
        }

        /**
         * Get the order meta key for a given field key.
         * Uses $meta_key_map for backward compatibility, or generates a default.
         *
         * @param string $field_key Field key from $payment_fields_config.
         * @return string Order meta key to store the field value under.
         */
        protected function get_meta_key( $field_key ) {
            if ( isset( $this->meta_key_map[$field_key] ) ) {
                return $this->meta_key_map[$field_key];
            }
            return '_wcpti_' . str_replace( '-', '_', $field_key );
        }

        /**
         * Render the gateway's checkout fieldset from pre-built form rows.
         *
         * @param array $params Array with a 'fields' key holding form-row HTML strings.
         */
        public function outputPaymentInputFields( $params = array() ) {
            $fields = $params['fields'];
            ?>

				<fieldset id="<?php 
            echo esc_attr( $this->id );
            ?>-wcpti-payment-form" class=' wc-payment-form'> <!-- wc-echeck-form -->
					<?php 
            do_action( 'woocommerce_wcpti_' . $this->id . '_form_start', $this->id );
            ?>
					<?php 
            if ( $this->description ) {
                echo wp_kses_post( wpautop( $this->description ) );
            }
            foreach ( $fields as $field ) {
                // Each $field is a complete, already-escaped form-row built above
                // (or supplied by the documented filter). wp_kses_post() would
                // strip the <input> elements outright, so it cannot be used here.
                echo $field;
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            }
            ?>
					<?php 
            do_action( 'woocommerce_wcpti_' . $this->id . '_form_end', $this->id );
            ?>
					<div class="clear"></div>
				</fieldset>
			<?php 
        }

    }

    /**
     * PayPal payout gateway.
     */
    class WCPTI_PayPal extends WCPTI_generic_gateway {
        /**
         * Default checkout title.
         *
         * @var string
         */
        protected $gateway_default_title = 'PayPal';

        /**
         * Default checkout description.
         *
         * @var string
         */
        protected $gateway_default_description = 'Get Paid via PayPal after we receive your package.';

        /**
         * Enabled by default.
         *
         * @var string
         */
        protected $gateway_default_enabled = 'yes';

        /**
         * Filter name for the checkout payment fields.
         *
         * @var string
         */
        protected $payment_fields_filter = 'woocommerce_wcpti_paypal_form_fields';

        /**
         * Checkout field definitions.
         *
         * @var array
         */
        protected $payment_fields_config = array(array(
            'key'      => 'paypal-email-address',
            'label'    => 'PayPal Email Address',
            'required' => true,
        ));

        /**
         * Field key => order meta key (backward compatible).
         *
         * @var array
         */
        protected $meta_key_map = array(
            'paypal-email-address' => '_wcpti_paypal_address',
        );

        /**
         * Configure gateway identity and run shared setup.
         */
        public function __construct() {
            $this->id = 'wcpti_paypal';
            $this->icon = apply_filters( 'woocommerce_paypal_icon', '' );
            $this->has_fields = true;
            $this->method_title = _x( 'PayPal TradeIn Payments', 'PayPal payment method', 'gyta-buyback' );
            $this->method_description = __( 'Pay via PayPal after the order is received from the customer.', 'gyta-buyback' );
            $this->generalSetup();
        }

    }

    /**
     * Check payout gateway.
     */
    class WCPTI_Check extends WCPTI_generic_gateway {
        /**
         * Default checkout title.
         *
         * @var string
         */
        protected $gateway_default_title = 'Check';

        /**
         * Default checkout description.
         *
         * @var string
         */
        protected $gateway_default_description = 'Receive a check payment after we receive your package.';

        /**
         * Enabled by default.
         *
         * @var string
         */
        protected $gateway_default_enabled = 'yes';

        /**
         * Configure gateway identity and run shared setup.
         */
        public function __construct() {
            $this->id = 'wcpti_check';
            $this->icon = apply_filters( 'woocommerce_cheque_icon', '' );
            $this->has_fields = false;
            $this->method_title = _x( 'Check TradeIn Payments', 'Check payment method', 'gyta-buyback' );
            $this->method_description = __( 'Mail a check after the order is received.', 'gyta-buyback' );
            $this->generalSetup();
        }

    }

    /**
     * Amazon Gift Card payout gateway.
     */
    class WCPTI_AmazonGiftCard extends WCPTI_generic_gateway {
        /**
         * Default checkout title.
         *
         * @var string
         */
        protected $gateway_default_title = 'Amazon Gift Card';

        /**
         * Default checkout description.
         *
         * @var string
         */
        protected $gateway_default_description = 'Receive an Amazon Gift Card after we receive your package.';

        /**
         * Disabled by default.
         *
         * @var string
         */
        protected $gateway_default_enabled = 'no';

        /**
         * Filter name for the checkout payment fields.
         *
         * @var string
         */
        protected $payment_fields_filter = 'woocommerce_wcpti_amazon_gift_card_form_fields';

        /**
         * Checkout field definitions.
         *
         * @var array
         */
        protected $payment_fields_config = array(array(
            'key'      => 'amazon-gift-card-address',
            'label'    => 'Amazon Gift Card email address',
            'required' => true,
        ));

        /**
         * Field key => order meta key (backward compatible).
         *
         * @var array
         */
        protected $meta_key_map = array(
            'amazon-gift-card-address' => '_wcpti_amazon-gift-card-address',
        );

        /**
         * Configure gateway identity and run shared setup.
         */
        public function __construct() {
            $this->id = 'wcpti_amazon_giftcard';
            $this->icon = apply_filters( 'woocommerce_cheque_icon', '' );
            $this->has_fields = true;
            $this->method_title = _x( 'Amazon Gift Card TradeIn Payment', 'Amazon Gift Card payment method', 'gyta-buyback' );
            $this->method_description = __( 'Send payment via Amazon Gift Card after the order is received.', 'gyta-buyback' );
            $this->generalSetup();
        }

    }

    /**
     * Store Credit (coupon payout) gateway — registered only on premium.
     */
    class WCPTI_StoreCredit extends WCPTI_generic_gateway {
        /**
         * Default checkout title.
         *
         * @var string
         */
        protected $gateway_default_title = 'Store Credit';

        /**
         * Default checkout description.
         *
         * @var string
         */
        protected $gateway_default_description = 'Receive store credit (a coupon code) after we receive your item.';

        /**
         * Disabled by default.
         *
         * @var string
         */
        protected $gateway_default_enabled = 'no';

        /**
         * Configure gateway identity and run shared setup.
         */
        public function __construct() {
            $this->id = 'wcpti_store_credit';
            $this->icon = apply_filters( 'woocommerce_cheque_icon', '' );
            $this->has_fields = false;
            $this->method_title = _x( 'Store Credit TradeIn Payments', 'Store credit payment method', 'gyta-buyback' );
            $this->method_description = __( 'Issue store credit (an automatically generated coupon) after the order is received.', 'gyta-buyback' );
            $this->generalSetup();
        }

    }

}

/**
 * Register the WCPTI payout gateways with WooCommerce.
 *
 * Premium-only gateways are appended only when premium code is available.
 *
 * @param array $methods Registered gateway class names.
 * @return array Gateway class names including the WCPTI payout gateways.
 */
function wcpti_add_gateways(  $methods  ) {
    $methods[] = 'WCPTI_Check';
    $methods[] = 'WCPTI_PayPal';
    $methods[] = 'WCPTI_AmazonGiftCard';
    return $methods;
}

add_filter( 'woocommerce_payment_gateways', 'wcpti_add_gateways' );
/**
 * Route payment gateways by cart mode.
 *
 * Our payout gateways all have IDs prefixed `wcpti_`. A trade-in cart pays the
 * customer → show only payout gateways; a normal purchase charges the customer
 * → show only the real gateways. In "buyback" mode every cart is a trade-in, so
 * only payout gateways are shown (previously all gateways were shown, which
 * could surface a "pay by card" method next to the payout methods).
 *
 * Zero-gateways guard: if filtering would leave the customer with no payment
 * method (e.g. dual mode enabled but no real gateway configured), we fall back
 * to the unfiltered set rather than dead-ending checkout with WooCommerce's
 * "no payment methods available" error.
 *
 * @param array $gateways Available gateways keyed by ID.
 * @return array
 */
function wcpti_filter_gateways_by_mode(  $gateways  ) {
    // Never interfere in wp-admin (e.g. manual order creation, settings).
    if ( is_admin() ) {
        return $gateways;
    }
    // In buyback mode every cart is a trade-in (a payout), so the shared filter
    // below keeps only payout gateways — no separate branch needed. A store still
    // on the default single "buyback" mode therefore no longer shows a stray
    // "pay by card" method next to the payout methods.
    $is_tradein = wcpti_cart_is_tradein();
    $filtered = array();
    foreach ( $gateways as $id => $gateway ) {
        $is_payout = 0 === strpos( $id, 'wcpti_' );
        if ( $is_tradein === $is_payout ) {
            // trade-in cart keeps payout gateways; purchase cart keeps the rest.
            $filtered[$id] = $gateway;
        }
    }
    // Don't strand the customer with no payment options.
    if ( empty( $filtered ) ) {
        return $gateways;
    }
    return $filtered;
}

add_filter( 'woocommerce_available_payment_gateways', 'wcpti_filter_gateways_by_mode', 100 );
/**
 * End: TradeIn Payment Methods
 */