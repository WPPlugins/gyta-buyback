<?php
/**
 * EasyPost Webhook Handler
 *
 * Registers a WP REST API endpoint to receive EasyPost webhook events
 * and processes tracker updates to automatically update order tracking data.
 *
 * @package GytaBuyBack
 * @since   2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCPTI_EasyPost_Webhooks {

    /**
     * Register hooks.
     */
    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_endpoint' ) );
    }

    /**
     * Register the webhook endpoint.
     * URL: POST /wp-json/wcpti/v1/easypost-webhook
     */
    public static function register_endpoint() {
        register_rest_route( 'wcpti/v1', '/easypost-webhook', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'handle_webhook' ),
            'permission_callback' => '__return_true', // Public endpoint, verified by HMAC
        ) );
    }

    /**
     * Handle an incoming EasyPost webhook event.
     *
     * @param WP_REST_Request $request The request object.
     * @return WP_REST_Response
     */
    public static function handle_webhook( $request ) {
        $body    = $request->get_body();
        $payload = json_decode( $body, true );

        if ( empty( $payload ) || ! isset( $payload['description'] ) ) {
            WCPTI_Logger::warning( 'EasyPost webhook: Empty or invalid payload received.' );
            return new WP_REST_Response( array( 'error' => 'Invalid payload' ), 400 );
        }

        // Verify webhook signature if secret is configured
        $webhook_secret = get_option( 'wcpti_settings_easypost_webhook_secret', '' );
        if ( ! empty( $webhook_secret ) ) {
            $signature = $request->get_header( 'X-Hmac-Signature' );
            if ( empty( $signature ) ) {
                WCPTI_Logger::warning( 'EasyPost webhook: Missing HMAC signature.' );
                return new WP_REST_Response( array( 'error' => 'Missing signature' ), 401 );
            }

            $expected = base64_encode( hash_hmac( 'sha256', $body, $webhook_secret, true ) );
            if ( ! hash_equals( $expected, $signature ) ) {
                WCPTI_Logger::error( 'EasyPost webhook: Invalid HMAC signature.' );
                return new WP_REST_Response( array( 'error' => 'Invalid signature' ), 401 );
            }
        }

        $event_type = $payload['description'];
        WCPTI_Logger::info( 'EasyPost webhook received: ' . $event_type );

        switch ( $event_type ) {
            case 'tracker.created':
            case 'tracker.updated':
                self::handle_tracker_event( $payload );
                break;

            default:
                WCPTI_Logger::debug( 'EasyPost webhook: Unhandled event type: ' . $event_type );
                break;
        }

        return new WP_REST_Response( array( 'status' => 'ok' ), 200 );
    }

    /**
     * Process a tracker event — update order tracking meta.
     *
     * @param array $payload Webhook payload.
     */
    private static function handle_tracker_event( $payload ) {
        if ( empty( $payload['result'] ) || empty( $payload['result']['tracking_code'] ) ) {
            WCPTI_Logger::warning( 'EasyPost webhook: Tracker event missing tracking_code.' );
            return;
        }

        $tracker        = $payload['result'];
        $tracking_code  = $tracker['tracking_code'];
        $tracking_status = isset( $tracker['status'] ) ? $tracker['status'] : '';
        $public_url     = isset( $tracker['public_url'] ) ? $tracker['public_url'] : '';

        WCPTI_Logger::info( "EasyPost tracker update: {$tracking_code} → {$tracking_status}" );

        // Find the order by tracking code
        $order = self::find_order_by_tracking( $tracking_code );
        if ( ! $order ) {
            WCPTI_Logger::warning( "EasyPost webhook: No order found for tracking code {$tracking_code}" );
            return;
        }

        $order_id = $order->get_id();

        // Update tracking meta
        $tracking_data = $order->get_meta( '_wcpti_easypost_tracking' );
        if ( ! is_array( $tracking_data ) ) {
            $tracking_data = array();
        }
        $tracking_data['status']         = $tracking_status;
        $tracking_data['tracking_code']  = $tracking_code;
        $tracking_data['public_url']     = $public_url;
        $tracking_data['updated_at']     = current_time( 'mysql' );

        if ( isset( $tracker['est_delivery_date'] ) ) {
            $tracking_data['est_delivery_date'] = $tracker['est_delivery_date'];
        }

        // Store tracking details (latest event)
        if ( ! empty( $tracker['tracking_details'] ) ) {
            $latest = end( $tracker['tracking_details'] );
            $tracking_data['latest_event'] = isset( $latest['message'] ) ? $latest['message'] : '';
            $tracking_data['latest_event_date'] = isset( $latest['datetime'] ) ? $latest['datetime'] : '';
        }

        $order->update_meta_data( '_wcpti_easypost_tracking', $tracking_data );
        $order->update_meta_data( '_wcpti_easypost_tracking_status', $tracking_status );
        $order->save();

        // Add order note
        $note = "Tracking Update ({$tracking_code}): {$tracking_status}";
        if ( ! empty( $tracking_data['latest_event'] ) ) {
            $note .= "\n" . $tracking_data['latest_event'];
        }
        $order->add_order_note( $note );

        // Auto-complete on delivery if enabled
        if ( $tracking_status === 'delivered' ) {
            $auto_complete = get_option( 'wcpti_settings_easypost_auto_complete_on_delivery', 'no' );
            if ( $auto_complete === 'yes' && ! $order->has_status( 'completed' ) ) {
                $order->update_status( 'completed', 'Auto-completed: Package delivered (EasyPost webhook).' );
                WCPTI_Logger::info( "Order #{$order_id} auto-completed — package delivered." );
            }
        }
    }

    /**
     * Find a WooCommerce order by tracking code.
     *
     * @param string $tracking_code EasyPost tracking code.
     * @return WC_Order|null
     */
    private static function find_order_by_tracking( $tracking_code ) {
        // Try the dedicated tracking code meta key first (fastest)
        $orders = wc_get_orders( array(
            'meta_key'   => '_wcpti_easypost_tracking_code',
            'meta_value' => $tracking_code,
            'limit'      => 1,
        ) );

        if ( ! empty( $orders ) ) {
            return $orders[0];
        }

        return null;
    }

    /**
     * Get the webhook URL for display in settings.
     *
     * @return string
     */
    public static function get_webhook_url() {
        return rest_url( 'wcpti/v1/easypost-webhook' );
    }
}
