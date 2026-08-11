<?php
/**
 * Twilio SMS client (Pro) — bare REST, no SDK.
 *
 * One job: POST a message to Twilio's Messages endpoint. Sits behind the
 * provider-agnostic `wcpti_send_sms_provider` filter so other providers can
 * replace it without touching the event wiring (includes/comms/comms.php).
 *
 * SECRET HYGIENE: the auth token is never logged and never appears in order
 * notes. Log lines carry the HTTP status + Twilio message SID only.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal Twilio Messages API client built on wp_remote_post().
 */
class WCPTI_Twilio_Client {

	/**
	 * Twilio account SID.
	 *
	 * @var string
	 */
	private $sid;

	/**
	 * Twilio auth token (never logged).
	 *
	 * @var string
	 */
	private $token;

	/**
	 * Sender: Twilio phone number or messaging service sender.
	 *
	 * @var string
	 */
	private $from;

	/**
	 * Load the Twilio credentials + sender from the plugin settings.
	 */
	public function __construct() {
		$this->sid   = trim( (string) get_option( 'wcpti_settings_twilio_sid', '' ) );
		$this->token = trim( (string) get_option( 'wcpti_settings_twilio_token', '' ) );
		$this->from  = trim( (string) get_option( 'wcpti_settings_twilio_from', '' ) );
	}

	/**
	 * Whether the SID, token, and sender are all present.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->sid && '' !== $this->token && '' !== $this->from;
	}

	/**
	 * Send one SMS.
	 *
	 * @param string $to   E.164 destination.
	 * @param string $body Message text.
	 * @return array { success, sid?, error? }
	 */
	public function send( $to, $body ) {
		if ( ! $this->is_configured() ) {
			return array(
				'success' => false,
				'error'   => __( 'Twilio is not configured.', 'gyta-buyback' ),
			);
		}
		$response = wp_remote_post(
			'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode( $this->sid ) . '/Messages.json',
			array(
				'timeout' => 15,
				'headers' => array(
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
					'Authorization' => 'Basic ' . base64_encode( $this->sid . ':' . $this->token ),
				),
				'body'    => array(
					'To'   => $to,
					'From' => $this->from,
					'Body' => $body,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'error'   => $response->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code >= 200 && $code < 300 && ! empty( $data['sid'] ) ) {
			WCPTI_Logger::info( 'Twilio SMS sent (' . $data['sid'] . ')' );
			return array(
				'success' => true,
				'sid'     => (string) $data['sid'],
			);
		}
		$error = isset( $data['message'] ) ? (string) $data['message'] : 'HTTP ' . $code;
		WCPTI_Logger::warning( 'Twilio SMS failed: ' . $error );
		return array(
			'success' => false,
			'error'   => $error,
		);
	}
}
