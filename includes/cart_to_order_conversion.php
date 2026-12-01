<?php

// phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
/**
 * Cart-to-order conversion: thank-you/View-Order trade-in UI (shipping label,
 * tracking, customer approval), order weight capture at checkout, and
 * pre-checkout address validation via EasyPost.
 *
 * @package GytaBuyback
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly.
}
add_action(
    'woocommerce_thankyou',
    'wcpti_content_thankyou',
    10,
    1
);
add_action(
    'woocommerce_view_order',
    'wcpti_content_thankyou',
    10,
    1
);
/**
 * Render the trade-in UI on the thank-you and My-Account View-Order pages.
 *
 * Outputs the shipping-label print/download buttons (or the EasyPost error),
 * the Pro tracking button, local drop-off instructions, and the customer
 * approve/decline forms when customer approval is required.
 *
 * @param int $order_id WooCommerce order ID.
 * @return void
 */
function wcpti_content_thankyou(  $order_id  ) {
    $order = wc_get_order( $order_id );
    // Trade-in specific UI (shipping label + customer approval). In buyback mode
    // every order qualifies; in a dual store a normal purchase order shows the
    // standard WooCommerce thank-you with none of this.
    if ( !wcpti_order_is_tradein( $order ) ) {
        return;
    }
    $wcpti_easypost_postage_label_png_url = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
    if ( '' === $wcpti_easypost_postage_label_png_url ) {
        $wcpti_easypost_error = $order->get_meta( '_wcpti_easypost_error' );
        if ( '' !== $wcpti_easypost_error ) {
            // The stored error is EasyPost's raw text or a note for the store
            // owner; the customer gets a plain message instead.
            echo "<p class='wcpti-shippingLabelErrorDisplay'>" . esc_html( wcpti_label_problem_customer_message( $order ) ) . '</p>';
            if ( current_user_can( 'manage_woocommerce' ) ) {
                // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
                /* translators: %s: why the shipping label could not be created */
                echo "<p class='wcpti-shippingLabelErrorDetail'><em>" . esc_html( sprintf( __( 'Only store managers see this: %s', 'gyta-buyback' ), $wcpti_easypost_error ) ) . '</em></p>';
            }
        }
    }
    if ( '' !== $wcpti_easypost_postage_label_png_url ) {
        ?>
		<div class="wcpti-actions <?php 
        echo esc_attr( wcpti_style_class() );
        ?>">
		<button class='wcpti_shipping_label_print wcpti-btn' type='button'
		onclick="window.open('<?php 
        echo esc_url( $wcpti_easypost_postage_label_png_url );
        ?>')"><?php 
        esc_html_e( 'Print Shipping Label', 'gyta-buyback' );
        ?></button>

		<a href="<?php 
        echo esc_url( $wcpti_easypost_postage_label_png_url );
        ?>"
			download="shipping_label.png"
			class="wcpti_shipping_label_download">
			<button type="button" class="wcpti-btn-outline"><?php 
        esc_html_e( 'Download Shipping Label', 'gyta-buyback' );
        ?></button>
		</a>
		</div>
		<?php 
    }
    if ( current_user_can( 'manage_woocommerce' ) ) {
        // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
        // Merchant-preview only — customers should never see admin pricing links.
        ?>
		<p style="color:#646970;font-style:italic;">
			<span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;color:#a7aaad;vertical-align:text-bottom;"></span>
			<?php 
        esc_html_e( 'Track your shipment in real-time with Pro.', 'gyta-buyback' );
        ?>
			<a href="<?php 
        echo esc_url( wcpti_upgrade_url() );
        ?>"><?php 
        echo esc_html( wcpti_upgrade_cta_text() );
        ?></a>
		</p>
		<?php 
    }
    $order_obj = new WC_Order($order_id);
    if ( isLocalPickup( $order_obj ) ) {
        $text_to_display = get_option( 'wcpti_settings_order_placed_local_drop_off' );
        // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- option may be false (unset) or string; mixed-type comparison, loose intentional.
        if ( '' != $text_to_display ) {
            echo '<h3 class="wcpti-localDropOffInstructionsHeader">' . esc_html( sprintf( 
                /* translators: %s: shipping method name (e.g. Local pickup) */
                __( '%s instructions', 'gyta-buyback' ),
                getShippingMethodLabel( $order_obj )
             ) ) . '</h3>';
            echo '<p class="wcpti-localDropOffInstructionsContent">' . esc_html( $text_to_display ) . '</p>';
        }
    }
    $customer_order_approval_required = get_option( 'wcpti_customer_order_approval_required' );
    if ( 'yes' === $customer_order_approval_required ) {
        $display_status = '';
        if ( 'cust-approved' === $order_obj->get_status() ) {
            $display_status = __( 'Customer Approved', 'gyta-buyback' );
        }
        if ( 'cust-disapproved' === $order_obj->get_status() ) {
            $display_status = __( 'Customer Disapproved', 'gyta-buyback' );
        }
        if ( '' !== $display_status ) {
            echo '<div id="wcpti_order_notices" class=" notice ">';
            // The 'error' and 'is-dismissible' classes are intentionally not added.
            echo '<p>' . wp_kses_post( sprintf( 
                /* translators: %s: current order status */
                __( 'Your Current Status is: %s', 'gyta-buyback' ),
                $display_status
             ) ) . '</p>';
            echo '</div>';
        }
        if ( 'wait-cust-app' === $order_obj->get_status() ) {
            ?>
				<div class="wcpti-actions <?php 
            echo esc_attr( wcpti_style_class() );
            ?>">
				<?php 
            // The order key MUST come from the order object, not $_REQUEST['key'].
            // On the My-Account "View Order" page (where customers land when they
            // click the order link in the approval-request email) the URL has no
            // ?key=, so reading the request left this empty — and the approval
            // handler bailed on the empty key before it ever reached the nonce
            // check. That was the real cause of approve/decline doing nothing; the
            // 1.5.1 nonce-TTL change never touched it. get_order_key() is correct
            // on every page: thank-you, View Order, and email-driven visits.
            $order_key = $order->get_order_key();
            // Long-lived approval nonce — must survive customer email-open delays.
            // Default WP nonce TTL is 24h; we extend to 30 days for these specific
            // fields only, then immediately restore the default. See
            // wcpti_extend_approval_nonce_life() in gyta-buyback.php (file scope).
            add_filter( 'nonce_life', 'wcpti_extend_approval_nonce_life' );
            ?>
				<form method='post' id='wcpti-wait-cust-app-form-approve' style="display:inline;">
					<?php 
            wp_nonce_field( 'wcpti_customer_approval_' . $order_id, 'wcpti_approval_nonce' );
            ?>
					<input type='hidden' name='command' value='customer order approval'>
					<input type='hidden' name='approval' value='true'>
					<input type='hidden' name='key' value="<?php 
            echo esc_attr( $order_key );
            ?>">
					<input type='submit' class='wcpti-btn' value="<?php 
            echo esc_attr( sprintf( 
                /* translators: %s: order total with currency symbol */
                __( 'I approve this order for %s', 'gyta-buyback' ),
                get_woocommerce_currency_symbol() . $order_obj->get_total()
             ) );
            ?>">
				</form>

				<form method='post' id='wcpti-wait-cust-app-form-disapprove' style="display:inline;">
					<?php 
            wp_nonce_field( 'wcpti_customer_approval_' . $order_id, 'wcpti_approval_nonce' );
            ?>
					<input type='hidden' name='command' value='customer order approval'>
					<input type='hidden' name='approval' value='false'>
					<input type='hidden' name='key' value="<?php 
            echo esc_attr( $order_key );
            ?>">
					<input type='submit' class='wcpti-btn-outline-danger' value="<?php 
            esc_attr_e( 'I DO NOT approve this order', 'gyta-buyback' );
            ?>">
				</form>
				</div>
				<?php 
            remove_filter( 'nonce_life', 'wcpti_extend_approval_nonce_life' );
            ?>
			<?php 
        }
    }
}

