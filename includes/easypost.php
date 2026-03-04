<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * EasyPost Integration — Thin Wrapper
 *
 * Delegates to WCPTI_EasyPost_Client (SDK-first, legacy fallback).
 * Public interface preserved for backward compatibility.
 *
 * @package GytaBuyBack
 * @since 2.0.0
 */

class WCPTI_EasyPost {

    /**
     * Validate a customer's address via EasyPost.
     *
     * @param array $params Billing address fields + order_id.
     * @return array ['success' => bool, 'message' => string|array, 'response' => string]
     */
    static function validateAddress( $params = array() ) {
        $easypost_api_key = get_option( 'wcpti_settings_easypost_api_key' );
        if ( $easypost_api_key == '' ) {
            return array( 'success' => false, 'message' => 'EasyPost API Key not on file, cannot verify address' );
        }

        // Build address array from billing params
        $address = array();
        $address['street1'] = $params['billing_address_1'];
        $street2 = $params['billing_address_2'];
        if ( $street2 ) {
            $address['street2'] = $street2;
        }
        $address['city']    = $params['billing_city'];
        $address['state']   = $params['billing_state'];
        $address['zip']     = $params['billing_postcode'];
        $address['country'] = $params['billing_country'];
        $address['phone']   = preg_replace( '/[^0-9]/', '', $params['billing_phone'] );

        // Validate required fields before hitting the API
        if ( strlen( $address['phone'] ) < 10 ) {
            return array( 'success' => false, 'message' => 'Invalid phone number: must be 10 digits' );
        }
        if ( $address['street1'] == '' ) {
            return array( 'success' => false, 'message' => 'Required field missing: Street' );
        }
        if ( $address['city'] == '' ) {
            return array( 'success' => false, 'message' => 'Required field missing: City' );
        }
        if ( $address['country'] == 'GB' ) {
            // UK doesn't require state
        } else {
            if ( $address['state'] == '' ) {
                return array( 'success' => false, 'message' => 'Required field missing: State, Province' );
            }
        }
        if ( $address['zip'] == '' ) {
            return array( 'success' => false, 'message' => 'Required field missing: Postal Code' );
        }
        if ( $address['country'] == '' ) {
            return array( 'success' => false, 'message' => 'Required field missing: Country' );
        }

        // Delegate to SDK wrapper
        $client = new WCPTI_EasyPost_Client();
        $result = $client->validate_address( $address );

        // Store response on the order if available
        $order_id = isset( $params['order_id'] ) ? $params['order_id'] : 0;
        if ( $order_id ) {
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $response_body = isset( $result['response'] ) ? $result['response'] : wp_json_encode( $result );
                $order->update_meta_data( '_wcpti_easypost_address_validation_response_body', $response_body );
                $order->save();
            } else {
                return array(
                    'success'  => false,
                    'message'  => 'Order not found.',
                    'response' => isset( $result['response'] ) ? $result['response'] : '',
                );
            }
        }

