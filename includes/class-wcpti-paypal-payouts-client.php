<?php
/**
 * PayPal Payouts API client (Pro).
 *
 * Thin REST client for the Payouts API — one payout batch per order attempt.
 * Idempotency is carried by the caller-supplied `sender_batch_id`
 * (`wcpti-{order}-a{attempt}`): PayPal rejects a duplicate batch id, which we
 * report as `duplicate` so the orchestrator can reconcile instead of paying
 * twice. OAuth tokens are cached in a transient (expiry − 60s); a 401 busts
 * the cache and retries ONCE.
 *
 * SECRET HYGIENE: the client secret and access token are never logged and
 * never appear in order notes. Log lines carry HTTP status + PayPal debug_id
 * only.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST client for the PayPal Payouts API: OAuth token handling, payout creation,
 * status lookups, and unclaimed-item cancellation.
 */
class WCPTI_PayPal_Payouts_Client {

	const TOKEN_TRANSIENT = 'wcpti_paypal_token';

	/**
	 * PayPal REST app client ID.
	 *
	 * @var string
	 */
	private $client_id;

	/**
	 * PayPal REST app client secret.
	 *
	 * @var string
	 */
	private $client_secret;

	/**
	 * Whether sandbox mode is enabled in settings.
	 *
	 * @var bool
	 */
	private $sandbox;

	/**
	 * Load credentials and mode from the plugin settings.
	 */
	public function __construct() {
		$this->client_id     = trim( (string) get_option( 'wcpti_settings_paypal_client_id', '' ) );
		$this->client_secret = trim( (string) get_option( 'wcpti_settings_paypal_client_secret', '' ) );
		$this->sandbox       = 'no' !== get_option( 'wcpti_settings_paypal_sandbox', 'yes' );
	}

	/**
	 * Whether PayPal Payouts is usable.
	 *
	 * @return bool Enabled in settings AND credentials present.
	 */
	public function is_configured() {
		return 'yes' === get_option( 'wcpti_settings_paypal_payouts_enabled', 'no' )
			&& '' !== $this->client_id
			&& '' !== $this->client_secret;
	}

	/**
	 * Whether the client is in sandbox mode.
	 *
	 * @return bool
	 */
	public function is_sandbox() {
		return $this->sandbox;
	}

	/**
	 * API host for the configured mode.
	 *
	 * @return string API base URL for the configured mode.
	 */
	private function base_url() {
		return $this->sandbox ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
	}

	/**
	 * Get (or mint) an OAuth access token.
	 *
	 * @param bool $force Skip the transient cache (after a 401).
	 * @return string|WP_Error
	 */
	private function get_access_token( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}
		delete_transient( self::TOKEN_TRANSIENT );