/**
 * Start: Store the cart weight into the order
 */
// Adapted from https://www.businessbloomer.com/woocommerce-save-display-order-total-weight/ (Business Bloomer).
add_action( 'woocommerce_checkout_update_order_meta', 'wcpti_save_weight_order' );
/**
 * Stamp trade-in metadata onto a newly checked-out order.
 *
 * Records `_wcpti_is_tradein` (yes/no) as the post-checkout source of truth,
 * and stores the cart weight in `_cart_weight` for trade-ins so the inbound
 * shipping label can be built later.
 *
 * @param int $order_id WooCommerce order ID.
 * @return void
 */
function wcpti_save_weight_order(  $order_id  ) {
    $order = wc_get_order( $order_id );
    if ( !$order ) {
        return;
    }
    // Stamp the order with whether it is a trade-in. This is the source of truth
    // for wcpti_order_is_tradein() once the order exists (the cart is gone by
    // then). In buyback mode this is always 'yes'.
    $is_tradein = wcpti_cart_is_tradein();
    $order->update_meta_data( '_wcpti_is_tradein', ( $is_tradein ? 'yes' : 'no' ) );
    // Cart weight is only used to build the inbound shipping label, so only store
    // it for trade-ins.
    if ( $is_tradein ) {
        $weight = WC()->cart->get_cart_contents_weight();
        $order->update_meta_data( '_cart_weight', sanitize_text_field( $weight ) );
    }
    $order->save();
}

