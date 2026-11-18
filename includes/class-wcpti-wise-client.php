<?php
/**
 * Wise (TransferWise) API client (Pro).
 *
 * Pays UK Bank Transfer trade-in orders from the merchant's Wise balance:
 * quote → recipient → transfer → fund (BALANCE). Idempotency rides Wise's
 * `customerTransactionId` — a UUID that the ORCHESTRATOR persists to the order
 * (`_wcpti_wise_ctid`) BEFORE the transfer call, so a crash between request
 * and response can never double-pay (Wise returns the original transfer for a
 * repeated ctid).
 *
 * Recipient details come from the UK Bank Transfer gateway's checkout fields
 * (meta prefix `_uk-bank-transfer-*` — the hyphenated prefix quirk is
 * load-bearing, resolved via WCPTI_UK_Bank_Transfer::getFieldList()). When the
 * "account number" matches an IBAN pattern the recipient is created as type
 * `iban` instead of `sort_code` (EU path, zero extra checkout fields).
 *
 * SECRET HYGIENE: the API token is never logged and never appears in notes.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST client for the Wise API: recipient creation, quote/transfer/fund flow,
 * and transfer status lookups.
 */
class WCPTI_Wise_Client {

	/**
	 * Wise API token.
	 *
	 * @var string
	 */
	private $api_token;