		$response = wp_remote_post(
			$this->base_url() . '/v1/oauth2/token',
			array(
				'timeout' => 30,
				'headers' => array(
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
					'Authorization' => 'Basic ' . base64_encode( $this->client_id . ':' . $this->client_secret ),
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => array( 'grant_type' => 'client_credentials' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || empty( $body['access_token'] ) ) {
			WCPTI_Logger::error( 'PayPal OAuth failed (HTTP ' . $code . ')', 'paypal_sign_in_failed', 'http_' . (int) $code );
			return new WP_Error( 'wcpti_paypal_auth', __( 'PayPal authentication failed — check the Client ID and Secret in Payouts settings.', 'gyta-buyback' ) );
		}
		$ttl = isset( $body['expires_in'] ) ? max( 60, (int) $body['expires_in'] - 60 ) : 300;
		set_transient( self::TOKEN_TRANSIENT, $body['access_token'], $ttl );
		return $body['access_token'];
	}

	/**
	 * Authenticated JSON request with one 401 retry.
	 *
	 * @param string     $method  GET|POST.
	 * @param string     $path    Path beginning with /.
	 * @param array|null $payload JSON payload for POST.
	 * @return array|WP_Error { code:int, body:array, debug_id:string }
	 */
	private function request( $method, $path, $payload = null ) {
		for ( $try = 0; $try < 2; $try++ ) {
			$token = $this->get_access_token( 1 === $try );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$args = array(
				'method'  => $method,
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
			);
			if ( null !== $payload ) {
				$args['body'] = wp_json_encode( $payload );
			}
			$response = wp_remote_request( $this->base_url() . $path, $args );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 401 === $code && 0 === $try ) {
				continue; // stale token — bust the cache and retry once.
			}
			return array(
				'code'     => $code,
				'body'     => json_decode( wp_remote_retrieve_body( $response ), true ),
				'debug_id' => (string) wp_remote_retrieve_header( $response, 'paypal-debug-id' ),
			);
		}
		return new WP_Error( 'wcpti_paypal_auth', __( 'PayPal authentication failed — check the Client ID and Secret in Payouts settings.', 'gyta-buyback' ) );
	}

	/**
	 * Send a payout for an order.
	 *
	 * @param WC_Order $order    Order (payment method wcpti_paypal).
	 * @param float    $amount   Amount in the ORDER currency.
	 * @param int      $attempt  Attempt number (re-keys the batch id).
	 * @return array { success, batch_id?, status?, duplicate?, error?, code? }
	 */
	public function create_payout( $order, $amount, $attempt ) {
		$receiver = (string) $order->get_meta( '_wcpti_paypal_address' );
		if ( '' === $receiver || ! is_email( $receiver ) ) {
			return array(
				'success' => false,
				'error'   => __( 'No valid PayPal email address on this order.', 'gyta-buyback' ),
			);
		}

		$currency = $order->get_currency();
		// PayPal rejects decimal fractions (even ".00") for zero-decimal currencies.
		$decimals = in_array( $currency, array( 'JPY', 'HUF', 'TWD' ), true ) ? 0 : 2;

		$batch_id = 'wcpti-' . $order->get_id() . '-a' . max( 1, (int) $attempt );
		$payload  = array(
			'sender_batch_header' => array(
				'sender_batch_id' => $batch_id,
				'email_subject'   => __( 'You have received your trade-in payout', 'gyta-buyback' ),
			),
			'items'               => array(
				array(
					'recipient_type' => 'EMAIL',
					'amount'         => array(
						'value'    => number_format( (float) $amount, $decimals, '.', '' ),
						'currency' => $currency,
					),
					'receiver'       => $receiver,
					'sender_item_id' => 'wcpti-order-' . $order->get_id(),
					/* translators: %s: order number */
					'note'           => sprintf( __( 'Trade-in payout for order %s', 'gyta-buyback' ), $order->get_order_number() ),
				),
			),
		);

		$res = $this->request( 'POST', '/v1/payments/payouts', $payload );
		if ( is_wp_error( $res ) ) {
			return array(
				'success'   => false,
				'error'     => $res->get_error_message(),
				'transient' => true,
			);
		}

		$body = is_array( $res['body'] ) ? $res['body'] : array();
		WCPTI_Logger::info( 'PayPal payout create for order #' . $order->get_id() . ': HTTP ' . $res['code'] . ( $res['debug_id'] ? ' (debug_id ' . $res['debug_id'] . ')' : '' ) );

		if ( 201 === $res['code'] && ! empty( $body['batch_header']['payout_batch_id'] ) ) {
			return array(
				'success'  => true,
				'batch_id' => (string) $body['batch_header']['payout_batch_id'],
				'status'   => (string) $body['batch_header']['batch_status'],
			);
		}

		$err_name = isset( $body['name'] ) ? (string) $body['name'] : '';
		$err_msg  = isset( $body['message'] ) ? (string) $body['message'] : '';

		// Duplicate batch id — the idempotency key did its job: a payout with
		// this key already exists, so report "already sent" instead of failing.
		// PayPal buries the signal in details[] ({"name":"USER_BUSINESS_ERROR",
		// "details":[{"issue":"Batch with given sender_batch_id already exists"}]});
		// the top-level message is a generic "User business error".
		$dup_haystack = $err_name . ' ' . $err_msg;
		if ( isset( $body['details'] ) && is_array( $body['details'] ) ) {
			foreach ( $body['details'] as $detail ) {
				$dup_haystack .= ' ' . ( isset( $detail['issue'] ) ? $detail['issue'] : '' ) . ' ' . ( isset( $detail['description'] ) ? $detail['description'] : '' );
			}
		}
		if ( 400 === $res['code'] && ( false !== stripos( $dup_haystack, 'already exist' ) || false !== stripos( $dup_haystack, 'ALREADY_EXISTS' ) ) ) {
			return array(
				'success'   => true,
				'duplicate' => true,
				'batch_id'  => '',
				'status'    => 'PENDING',
			);
		}

		if ( 403 === $res['code'] ) {
			return array(
				'success' => false,
				'code'    => 403,
				'error'   => __( 'PayPal refused the payout (403). Enable "Payouts" for this app on developer.paypal.com and make sure your PayPal business account is approved for Payouts.', 'gyta-buyback' ),
			);
		}

		return array(
			'success'   => false,
			'code'      => $res['code'],
			'error'     => trim( $err_name . ' ' . $err_msg . ( $res['debug_id'] ? ' (debug_id ' . $res['debug_id'] . ')' : '' ) ),
			// 5xx/429/0 are AMBIGUOUS: PayPal may have accepted the batch before
			// the response was lost. Treating them as confirmed-dead is what lets
			// a retry mint a new sender_batch_id and pay the customer twice.
			'transient' => $this->is_ambiguous_http( $res['code'] ),
		);
	}

	/**
	 * Is this HTTP status ambiguous rather than a confirmed rejection?
	 *
	 * @param int $code HTTP status.
	 * @return bool
	 */
	private function is_ambiguous_http( $code ) {
		$code = (int) $code;
		return $code >= 500 || 429 === $code || 0 === $code;
	}

	/**
	 * Fetch the status of a payout batch.
	 *
	 * @param string $batch_id PayPal payout_batch_id.
	 * @return array { success, state?: processing|success|unclaimed|failed, txn_id?, raw?, error? }
	 */
	public function get_payout_status( $batch_id ) {
		$res = $this->request( 'GET', '/v1/payments/payouts/' . rawurlencode( $batch_id ) );
		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'error'   => $res->get_error_message(),
			);
		}
		$body = is_array( $res['body'] ) ? $res['body'] : array();
		if ( 200 !== $res['code'] ) {
			return array(
				'success' => false,
				/* translators: %d: HTTP status code */
				'error'   => sprintf( __( 'PayPal status lookup failed (HTTP %d).', 'gyta-buyback' ), $res['code'] ) . ( $res['debug_id'] ? ' debug_id ' . $res['debug_id'] : '' ),
			);
		}

