<?php // phpcs:disable WordPress.Files.FileName -- legacy filename predates WPCS adoption; renaming breaks require paths in shipped zips.
/**
 * WP-CLI Commands for Gyta Buyback
 *
 * Usage:
 *   wp gyta diagnose                  — Run plugin diagnostics
 *   wp gyta settings                  — List all settings
 *   wp gyta get <key>                 — Get a setting value
 *   wp gyta set <key> <value>         — Set a setting value
 *   wp gyta status                    — Show EasyPost status
 *   wp gyta test-address              — Test address validation
 *   wp gyta test-label <order_id>     — Create a test label
 *   wp gyta refund <order_id>         — Refund a shipping label
 *
 * @package GytaBuyback
 * @since   2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Nothing here is useful outside WP-CLI; bail rather than define the command.
if ( ! defined( 'WP_CLI' ) ) {
	return;
}

/**
 * WP-CLI command class exposing the `wp gyta` diagnostics and settings commands.
 */
class WCPTI_CLI_Command extends WP_CLI_Command {

	/**
	 * All plugin settings keys mapped to labels.
	 */
	private static function get_settings_map() {
		return array(
			'wcpti_settings_company_name'                 => 'Company Name',
			'wcpti_settings_shipping_name'                => 'Shipping Name',
			'wcpti_settings_address_1'                    => 'Address Line 1',
			'wcpti_settings_address_2'                    => 'Address Line 2',
			'wcpti_settings_city'                         => 'City',
			'wcpti_settings_state'                        => 'State',
			'wcpti_settings_postal_code'                  => 'Postal Code',
			'wcpti_settings_country'                      => 'Country',
			'wcpti_settings_shipping_phone_number'        => 'Phone Number',
			'wcpti_settings_checkout_product_title'       => 'Checkout Product Title',
			'wcpti_settings_checkout_product_title_tag'   => 'Product Title Tag',
			'wcpti_settings_show_categories_on_checkout_page' => 'Show Categories on Checkout',
			'wcpti_customer_order_approval_required'      => 'Customer Approval Required',
			'wcpti_settings_vpfi_use_easypost'            => 'Use EasyPost',
			'wcpti_settings_vpfi_field_title'             => 'Field Title',
			'wcpti_settings_vpfi_field_description'       => 'Field Description',
			'wcpti_settings_vpfi_field_type'              => 'Field Type',
			'wcpti_settings_easypost_api_key'             => 'EasyPost API Key',
			'wcpti_settings_easypost_compound_carrier_service' => 'Carrier.Service',
			'wcpti_settings_easypost_royal_mail_predefined_package_size' => 'Royal Mail Package Size',
			'wcpti_settings_order_placed_local_drop_off'  => 'Local Drop-Off Instructions',
			'wcpti_settings_order_complete_email_content' => 'Order Complete Email Content',
		);
	}

	/**
	 * List all Gyta Buyback settings.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp gyta settings
	 *     wp gyta settings --format=json
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments; supports 'format'.
	 */
	public function settings( $args, $assoc_args ) {
		$map  = self::get_settings_map();
		$rows = array();
		foreach ( $map as $key => $label ) {
			$value = get_option( $key, '' );
			if ( 'wcpti_settings_easypost_api_key' === $key && $value ) {
				$value = substr( $value, 0, 8 ) . '...' . substr( $value, -4 );
			}
			$rows[] = array(
				'Key'   => $key,
				'Label' => $label,
				'Value' => is_array( $value ) ? wp_json_encode( $value ) : (string) $value,
			);
		}
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		\WP_CLI\Utils\format_items( $format, $rows, array( 'Key', 'Label', 'Value' ) );
	}

