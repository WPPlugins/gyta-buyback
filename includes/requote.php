<?php

/**
 * P1-B — Post-inspection re-quote / counter-offer.
 *
 * The defining buyback interaction: a device arrives in a different condition
 * than declared, the merchant revises the payout, and the customer must consent.
 *
 * This reuses the EXISTING customer-approval state machine rather than building
 * a new one: sending a revised offer updates the order total to the new amount
 * and moves the order to "Waiting for customer approval" (wc-wait-cust-app).
 * The customer then sees the approve/decline buttons already rendered on their
 * order page (the approve button shows get_total(), now the revised amount) and
 * the existing controller in gyta-buyback.php handles their response.
 *
 * Requires the "Customer Order Approval" feature to be enabled — that's where
 * the custom statuses + controller are registered. Premium.
 *
 * Follow-up (not yet built): auto-create a return shipping label on decline
 * (needs a reverse to/from mode in WCPTI_EasyPost::createLabel).
 *
 * @package GytaBuyback
 * @since   1.6.0
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Is re-quote usable? Premium + the approval state machine must be enabled.
 *
 * @return bool
 */
function wcpti_requote_available() {
    return wcpti_fs()->can_use_premium_code__premium_only() && 'yes' === get_option( 'wcpti_customer_order_approval_required' );
}

add_action( 'woocommerce_admin_order_data_after_order_details', 'wcpti_render_requote_panel' );
/**
 * Render the re-quote panel on the order edit screen (legacy + HPOS).
 *
 * @param WC_Order $order Order being edited.
 */
