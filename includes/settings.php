<?php

if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly
}
/**
 * Start: Settings tab
 **/
// from: https://www.speakinginbytes.com/2014/07/woocommerce-settings-tab/
class WCPTI_Settings_Tab {
    /**
     * Bootstraps the class and hooks required actions & filters.
     *
     * Note: The WooCommerce "settings tab" hooks have been removed since
     * v2.0 — settings now live under the dedicated Gyta Buyback admin page.
     * The class is retained so dashboard.php can call get_settings().
     */
    public static function init() {
        // Settings are rendered by admin/dashboard.php; no WC tab needed.
    }

    /**
     * Uses the WooCommerce options API to save settings via the @see woocommerce_update_options() function.
     *
     * @uses woocommerce_update_options()
     * @uses self::get_settings()
     */
    public static function update_settings() {
        woocommerce_update_options( self::get_settings() );
    }

    /**
     * Get all the settings for this plugin for @see woocommerce_admin_fields() function.
     *
     * @return array Array of settings for @see woocommerce_admin_fields() function.
     */
    public static function get_settings() {
        // https://www.easypost.com/service-levels-and-parcels
        $easypost_service_levels = (require WCPTI_PLUGIN_DIR . 'includes/data/easypost-service-levels.php');
        $activation_date = get_option( '_wcpti_settings_activation_date' );
        $settings = array();
        $settings[] = array(
            'name' => __( 'Gyta BuyBack Settings', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Please carefully utilize all of the settings below', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_ptis',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_header_end',
        );
        $settings[] = array(
            'name' => __( 'Mailing Address', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Where do you want the products you\'re buying to be mailed to?', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_mailing_address',
        );
        $settings[] = array(
            'name' => __( 'Company Name', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_company_name',
        );
        $settings[] = array(
            'name' => __( 'Name', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'Optional', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_shipping_name',
        );
        $settings[] = array(
            'name' => __( 'Address Line 1', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_address_1',
        );
        $settings[] = array(
            'name' => __( 'Address Line 2', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'Optional', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_address_2',
        );
        $settings[] = array(
            'name' => __( 'Town/City', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_city',
        );
        $settings[] = array(
            'name' => __( 'State or Province Abbreviation, or County if in the UK', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_state',
        );
        $settings[] = array(
            'name' => __( 'Postal Code', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_postal_code',
        );
        $settings[] = array(
            'name'    => __( 'Country', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'US' => __( 'United States', 'gyta-buyback' ),
                'AU' => __( 'Australia', 'gyta-buyback' ),
                'AT' => __( 'Austria', 'gyta-buyback' ),
                "CA" => __( 'Canada', 'gyta-buyback' ),
                "DE" => __( 'Germany', 'gyta-buyback' ),
                'ES' => __( 'Spain', 'gyta-buyback' ),
                'MX' => __( 'Mexico', 'gyta-buyback' ),
                "GB" => __( 'United Kingdom', 'gyta-buyback' ),
            ),
            'id'      => 'wcpti_settings_country',
        );
        $settings[] = array(
            'name' => __( 'Phone Number', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_shipping_phone_number',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_1_end',
        );
        $settings[] = array(
            'name' => __( 'Checkout Options', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Clean up and modify the WooCommerce default checkout options to make it more buyback friendly', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_checkout_options',
        );
        $settings[] = array(
            'name'     => __( 'Billing details replacement', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Change "Billing details" and "Billing & Shipping" to "Contact Information"', 'gyta-buyback' ),
            'desc_tip' => __( 'WooCommerce assumes you are selling a product instead of buying one.  This fixes a visual issue in the checkout process.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_billing_details_display_change',
            'default'  => 'yes',
        );
        $settings[] = array(
            'name'     => __( 'Remove Company Name', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Remove the "Company Name" input from Contact Information when checking out', 'gyta-buyback' ),
            'desc_tip' => __( 'One less field helps smooth out the checkout process.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_billing_details_remove_company_name',
            'default'  => 'yes',
        );
        $settings[] = array(
            'name'     => __( 'Customer Order Approval', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Require customers to approve received order changes before payment is processed', 'gyta-buyback' ),
            'desc_tip' => __( 'Best for businesses doing bulk or PO-based buybacks where changes to the order after receiving are common.', 'gyta-buyback' ),
            'id'       => 'wcpti_customer_order_approval_required',
            'default'  => 'no',
        );
        /*
        array(
        	'name' => __( 'Cart Shipping To Address', 'gyta-buyback' ),
        	'type' => 'checkbox',
        	//'options' => array('US'=>"United States", "CA"=>"Canada"),
        	'desc' => __( 'Remove the "Shipping to" and address display from the cart summary when checking out', 'gyta-buyback' ),
        	'desc_tip'  => __( 'Cleans up the display since showing the customer their own address is not relevant to buybacks.', 'gyta-buyback' ),
        	'id'   => 'wcpti_settings_remove_shipping_to_and_address',
        ),
        */
        /*
        array(
        	'name' => __( 'Remove Ship To', 'gyta-buyback' ),
        	'type' => 'checkbox',
        	//'options' => array('US'=>"United States", "CA"=>"Canada"),
        	'desc' => __( 'Remove the "Ship to a different address?" input when checking out', 'gyta-buyback' ),
        	'desc_tip'  => __( 'No need for a shipping address from the customer since you are not shipping items to them.', 'gyta-buyback' ),
        	'id'   => 'wcpti_settings_remove_ship_to',
        ),
        */
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_2_end',
        );
        $settings[] = array(
            'name' => __( 'Variable Product Fields', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Hide various fields in the product-variations administration screen to make it easier to set up and change prices.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_variable_product_options',
        );
        // Free plan: show grayed-out disabled fields with upgrade prompt
        $upgrade_url = admin_url( 'admin.php?page=wcpti-menu-pricing' );
        $upgrade_desc = sprintf(
            '<span style="color:#a7aaad;"><span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;vertical-align:text-bottom;"></span> %s <a href="%s">%s</a></span>',
            esc_html__( 'Simplify your product editing workflow.', 'gyta-buyback' ),
            esc_url( $upgrade_url ),
            esc_html__( 'Upgrade to Pro →', 'gyta-buyback' )
        );
        $disabled_fields = array(
            array(
                'key'  => 'Image',
                'name' => __( 'Image', 'gyta-buyback' ),
                'desc' => __( 'Hide Image display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'SKU',
                'name' => __( 'SKU', 'gyta-buyback' ),
                'desc' => __( 'Hide SKU display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'Stock Status',
                'name' => __( 'Stock Status', 'gyta-buyback' ),
                'desc' => __( 'Hide Stock Status display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'Description',
                'name' => __( 'Description', 'gyta-buyback' ),
                'desc' => __( 'Hide Description display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'Use EasyPost',
                'name' => __( 'Use EasyPost', 'gyta-buyback' ),
                'desc' => __( 'Use EasyPost to generate shipping labels', 'gyta-buyback' ),
            )
        );
        foreach ( $disabled_fields as $field ) {
            $settings[] = array(
                'name'              => $field['name'],
                'type'              => 'checkbox',
                'desc'              => '<span style="color:#a7aaad;">' . esc_html( $field['desc'] ) . '</span>',
                'id'                => 'wcpti_settings_vpfi_disabled_' . sanitize_key( $field['key'] ),
                'default'           => 'no',
                'custom_attributes' => array(
                    'disabled' => 'disabled',
                ),
            );
        }
        $settings[] = array(
            'type' => 'info',
            'text' => $upgrade_desc,
            'id'   => 'wcpti_settings_vpfi_upgrade_notice',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_variable_product_options_end',
        );
        $settings[] = array(
            'name' => __( 'EasyPost', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Use EasyPost to handle shipping label generation', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_easypost_options',
        );
        // mode is determined by the API key, shouldn't be based on selection here (EasyPost API doesn't line up with how they're distributing API keys)
        /*
        array(
        	'name' => __( 'Mode', 'gyta-buyback' ),
        	'type' => 'select',
        	'options' => array('production'=>"Production", "test"=>"Test"),
        	'desc' => __( 'Test mode will not charge shipping or generate valid shipping labels, but will allow for testing of the process.', 'gyta-buyback' ),
        	'id'   => 'wcpti_settings_easypost_mode',
        ),
        */
        $settings[] = array(
            'name' => __( 'API Key', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'In your EasyPost account, click on your account name in the left navigation and go to "API Keys"', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_easypost_api_key',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_easypost_end',
        );
        $settings[] = array(
            'name' => __( 'Webhooks', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => sprintf( __( 'Receive real-time tracking updates from EasyPost. Add this URL as a webhook in your <a href="https://www.easypost.com/account/webhooks" target="_blank">EasyPost Dashboard</a>: <code>%s</code>', 'gyta-buyback' ), esc_url( rest_url( 'wcpti/v1/easypost-webhook' ) ) ),
            'id'   => 'wcpti_settings_tab_section_title_webhooks',
        );
        $settings[] = array(
            'name' => __( 'Webhook Secret', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'HMAC secret from your EasyPost webhook configuration. Leave blank to skip signature validation (not recommended for production).', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_easypost_webhook_secret',
        );
        $settings[] = array(
            'name'    => __( 'Auto-Complete on Delivery', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Automatically mark orders as "Completed" when EasyPost reports the package as delivered.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_auto_complete_on_delivery',
            'default' => 'no',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_webhooks_end',
        );
        $settings[] = array(
            'name' => __( 'EasyPost Advanced', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Shipping service, label format, insurance, and carrier-specific options.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_easypost_advanced',
        );
        $settings[] = array(
            'name'    => __( 'Preferred Shipping Service', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => $easypost_service_levels,
            'desc'    => __( 'Selected your preferred shipping service.  If it is unavailable, the system will choose the least expensive available rate for you.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_compound_carrier_service',
        );
        $settings[] = array(
            'name'     => __( 'Skip Easypost Address Validation', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Disable Easypost Address Validation before creating shipping labels', 'gyta-buyback' ),
            'desc_tip' => __( 'Enable this option only if you are having repeated problems with EasyPost failing address verification. Using unvalidated addresses may cause shipping label errors.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_easypost_skip_address_validation',
            'default'  => 'no',
        );
        $settings[] = array(
            'name'    => __( 'Royal Mail Predefined Package', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => [
                ''             => __( 'Please Select', 'gyta-buyback' ),
                'LARGELETTER'  => 'LARGELETTER',
                'SMALLPARCEL'  => 'SMALLPARCEL',
                'MEDIUMPARCEL' => 'MEDIUMPARCEL',
                'LETTER'       => 'LETTER',
                'PRINTEDPAPER' => 'PRINTEDPAPER',
            ],
            'desc'    => __( 'For Royal Mail ONLY - Select a default package size for shipping label generation', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_royal_mail_predefined_package_size',
        );
        $settings[] = array(
            'name'    => __( 'Label Format', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                ''     => __( 'Default (carrier default)', 'gyta-buyback' ),
                'PNG'  => __( 'PNG (Image)', 'gyta-buyback' ),
                'PDF'  => __( 'PDF (Document)', 'gyta-buyback' ),
                'ZPL'  => __( 'ZPL (Thermal Printer)', 'gyta-buyback' ),
                'EPL2' => __( 'EPL2 (Thermal Printer)', 'gyta-buyback' ),
            ),
            'desc'    => __( 'Preferred format for shipping labels. Leave at default to use the carrier\'s standard format.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_label_format',
            'default' => '',
        );
        $settings[] = array(
            'name'    => __( 'Enable Shipping Insurance', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Automatically add shipping insurance to labels.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_enable_insurance',
            'default' => 'no',
        );
        $settings[] = array(
            'name'    => __( 'Insurance Amount', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'order_total' => __( 'Use Order Total', 'gyta-buyback' ),
                'custom'      => __( 'Custom Amount (enter below)', 'gyta-buyback' ),
            ),
            'desc'    => __( 'How to calculate the insurance value.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_insurance_amount',
            'default' => 'order_total',
        );
        $settings[] = array(
            'name'              => __( 'Custom Insurance Amount ($)', 'gyta-buyback' ),
            'type'              => 'number',
            'desc'              => __( 'Fixed insurance amount when "Custom Amount" is selected above.', 'gyta-buyback' ),
            'id'                => 'wcpti_settings_easypost_insurance_custom_amount',
            'default'           => '100',
            'custom_attributes' => array(
                'min'  => '0',
                'step' => '0.01',
            ),
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_easypost_advanced_end',
        );
        $settings[] = array(
            'name' => __( 'Email Content', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Additional customization to emails.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_email_options',
        );
        $settings[] = array(
            'name' => __( 'Local Drop Off Instructions', 'gyta-buyback' ),
            'type' => 'textarea',
            'desc' => __( 'Custom information for local drop-off customers. Default is "Thanks for your order.  Please drop off your item(s) during our normal business hours."', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_order_placed_local_drop_off',
        );
        $settings[] = array(
            'name' => __( 'Order Completed', 'gyta-buyback' ),
            'type' => 'textarea',
            'desc' => __( 'Email sent when status is changed to "Completed".  Default is "We have finished processing your order and your payment has been sent."', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_order_complete_email_content',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_title_email_options',
        );
        return apply_filters( 'wcpti_settings_tab_settings', $settings );
    }

}

WCPTI_Settings_Tab::init();
/**
 * End: Settings tab
 **/