	/**
	 * Get a specific setting value.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : The setting key.
	 *
	 * ## EXAMPLES
	 *     wp gyta get wcpti_settings_country
	 *
	 * @param array $args       Positional arguments; [0] is the setting key.
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function get( $args, $assoc_args ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- WP-CLI command signature.
		$key   = $args[0];
		$map   = self::get_settings_map();
		$value = get_option( $key, null );
		if ( null === $value ) {
			WP_CLI::warning( "Setting '$key' not found." );
			return;
		}
		$label = isset( $map[ $key ] ) ? $map[ $key ] : $key;
		WP_CLI::log( "$label ($key): " . ( is_array( $value ) ? wp_json_encode( $value ) : $value ) );
	}

	/**
	 * Set a setting value.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : The setting key.
	 *
	 * <value>
	 * : The new value.
	 *
	 * ## EXAMPLES
	 *     wp gyta set wcpti_settings_country US
	 *     wp gyta set wcpti_settings_easypost_compound_carrier_service usps.Priority
	 *
	 * @param array $args       Positional arguments; [0] is the setting key, [1] the new value.
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function set( $args, $assoc_args ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- WP-CLI command signature.
		$key   = $args[0];
		$value = $args[1];
		$map   = self::get_settings_map();
		if ( ! isset( $map[ $key ] ) ) {
			WP_CLI::warning( "Unknown setting key: $key. Proceeding anyway." );
		}
		update_option( $key, $value );
		$label = isset( $map[ $key ] ) ? $map[ $key ] : $key;
		WP_CLI::success( "$label ($key) set to: $value" );
	}

	/**
	 * Show EasyPost integration status.
	 *
	 * ## EXAMPLES
	 *     wp gyta status
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function status( $args, $assoc_args ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- WP-CLI command signature.
		$client = new WCPTI_EasyPost_Client();
		WP_CLI::log( 'EasyPost Status:' );
		WP_CLI::log( '  SDK Available: ' . ( class_exists( '\EasyPost\EasyPostClient' ) ? 'Yes' : 'No' ) );
		WP_CLI::log( '  SDK Active:    ' . ( $client->is_sdk_active() ? 'Yes' : 'No' ) );
		WP_CLI::log( '  Key Mode:      ' . $client->get_key_mode() );
		WP_CLI::log( '  API Key:       ' . ( get_option( 'wcpti_settings_easypost_api_key' ) ? 'Set' : 'Not set' ) );
		WP_CLI::log( '  Service:       ' . get_option( 'wcpti_settings_easypost_compound_carrier_service', '(none)' ) );
	}

	/**
	 * Test EasyPost address validation.
	 *
	 * ## OPTIONS
	 *
	 * [--street=<street>]
	 * : Street address. Default: 417 Montgomery Street
	 *
	 * [--city=<city>]
	 * : City. Default: San Francisco
	 *
	 * [--state=<state>]
	 * : State. Default: CA
	 *
	 * [--zip=<zip>]
	 * : Postal code. Default: 94104
	 *
	 * [--country=<country>]
	 * : Country. Default: US
	 *
	 * [--phone=<phone>]
	 * : Phone. Default: 4155551234
	 *
	 * ## EXAMPLES
	 *     wp gyta test-address
	 *     wp gyta test-address --street="388 Market St" --zip=94111
	 *
	 * @subcommand test-address
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments; supports street, city, state, zip, country, phone.
	 */
	public function test_address( $args, $assoc_args ) {
		$result = WCPTI_EasyPost::validateAddress(
			array(
				'billing_address_1' => isset( $assoc_args['street'] ) ? $assoc_args['street'] : '417 Montgomery Street',
				'billing_address_2' => '',
				'billing_city'      => isset( $assoc_args['city'] ) ? $assoc_args['city'] : 'San Francisco',
				'billing_state'     => isset( $assoc_args['state'] ) ? $assoc_args['state'] : 'CA',
				'billing_postcode'  => isset( $assoc_args['zip'] ) ? $assoc_args['zip'] : '94104',
				'billing_country'   => isset( $assoc_args['country'] ) ? $assoc_args['country'] : 'US',
				'billing_phone'     => isset( $assoc_args['phone'] ) ? $assoc_args['phone'] : '4155551234',
			)
		);
		if ( $result['success'] ) {
			WP_CLI::success( 'Address is valid.' );
		} else {
			$msg = is_array( $result['message'] ) ? implode( ', ', $result['message'] ) : $result['message'];
			WP_CLI::error( 'Address validation failed: ' . $msg );
		}
	}