		// Single-item batches: the item's transaction_status is authoritative.
		$item_status  = isset( $body['items'][0]['transaction_status'] ) ? strtoupper( (string) $body['items'][0]['transaction_status'] ) : '';
		$batch_status = isset( $body['batch_header']['batch_status'] ) ? strtoupper( (string) $body['batch_header']['batch_status'] ) : '';
		$txn_id       = isset( $body['items'][0]['transaction_id'] ) ? (string) $body['items'][0]['transaction_id'] : '';
		$item_id      = isset( $body['items'][0]['payout_item_id'] ) ? (string) $body['items'][0]['payout_item_id'] : '';
		$status       = '' !== $item_status ? $item_status : $batch_status;

		$map = array(
			'SUCCESS'   => 'success',
			'UNCLAIMED' => 'unclaimed',
			'FAILED'    => 'failed',
			'RETURNED'  => 'failed',
			'BLOCKED'   => 'failed',
			'REFUNDED'  => 'failed',
			'REVERSED'  => 'failed',
			'DENIED'    => 'failed',
			'CANCELED'  => 'failed',
		);
		return array(
			'success' => true,
			'state'   => isset( $map[ $status ] ) ? $map[ $status ] : 'processing',
			'txn_id'  => $txn_id,
			'item_id' => $item_id,
			'raw'     => $status,
		);
	}

	/**
	 * Cancel an UNCLAIMED payout item so the money returns before a resend.
	 *
	 * @param string $item_id PayPal payout_item_id.
	 * @return array { success, raw?, error? }
	 */
	public function cancel_payout_item( $item_id ) {
		$res = $this->request( 'POST', '/v1/payments/payouts-item/' . rawurlencode( $item_id ) . '/cancel' );
		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'error'   => $res->get_error_message(),
			);
		}
		$body   = is_array( $res['body'] ) ? $res['body'] : array();
		$status = isset( $body['transaction_status'] ) ? strtoupper( (string) $body['transaction_status'] ) : '';
		if ( in_array( $res['code'], array( 200, 201 ), true ) && 'RETURNED' === $status ) {
			return array(
				'success' => true,
				'raw'     => $status,
			);
		}
		// Already returned/refunded (e.g. the 30-day auto-return happened) also
		// means the money is safe to resend.
		$err_name = isset( $body['name'] ) ? (string) $body['name'] : '';
		if ( false !== stripos( $err_name, 'ALREADY' ) || in_array( $status, array( 'RETURNED', 'REFUNDED', 'REVERSED' ), true ) ) {
			return array(
				'success' => true,
				'raw'     => '' !== $status ? $status : $err_name,
			);
		}
		return array(
			'success' => false,
			/* translators: %d: HTTP status code */
			'error'   => sprintf( __( 'PayPal did not confirm the cancellation (HTTP %d).', 'gyta-buyback' ), $res['code'] ) . ( isset( $body['message'] ) ? ' ' . $body['message'] : '' ),
		);
	}
}
