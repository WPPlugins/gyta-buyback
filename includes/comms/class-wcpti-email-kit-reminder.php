<?php
/**
 * "Kit reminder" customer email (Pro).
 *
 * Sent N days after the shipping kit was DELIVERED if the device hasn't
 * started moving back to the store. Registered through the standard
 * woocommerce_email_classes filter, so the merchant controls enable/subject/
 * heading under WooCommerce → Settings → Emails. Scheduling/revalidation live
 * in includes/comms/comms.php.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer email reminding them to send their device after the kit arrived.
 */
class WCPTI_Email_Kit_Reminder extends WC_Email {

	/**
	 * Set up the email id, titles, template paths, and placeholders, then let WC_Email load settings.
	 */
	public function __construct() {
		$this->id             = 'wcpti_kit_reminder';
		$this->customer_email = true;
		$this->title          = __( 'Trade-in kit reminder', 'gyta-buyback' );
		$this->description    = __( 'Nudges the customer a few days after their shipping kit arrived if the device has not been sent back yet.', 'gyta-buyback' );
		$this->template_html  = 'emails/wcpti-kit-reminder.php';
		$this->template_plain = 'emails/plain/wcpti-kit-reminder.php';
		$this->template_base  = WCPTI_PLUGIN_DIR . 'templates/';
		$this->placeholders   = array(
			'{order_number}' => '',
		);
		parent::__construct();
	}

	/**
	 * Default email subject (merchant-overridable in the email settings).
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Ready to send your device? Your prepaid label is waiting', 'gyta-buyback' );
	}

	/**
	 * Default email heading (merchant-overridable in the email settings).
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your trade-in kit arrived — here\'s your next step', 'gyta-buyback' );
	}

	/**
	 * Send the reminder to the order's billing email (if the email is enabled).
	 *
	 * @param int $order_id Order id.
	 */
	public function trigger( $order_id ) {
		$this->setup_locale();
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->object                         = $order;
			$this->recipient                      = $order->get_billing_email();
			$this->placeholders['{order_number}'] = $order->get_order_number();
		}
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
				'order'              => $this->object,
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
				'order'              => $this->object,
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