        return $result;
    }

    /**
     * Create a shipping label for an order.
     *
     * @param array $params {
     *     @type WC_Order $orderObj  The WooCommerce order object.
     *     @type int      $order_id  The order ID.
     * }
     * @return bool|null True on success, null on failure (errors stored in order meta).
     */
    static function createLabel( $params = array() ) {
        $orderObj = $params['orderObj'];
        $order_id = $params['order_id'];
        $order    = wc_get_order( $order_id );

        // Clear previous errors
        $order->update_meta_data( '_wcpti_easypost_error', null );
        $order->update_meta_data( '_wcpti_easypost_error_debug', null );
        $order->save();

        $easypost_api_key = get_option( 'wcpti_settings_easypost_api_key' );
        if ( $easypost_api_key == '' ) {
            $order->update_meta_data( '_wcpti_easypost_error', 'Configuration Error Code 212' );
            $order->save();
            return;
        }

        // Build TO address (merchant/store - where items are shipped TO)
        $to_address = array();
        $to_address['name']    = sanitize_text_field( get_option( 'wcpti_settings_shipping_name' ) );
        $to_address['street1'] = sanitize_text_field( get_option( 'wcpti_settings_address_1' ) );
        $street2 = sanitize_text_field( get_option( 'wcpti_settings_address_2' ) );
        if ( $street2 ) {
            $to_address['street2'] = $street2;
        }
        $to_address['city']    = sanitize_text_field( get_option( 'wcpti_settings_city' ) );
        $to_address['state']   = sanitize_text_field( get_option( 'wcpti_settings_state' ) );
        $to_address['zip']     = sanitize_text_field( get_option( 'wcpti_settings_postal_code' ) );
        $to_address['country'] = sanitize_text_field( get_option( 'wcpti_settings_country' ) );
        $to_address['company'] = sanitize_text_field( get_option( 'wcpti_settings_company_name' ) );
        $to_address['phone']   = sanitize_text_field( get_option( 'wcpti_settings_shipping_phone_number' ) );

        // Build FROM address (customer - where items ship FROM)
        $from_address = array();
        $from_address['name']    = sanitize_text_field( $orderObj->get_shipping_first_name() . ' ' . $orderObj->get_shipping_last_name() );
        $from_address['street1'] = sanitize_text_field( $orderObj->get_shipping_address_1() );
        $street2 = sanitize_text_field( $orderObj->get_shipping_address_2() );
        if ( $street2 ) {
            $from_address['street2'] = $street2;
        }
        $from_address['city'] = sanitize_text_field( $orderObj->get_shipping_city() );
        if ( $orderObj->get_shipping_state() ) {
            $from_address['state'] = sanitize_text_field( $orderObj->get_shipping_state() );
        }
        $from_address['zip']     = sanitize_text_field( $orderObj->get_shipping_postcode() );
        $from_address['country'] = sanitize_text_field( $orderObj->get_shipping_country() );
        $shipping_from_array     = $orderObj->get_address();
        $from_address['phone']   = sanitize_text_field( $shipping_from_array['phone'] );

        // Calculate weight in ounces
        $weight        = $order->get_meta( '_cart_weight' );
        $weight_ounces = false;
        if ( $weight == '' || $weight == '0' ) {
            $item_count = $orderObj->get_item_count();
            if ( $item_count == '' ) {
                $item_count = 1;
            }
            $weight_ounces = ( $item_count * 16 ); // assume 2 lbs per item
        } else {
            $weight_units = get_option( 'woocommerce_weight_unit' );
            if ( $weight_units == 'lbs' ) {
                $weight_ounces = round( $weight * 16.0, 1 );
            } elseif ( $weight_units == 'kg' ) {
                $weight_ounces = round( $weight * 35.274, 1 );
            } elseif ( $weight_units == 'g' ) {
                $weight_ounces = round( $weight / 28.35, 1 );
            } elseif ( $weight_units == 'oz' ) {
                $weight_ounces = round( $weight, 1 );
            }
        }

        // Build parcel
        $parcel           = array();
        $parcel['weight'] = $weight_ounces;
        $carrier_service  = get_option( 'wcpti_settings_easypost_compound_carrier_service' );
        $carrier          = '';
        $service          = '';
        if ( $carrier_service != '' ) {
            list( $carrier, $service ) = explode( '.', $carrier_service );
        }
        if ( strtolower( $carrier ) == 'royalmail' && get_option( 'wcpti_settings_easypost_royal_mail_predefined_package_size' ) != '' ) {
            $parcel['predefined_package'] = get_option( 'wcpti_settings_easypost_royal_mail_predefined_package_size' );
        }

        // Build options
        $options = array( 'print_custom_1' => 'Order # ' . $orderObj->get_id() );

        // Interlink Express needs PDF label format
        if ( str_starts_with( strtolower( $carrier ), 'interlink' ) ) {
            $options['label_format'] = 'PDF';
            $options['label_size']   = '8.5x11';
        }

        // Label format override (Phase 4D)
        $label_format = get_option( 'wcpti_settings_easypost_label_format', '' );
        if ( $label_format && $label_format !== 'default' ) {
            $options['label_format'] = $label_format;
        }

        // Insurance (Phase 4C)
        $insurance_amount = 0;
        if ( get_option( 'wcpti_settings_easypost_insurance_enabled' ) === 'yes' ) {
            $insurance_default = get_option( 'wcpti_settings_easypost_insurance_amount', '' );
            if ( $insurance_default === 'order_total' || $insurance_default === '' ) {
                $insurance_amount = (float) $order->get_total();
            } else {
                $insurance_amount = (float) $insurance_default;
            }
        }

        // Delegate to SDK wrapper
        $client = new WCPTI_EasyPost_Client();
        $result = $client->create_and_buy_shipment(
            array(
                'to_address'   => $to_address,
                'from_address' => $from_address,
                'parcel'       => $parcel,
                'options'      => $options,
                'carrier'      => $carrier,
                'service'      => $service,
                'insurance'    => $insurance_amount > 0 ? (string) $insurance_amount : '',
            ),
            $order
        );

        if ( $result['success'] ) {
            return true;
        }

        return null;
    }
}