<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Start: TradeIn Payment Methods
 **/

add_action( 'plugins_loaded', 'wcpti_init_gateway_class' );

function wcpti_init_gateway_class() {

	class WCPTI_generic_gateway extends WC_Payment_Gateway {

		public $title;
		public $description;
		public $instructions;

		function generalSetup() {
			// Load the settings.
			$this->init_form_fields();
			$this->init_settings();

			// Define user set variables.
			$this->title        = $this->get_option( 'title' );
			$this->description  = $this->get_option( 'description' );
			$this->instructions = $this->get_option( 'instructions' );
		}
		
		public function process_payment( $order_id ) {
			global $woocommerce;
			$order = wc_get_order( $order_id );
			$orderObj = new WC_Order( $order_id );
			if(!isLocalPickup($orderObj)) {
				if(get_option( 'wcpti_settings_vpfi_use_easypost' )!='no') {
					WCPTI_EasyPost::createLabel(array('orderObj'=>$orderObj, 'order_id'=>$order_id));
				}
			}
			$order->update_status('on-hold', __('"Order Created" email sent. Gyta Automatic Status Handling:', 'woothemes'));
			//$order->update_status('on-hold'); // the line above seems to make a memo in the order that we don't need or want.
			$woocommerce->cart->empty_cart();
			// Return thankyou redirect
			return array(
				'result' => 'success',
				'redirect' => $this->get_return_url( $order )
			);
		}
		
		public function outputPaymentInputFields($params=array()) {
			$fields = $params['fields'];
			?>

				<fieldset id="<?php echo esc_attr( $this->id ); ?>-wcpti-payment-form" class=' wc-payment-form'> <!-- wc-echeck-form -->
					<?php do_action( 'woocommerce_wcpti_'.$this->id.'_form_start', $this->id ); ?>
					<?php
						if ( $this->description ) {
							echo wpautop( wp_kses_post( $this->description ) );
						}
						foreach ( $fields as $field ) {
							echo $field; // phpcs:ignore WordPress.XSS.EscapeOutput.OutputNotEscaped
						}
					?>
					<?php do_action( 'woocommerce_wcpti_'.$this->id.'_form_end', $this->id ); ?>
					<div class="clear"></div>
				</fieldset>
			<?php
			
		}
		
	}

	class WCPTI_PayPal extends WCPTI_generic_gateway {

		function __construct() {
			$this->id                 = 'wcpti_paypal';
			$this->icon               = apply_filters( 'woocommerce_paypal_icon', '' );
			$this->has_fields         = true;
			$this->method_title       = _x( 'PayPal TradeIn Payments', 'PayPal payment method', 'woocommerce' );
			$this->method_description = __( 'Pay via PayPal after the order is received from the customer.','woocommerce');
			
			$this->generalSetup(); // run method in the parent class
			
			// Actions.
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

			// Customer Emails.
			// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

		}
		
		public function init_form_fields(){

			$this->form_fields = array(
				'enabled' => array(
					'title'       => 'Enable/Disable',
					'label'       => 'Enable '.$this->method_title,
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'yes'
				),
				'title' => array(
					'title'       => 'Title',
					'type'        => 'text',
					'description' => 'This controls the title which the user sees during checkout.',
					'default'     => 'PayPal',
					'desc_tip'    => true,
				),
				'description' => array(
					'title'       => 'Description',
					'type'        => 'textarea',
					'description' => 'This controls the description which the user sees during checkout.',
					'default'     => 'Get Paid via PayPal after we receive your package.',
				),
				/*
				'testmode' => array(
					'title'       => 'Test mode',
					'label'       => 'Enable Test Mode',
					'type'        => 'checkbox',
					'description' => 'Place the payment gateway in test mode using test API keys.',
					'default'     => 'yes',
					'desc_tip'    => true,
				),
				'test_publishable_key' => array(
					'title'       => 'Test Publishable Key',
					'type'        => 'text'
				),
				'test_private_key' => array(
					'title'       => 'Test Private Key',
					'type'        => 'password',
				),
				'publishable_key' => array(
					'title'       => 'Live Publishable Key',
					'type'        => 'text'
				),
				'private_key' => array(
					'title'       => 'Live Private Key',
					'type'        => 'password'
				)
				*/
			);
		}
		
		public function payment_fields() {
			$fields = array();

			$default_fields = array(
				'paypal-email-address' => '<p class="form-row form-row-first">
					<label for="' . esc_attr( $this->id ) . '-paypal-email-address">' . esc_html__( 'PayPal Email Address', 'woocommerce' ) . '&nbsp;<span class="required">*</span></label>
					<input id="' . esc_attr( $this->id ) . '-paypal-email-address" class="input-text wcpti-paypal-form-paypal-email-address" type="text" autocomplete="off"  name="' . esc_attr( $this->id ) . '-paypal-email-address" />
				</p>',
				
			);

			$fields = wp_parse_args( $fields, apply_filters( 'woocommerce_wcpti_paypal_form_fields', $default_fields, $this->id ) );
			
			$this->outputPaymentInputFields(array('fields'=>$fields));
			
		}
		
		public function process_payment( $order_id ) {
			update_post_meta( $order_id, '_wcpti_paypal_address', sanitize_text_field($_POST[ $this->id .'-paypal-email-address' ]) );
			return parent::process_payment($order_id);
		}
		
		public function validate_fields() {
			if( empty( sanitize_text_field($_POST[  $this->id .'-paypal-email-address' ])) ) {
				wc_add_notice(  '<b>PayPal Email Address</b> is required to be paid via PayPal', 'error' );
				return false;
			}
			return true;
		}
		
		
	}
	
	class WCPTI_Check extends WCPTI_generic_gateway {
		function __construct() {
			$this->id                 = 'wcpti_check';
			$this->icon               = apply_filters( 'woocommerce_cheque_icon', '' );
			$this->has_fields         = false;
			$this->method_title       = _x( 'Check TradeIn Payments', 'Check payment method', 'woocommerce' );
			$this->method_description = __( 'Mail a check after the order is received.','woocommerce');
			
			$this->generalSetup(); // run method in the parent class
			
			// Actions.
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

			// Customer Emails.
			// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

		}
		
		
		public function init_form_fields(){

			$this->form_fields = array(
				'enabled' => array(
					'title'       => 'Enable/Disable',
					'label'       => 'Enable '.$this->method_title,
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'yes'
				),
				'title' => array(
					'title'       => 'Title',
					'type'        => 'text',
					'description' => 'This controls the title which the user sees during checkout.',
					'default'     => 'Check',
					'desc_tip'    => true,
				),
				'description' => array(
					'title'       => 'Description',
					'type'        => 'textarea',
					'description' => 'This controls the description which the user sees during checkout.',
					'default'     => 'Receive a printed check after we receive your package.',
				),
				/*
				'testmode' => array(
					'title'       => 'Test mode',
					'label'       => 'Enable Test Mode',
					'type'        => 'checkbox',
					'description' => 'Place the payment gateway in test mode using test API keys.',
					'default'     => 'yes',
					'desc_tip'    => true,
				),
				'test_publishable_key' => array(
					'title'       => 'Test Publishable Key',
					'type'        => 'text'
				),
				'test_private_key' => array(
					'title'       => 'Test Private Key',
					'type'        => 'password',
				),
				'publishable_key' => array(
					'title'       => 'Live Publishable Key',
					'type'        => 'text'
				),
				'private_key' => array(
					'title'       => 'Live Private Key',
					'type'        => 'password'
				)
				*/
			);
		}
		
		
		
		
	}

	class WCPTI_AmazonGiftCard extends WCPTI_generic_gateway {
		function __construct() {
			$this->id                 = 'wcpti_amazon_gift_card';
			$this->icon               = apply_filters( 'woocommerce_cheque_icon', '' ); // woocommerce_bacs_icon
			$this->has_fields         = false;
			$this->method_title       = _x( 'Amazon Gift Card TradeIn Payment', 'Amazon Gift Card payment method', 'woocommerce' );
			$this->method_description = __( 'Send payment via Amazon Gift Card after the order is received.','woocommerce');
		
			$this->generalSetup(); // run method in the parent class
		
			// Actions.
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

			// Customer Emails.
			// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

		}
	
	
		public function init_form_fields(){

			$this->form_fields = array(
				'enabled' => array(
					'title'       => 'Enable/Disable',
					'label'       => 'Enable '.$this->method_title,
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'no'
				),
				'title' => array(
					'title'       => 'Title',
					'type'        => 'text',
					'description' => 'This controls the title which the user sees during checkout.',
					'default'     => 'Amazon Gift Card',
					'desc_tip'    => true,
				),
				'description' => array(
					'title'       => 'Description',
					'type'        => 'textarea',
					'description' => 'This controls the description which the user sees during checkout.',
					'default'     => 'Get Paid via an Amazon Gift Card after we receive your package.',
				),
				/*
				'testmode' => array(
					'title'       => 'Test mode',
					'label'       => 'Enable Test Mode',
					'type'        => 'checkbox',
					'description' => 'Place the payment gateway in test mode using test API keys.',
					'default'     => 'yes',
					'desc_tip'    => true,
				),
				'test_publishable_key' => array(
					'title'       => 'Test Publishable Key',
					'type'        => 'text'
				),
				'test_private_key' => array(
					'title'       => 'Test Private Key',
					'type'        => 'password',
				),
				'publishable_key' => array(
					'title'       => 'Live Publishable Key',
					'type'        => 'text'
				),
				'private_key' => array(
					'title'       => 'Live Private Key',
					'type'        => 'password'
				)
				*/
			);
		}
	
		public function payment_fields() {
			$fields = array();

			$default_fields = array(
				'amazon-gift-card-address' => '<p class="form-row form-row-first">
					<label for="' . esc_attr( $this->id ) . '-amazon-gift-card-address">' . esc_html__( 'Amazon Gift Card email address', 'woocommerce' ) . '&nbsp;<span class="required">*</span></label>
					<input id="' . esc_attr( $this->id ) . '-amazon-gift-card-address" class="input-text wcpti-form-amazon-gift-card-address" type="text" autocomplete="off"  name="' . esc_attr( $this->id ) . '-amazon-gift-card-address" />
				</p>',
			
			);

			$fields = wp_parse_args( $fields, apply_filters( 'woocommerce_wcpti_amazon_gift_card_form_fields', $default_fields, $this->id ) );
		
			$this->outputPaymentInputFields(array('fields'=>$fields));
		
		}

		public function process_payment( $order_id ) {
			update_post_meta( $order_id, '_wcpti_amazon-gift-card-address', sanitize_text_field($_POST[  $this->id .'-amazon-gift-card-address' ]) );
			return parent::process_payment($order_id);
		}
	
		public function validate_fields() {
			if( empty( sanitize_text_field($_POST[ $this->id.'-amazon-gift-card-address' ])) ) {
				wc_add_notice(  '<b>Email address</b> is required to be paid via Amazon Gift Card', 'error' );
				return false;
			}
			return true;
		}

	
	
	}

	if (true ) { //  wcpti_fs()->can_use_premium_code__premium_only() 
	
		class WCPTI_Zelle extends WCPTI_generic_gateway {
			function __construct() {
				$this->id                 = 'wcpti_zelle';
				$this->icon               = apply_filters( 'woocommerce_cheque_icon', '' );
				$this->has_fields         = false;
				$this->method_title       = _x( 'Zelle TradeIn Payments', 'Zelle payment method', 'woocommerce' );
				$this->method_description = __( 'Send payment via Zelle after the order is received.','woocommerce');
			
				$this->generalSetup(); // run method in the parent class
			
				// Actions.
				add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
				// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

				// Customer Emails.
				// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

			}
		
		
			public function init_form_fields(){

				$this->form_fields = array(
					'enabled' => array(
						'title'       => 'Enable/Disable',
						'label'       => 'Enable '.$this->method_title,
						'type'        => 'checkbox',
						'description' => '',
						'default'     => 'no'
					),
					'title' => array(
						'title'       => 'Title',
						'type'        => 'text',
						'description' => 'This controls the title which the user sees during checkout.',
						'default'     => 'Zelle',
						'desc_tip'    => true,
					),
					'description' => array(
						'title'       => 'Description',
						'type'        => 'textarea',
						'description' => 'This controls the description which the user sees during checkout.',
						'default'     => 'Receive a payment via Zelle after we receive your package.',
					),
					/*
					'testmode' => array(
						'title'       => 'Test mode',
						'label'       => 'Enable Test Mode',
						'type'        => 'checkbox',
						'description' => 'Place the payment gateway in test mode using test API keys.',
						'default'     => 'yes',
						'desc_tip'    => true,
					),
					'test_publishable_key' => array(
						'title'       => 'Test Publishable Key',
						'type'        => 'text'
					),
					'test_private_key' => array(
						'title'       => 'Test Private Key',
						'type'        => 'password',
					),
					'publishable_key' => array(
						'title'       => 'Live Publishable Key',
						'type'        => 'text'
					),
					'private_key' => array(
						'title'       => 'Live Private Key',
						'type'        => 'password'
					)
					*/
				);
			}
		
			public function payment_fields() {
				$fields = array();

				$default_fields = array(
					'zelle-address' => '<p class="form-row form-row-first">
						<label for="' . esc_attr( $this->id ) . '-zelle-address">' . esc_html__( 'Zelle Address [email or phone]', 'woocommerce' ) . '&nbsp;<span class="required">*</span></label>
						<input id="' . esc_attr( $this->id ) . '-zelle-address" class="input-text wcpti-zelle-form-zelle-address" type="text" autocomplete="off"  name="' . esc_attr( $this->id ) . '-zelle-address" />
					</p>',
				
				);

				$fields = wp_parse_args( $fields, apply_filters( 'woocommerce_wcpti_zelle_form_fields', $default_fields, $this->id ) );
			
				$this->outputPaymentInputFields(array('fields'=>$fields));
			
			}
		
			public function process_payment( $order_id ) {
				update_post_meta( $order_id, '_wcpti_zelle_address', sanitize_text_field($_POST[ $this->id.'-zelle-address' ]) );
				return parent::process_payment($order_id);
			}
		
			public function validate_fields() {
				if( empty( sanitize_text_field($_POST[  $this->id .'-zelle-address' ])) ) {
					wc_add_notice(  '<b>Zelle Address [email or phone]</b> is required to be paid via Zelle', 'error' );
					return false;
				}
				return true;
			}

		
		
		}
	}
	
	if (true) { //  wcpti_fs()->can_use_premium_code__premium_only() 

		class WCPTI_Venmo extends WCPTI_generic_gateway {
			function __construct() {
				$this->id                 = 'wcpti_venmo';
				$this->icon               = apply_filters( 'woocommerce_cheque_icon', '' );
				$this->has_fields         = false;
				$this->method_title       = _x( 'Venmo TradeIn Payments', 'Venmo payment method', 'woocommerce' );
				$this->method_description = __( 'Send payment via Venmo after the order is received.','woocommerce');
			
				$this->generalSetup(); // run method in the parent class
			
				// Actions.
				add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
				// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

				// Customer Emails.
				// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

			}
		
		
			public function init_form_fields(){

				$this->form_fields = array(
					'enabled' => array(
						'title'       => 'Enable/Disable',
						'label'       => 'Enable '.$this->method_title,
						'type'        => 'checkbox',
						'description' => '',
						'default'     => 'no'
					),
					'title' => array(
						'title'       => 'Title',
						'type'        => 'text',
						'description' => 'This controls the title which the user sees during checkout.',
						'default'     => 'Venmo',
						'desc_tip'    => true,
					),
					'description' => array(
						'title'       => 'Description',
						'type'        => 'textarea',
						'description' => 'This controls the description which the user sees during checkout.',
						'default'     => 'Receive a payment via Venmo after we receive your package.',
					),
					/*
					'testmode' => array(
						'title'       => 'Test mode',
						'label'       => 'Enable Test Mode',
						'type'        => 'checkbox',
						'description' => 'Place the payment gateway in test mode using test API keys.',
						'default'     => 'yes',
						'desc_tip'    => true,
					),
					'test_publishable_key' => array(
						'title'       => 'Test Publishable Key',
						'type'        => 'text'
					),
					'test_private_key' => array(
						'title'       => 'Test Private Key',
						'type'        => 'password',
					),
					'publishable_key' => array(
						'title'       => 'Live Publishable Key',
						'type'        => 'text'
					),
					'private_key' => array(
						'title'       => 'Live Private Key',
						'type'        => 'password'
					)
					*/
				);
			}
		
			public function payment_fields() {
				$fields = array();

				$default_fields = array(
					'venmo-address' => '<p class="form-row form-row-first">
						<label for="' . esc_attr( $this->id ) . '-venmo-address">' . esc_html__( 'Venmo Address [email or phone]', 'woocommerce' ) . '&nbsp;<span class="required">*</span></label>
						<input id="' . esc_attr( $this->id ) . '-venmo-address" class="input-text wcpti-venmo-form-venmo-address" type="text" autocomplete="off"  name="' . esc_attr( $this->id ) . '-venmo-address" />
					</p>',
				
				);

				$fields = wp_parse_args( $fields, apply_filters( 'woocommerce_wcpti_venmo_form_fields', $default_fields, $this->id ) );
			
				$this->outputPaymentInputFields(array('fields'=>$fields));
			
			}

			public function process_payment( $order_id ) {
				update_post_meta( $order_id, '_wcpti_venmo_address', sanitize_text_field($_POST[ $this->id .'-venmo-address' ]) );
				return parent::process_payment($order_id);
			}
		
			public function validate_fields() {
				if( empty( sanitize_text_field($_POST[ $this->id.'-venmo-address' ])) ) {
					wc_add_notice(  '<b>Venmo Address [email or phone]</b> is required to be paid via Venmo', 'error' );
					return false;
				}
				return true;
			}

		
		
		}
	}
	
	if (true) { //  wcpti_fs()->can_use_premium_code__premium_only() 
	
		class WCPTI_Interac extends WCPTI_generic_gateway {
			function __construct() {
				$this->id                 = 'wcpti_interac';
				$this->icon               = apply_filters( 'woocommerce_cheque_icon', '' );
				$this->has_fields         = false;
				$this->method_title       = _x( 'Interac e-Transfer TradeIn Payments', 'Interac e-Transfer payment method', 'woocommerce' );
				$this->method_description = __( 'Send payment via Interac e-Transfer after the order is received.','woocommerce');
			
				$this->generalSetup(); // run method in the parent class
			
				// Actions.
				add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
				// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

				// Customer Emails.
				// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

			}
		
		
			public function init_form_fields(){

				$this->form_fields = array(
					'enabled' => array(
						'title'       => 'Enable/Disable',
						'label'       => 'Enable '.$this->method_title,
						'type'        => 'checkbox',
						'description' => '',
						'default'     => 'no'
					),
					'title' => array(
						'title'       => 'Title',
						'type'        => 'text',
						'description' => 'This controls the title which the user sees during checkout.',
						'default'     => 'Interac e-Transfer',
						'desc_tip'    => true,
					),
					'description' => array(
						'title'       => 'Description',
						'type'        => 'textarea',
						'description' => 'This controls the description which the user sees during checkout.',
						'default'     => 'Receive a payment via Interac e-Transfer after we receive your package.',
					),
					/*
					'testmode' => array(
						'title'       => 'Test mode',
						'label'       => 'Enable Test Mode',
						'type'        => 'checkbox',
						'description' => 'Place the payment gateway in test mode using test API keys.',
						'default'     => 'yes',
						'desc_tip'    => true,
					),
					'test_publishable_key' => array(
						'title'       => 'Test Publishable Key',
						'type'        => 'text'
					),
					'test_private_key' => array(
						'title'       => 'Test Private Key',
						'type'        => 'password',
					),
					'publishable_key' => array(
						'title'       => 'Live Publishable Key',
						'type'        => 'text'
					),
					'private_key' => array(
						'title'       => 'Live Private Key',
						'type'        => 'password'
					)
					*/
				);
			}
		
			public function payment_fields() {
				$fields = array();

				$default_fields = array(
					'interac-address' => '<p class="form-row form-row-first">
						<label for="' . esc_attr( $this->id ) . '-interac-address">' . esc_html__( 'Interac e-Transfer email address', 'woocommerce' ) . '&nbsp;<span class="required">*</span></label>
						<input id="' . esc_attr( $this->id ) . '-interac-address" class="input-text wcpti-interac-form-interac-address" type="text" autocomplete="off"  name="' . esc_attr( $this->id ) . '-interac-address" />
					</p>',
				
				);

				$fields = wp_parse_args( $fields, apply_filters( 'woocommerce_wcpti_interac_form_fields', $default_fields, $this->id ) );
			
				$this->outputPaymentInputFields(array('fields'=>$fields));
			
			}

			public function process_payment( $order_id ) {
				update_post_meta( $order_id, '_wcpti_interac_address', sanitize_text_field($_POST[  $this->id .'-interac-address' ]) );
				return parent::process_payment($order_id);
			}
		
			public function validate_fields() {
				if( empty( sanitize_text_field($_POST[ $this->id.'-interac-address' ])) ) {
					wc_add_notice(  '<b>Interac e-Transfer email address</b> is required to be paid via Interac e-Transfer', 'error' );
					return false;
				}
				return true;
			}

		
		
		}

		class WCPTI_UK_Bank_Transfer extends WCPTI_generic_gateway {
			function __construct() {
				$this->id                 = 'wcpti_uk_bank_transfer';
				$this->icon               = apply_filters( 'woocommerce_cheque_icon', '' );
				$this->has_fields         = false;
				$this->method_title       = _x( 'UK Bank Transfer TradeIn Payments', 'UK Bank Transfer payment method', 'woocommerce' );
				$this->method_description = __( 'Send payment via UK Bank Transfer after the order is received.','woocommerce');
			
				$this->generalSetup(); // run method in the parent class
			
				// Actions.
				add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
				// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

				// Customer Emails.
				// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

			}
		
		
			public function init_form_fields(){

				$this->form_fields = array(
					'enabled' => array(
						'title'       => 'Enable/Disable',
						'label'       => 'Enable '.$this->method_title,
						'type'        => 'checkbox',
						'description' => '',
						'default'     => 'no'
					),
					'title' => array(
						'title'       => 'Title',
						'type'        => 'text',
						'description' => 'This controls the title which the user sees during checkout.',
						'default'     => 'Bank Transfer',
						'desc_tip'    => true,
					),
					'description' => array(
						'title'       => 'Description',
						'type'        => 'textarea',
						'description' => 'This controls the description which the user sees during checkout.',
						'default'     => 'Receive a payment via bank transfer after we receive your package.',
					),
					/*
					'testmode' => array(
						'title'       => 'Test mode',
						'label'       => 'Enable Test Mode',
						'type'        => 'checkbox',
						'description' => 'Place the payment gateway in test mode using test API keys.',
						'default'     => 'yes',
						'desc_tip'    => true,
					),
					'test_publishable_key' => array(
						'title'       => 'Test Publishable Key',
						'type'        => 'text'
					),
					'test_private_key' => array(
						'title'       => 'Test Private Key',
						'type'        => 'password',
					),
					'publishable_key' => array(
						'title'       => 'Live Publishable Key',
						'type'        => 'text'
					),
					'private_key' => array(
						'title'       => 'Live Private Key',
						'type'        => 'password'
					)
					*/
				);
			}
			
			// WCPTI_UK_Bank_Transfer::getFieldList();
			static function getFieldList() {
				$theseFields = array('uk-bank-transfer-full-name'=>'Full Name',
									'uk-bank-transfer-account-number'=>'Account Number',
									'uk-bank-transfer-sort-code'=>'Sort Code',
									);
				return $theseFields;
			}
		
			public function payment_fields() {
				$fields = array();

/*
Full Name, Account Number (8 digit number) and a sort code 
*/
				$theseFields = self::getFieldList();
				$default_fields = array();
				foreach($theseFields AS $key=>$value) {
					$default_fields[$key] = 
						'<p class="form-row form-row-first">
							<label for="' . esc_attr( $this->id ) . '-'.$key.'">' . esc_html__( $value, 'woocommerce' ) . '&nbsp;<span class="required">*</span></label>
							<input id="' . esc_attr( $this->id ) . '-'.$key.'" class="input-text wcpti-form-'.$key.'" type="text" autocomplete="off"  name="' . esc_attr( $this->id ) . '-'.$key.'" />
						</p>';
				
				}

				$fields = wp_parse_args( $fields, apply_filters( 'woocommerce_wcpti_interac_form_fields', $default_fields, $this->id ) );
			
				$this->outputPaymentInputFields(array('fields'=>$fields));
			
			}

			public function process_payment( $order_id ) {
				$theseFields = self::getFieldList();
				foreach($theseFields AS $key=>$value) {
					update_post_meta( $order_id, '_'.$key, sanitize_text_field($_POST[  $this->id .'-'.$key ]) );
				}
				return parent::process_payment($order_id);
			}
		
			public function validate_fields() {
				$theseFields = self::getFieldList();
				foreach($theseFields AS $key=>$value) {
					if( empty( sanitize_text_field($_POST[ $this->id.'-'.$key ])) ) {
						wc_add_notice(  '<b>'.$value.'</b> is required to be paid via Bank Transfer', 'error' );
						return false;
					}
				}
				return true;
			}

		
		
		}

	}

	if (true) { //  wcpti_fs()->can_use_premium_code__premium_only() 
		class WCPTI_ACH_no_input extends WCPTI_generic_gateway {
			function __construct() {
				$this->id                 = 'wcpti_ach_no_input';
				$this->icon               = apply_filters( 'woocommerce_cheque_icon', '' );
				$this->has_fields         = false;
				$this->method_title       = _x( 'ACH TradeIn Payments', 'ACH for established customers', 'woocommerce' );
				$this->method_description = __( 'ACH transfers for established customers with account numbers on file.','woocommerce');
			
				$this->generalSetup(); // run method in the parent class
			
				// Actions.
				add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
				// add_action( 'woocommerce_thankyou_cheque', array( $this, 'thankyou_page' ) );

				// Customer Emails.
				// add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

			}
		
		
			public function init_form_fields(){

				$this->form_fields = array(
					'enabled' => array(
						'title'       => 'Enable/Disable',
						'label'       => 'Enable '.$this->method_title,
						'type'        => 'checkbox',
						'description' => '',
						'default'     => 'no'
					),
					'title' => array(
						'title'       => 'Title',
						'type'        => 'text',
						'description' => 'This controls the title which the user sees during checkout.',
						'default'     => 'ACH Transfer',
						'desc_tip'    => true,
					),
					'description' => array(
						'title'       => 'Description',
						'type'        => 'textarea',
						'description' => 'This controls the description which the user sees during checkout.',
						'default'     => 'ACH Transfer for established customers',
					),
					/*
					'testmode' => array(
						'title'       => 'Test mode',
						'label'       => 'Enable Test Mode',
						'type'        => 'checkbox',
						'description' => 'Place the payment gateway in test mode using test API keys.',
						'default'     => 'yes',
						'desc_tip'    => true,
					),
					'test_publishable_key' => array(
						'title'       => 'Test Publishable Key',
						'type'        => 'text'
					),
					'test_private_key' => array(
						'title'       => 'Test Private Key',
						'type'        => 'password',
					),
					'publishable_key' => array(
						'title'       => 'Live Publishable Key',
						'type'        => 'text'
					),
					'private_key' => array(
						'title'       => 'Live Private Key',
						'type'        => 'password'
					)
					*/
				);
			}
		
		
		
		
	}
	}

}
function wcpti_add_gateways( $methods ) {
	$methods[] = 'WCPTI_Check';
	$methods[] = 'WCPTI_PayPal';
	$methods[] = 'WCPTI_AmazonGiftCard';
	
	if (true) { //  wcpti_fs()->can_use_premium_code__premium_only() 
		$methods[] = 'WCPTI_Zelle';
		$methods[] = 'WCPTI_Venmo';
		$methods[] = 'WCPTI_Interac';
		$methods[] = 'WCPTI_ACH_no_input';
		$methods[] = 'WCPTI_UK_Bank_Transfer';
	}
	return $methods;
}
add_filter( 'woocommerce_payment_gateways', 'wcpti_add_gateways' );

/**
 * End: TradeIn Payment Methods
 **/