/**
 * End: Store the cart weight into the order
 */
/**
 * Start: Validate the address before checking out
 */
add_action( 'woocommerce_checkout_process', 'wcpti_validate_address_pre_checkout' );
/**
 * Validate the billing address with EasyPost before checkout completes.
 *
 * Runs on `woocommerce_checkout_process` for trade-in carts only. Skips
 * validation when no EasyPost key is configured, when local pickup is the
 * chosen shipping method, or when validation is disabled in settings. On
 * failure it adds an error notice, which stops the checkout.
 *
 * @return void
 */
function wcpti_validate_address_pre_checkout() {
    // Only validate the customer address for trade-ins (it becomes the inbound
    // label's "from" address). Normal purchases in a dual store skip this.
    if ( !wcpti_cart_is_tradein() ) {
        return;
    }
    $easypost_api_key = get_option( 'wcpti_settings_easypost_api_key' );
    // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- option may be false (unset) or string; mixed-type comparison, loose intentional.
    if ( '' == $easypost_api_key ) {
        // If no key is on file, skip this check because it won't work anyways.
        return;
    }
    // https://stackoverflow.com/questions/49535670/make-order-notes-required-if-shipping-method-is-local-pickup-in-woocommerce
    // No chosen method (shipping disabled / stale session) must not fatal; an empty
    // method falls through to address validation, which is the correct default.
    $chosen_methods = ( WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array() );
    $chosen_shipping = explode( ':', (string) ($chosen_methods[0] ?? '') );
    if ( 'local_pickup' === $chosen_shipping[0] ) {
        return;
        // No need to validate the address, they're going to drop it off.
    }
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- runs inside WooCommerce's checkout submit (its own nonce).
    $params = array();
    $params['billing_address_1'] = ( isset( $_POST['billing_address_1'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_address_1'] ) ) : '' );
    $params['billing_address_2'] = ( isset( $_POST['billing_address_2'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_address_2'] ) ) : '' );
    $params['billing_city'] = ( isset( $_POST['billing_city'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_city'] ) ) : '' );
    $params['billing_state'] = ( isset( $_POST['billing_state'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_state'] ) ) : '' );
    $params['billing_postcode'] = ( isset( $_POST['billing_postcode'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_postcode'] ) ) : '' );
    $params['billing_phone'] = ( isset( $_POST['billing_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_phone'] ) ) : '' );
    $params['billing_country'] = ( isset( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : '' );
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    $address_validation_result = array(
        'success' => true,
    );
    // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- option may be false (unset) or string; mixed-type comparison, loose intentional.
    if ( get_option( 'wcpti_settings_vpfi_use_easypost' ) != 'no' ) {
        // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- option may be false (unset) or string; mixed-type comparison, loose intentional.
        if ( get_option( 'wcpti_settings_easypost_skip_address_validation' ) != 'yes' ) {
            $address_validation_result = WCPTI_EasyPost::validateAddress( $params );
        }
    }
    if ( true !== $address_validation_result['success'] ) {
        $message = $address_validation_result['message'];
        if ( is_array( $message ) ) {
            $message = implode( ', ', $message );
        }
        wc_add_notice( sprintf( 
            /* translators: %s: address validation error detail */
            __( 'Shipping Validation Error: %s', 'gyta-buyback' ),
            $message
         ), 'error' );
        // Adding an 'error' notice is what stops the checkout process.
    }
}

/**
 * End: Validate the address before checking out
 */