	/**
	 * Wise profile (business account) id.
	 *
	 * @var string
	 */
	private $profile_id;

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
		$this->api_token  = trim( (string) get_option( 'wcpti_settings_wise_api_token', '' ) );
		$this->profile_id = trim( (string) get_option( 'wcpti_settings_wise_profile_id', '' ) );
		$this->sandbox    = 'no' !== get_option( 'wcpti_settings_wise_sandbox', 'yes' );
	}

	/**
	 * Whether Wise payouts are usable.
	 *
	 * @return bool Enabled in settings AND credentials present.
	 */
	public function is_configured() {
		return 'yes' === get_option( 'wcpti_settings_wise_enabled', 'no' )
			&& '' !== $this->api_token
			&& '' !== $this->profile_id;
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
	 * 1.6.7: Wise retired its V1 sandbox host (the old transferwise.tech one)
	 * on 2026-06-30; it now answers 410 Gone. Sandbox mode uses the V2 sandbox.
	 * Paths are unchanged. V2 needs sandbox credentials issued for V2.
	 * https://docs.wise.com/guides/developer/environments/sandbox-v2-migration
	 *
	 * @return string
	 */
	private function base_url() {
		return $this->sandbox ? 'https://api.wise-sandbox.com' : 'https://api.transferwise.com';
	}

	/**
	 * Authenticated JSON request.
	 *
	 * @param string     $method  GET|POST.
	 * @param string     $path    Path beginning with /.
	 * @param array|null $payload JSON payload.
	 * @return array|WP_Error { code:int, body:array }
	 */
	private function request( $method, $path, $payload = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_token,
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
		return array(
			'code'         => (int) wp_remote_retrieve_response_code( $response ),
			'body'         => json_decode( wp_remote_retrieve_body( $response ), true ),
			// 1.6.7: Wise's strong-customer-authentication answer (see needs_approval_in_wise()).
			'2fa_approval' => strtoupper( (string) wp_remote_retrieve_header( $response, 'x-2fa-approval-result' ) ),
		);
	}

	/**
	 * Did Wise refuse to fund this transfer over the API because the account
	 * owner has to approve it in Wise itself?
	 *
	 * 1.6.7: Wise accounts in the UK and EEA can't fund transfers with a
	 * personal API token (strong customer authentication). Wise answers 403
	 * with `x-2fa-approval-result: REJECTED`; the transfer still exists and can
	 * be funded in the Wise website or app. That is not a balance problem.
	 * https://docs.wise.com/guides/developer/auth-and-security/personal-api-token
	 *
	 * @param array $res A request() result.
	 * @return bool
	 */
	private function needs_approval_in_wise( $res ) {
		return 403 === (int) $res['code'] && 'REJECTED' === ( isset( $res['2fa_approval'] ) ? $res['2fa_approval'] : '' );
	}

	/**
	 * Pull the most specific error message out of a Wise error body.
	 *
	 * @param array|null $body     Decoded JSON response body.
	 * @param string     $fallback Message to use when the body carries none.
	 * @return string First error message out of a Wise error body.
	 */
	private function error_from_body( $body, $fallback ) {
		if ( isset( $body['errors'][0]['message'] ) ) {
			return (string) $body['errors'][0]['message'];
		}
		if ( isset( $body['message'] ) ) {
			return (string) $body['message'];
		}
		return $fallback;
	}

	/**
	 * Is this HTTP status ambiguous rather than a confirmed rejection?
	 *
	 * 5xx, 429 and 0 mean the request may well have been ACCEPTED before the
	 * response was lost. Treating them as confirmed-dead is what lets a retry
	 * mint a fresh idempotency key and pay the customer twice, so they are
	 * flagged transient: the orchestrator then polls instead of re-keying.
	 *
	 * @param int $code HTTP status.
	 * @return bool
	 */
	private function is_ambiguous_http( $code ) {
		$code = (int) $code;
		return $code >= 500 || 429 === $code || 0 === $code;
	}

	/**
	 * Read the recipient's bank details off the order (UK gateway fields).
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error { name, account, sort_code, type: sort_code|iban }
	 */
	public function recipient_details( $order ) {
		$fields = array();
		if ( class_exists( 'WCPTI_UK_Bank_Transfer' ) ) {
			// key => label; the order meta key is '_' . key (hyphens preserved).
			foreach ( WCPTI_UK_Bank_Transfer::getFieldList() as $key => $label ) {
				$fields[ $key ] = (string) $order->get_meta( '_' . $key );
			}
		}
		$name    = isset( $fields['uk-bank-transfer-full-name'] ) ? trim( $fields['uk-bank-transfer-full-name'] ) : '';
		$account = isset( $fields['uk-bank-transfer-account-number'] ) ? preg_replace( '/\s+/', '', $fields['uk-bank-transfer-account-number'] ) : '';
		$sort    = isset( $fields['uk-bank-transfer-sort-code'] ) ? preg_replace( '/[^0-9]/', '', $fields['uk-bank-transfer-sort-code'] ) : '';

		if ( '' === $name || '' === $account ) {
			return new WP_Error( 'wcpti_wise_details', __( 'No bank details found on this order.', 'gyta-buyback' ) );
		}
		// IBAN auto-detect: country code + 2 check digits + BBAN.
		$is_iban = (bool) preg_match( '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{10,30}$/i', $account );
		if ( ! $is_iban && ( 6 !== strlen( $sort ) || 8 !== strlen( $account ) ) ) {
			return new WP_Error( 'wcpti_wise_details', __( 'Bank details on this order are not a valid UK sort code + account number (or IBAN).', 'gyta-buyback' ) );
		}
		return array(
			'name'      => $name,
			'account'   => strtoupper( $account ),
			'sort_code' => $sort,
			'type'      => $is_iban ? 'iban' : 'sort_code',
		);
	}

	/**
	 * Create (or reuse) the Wise recipient account for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return int|WP_Error Recipient account id.
	 */
	public function ensure_recipient( $order ) {
		$existing = (int) $order->get_meta( '_wcpti_wise_recipient_id' );
		if ( $existing > 0 ) {
			return $existing;
		}
		$details = $this->recipient_details( $order );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		$currency = 'iban' === $details['type'] ? $order->get_currency() : 'GBP';
		$payload  = array(
			'currency'          => $currency,
			'type'              => $details['type'],
			'profile'           => (int) $this->profile_id,
			'ownedByCustomer'   => false,
			'accountHolderName' => $details['name'],
			'details'           => 'iban' === $details['type']
				// Wise's iban-type contract uses the UPPERCASE 'IBAN' details key
				// (unlike the camelCase sortCode/accountNumber of sort_code type).
				? array(
					'legalType' => 'PRIVATE',
					'IBAN'      => $details['account'],
				)
				: array(
					'legalType'     => 'PRIVATE',
					'sortCode'      => $details['sort_code'],
					'accountNumber' => $details['account'],
				),
		);

		$res = $this->request( 'POST', '/v1/accounts', $payload );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! in_array( $res['code'], array( 200, 201 ), true ) || empty( $res['body']['id'] ) ) {
			WCPTI_Logger::error( 'Wise recipient create failed for order #' . $order->get_id() . ' (HTTP ' . $res['code'] . ')', 'wise_recipient_failed', 'http_' . (int) $res['code'] );
			return new WP_Error( 'wcpti_wise_recipient', $this->error_from_body( $res['body'], __( 'Wise rejected the recipient bank details.', 'gyta-buyback' ) ) );
		}
		$recipient_id = (int) $res['body']['id'];
		$order->update_meta_data( '_wcpti_wise_recipient_id', (string) $recipient_id );
		$order->save();
		return $recipient_id;
	}

	/**
	 * Create + fund a transfer for the order.
	 *
	 * The caller must have persisted $ctid on the order BEFORE calling — the
	 * ctid is the idempotency key (Wise returns the original transfer when a
	 * ctid is reused).
	 *
	 * @param WC_Order $order  Order.
	 * @param float    $amount Amount in the order currency.
	 * @param string   $ctid   customerTransactionId (uuid) — already persisted.
	 * @return array { success, transfer_id?, state?, error?, transient?, approval_needed? }
	 */
	public function create_and_fund_transfer( $order, $amount, $ctid ) {
		$recipient_id = $this->ensure_recipient( $order );
		if ( is_wp_error( $recipient_id ) ) {
			return array(
				'success' => false,
				'error'   => $recipient_id->get_error_message(),
			);
		}
		$currency = $order->get_currency();

		// 1) Quote — source == target currency: a plain balance payout, no FX.
		$quote = $this->request(
			'POST',
			'/v3/profiles/' . rawurlencode( $this->profile_id ) . '/quotes',
			array(
				'sourceCurrency' => $currency,
				'targetCurrency' => $currency,
				'targetAmount'   => round( (float) $amount, 2 ),
				'payOut'         => 'BANK_TRANSFER',
			) 
		);
		if ( is_wp_error( $quote ) ) {
			return array(
				'success'   => false,
				'error'     => $quote->get_error_message(),
				'transient' => true,
			);
		}
		if ( ! in_array( $quote['code'], array( 200, 201 ), true ) || empty( $quote['body']['id'] ) ) {
			return array(
				'success'   => false,
				'error'     => $this->error_from_body( $quote['body'], __( 'Wise quote failed.', 'gyta-buyback' ) ),
				'transient' => $this->is_ambiguous_http( $quote['code'] ),
			);
		}

		// 2) Transfer — idempotent on ctid.
		$transfer = $this->request(
			'POST',
			'/v1/transfers',
			array(
				'targetAccount'         => (int) $recipient_id,
				'quoteUuid'             => (string) $quote['body']['id'],
				'customerTransactionId' => $ctid,
				'details'               => array(
					// Bank reference, not customer-facing prose: ASCII-only (banks
					// reject exotic characters) and ≤18 chars (GBP Faster Payments
					// limit) — the ASCII strip makes the byte-based substr safe.
					'reference' => substr( 'Trade-in ' . preg_replace( '/[^A-Za-z0-9\- ]/', '', (string) $order->get_order_number() ), 0, 18 ),
				),
			) 
		);
		if ( is_wp_error( $transfer ) ) {
			// The transfer MAY have been created — the poller re-checks by ctid.
			return array(
				'success'   => false,
				'error'     => $transfer->get_error_message(),
				'transient' => true,
			);
		}
		if ( ! in_array( $transfer['code'], array( 200, 201 ), true ) || empty( $transfer['body']['id'] ) ) {
			return array(
				'success'   => false,
				'error'     => $this->error_from_body( $transfer['body'], __( 'Wise transfer failed.', 'gyta-buyback' ) ),
				// 5xx/429 may have created the transfer server-side — never re-key on those.
				'transient' => $this->is_ambiguous_http( $transfer['code'] ),
			);
		}
		$transfer_id = (string) $transfer['body']['id'];
		WCPTI_Logger::info( 'Wise transfer created for order #' . $order->get_id() . ' (transfer ' . $transfer_id . ')' );

		// 3) Fund from balance.
		$fund = $this->request( 'POST', '/v3/profiles/' . rawurlencode( $this->profile_id ) . '/transfers/' . rawurlencode( $transfer_id ) . '/payments', array( 'type' => 'BALANCE' ) );
		if ( is_wp_error( $fund ) ) {
			return array(
				'success'     => false,
				'transfer_id' => $transfer_id,
				'error'       => $fund->get_error_message(),
				'transient'   => true,
			);
		}
		if ( $this->needs_approval_in_wise( $fund ) ) {
			// Keep the transfer: the merchant approves (funds) it in Wise, and the
			// poller marks the payout Paid once Wise reports it sent. Never treat
			// this as failed, or a retry would create a second transfer.
			WCPTI_Logger::info( 'Wise transfer ' . $transfer_id . ' for order #' . $order->get_id() . ' needs approval in Wise (account requires it).' );
			return array(
				'success'         => true,
				'transfer_id'     => $transfer_id,
				'state'           => 'processing',
				'approval_needed' => true,
			);
		}
		$fund_status = isset( $fund['body']['status'] ) ? strtoupper( (string) $fund['body']['status'] ) : '';
		if ( ! in_array( $fund['code'], array( 200, 201 ), true ) || 'REJECTED' === $fund_status ) {
			$err = $this->error_from_body( $fund['body'], '' );
			if ( '' === $err || false !== stripos( $err, 'balance' ) || 'REJECTED' === $fund_status ) {
				/* translators: %s: currency code */
				$err = sprintf( __( 'Wise could not fund the transfer — top up your %s Wise balance and use Retry payout.', 'gyta-buyback' ), $currency );
			}
			return array(
				'success'     => false,
				'transfer_id' => $transfer_id,
				'error'       => $err,
				'transient'   => $this->is_ambiguous_http( $fund['code'] ),
			);
		}

		return array(
			'success'     => true,
			'transfer_id' => $transfer_id,
			'state'       => 'processing',
		);
	}

	/**
	 * Where the merchant approves a transfer in Wise (1.6.7).
	 *
	 * Wise's home lists transfers waiting to be paid. Checked 2026-11-16: both
	 * addresses answer and send a signed-out visitor to Wise's sign-in first.
	 *
	 * @return string
	 */
	public function approval_url() {
		return $this->sandbox ? 'https://wise-sandbox.com/home' : 'https://wise.com/home';
	}

	/**
	 * Fetch a transfer's status.
	 *
	 * @param string $transfer_id Wise transfer id.
	 * @return array { success, state?: processing|success|failed, warn?, raw?, error? }
	 */
	public function get_transfer_status( $transfer_id ) {
		$res = $this->request( 'GET', '/v1/transfers/' . rawurlencode( $transfer_id ) );
		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'error'   => $res->get_error_message(),
			);
		}
		if ( 200 !== $res['code'] || empty( $res['body']['status'] ) ) {
			return array(
				'success' => false,
				/* translators: %d: HTTP status code */
				'error'   => sprintf( __( 'Wise status lookup failed (HTTP %d).', 'gyta-buyback' ), $res['code'] ),
			);
		}
		$raw = strtolower( (string) $res['body']['status'] );

		$success = array( 'outgoing_payment_sent' );
		$failed  = array( 'cancelled', 'funds_refunded', 'charged_back' );
		$state   = 'processing';
		$warn    = '';
		if ( in_array( $raw, $success, true ) ) {
			$state = 'success';
		} elseif ( in_array( $raw, $failed, true ) ) {
			$state = 'failed';
		} elseif ( 'bounced_back' === $raw ) {
			$warn = __( 'Wise reports the payment bounced back — it will retry or refund; keep an eye on this transfer in Wise.', 'gyta-buyback' );
		}
		return array(
			'success' => true,
			'state'   => $state,
			'warn'    => $warn,
			'raw'     => $raw,
		);
	}
}