function wcpti_render_requote_panel(  $order  ) {
    wcpti_render_requote_panel_locked( $order );
    return;
    if ( !wcpti_order_is_tradein( $order ) ) {
        return;
    }
    $currency = get_woocommerce_currency_symbol( $order->get_currency() );
    $current = $order->get_total();
    $original = $order->get_meta( '_wcpti_original_payout' );
    $revised = $order->get_meta( '_wcpti_revised_payout' );
    echo '<div class="wcpti-requote" style="clear:both;margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:4px;">';
    echo '<h3 style="margin-top:0;">' . esc_html__( 'Trade-In Re-Quote', 'gyta-buyback' ) . '</h3>';
    if ( '' !== $original ) {
        echo '<p style="margin:4px 0;">' . esc_html__( 'Original payout:', 'gyta-buyback' ) . ' ' . esc_html( $currency . $original ) . '</p>';
    }
    if ( '' !== $revised ) {
        echo '<p style="margin:4px 0;">' . esc_html__( 'Last revised offer:', 'gyta-buyback' ) . ' <strong>' . esc_html( $currency . $revised ) . '</strong></p>';
    }
    if ( !wcpti_requote_available() ) {
        echo '<p style="color:#646970;">' . esc_html__( 'Enable "Customer Order Approval" (Gyta Buyback → Checkout) to send a revised offer the customer can approve or decline.', 'gyta-buyback' ) . '</p>';
        echo '</div>';
        return;
    }
    ?>
	<div class="wcpti-requote-form">
		<p style="margin:8px 0 4px;">
			<label for="wcpti_revised_amount"><strong><?php 
    esc_html_e( 'Revised payout amount', 'gyta-buyback' );
    ?></strong></label><br>
			<input type="number" step="0.01" min="0" id="wcpti_revised_amount" value="<?php 
    echo esc_attr( $current );
    ?>" style="width:140px;">
		</p>
		<p style="margin:8px 0 4px;">
			<label for="wcpti_revised_reason"><?php 
    esc_html_e( 'Reason / note to customer (optional)', 'gyta-buyback' );
    ?></label><br>
			<textarea id="wcpti_revised_reason" rows="2" style="width:100%;"></textarea>
		</p>
		<p style="margin:8px 0 4px;">
			<label for="wcpti_requote_photos"><?php 
    esc_html_e( 'Inspection photos (optional, up to 6)', 'gyta-buyback' );
    ?></label><br>
			<?php 
    // NO name attribute: this input must never ride the order-save #post form — JS reads .files.
    ?>
			<input type="file" id="wcpti_requote_photos" accept="image/jpeg,image/png,image/webp" multiple>
			<span style="display:block;color:#646970;font-size:12px;"><?php 
    esc_html_e( 'Shown to the customer with the revised offer. Note: uploaded images get public media URLs.', 'gyta-buyback' );
    ?></span>
		</p>
		<button type="button" class="button button-primary" id="wcpti_send_revised_offer_btn"
			data-order="<?php 
    echo esc_attr( $order->get_id() );
    ?>"
			data-nonce="<?php 
    echo esc_attr( wp_create_nonce( 'wcpti_send_revised_offer_' . $order->get_id() ) );
    ?>"
			data-url="<?php 
    echo esc_url( admin_url( 'admin-post.php' ) );
    ?>">
			<?php 
    esc_html_e( 'Send revised offer to customer', 'gyta-buyback' );
    ?>
		</button>
	</div>
	<script>
	/*
	 * The order-edit screen is one big form (id="post"). A nested form element
	 * here is dropped by the HTML parser, and a hidden name="action" input would
	 * override WordPress's action=editpost — silently breaking EVERY order save.
	 * So we never touch the DOM's form structure at all: the payload (including
	 * the photo files) goes out via FormData + fetch to admin-post, and we follow
	 * the redirect by reloading.
	 */
	( function () {
		var btn = document.getElementById( 'wcpti_send_revised_offer_btn' );
		if ( ! btn ) { return; }
		btn.addEventListener( 'click', function () {
			var data = new FormData();
			data.append( 'action', 'wcpti_send_revised_offer' );
			data.append( 'order_id', btn.getAttribute( 'data-order' ) );
			data.append( 'wcpti_requote_nonce', btn.getAttribute( 'data-nonce' ) );
			data.append( 'wcpti_revised_amount', document.getElementById( 'wcpti_revised_amount' ).value );
			data.append( 'wcpti_revised_reason', document.getElementById( 'wcpti_revised_reason' ).value );
			var files = document.getElementById( 'wcpti_requote_photos' );
			if ( files && files.files ) {
				if ( files.files.length > 6 ) {
					window.alert( '<?php 
    echo esc_js( __( 'Please choose at most 6 photos.', 'gyta-buyback' ) );
    ?>' );
					return;
				}
				for ( var i = 0; i < files.files.length; i++ ) {
					data.append( 'wcpti_photos[]', files.files[ i ] );
				}
			}
			btn.disabled = true;
			window.fetch( btn.getAttribute( 'data-url' ), { method: 'POST', body: data, credentials: 'same-origin' } )
				.then( function ( response ) {
					/*
					 * fetch() resolves for 4xx/5xx too, so reloading unconditionally
					 * turned every failure into a silent success: if the photos push
					 * the request past post_max_size, PHP hands the script an EMPTY
					 * $_POST, the nonce check dies with a 403, and the merchant just
					 * saw the page reload and assumed the offer went out.
					 */
					if ( ! response.ok ) {
						btn.disabled = false;
						window.alert( '<?php 
    echo esc_js( __( 'The revised offer was NOT sent. If you attached photos they may be too large for this server — try fewer or smaller images.', 'gyta-buyback' ) );
    ?>' );
						return;
					}
					window.location.reload();
				} )
				.catch( function () { btn.disabled = false; window.alert( '<?php 
    echo esc_js( __( 'Could not send the revised offer. Please try again.', 'gyta-buyback' ) );
    ?>' ); } );
		} );
	} )();
	</script>
	<?php 
    echo '</div>';
}

/**
 * Free plan: a grayed-out preview of the re-quote panel with an upgrade link, so
 * the feature is discoverable on the order screen rather than silently absent.
 * Only shown on trade-in orders (which is every order in Buyback mode).
 *
 * @param WC_Order $order Order being edited.
 */
function wcpti_render_requote_panel_locked(  $order  ) {
    if ( !function_exists( 'wcpti_fs' ) || !wcpti_fs()->is_free_plan() ) {
        return;
    }
    if ( !wcpti_order_is_tradein( $order ) ) {
        return;
    }
    echo '<div class="wcpti-requote wcpti-locked" style="clear:both;margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:4px;opacity:.85;">';
    echo '<h3 style="margin-top:0;">' . esc_html__( 'Trade-In Re-Quote', 'gyta-buyback' ) . ' <span class="wcpti-pro-badge">PRO</span></h3>';
    echo '<p style="margin:4px 0;color:#646970;">' . esc_html__( 'Revise the payout after inspection and send the customer a new offer they can approve or decline — right from the order screen.', 'gyta-buyback' ) . '</p>';
    echo '<p style="margin:8px 0 0;"><a href="' . esc_url( wcpti_upgrade_url() ) . '" class="button">' . esc_html( wcpti_upgrade_cta_text() ) . '</a></p>';
    echo '</div>';
}

add_action( 'admin_post_wcpti_send_revised_offer', 'wcpti_handle_send_revised_offer' );
/**
 * Handle the revised-offer submission posted from the order-edit panel.
 *
 * Verifies capability + nonce, updates the order total to the revised amount,
 * archives/attaches inspection photos, and moves the order to the
 * awaiting-customer-approval status.
 */
function wcpti_handle_send_revised_offer() {
    $order_id = ( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
    if ( !current_user_can( 'edit_shop_orders' ) && !current_user_can( 'manage_woocommerce' ) ) {
        // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capabilities.
        wp_die( esc_html__( 'You are not allowed to do this.', 'gyta-buyback' ) );
    }
    check_admin_referer( 'wcpti_send_revised_offer_' . $order_id, 'wcpti_requote_nonce' );
    $order = wc_get_order( $order_id );
    $redirect_url = ( $order ? $order->get_edit_order_url() : admin_url() );
    if ( !$order || !wcpti_requote_available() ) {
        wp_safe_redirect( $redirect_url );
        exit;
    }
    $amount = ( isset( $_POST['wcpti_revised_amount'] ) ? wc_format_decimal( wp_unslash( $_POST['wcpti_revised_amount'] ) ) : '' );
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_format_decimal() sanitizes to a plain decimal string, then validated below.
    $reason = ( isset( $_POST['wcpti_revised_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wcpti_revised_reason'] ) ) : '' );
    if ( '' === $amount || !is_numeric( $amount ) || (float) $amount < 0 ) {
        $order->add_order_note( __( 'Revised offer not sent: invalid amount.', 'gyta-buyback' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }
    $currency = get_woocommerce_currency_symbol( $order->get_currency() );
    $old_total = $order->get_total();
    // Preserve the original payout the first time we revise.
    if ( '' === $order->get_meta( '_wcpti_original_payout' ) ) {
        $order->update_meta_data( '_wcpti_original_payout', $old_total );
    }
    $order->update_meta_data( '_wcpti_revised_payout', $amount );
    $order->set_total( (float) $amount );
    // Inspection photos (optional): each revision REPLACES the current set,
    // the old set rolls into history. Media-library URLs are public — the
    // panel says so next to the file input.
    $photos_submitted = !empty( $_FILES['wcpti_photos'] ) && !empty( $_FILES['wcpti_photos']['name'] );
    $photo_ids = wcpti_requote_handle_photo_uploads( $order );
    if ( !empty( $photo_ids ) ) {
        $previous = $order->get_meta( '_wcpti_requote_photos' );
        if ( is_array( $previous ) && !empty( $previous ) ) {
            $history = $order->get_meta( '_wcpti_requote_photos_history' );
            $history = ( is_array( $history ) ? $history : array() );
            $history[] = array(
                'ids'  => $previous,
                'time' => time(),
            );
            $order->update_meta_data( '_wcpti_requote_photos_history', $history );
        }
        $order->update_meta_data( '_wcpti_requote_photos', $photo_ids );
    } elseif ( $photos_submitted ) {
        // The merchant attached photos and NONE survived (over upload_max_filesize,
        // or a rejected mime type). Leaving the old set in place showed the previous
        // offer's photos to the customer as the evidence for this NEW, lower amount.
        // Retire them to history instead, and tell the merchant it happened.
        $previous = $order->get_meta( '_wcpti_requote_photos' );
        if ( is_array( $previous ) && !empty( $previous ) ) {
            $history = $order->get_meta( '_wcpti_requote_photos_history' );
            $history = ( is_array( $history ) ? $history : array() );
            $history[] = array(
                'ids'  => $previous,
                'time' => time(),
            );
            $order->update_meta_data( '_wcpti_requote_photos_history', $history );
            $order->update_meta_data( '_wcpti_requote_photos', array() );
        }
        $order->add_order_note( __( 'Revised offer sent, but the inspection photos could not be uploaded (too large, or an unsupported file type). The customer is seeing this offer without photos.', 'gyta-buyback' ) );
    }
    // Internal audit note.
    $order->add_order_note( sprintf( 
        /* translators: 1: previous amount, 2: revised amount (both already include the currency symbol) */
        __( 'Revised offer sent to customer: %1$s → %2$s', 'gyta-buyback' ),
        $currency . $old_total,
        $currency . $amount
     ) );
    // Persist total + status (update_status saves the order, including the new
    // total and meta) so the customer's approve button shows the revised amount.
    $order->update_status( 'wc-wait-cust-app', __( 'Gyta Re-Quote: awaiting customer approval of revised offer.', 'gyta-buyback' ) );
    /**
     * A revised offer was sent. Quote expiry re-locks the price window here.
     *
     * @param WC_Order $order The re-quoted order.
     */
    do_action( 'wcpti_revised_offer_sent', $order );
    // Customer-facing note. Adding a customer note fires WooCommerce's
    // "Customer note" email automatically (woocommerce_new_customer_note), so we
    // do not trigger it a second time.
    $customer_msg = ( '' !== $reason ? sprintf( 
        /* translators: 1: revised amount with currency symbol, 2: merchant's reason */
        __( 'We have revised your offer to %1$s. %2$s Please review and approve or decline it on your order page.', 'gyta-buyback' ),
        $currency . $amount,
        $reason
     ) : sprintf( 
        /* translators: %s: revised amount with currency symbol */
        __( 'We have revised your offer to %s. Please review and approve or decline it on your order page.', 'gyta-buyback' ),
        $currency . $amount
     ) );
    $order->add_order_note( $customer_msg, true );
    wp_safe_redirect( $redirect_url );
    exit;
}

/**
 * Sideload the inspection photos posted with a revised offer.
 *
 * Limits: ≤6 files, each ≤ min(8MB, server upload cap); jpeg/png/webp only,
 * verified via wp_check_filetype_and_ext (never trust the client MIME).
 * Attachments are unattached (parent 0 — HPOS-safe; order posts may not
 * exist as attachment parents).
 *
 * @param WC_Order $order Order (for logging only — linkage is by the caller).
 * @return int[] Attachment ids (empty when nothing valid was uploaded).
 */
function wcpti_requote_handle_photo_uploads(  $order  ) {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- caller already ran check_admin_referer().
    if ( empty( $_FILES['wcpti_photos'] ) || !isset( $_FILES['wcpti_photos']['name'] ) || !is_array( $_FILES['wcpti_photos']['name'] ) ) {
        return array();
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    $files = $_FILES['wcpti_photos'];
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated file-by-file below.
    $count = min( 6, count( $files['name'] ) );
    $max_size = min( 8 * MB_IN_BYTES, wp_max_upload_size() );
    $allowed = array(
        'jpg',
        'jpeg',
        'png',
        'webp'
    );
    $ids = array();
    for ($i = 0; $i < $count; $i++) {
        if ( !isset( $files['error'][$i] ) || UPLOAD_ERR_OK !== (int) $files['error'][$i] ) {
            continue;
        }
        if ( (int) $files['size'][$i] > $max_size ) {
            continue;
        }
        $check = wp_check_filetype_and_ext( $files['tmp_name'][$i], $files['name'][$i] );
        if ( empty( $check['ext'] ) || !in_array( strtolower( $check['ext'] ), $allowed, true ) ) {
            continue;
        }
        // media_handle_sideload: same media pipeline, but keyed off a readable
        // tmp file instead of is_uploaded_file() — the nonce + capability
        // checks above already authenticated this request, and tmp_name comes
        // from PHP's own $_FILES, never from request data.
        $attachment_id = media_handle_sideload( array(
            'name'     => sanitize_file_name( $files['name'][$i] ),
            'type'     => $check['type'],
            'tmp_name' => $files['tmp_name'][$i],
            'error'    => $files['error'][$i],
            'size'     => $files['size'][$i],
        ), 0 );
        if ( !is_wp_error( $attachment_id ) ) {
            // Tag it so the REST/media-library filters below can keep inspection
            // photos out of public enumeration. These frames routinely show IMEI
            // and serial stickers, lock screens and the customer's property.
            update_post_meta( $attachment_id, '_wcpti_inspection_photo', 1 );
            $ids[] = (int) $attachment_id;
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    if ( !empty( $ids ) ) {
        WCPTI_Logger::info( count( $ids ) . ' inspection photo(s) attached to order #' . $order->get_id() );
    }
    return $ids;
}

/* ───────────────── Customer-facing photo gallery ───────────────── */
add_action( 'woocommerce_thankyou', 'wcpti_requote_photo_gallery', 9 );
add_action( 'woocommerce_view_order', 'wcpti_requote_photo_gallery', 9 );
/**
 * Inspection-photo gallery on the approval page (thank-you / view-order),
 * shown while the revised offer awaits the customer's decision.
 *
 * @param int $order_id Order id the page is rendering.
 */
function wcpti_requote_photo_gallery(  $order_id  ) {
    $order = wc_get_order( $order_id );
    if ( !$order || !wcpti_fs()->can_use_premium_code__premium_only() ) {
        return;
    }
    if ( !$order->has_status( 'wait-cust-app' ) || '' === (string) $order->get_meta( '_wcpti_revised_payout' ) ) {
        return;
    }
    $ids = $order->get_meta( '_wcpti_requote_photos' );
    if ( !is_array( $ids ) || empty( $ids ) ) {
        return;
    }
    echo '<div class="wcpti-requote-photos wcpti-box ' . esc_attr( ( function_exists( 'wcpti_style_class' ) ? wcpti_style_class() : '' ) ) . '">';
    echo '<h3 style="margin:0 0 8px;">' . esc_html__( 'Inspection photos', 'gyta-buyback' ) . '</h3>';
    echo '<p style="margin:0 0 10px;color:#646970;font-size:13px;">' . esc_html__( 'Here\'s what we found when inspecting your device — the revised offer below reflects it.', 'gyta-buyback' ) . '</p>';
    echo '<div style="display:flex;gap:8px;flex-wrap:wrap;">';
    foreach ( $ids as $attachment_id ) {
        $full = wp_get_attachment_image_url( (int) $attachment_id, 'full' );
        $thumb = wp_get_attachment_image(
            (int) $attachment_id,
            'medium',
            false,
            array(
                'style' => 'max-width:150px;height:auto;border-radius:6px;',
            )
        );
        if ( $full && $thumb ) {
            echo '<a href="' . esc_url( $full ) . '" target="_blank" rel="noopener">' . wp_kses_post( $thumb ) . '</a>';
        }
    }
    echo '</div></div>';
}

add_action(
    'woocommerce_email_after_order_table',
    'wcpti_requote_photos_email',
    23,
    3
);
/**
 * Same gallery in the revised-offer email — prio 23 (between net 22 / VAT 24),
 * guarded to the awaiting-approval window.
 *
 * @param WC_Order|mixed $order         Order the email is about.
 * @param bool           $sent_to_admin Whether this email goes to the admin.
 * @param bool           $plain_text    Whether the email renders as plain text.
 */
function wcpti_requote_photos_email(  $order, $sent_to_admin, $plain_text  ) {
    if ( $sent_to_admin || !$order instanceof WC_Order ) {
        return;
    }
    if ( !$order->has_status( 'wait-cust-app' ) || '' === (string) $order->get_meta( '_wcpti_revised_payout' ) ) {
        return;
    }
    $ids = $order->get_meta( '_wcpti_requote_photos' );
    if ( !is_array( $ids ) || empty( $ids ) ) {
        return;
    }
    if ( $plain_text ) {
        echo "\n" . esc_html__( 'Inspection photos:', 'gyta-buyback' ) . "\n";
        foreach ( $ids as $attachment_id ) {
            $full = wp_get_attachment_image_url( (int) $attachment_id, 'full' );
            if ( $full ) {
                echo esc_url( $full ) . "\n";
            }
        }
        return;
    }
    echo '<p style="margin:8px 0 4px;"><strong>' . esc_html__( 'Inspection photos:', 'gyta-buyback' ) . '</strong></p><p style="margin:0 0 8px;">';
    foreach ( $ids as $attachment_id ) {
        $full = wp_get_attachment_image_url( (int) $attachment_id, 'full' );
        $thumb = wp_get_attachment_image_url( (int) $attachment_id, 'medium' );
        if ( $full && $thumb ) {
            echo '<a href="' . esc_url( $full ) . '"><img src="' . esc_url( $thumb ) . '" alt="" style="max-width:140px;height:auto;margin:0 6px 6px 0;border-radius:4px;"></a>';
        }
    }
    echo '</p>';
}

/*
─────────────── Inspection-photo privacy ───────────────
* media_handle_sideload() files land in the Media Library as ordinary
* unattached attachments (post_parent 0, post_status inherit). WordPress's
* /wp/v2/media endpoint is readable by ANY anonymous visitor, so without this
* every inspection photo the store has ever taken is enumerable as a complete,
* chronological index — and those frames routinely show IMEI/serial stickers,
* lock screens and the customer's device.
*
* Photos are tagged with _wcpti_inspection_photo on upload; here they are
* hidden from REST enumeration and the media grid for anyone who cannot manage
* orders. Direct URLs still resolve, which is what lets the customer see the
* evidence for their revised offer in email and on the order page — the hole
* this closes is DISCOVERY, not the individual signed-ish link.
*/
/**
 * Whether the current user may browse inspection photos in REST / the media grid.
 *
 * @return bool
 */
function wcpti_user_can_see_inspection_photos() {
    return current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
    // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capabilities.
}

add_filter( 'rest_attachment_query', 'wcpti_hide_inspection_photos_from_rest' );
/**
 * Hide inspection photos from anonymous /wp/v2/media enumeration.
 *
 * @param array $args WP_Query args for the REST attachment query.
 * @return array Filtered query args.
 */
function wcpti_hide_inspection_photos_from_rest(  $args  ) {
    if ( wcpti_user_can_see_inspection_photos() ) {
        return $args;
    }
    if ( !isset( $args['meta_query'] ) || !is_array( $args['meta_query'] ) ) {
        $args['meta_query'] = array();
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
    }
    $args['meta_query'][] = array(
        'key'     => '_wcpti_inspection_photo',
        'compare' => 'NOT EXISTS',
    );
    return $args;
}

add_filter( 'ajax_query_attachments_args', 'wcpti_hide_inspection_photos_from_grid' );
/**
 * Same treatment for the wp-admin media grid, so a subscriber-level user with
 * upload_files cannot browse inspection photos either.
 *
 * @param array $args Query args for the media-grid AJAX attachment query.
 * @return array Filtered query args.
 */
function wcpti_hide_inspection_photos_from_grid(  $args  ) {
    if ( wcpti_user_can_see_inspection_photos() ) {
        return $args;
    }
    if ( !isset( $args['meta_query'] ) || !is_array( $args['meta_query'] ) ) {
        $args['meta_query'] = array();
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
    }
    $args['meta_query'][] = array(
        'key'     => '_wcpti_inspection_photo',
        'compare' => 'NOT EXISTS',
    );
    return $args;
}