	/**
	 * Create a shipping label for an order.
	 *
	 * ## OPTIONS
	 *
	 * <order_id>
	 * : The WooCommerce order ID.
	 *
	 * ## EXAMPLES
	 *     wp gyta test-label 15
	 *
	 * @subcommand test-label
	 *
	 * @param array $args       Positional arguments; [0] is the order ID.
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function test_label( $args, $assoc_args ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- WP-CLI command signature.
		$order_id = (int) $args[0];
		$order    = wc_get_order( $order_id );
		if ( ! $order ) {
			WP_CLI::error( "Order #$order_id not found." );
		}
		WP_CLI::log( "Creating label for order #$order_id..." );
		$result = WCPTI_EasyPost::createLabel(
			array(
				'orderObj' => $order,
				'order_id' => $order_id,
			)
		);
		$order  = wc_get_order( $order_id );
		if ( true === $result ) {
			WP_CLI::success( 'Label created.' );
			WP_CLI::log( '  Shipment ID:  ' . $order->get_meta( '_wcpti_easypost_shipment_id' ) );
			WP_CLI::log( '  Tracking:     ' . $order->get_meta( '_wcpti_easypost_tracking_code' ) );
			WP_CLI::log( '  Label URL:    ' . $order->get_meta( '_wcpti_easypost_postage_label_png_url' ) );
			$rate = $order->get_meta( 'wcpti_easypost_selected_rate' );
			if ( is_array( $rate ) && ! empty( $rate ) ) {
				WP_CLI::log( '  Rate:         $' . $rate['rate'] . ' ' . $rate['carrier'] . ' ' . $rate['service'] );
			}
		} else {
			$error_meta = $order->get_meta( '_wcpti_easypost_error' );
			WP_CLI::error( 'Label creation failed: ' . ( $error_meta ? $error_meta : 'Unknown error' ) );
		}
	}

	/**
	 * Refund a shipping label for an order.
	 *
	 * ## OPTIONS
	 *
	 * <order_id>
	 * : The WooCommerce order ID.
	 *
	 * ## EXAMPLES
	 *     wp gyta refund 15
	 *
	 * @param array $args       Positional arguments; [0] is the order ID.
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function refund( $args, $assoc_args ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- WP-CLI command signature.
		$order_id = (int) $args[0];
		$order    = wc_get_order( $order_id );
		if ( ! $order ) {
			WP_CLI::error( "Order #$order_id not found." );
		}
		$shipment_id = $order->get_meta( '_wcpti_easypost_shipment_id' );
		if ( empty( $shipment_id ) ) {
			WP_CLI::error( 'No shipment found on order #' . $order_id );
		}
		WP_CLI::log( "Refunding shipment $shipment_id..." );
		$client = new WCPTI_EasyPost_Client();
		$result = $client->refund_shipment( $shipment_id );
		if ( $result['success'] ) {
			$order->update_meta_data( '_wcpti_easypost_refund_status', $result['status'] );
			$order->save();
			/* translators: %s: refund status */
			$order->add_order_note( sprintf( __( 'Label refund via WP-CLI. Status: %s', 'gyta-buyback' ), $result['status'] ) );
			WP_CLI::success( 'Refund status: ' . $result['status'] );
		} else {
			WP_CLI::error( 'Refund failed: ' . $result['error'] );
		}
	}

	/**
	 * Run diagnostics on the plugin.
	 *
	 * ## EXAMPLES
	 *     wp gyta diagnose
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function diagnose( $args, $assoc_args ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- WP-CLI command signature.
		WP_CLI::log( '=== Gyta Buyback Diagnostics ===' );
		WP_CLI::log( '' );
		WP_CLI::log( 'Plugin Version:  ' . WCPTI_VERSION );
		WP_CLI::log( 'DB Version:      ' . get_option( 'wcpti_db_version', 'not set' ) );
		WP_CLI::log( 'PHP Version:     ' . PHP_VERSION );
		WP_CLI::log( 'WC Version:      ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : 'not loaded' ) );

		$client = new WCPTI_EasyPost_Client();
		WP_CLI::log( '' );
		WP_CLI::log( 'EasyPost SDK:    ' . ( $client->is_sdk_active() ? 'Active (' . $client->get_key_mode() . ' mode)' : 'Inactive' ) );
		WP_CLI::log( '' );

		$classes = array( 'WCPTI_EasyPost', 'WCPTI_EasyPost_Client', 'WCPTI_Logger', 'WCPTI_Migrator', 'WCPTI_Settings_Tab', 'WCPTI_generic_gateway' );
		$missing = 0;
		foreach ( $classes as $c ) {
			if ( ! class_exists( $c ) ) {
				WP_CLI::warning( "Class $c missing!" );
				++$missing;
			}
		}
		WP_CLI::log( 'Classes:         ' . ( count( $classes ) - $missing ) . '/' . count( $classes ) . ' loaded' );

		$gateways = WC()->payment_gateways()->payment_gateways();
		$gw_count = 0;
		foreach ( $gateways as $id => $gw ) {
			if ( str_starts_with( $id, 'wcpti_' ) ) {
				++$gw_count;
			}
		}
		WP_CLI::log( 'Gateways:        ' . $gw_count . ' registered' );
		WP_CLI::log( 'Settings:        ' . count( WCPTI_Settings_Tab::get_settings() ) . ' fields' );
		WP_CLI::log( '' );
		WP_CLI::success( 'Diagnostics complete.' );
	}
}

WP_CLI::add_command( 'gyta', 'WCPTI_CLI_Command' );
