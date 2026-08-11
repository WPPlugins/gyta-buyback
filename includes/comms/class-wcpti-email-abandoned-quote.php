<?php
/**
 * "Abandoned quote" customer email (Pro).
 *
 * One (and only one — no drip) follow-up when someone starts a trade-in but
 * never checks out. Capture, debounce, suppression, and privacy live in
 * includes/comms/comms.php; this class is just the send. The merchant
 * controls enable/subject/heading under WooCommerce → Settings → Emails.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer email sent once when a trade-in quote is abandoned before checkout.
 */
class WCPTI_Email_Abandoned_Quote extends WC_Email {

	/**
	 * The quote snapshot being sent.
	 *
	 * @var array
	 */
	public $snapshot = array();

	/**
	 * Set up the email id, titles, and template paths, then let WC_Email load settings.
	 */
	public function __construct() {
		$this->id             = 'wcpti_abandoned_quote';
		$this->customer_email = true;
		$this->title          = __( 'Abandoned trade-in quote', 'gyta-buyback' );
		$this->description    = __( 'A single follow-up when a customer gets a trade-in quote but does not finish checking out.', 'gyta-buyback' );
		$this->template_html  = 'emails/wcpti-abandoned-quote.php';
		$this->template_plain = 'emails/plain/wcpti-abandoned-quote.php';
		$this->template_base  = WCPTI_PLUGIN_DIR . 'templates/';
		parent::__construct();
	}

	/**
	 * Default email subject (merchant-overridable in the email settings).
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your trade-in quote is still waiting', 'gyta-buyback' );
	}

	/**
	 * Default email heading (merchant-overridable in the email settings).
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Still thinking it over?', 'gyta-buyback' );
	}

	/**
	 * Send the email to the snapshot's address (if the email is enabled).
	 *
	 * @param array $snapshot { email, name?, items: [ { label, quote? } … ] }.
	 */
	public function trigger( $snapshot ) {
		$this->setup_locale();
		$this->snapshot  = is_array( $snapshot ) ? $snapshot : array();
		$this->recipient = isset( $this->snapshot['email'] ) ? (string) $this->snapshot['email'] : '';
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * Render the HTML body from the plugin's email template.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			array(
				'snapshot'           => $this->snapshot,
				'email_heading'      => $this->get_heading(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
				// WooCommerce's per-email "Additional content" setting — without
				// this the template has no variable to render and the merchant's
				// configured text silently never appears.
				'additional_content' => $this->get_additional_content(),
			),
			'',
			$this->template_base 
		);
	}

	/**
	 * Render the plain-text body from the plugin's email template.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			array(
				'snapshot'           => $this->snapshot,
				'email_heading'      => $this->get_heading(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
				// WooCommerce's per-email "Additional content" setting — without
				// this the template has no variable to render and the merchant's
				// configured text silently never appears.
				'additional_content' => $this->get_additional_content(),
			),
			'',
			$this->template_base 
		);
	}
}
