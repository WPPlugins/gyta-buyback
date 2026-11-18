<?php

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Universal.Files.SeparateFunctionsFromOO.Mixed -- established public API/file layout since 1.x — renaming breaks backwards compatibility.
if ( !defined( 'ABSPATH' ) ) {
    exit;
    // Exit if accessed directly.
}
/**
 * Lock a premium settings field on the free plan: disable the input, gray it
 * (class `wcpti-locked`), and append a "PRO" badge + upgrade link so the option
 * stays visible as an upsell instead of being hidden. On premium, returns the
 * field unchanged. Server-side enforcement still lives in wcpti_store_mode().
 *
 * @param array $field A WooCommerce settings field definition.
 * @return array
 */
function wcpti_settings_lock(  array $field  ) {
    if ( function_exists( 'wcpti_fs' ) && wcpti_fs()->can_use_premium_code__premium_only() ) {
        return $field;
    }
    $field['custom_attributes'] = ( isset( $field['custom_attributes'] ) ? $field['custom_attributes'] : array() );
    $field['custom_attributes']['disabled'] = 'disabled';
    $field['class'] = trim( (( isset( $field['class'] ) ? $field['class'] : '' )) . ' wcpti-locked' );
    $link = '<a href="' . esc_url( wcpti_upgrade_url() ) . '" class="wcpti-pro-link">' . esc_html( wcpti_upgrade_cta_text() ) . '</a>';
    $field['desc'] = (( isset( $field['desc'] ) ? $field['desc'] : '' )) . ' <span class="wcpti-pro-badge">PRO</span> ' . $link;
    return $field;
}

add_action( 'woocommerce_admin_field_info', 'wcpti_render_info_field' );
/**
 * Renderer for the custom 'info' settings field type — WooCommerce has no
 * built-in one, so without this the row (used for the free-plan VPFI upsell
 * notice) silently rendered nothing.
 *
 * @param array $field Field definition ('text' key holds the HTML).
 * @return void
 */
function wcpti_render_info_field(  $field  ) {
    ?>
	<tr class="wcpti-info-row" valign="top">
		<th scope="row" class="titledesc"></th>
		<td class="forminp"><?php 
    echo wp_kses_post( ( isset( $field['text'] ) ? $field['text'] : '' ) );
    ?></td>
	</tr>
	<?php 
}

add_filter(
    'woocommerce_admin_settings_sanitize_option_wcpti_settings_store_mode',
    'wcpti_sanitize_store_mode',
    10,
    1
);
/**
 * Server-side guard for the Store Mode option: on the free plan the premium
 * modes must never persist (the JS disables the options; this stops form
 * tampering). Stores 'buyback' and flags the block so the dashboard can show a
 * trial CTA notice after save.
 *
 * @param mixed $value Sanitized value about to be saved.
 * @return mixed
 */
function wcpti_sanitize_store_mode(  $value  ) {
    if ( in_array( $value, array('dual', 'net'), true ) && function_exists( 'wcpti_fs' ) && wcpti_fs()->is_free_plan() ) {
        set_transient( 'wcpti_store_mode_blocked', $value, 60 );
        return 'buyback';
    }
    return $value;
}

/**
 * Product-category options (term_id => name) for the trade-in catalog
 * multiselect. Used by the "Trade-in categories" setting.
 *
 * @return array
 */
function wcpti_product_cat_options() {
    $opts = array();
    $terms = get_terms( array(
        'taxonomy'   => 'product_cat',
        'hide_empty' => false,
    ) );
    if ( !is_wp_error( $terms ) && is_array( $terms ) ) {
        foreach ( $terms as $term ) {
            $opts[(string) $term->term_id] = $term->name;
        }
    }
    return $opts;
}

/**
 * Country options (code => name) for the store's mailing address.
 *
 * 1.6.7: every country WooCommerce knows, instead of a fixed list of eight.
 * The old list lost at least one trial (a Netherlands store could not save its
 * country: WooCommerce only saves a select value that is in its options). The
 * eight original codes stay valid, so no saved setting changes.
 *
 * @return array<string,string>
 */
function wcpti_store_country_options() {
    $legacy = array(
        'US' => __( 'United States', 'gyta-buyback' ),
        'AU' => __( 'Australia', 'gyta-buyback' ),
        'AT' => __( 'Austria', 'gyta-buyback' ),
        'CA' => __( 'Canada', 'gyta-buyback' ),
        'DE' => __( 'Germany', 'gyta-buyback' ),
        'ES' => __( 'Spain', 'gyta-buyback' ),
        'MX' => __( 'Mexico', 'gyta-buyback' ),
        'GB' => __( 'United Kingdom', 'gyta-buyback' ),
    );
    $countries = array();
    if ( function_exists( 'WC' ) ) {
        $wc = WC();
        if ( is_object( $wc ) && isset( $wc->countries ) && is_object( $wc->countries ) && method_exists( $wc->countries, 'get_countries' ) ) {
            $countries = (array) $wc->countries->get_countries();
        }
    }
    if ( empty( $countries ) ) {
        return $legacy;
    }
    // Never drop a code a store may already have saved.
    foreach ( $legacy as $code => $name ) {
        if ( !isset( $countries[$code] ) ) {
            $countries[$code] = $name;
        }
    }
    return $countries;
}

/**
 * Countries EasyPost's built-in carrier accounts ship FROM without the store
 * connecting its own carrier (checked 2026-11-13 on EasyPost's carrier pages:
 * USPS, UPS, FedEx and others from the US; Canada Post from Canada).
 */
const WCPTI_EASYPOST_BUILT_IN_ORIGINS = array('US', 'CA');
/**
 * Payout methods that only work in one country, keyed by gateway id.
 * Checked 2026-11-13: Zelle, Venmo and ACH are US-only; Interac is Canadian;
 * the UK Bank Transfer method pays UK bank accounts.
 */
const WCPTI_SINGLE_COUNTRY_PAYOUTS = array(
    'wcpti_zelle'            => 'US',
    'wcpti_venmo'            => 'US',
    'wcpti_ach_no_input'     => 'US',
    'wcpti_interac'          => 'CA',
    'wcpti_uk_bank_transfer' => 'GB',
);
/**
 * Countries where PayPal lets a business receive payouts but not send them
 * (PayPal Payouts country list, updated 2026-10-02).
 */
const WCPTI_PAYPAL_RECEIVE_ONLY = array('IN', 'MX');
/**
 * Whether one of Gyta's payout gateways is switched on in WooCommerce.
 *
 * @param string $gateway_id Gateway id, e.g. wcpti_zelle.
 * @return bool
 */
function wcpti_payout_gateway_enabled(  $gateway_id  ) {
    $settings = get_option( 'woocommerce_' . $gateway_id . '_settings', array() );
    return is_array( $settings ) && isset( $settings['enabled'] ) && 'yes' === $settings['enabled'];
}

/**
 * The store's country as the settings screen shows it: the saved value, or,
 * when never saved, WooCommerce's store country (which the page pre-selects).
 *
 * @return string Two-letter country code.
 */
function wcpti_store_country_current() {
    $country = (string) get_option( 'wcpti_settings_country', '' );
    if ( '' === $country ) {
        $country = (string) strtok( (string) get_option( 'woocommerce_default_country', 'US' ), ':' );
    }
    return strtoupper( $country );
}

/**
 * What won't work from this country because of one change a store is making.
 *
 * 1.6.7 (Kyle, 2026-11-13: warn only where they can break things, not
 * forever): checked at the moment of a change, never on page load.
 *  - $change ''        : the Country field changed; every conflict with the
 *                        store's current settings.
 *  - $change 'labels'  : "Use EasyPost" was just switched on; the label
 *                        conflict only, as if it were on.
 *  - $change a gateway : that payout method was just switched on; its
 *                        conflict only, as if it were on.
 * Warnings only: nothing is blocked (a store may connect a carrier later).
 *
 * @param string $country Two-letter country code.
 * @param string $change  '' | 'labels' | a payout gateway id.
 * @return string[] Plain-text warnings, empty when nothing conflicts.
 */
function wcpti_store_country_conflicts(  $country, $change = ''  ) {
    $country = strtoupper( trim( (string) $country ) );
    $change = (string) $change;
    if ( '' === $country ) {
        return array();
    }
    $names = wcpti_store_country_options();
    $name = ( isset( $names[$country] ) ? $names[$country] : $country );
    $labels_on = 'labels' === $change || '' === $change && 'no' !== get_option( 'wcpti_settings_vpfi_use_easypost' );
    $gateway_on = static function ( $gateway_id ) use($change) {
        return $change === $gateway_id || '' === $change && wcpti_payout_gateway_enabled( $gateway_id );
    };
    $warnings = array();
    if ( $labels_on && !in_array( $country, WCPTI_EASYPOST_BUILT_IN_ORIGINS, true ) ) {
        $warnings[] = sprintf( 
            /* translators: %s: country name */
            __( 'Shipping labels: EasyPost\'s built-in carriers don\'t ship from %s. Connect your own carrier account in EasyPost before customers check out, or switch to local drop-off.', 'gyta-buyback' ),
            $name
         );
    }
    $labels = array(
        'wcpti_zelle'            => __( 'Zelle', 'gyta-buyback' ),
        'wcpti_venmo'            => __( 'Venmo', 'gyta-buyback' ),
        'wcpti_ach_no_input'     => __( 'ACH Transfer', 'gyta-buyback' ),
        'wcpti_interac'          => __( 'Interac e-Transfer', 'gyta-buyback' ),
        'wcpti_uk_bank_transfer' => __( 'UK Bank Transfer', 'gyta-buyback' ),
    );
    $home = array(
        'US' => __( 'the United States', 'gyta-buyback' ),
        'CA' => __( 'Canada', 'gyta-buyback' ),
        'GB' => __( 'the United Kingdom', 'gyta-buyback' ),
    );
    foreach ( WCPTI_SINGLE_COUNTRY_PAYOUTS as $gateway_id => $only_in ) {
        if ( $country !== $only_in && $gateway_on( $gateway_id ) ) {
            $warnings[] = sprintf( 
                /* translators: 1: payout method, 2: the one country it works in */
                __( 'Payouts: %1$s is switched on, but it only works in %2$s. Customers elsewhere can\'t be paid this way.', 'gyta-buyback' ),
                $labels[$gateway_id],
                $home[$only_in]
             );
        }
    }
    if ( in_array( $country, WCPTI_PAYPAL_RECEIVE_ONLY, true ) && $gateway_on( 'wcpti_paypal' ) ) {
        $warnings[] = sprintf( 
            /* translators: %s: country name */
            __( 'Payouts: PayPal doesn\'t let businesses in %s send payouts, so PayPal payouts won\'t work from this store.', 'gyta-buyback' ),
            $name
         );
    }
    return $warnings;
}

/**
 * Warning box HTML for a list of warnings ('' when there are none).
 *
 * @param string[] $warnings Plain-text warnings.
 * @return string HTML.
 */
function wcpti_store_country_conflicts_html(  array $warnings  ) {
    if ( empty( $warnings ) ) {
        return '';
    }
    $items = '';
    foreach ( $warnings as $warning ) {
        $items .= '<li>' . esc_html( $warning ) . '</li>';
    }
    return '<div class="wcpti-country-conflicts notice notice-warning inline" style="margin:8px 0 0">' . '<p><strong>' . esc_html__( 'Check before customers check out:', 'gyta-buyback' ) . '</strong></p>' . '<ul style="list-style:disc;margin-left:20px">' . $items . '</ul></div>';
}

add_action( 'wp_ajax_wcpti_country_conflicts', 'wcpti_ajax_country_conflicts' );
/**
 * AJAX: warnings for a change just made on screen (not saved yet).
 * POST: country (optional, defaults to the store's), change ('' | 'labels' |
 * a payout gateway id).
 *
 * @return void
 */
function wcpti_ajax_country_conflicts() {
    check_ajax_referer( 'wcpti_country_conflicts', 'nonce' );
    if ( !current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array(
            'message' => 'forbidden',
        ), 403 );
    }
    $country = ( isset( $_POST['country'] ) ? sanitize_text_field( wp_unslash( $_POST['country'] ) ) : '' );
    if ( '' === $country ) {
        $country = wcpti_store_country_current();
    }
    $change = ( isset( $_POST['change'] ) ? sanitize_key( wp_unslash( $_POST['change'] ) ) : '' );
    $allowed = array_merge( array('', 'labels', 'wcpti_paypal'), array_keys( WCPTI_SINGLE_COUNTRY_PAYOUTS ) );
    if ( !in_array( $change, $allowed, true ) ) {
        $change = '';
    }
    wp_send_json_success( array(
        'html' => wcpti_store_country_conflicts_html( wcpti_store_country_conflicts( $country, $change ) ),
    ) );
}

add_action( 'admin_footer', 'wcpti_country_conflicts_script' );
/**
 * Which change a screen watches: the field id and the change it reports.
 * Gyta settings: the Country field and "Use EasyPost". A Gyta payout method's
 * WooCommerce settings page: its Enable checkbox.
 *
 * @return array<int,array{field:string,change:string,on_check:bool}>
 */
function wcpti_country_conflicts_watched_fields() {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only page checks.
    $page = ( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '' );
    $section = ( isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '' );
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if ( 'wcpti-menu' === $page ) {
        return array(array(
            'field'    => 'wcpti_settings_country',
            'change'   => '',
            'on_check' => false,
        ), array(
            'field'    => 'wcpti_settings_vpfi_use_easypost',
            'change'   => 'labels',
            'on_check' => true,
        ));
    }
    $gateways = array_merge( array('wcpti_paypal'), array_keys( WCPTI_SINGLE_COUNTRY_PAYOUTS ) );
    if ( 'wc-settings' === $page && in_array( $section, $gateways, true ) ) {
        return array(array(
            'field'    => 'woocommerce_' . $section . '_enabled',
            'change'   => $section,
            'on_check' => true,
        ));
    }
    return array();
}

/**
 * Show the warning next to a watched field at the moment it changes, and
 * remove it when the change is undone. Nothing shows on page load.
 *
 * @return void
 */
function wcpti_country_conflicts_script() {
    $watched = wcpti_country_conflicts_watched_fields();
    if ( empty( $watched ) || !current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    ?>
	<script>
	( function () {
		if ( ! window.fetch ) {
			return;
		}
		var watched = <?php 
    echo wp_json_encode( $watched );
    ?>;
		var nonce = <?php 
    echo wp_json_encode( wp_create_nonce( 'wcpti_country_conflicts' ) );
    ?>;
		var countryField = document.getElementById( 'wcpti_settings_country' );
		watched.forEach( function ( w ) {
			var field = document.getElementById( w.field );
			if ( ! field ) {
				return;
			}
			var cell = field.closest( 'td' ) || field.parentNode;
			field.addEventListener( 'change', function () {
				var old = cell.querySelector( '.wcpti-country-conflicts' );
				if ( old ) {
					old.remove();
				}
				if ( w.on_check && ! field.checked ) {
					return;
				}
				var body = new URLSearchParams();
				body.append( 'action', 'wcpti_country_conflicts' );
				body.append( 'nonce', nonce );
				body.append( 'change', w.change );
				body.append( 'country', countryField ? countryField.value : '' );
				fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( r ) {
						var stale = cell.querySelector( '.wcpti-country-conflicts' );
						if ( stale ) {
							stale.remove();
						}
						if ( r && r.success && r.data && r.data.html && ! ( w.on_check && ! field.checked ) ) {
							cell.insertAdjacentHTML( 'beforeend', r.data.html );
						}
					} );
			} );
		} );
	} )();
	</script>
	<?php 
}

/**
 * Settings definitions for the plugin.
 *
 * Originally a WooCommerce settings tab (based on
 * https://www.speakinginbytes.com/2014/07/woocommerce-settings-tab/); the tab
 * hooks are gone since v2.0 and the class now only supplies get_settings() to
 * the dedicated Gyta Buyback admin page.
 */
class WCPTI_Settings_Tab {
    /**
     * Bootstraps the class and hooks required actions & filters.
     *
     * Note: The WooCommerce "settings tab" hooks have been removed since
     * v2.0 — settings now live under the dedicated Gyta Buyback admin page.
     * The class is retained so dashboard.php can call get_settings().
     */
    public static function init() {
        // Settings are rendered by admin/dashboard.php; no WC tab needed.
    }

    /**
     * Uses the WooCommerce options API to save settings via the @see woocommerce_update_options() function.
     *
     * @uses woocommerce_update_options()
     * @uses self::get_settings()
     */
    public static function update_settings() {
        woocommerce_update_options( self::get_settings() );
    }

    /**
     * Get all the settings for this plugin for @see woocommerce_admin_fields() function.
     *
     * @return array Array of settings for @see woocommerce_admin_fields() function.
     */
    public static function get_settings() {
        // Service-level reference: https://www.easypost.com/service-levels-and-parcels.
        $easypost_service_levels = (require WCPTI_PLUGIN_DIR . 'includes/data/easypost-service-levels.php');
        $settings = array();
        $settings[] = array(
            'name' => __( 'Gyta Buyback Settings', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Please carefully utilize all of the settings below', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_ptis',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_header_end',
        );
        $settings[] = array(
            'name' => __( 'Mailing Address', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Where do you want the products you\'re buying to be mailed to?', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_mailing_address',
        );
        $settings[] = array(
            'name' => __( 'Company Name', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_company_name',
        );
        $settings[] = array(
            'name' => __( 'Name', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'Optional', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_shipping_name',
        );
        $settings[] = array(
            'name' => __( 'Address Line 1', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_address_1',
        );
        $settings[] = array(
            'name' => __( 'Address Line 2', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'Optional', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_address_2',
        );
        $settings[] = array(
            'name' => __( 'Town/City', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_city',
        );
        $settings[] = array(
            'name' => __( 'State or Province Abbreviation, or County if in the UK', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_state',
        );
        $settings[] = array(
            'name' => __( 'Postal Code', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_postal_code',
        );
        $settings[] = array(
            'name'    => __( 'Country', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => wcpti_store_country_options(),
            'default' => 'US',
            'desc'    => __( 'Shipping labels are bought through EasyPost. Its built-in carriers ship from the United States, plus Canada Post from Canada. From any other country, connect your own carrier account (for example DHL Express) in EasyPost, or use local drop-off, which works everywhere.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_country',
        );
        $settings[] = array(
            'name' => __( 'Phone Number', 'gyta-buyback' ),
            'type' => 'text',
            'id'   => 'wcpti_settings_shipping_phone_number',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_1_end',
        );
        $settings[] = array(
            'name' => __( 'Checkout Options', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Clean up and modify the WooCommerce default checkout options to make it more buyback friendly', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_checkout_options',
        );
        // Store Mode — controls whether the whole store is a trade-in site
        // (default, legacy) or a dual store where customers can buy OR trade in.
        // wcpti_store_mode() forces 'buyback' on the free plan regardless of what
        // is stored here.
        //
        // 'dual' is premium-only and is enforced server-side by wcpti_store_mode()
        // (free installs always behave as buyback regardless of what is stored).
        $is_premium = wcpti_fs()->can_use_premium_code__premium_only();
        $store_mode_options = array(
            'buyback' => __( 'Buyback only — the entire store is a trade-in site (default)', 'gyta-buyback' ),
            'dual'    => ( $is_premium ? __( 'Dual — customers can buy OR trade in (separate flows)', 'gyta-buyback' ) : __( 'Dual — buy OR trade in (Pro)', 'gyta-buyback' ) ),
            'net'     => ( $is_premium ? __( 'Net settlement — trade in toward a purchase (pay the difference)', 'gyta-buyback' ) : __( 'Net — trade in toward a purchase (Pro)', 'gyta-buyback' ) ),
        );
        $store_mode_desc = sprintf( 
            /* translators: %s: docs link */
            __( 'How your store behaves: Buyback only, Dual (buy + trade-in), or Net (trade in toward a purchase). %s', 'gyta-buyback' ),
            '<a href="https://docs.gytabuyback.com/features/store-modes/" target="_blank" rel="noopener">' . esc_html__( 'Learn about store modes →', 'gyta-buyback' ) . '</a>'
         );
        $store_mode_desc .= '<br><span class="wcpti-flow-hint">' . esc_html__( 'This is the global switch. Below, each flow-specific setting is tagged with its flow — and only the selected flow\'s settings are shown.', 'gyta-buyback' ) . '</span>';
        if ( !$is_premium ) {
            $store_mode_desc .= ' <span class="wcpti-pro-badge">PRO</span> ' . esc_html__( 'Dual and Net modes are Pro features.', 'gyta-buyback' ) . ' <a href="' . esc_url( wcpti_upgrade_url() ) . '" class="wcpti-pro-link">' . esc_html( wcpti_upgrade_cta_text() ) . '</a>';
        }
        $settings[] = array(
            'name'     => __( 'Store Mode', 'gyta-buyback' ),
            'type'     => 'select',
            'options'  => $store_mode_options,
            'desc'     => $store_mode_desc,
            'desc_tip' => __( 'Dual: a cart is either a purchase or a trade-in (never mixed). Net: the customer buys and applies trade-in credit, paying the difference.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_store_mode',
            'default'  => 'buyback',
        );
        // ── Trade-in catalog (Dual & Net) — designate which products are trade-in
        // devices once, site-wide, by category. Per-product roles (product editor /
        // Quick Edit) override this. Mode-agnostic: the same catalog drives Dual
        // buttons and the Net selector with no re-tagging when switching modes.
        $settings[] = wcpti_settings_lock( array(
            'name'     => __( 'Trade-in categories', 'gyta-buyback' ),
            'type'     => 'multiselect',
            'class'    => 'wc-enhanced-select',
            'options'  => wcpti_product_cat_options(),
            'desc'     => __( 'Products in these categories are offered for trade-in (Dual &amp; Net modes) — no need to tag each product. A per-product role still overrides this.', 'gyta-buyback' ),
            'desc_tip' => __( 'Set your trade-in catalog once. Switching between Dual and Net needs no re-tagging. Sub-categories of a selected category are included.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_tradein_categories',
            'default'  => array(),
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'     => __( 'Trade-in devices are also for sale', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Also sell the devices in your trade-in categories (for refurbishers who both sell and accept the same models).', 'gyta-buyback' ),
            'desc_tip' => __( 'Off by default: trade-in-category devices are accepted for trade-in but not sold.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_tradein_devices_sellable',
            'default'  => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'        => __( 'Trade-in button label', 'gyta-buyback' ),
            'type'        => 'text',
            'desc'        => __( 'Text for the trade-in button shown in Dual mode.', 'gyta-buyback' ),
            'id'          => 'wcpti_settings_tradein_button_label',
            'placeholder' => __( 'Trade in / Sell to us', 'gyta-buyback' ),
            'default'     => '',
        ) );
        // ── Buyback-mode button labels (free). The whole store is a trade-in,
        // so the product "Add to cart" and checkout "Place order" buttons are
        // really sell actions — relabel them. Auto-applies via the default.
        $settings[] = array(
            'name'        => __( 'Buyback button label', 'gyta-buyback' ),
            'type'        => 'text',
            'desc'        => __( 'Label for the product "Add to cart" button in Buyback mode. Your customers sell to you, so it defaults to "Trade in / Sell to us".', 'gyta-buyback' ),
            'id'          => 'wcpti_settings_buyback_button_label',
            'placeholder' => __( 'Trade in / Sell to us', 'gyta-buyback' ),
            'default'     => '',
        );
        $settings[] = array(
            'name'        => __( 'Buyback checkout button label', 'gyta-buyback' ),
            'type'        => 'text',
            'desc'        => __( 'Label for the checkout "Place order" button in Buyback mode. Defaults to "Get my offer".', 'gyta-buyback' ),
            'id'          => 'wcpti_settings_buyback_checkout_button_label',
            'placeholder' => __( 'Get my offer', 'gyta-buyback' ),
            'default'     => '',
        );
        $settings[] = array(
            'name'     => __( 'Billing details replacement', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Change "Billing details" and "Billing & Shipping" to "Contact Information"', 'gyta-buyback' ),
            'desc_tip' => __( 'WooCommerce assumes you are selling a product instead of buying one.  This fixes a visual issue in the checkout process.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_billing_details_display_change',
            'default'  => 'yes',
        );
        $settings[] = array(
            'name'     => __( 'Remove Company Name', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Remove the "Company Name" input from Contact Information when checking out', 'gyta-buyback' ),
            'desc_tip' => __( 'One less field helps smooth out the checkout process.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_billing_details_remove_company_name',
            'default'  => 'yes',
        );
        $settings[] = array(
            'name'     => __( 'Customer Order Approval', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Require customers to approve received order changes before payment is processed', 'gyta-buyback' ),
            'desc_tip' => __( 'Best for businesses doing bulk or PO-based buybacks where changes to the order after receiving are common.', 'gyta-buyback' ),
            'id'       => 'wcpti_customer_order_approval_required',
            'default'  => 'no',
        );
        // ── Trade-in device details (Buyback & Dual) ──────────────
        // Per-line-item condition / IMEI / notes for items the customer is trading
        // in. This is NOT the Net "trade in toward a purchase" picker (that lives in
        // includes/net_settlement.php and shows only in Net mode). Premium; locked on
        // free. Per-mode show/hide is handled in assets/js/admin-settings.js.
        $settings[] = wcpti_settings_lock( array(
            'name'     => __( 'Collect trade-in device details', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Ask for each traded-in item\'s condition, IMEI / serial, and notes (Buyback &amp; Dual modes).', 'gyta-buyback' ),
            'desc_tip' => __( 'Captured per line item and shown on the order, emails, and the customer order view. For the Net "trade in toward a purchase" picker, see the Net settings below.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_collect_device_details',
            'default'  => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Collect device details on', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'checkout' => __( 'Checkout', 'gyta-buyback' ),
                'cart'     => __( 'Cart', 'gyta-buyback' ),
                'product'  => __( 'Single product page', 'gyta-buyback' ),
                'all'      => __( 'All (product page, cart & checkout)', 'gyta-buyback' ),
            ),
            'desc'    => __( 'Where the condition / IMEI / notes fields appear for trade-in items.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_device_details_placement',
            'default' => 'checkout',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Condition options', 'gyta-buyback' ),
            'type'    => 'textarea',
            'desc'    => __( 'One condition per line. Shown as a dropdown when collecting device details.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_device_conditions',
            'css'     => 'min-height:90px;',
            'default' => "Like New\nGood\nFair\nBroken / For Parts",
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Require IMEI / serial number', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Make the IMEI / serial number a required field for each device.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_device_imei_required',
            'default' => 'no',
        ) );
        // ── Condition-quiz pricing (all modes) ──────────────
        $settings[] = wcpti_settings_lock( array(
            'name'     => __( 'Condition quiz pricing', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Ask assessment questions and price from your base price with % adjustments — instead of one variation per condition.', 'gyta-buyback' ),
            'desc_tip' => __( 'The product (or variation) price becomes the "perfect condition" base; each answer adjusts it by a percentage. Existing variation-priced stores are untouched until you enable this.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_quiz_enabled',
            'default'  => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'        => __( 'Quiz questions', 'gyta-buyback' ),
            'type'        => 'textarea',
            'desc'        => __( 'One question per line: Question | Answer: percent | Answer: percent. Negative percentages reduce the offer.', 'gyta-buyback' ),
            'id'          => 'wcpti_settings_quiz_questions',
            'css'         => 'min-height:90px;',
            'placeholder' => "Does it power on? | Yes: 0 | No: -40\nScreen condition | Perfect: 0 | Scratched: -15 | Cracked: -35",
            'default'     => '',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'              => __( 'Quote lock (days)', 'gyta-buyback' ),
            'type'              => 'number',
            'desc'              => __( 'Honor the quoted price for this many days — shown to the customer and enforced at approval. 0 disables.', 'gyta-buyback' ),
            'id'                => 'wcpti_settings_quote_expiry_days',
            'default'           => '0',
            'custom_attributes' => array(
                'min'  => '0',
                'step' => '1',
            ),
        ) );
        // ── Store credit payout ──────────────
        $settings[] = wcpti_settings_lock( array(
            'name'              => __( 'Store credit bonus (%)', 'gyta-buyback' ),
            'type'              => 'number',
            'desc'              => __( 'Extra percentage when the customer is paid via Store Credit (e.g. 10 pays 110% of the offer as a coupon). Leave 0 for no bonus.', 'gyta-buyback' ),
            'id'                => 'wcpti_settings_store_credit_bonus_percent',
            'default'           => '0',
            'custom_attributes' => array(
                'min'  => '0',
                'step' => '1',
            ),
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Store credit bonus badge color', 'gyta-buyback' ),
            'type'    => 'text',
            'desc'    => __( 'Color of the "+X% bonus" badge shown on the Store Credit payment method (used only when the bonus is above 0).', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_store_credit_badge_color',
            'class'   => 'wcpti-color-picker',
            'default' => '#2e7d32',
        ) );
        // ── Net settlement (trade in toward a purchase) — Net mode only ──
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Net: return shipping label', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'apple'   => __( 'Apple-style — include the return label with the new item', 'gyta-buyback' ),
                'samsung' => __( 'Samsung-style — email the return label at checkout', 'gyta-buyback' ),
                'none'    => __( 'Manual — no automatic return label', 'gyta-buyback' ),
            ),
            'desc'    => __( 'How the customer gets the prepaid label to mail back their traded-in device (Net store mode only).', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_net_return_label_mode',
            'default' => 'apple',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'              => __( 'Net: days to return device', 'gyta-buyback' ),
            'type'              => 'number',
            'desc'              => __( 'Deadline shown to the customer to mail their trade-in after receiving the new item.', 'gyta-buyback' ),
            'id'                => 'wcpti_settings_net_return_days',
            'default'           => '14',
            'custom_attributes' => array(
                'min'  => '1',
                'step' => '1',
            ),
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Net: show trade-in selector on', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'both'     => __( 'Cart and Checkout', 'gyta-buyback' ),
                'cart'     => __( 'Cart only', 'gyta-buyback' ),
                'checkout' => __( 'Checkout only', 'gyta-buyback' ),
            ),
            'desc'    => __( 'Where the "trade in for credit" selector appears during the purchase.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_net_selector_placement',
            'default' => 'both',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Net: show selector on product pages', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Also show the trade-in picker on single product pages — the customer picks their old device while viewing the new one, and the credit follows them to the cart.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_net_selector_on_product',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'        => __( 'Net: trade-in selector label', 'gyta-buyback' ),
            'type'        => 'text',
            'desc'        => __( 'Headline for the trade-in selector.', 'gyta-buyback' ),
            'id'          => 'wcpti_settings_net_tradein_label',
            'placeholder' => __( 'Have a device to trade in? Get instant credit', 'gyta-buyback' ),
            'default'     => '',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Net: when trade-in value exceeds cart total', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'coupon' => __( 'Coupon for the difference — issue a coupon for the leftover credit', 'gyta-buyback' ),
                'zero'   => __( 'Balance to zero — cap credit at the cart total (forfeit the rest)', 'gyta-buyback' ),
            ),
            'desc'    => __( 'If a customer trades in a device worth more than their purchase (e.g. a $400 device toward a $300 order), what happens to the extra credit.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_net_excess_handling',
            'default' => 'coupon',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Net: when the device grades HIGHER at inspection', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'coupon' => __( 'Store-credit coupon for the difference (emailed automatically)', 'gyta-buyback' ),
                'manual' => __( 'Just note it on the order — I\'ll settle it manually', 'gyta-buyback' ),
            ),
            'desc'    => __( 'Used by the Reconcile panel on the order screen. A LOWER grade always creates a payment-link invoice for the difference.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_net_reconcile_higher',
            'default' => 'coupon',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'VAT margin scheme', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Flag second-hand goods sold under the VAT margin scheme (adds a note to checkout, emails, and exports — tax calculation is untouched)', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_vat_margin_enabled',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Margin-scheme categories', 'gyta-buyback' ),
            'type'    => 'multiselect',
            'class'   => 'wc-enhanced-select',
            'css'     => 'min-width:300px;',
            'options' => wcpti_product_cat_options(),
            'desc'    => __( 'Every product in these categories is treated as margin-scheme (per-product checkbox also available on the product edit screen).', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_vat_margin_categories',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'        => __( 'Margin-scheme note', 'gyta-buyback' ),
            'type'        => 'textarea',
            'desc'        => __( 'Shown to customers on margin-scheme orders. Leave empty for the default wording.', 'gyta-buyback' ),
            'id'          => 'wcpti_settings_vat_margin_note',
            'placeholder' => __( 'Margin scheme — used goods. VAT is not shown separately and cannot be deducted (Art. 313 ff. EU VAT Directive / VAT margin scheme for second-hand goods).', 'gyta-buyback' ),
        ) );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_2_end',
        );
        $settings[] = array(
            'name' => __( 'Variable Product Fields', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Hide various fields in the product-variations administration screen to make it easier to set up and change prices.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_variable_product_options',
        );
        // Free plan: show grayed-out disabled fields with upgrade prompt.
        $upgrade_desc = sprintf(
            '<span style="color:#a7aaad;"><span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;vertical-align:text-bottom;"></span> %s <a href="%s">%s</a></span>',
            esc_html__( 'Simplify your product editing workflow.', 'gyta-buyback' ),
            esc_url( wcpti_upgrade_url() ),
            esc_html( wcpti_upgrade_cta_text() )
        );
        $disabled_fields = array(
            array(
                'key'  => 'Image',
                'name' => __( 'Image', 'gyta-buyback' ),
                'desc' => __( 'Hide Image display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'SKU',
                'name' => __( 'SKU', 'gyta-buyback' ),
                'desc' => __( 'Hide SKU display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'Stock Status',
                'name' => __( 'Stock Status', 'gyta-buyback' ),
                'desc' => __( 'Hide Stock Status display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'Description',
                'name' => __( 'Description', 'gyta-buyback' ),
                'desc' => __( 'Hide Description display', 'gyta-buyback' ),
            ),
            array(
                'key'  => 'Use EasyPost',
                'name' => __( 'Use EasyPost', 'gyta-buyback' ),
                'desc' => __( 'Use EasyPost to generate shipping labels', 'gyta-buyback' ),
            )
        );
        foreach ( $disabled_fields as $field ) {
            $settings[] = array(
                'name'              => $field['name'],
                'type'              => 'checkbox',
                'desc'              => '<span style="color:#a7aaad;">' . esc_html( $field['desc'] ) . '</span>',
                'id'                => 'wcpti_settings_vpfi_disabled_' . sanitize_key( $field['key'] ),
                'default'           => 'no',
                'is_option'         => false,
                'custom_attributes' => array(
                    'disabled' => 'disabled',
                ),
            );
        }
        $settings[] = array(
            'type' => 'info',
            'text' => $upgrade_desc,
            'id'   => 'wcpti_settings_vpfi_upgrade_notice',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_variable_product_options_end',
        );
        $settings[] = array(
            'name' => __( 'EasyPost', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Use EasyPost to handle shipping label generation', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_easypost_options',
        );
        // There is deliberately no test/production Mode setting: EasyPost derives the mode from the API key itself.
        $settings[] = array(
            'name' => __( 'API Key', 'gyta-buyback' ),
            'type' => 'password',
            'desc' => __( 'In your EasyPost account, click on your account name in the left navigation and go to "API Keys"', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_easypost_api_key',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_easypost_end',
        );
        $settings[] = array(
            'name' => __( 'Webhooks', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => sprintf( 
                /* translators: %s: the plugin's EasyPost webhook URL */
                __( 'Receive real-time tracking updates from EasyPost. Add this URL as a webhook in your <a href="https://www.easypost.com/account/webhooks" target="_blank">EasyPost Dashboard</a>: <code>%s</code>', 'gyta-buyback' ),
                esc_url( rest_url( 'wcpti/v1/easypost-webhook' ) )
             ),
            'id'   => 'wcpti_settings_tab_section_title_webhooks',
        );
        $settings[] = array(
            'name'     => __( 'Webhook Secret (required)', 'gyta-buyback' ),
            'type'     => 'text',
            'desc'     => __( 'Paste this exact value into the "Secret" field of your EasyPost webhook. Generated automatically — you should not need to change it.', 'gyta-buyback' ),
            'desc_tip' => __( 'Every webhook request must be signed with this secret. Tracking updates can complete an order and release a payout, so unsigned requests are rejected. If you clear this field a new secret is generated on the next page load and tracking updates stop arriving until EasyPost is updated to match.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_easypost_webhook_secret',
        );
        $settings[] = array(
            'name'    => __( 'Auto-Complete on Delivery', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Automatically mark orders as "Completed" when EasyPost reports the package as delivered.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_auto_complete_on_delivery',
            'default' => 'no',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_webhooks_end',
        );
        $settings[] = array(
            'name' => __( 'EasyPost Advanced', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Shipping service, label format, insurance, and carrier-specific options.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_easypost_advanced',
        );
        $settings[] = array(
            'name'    => __( 'Preferred Shipping Service', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => $easypost_service_levels,
            'desc'    => __( 'Selected your preferred shipping service.  If it is unavailable, the system will choose the least expensive available rate for you.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_compound_carrier_service',
        );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Return label on decline', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'When a customer declines an offer for a device you already received, automatically buy a store-to-customer return label and email them the tracking.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_return_label_on_decline',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Shipping kits', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Send customers an empty prepaid shipping kit first (box + label), instead of asking them to pack and print. The device label is bought when you mark the kit sent.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_kit_enabled',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Kit: return label delivery', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'in_box' => __( 'Printed in the box — I print it and pack it with the kit', 'gyta-buyback' ),
                'email'  => __( 'Emailed — the customer gets the label link when the kit ships', 'gyta-buyback' ),
            ),
            'id'      => 'wcpti_settings_kit_inbound_label',
            'default' => 'in_box',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'              => __( 'Kit weight (oz)', 'gyta-buyback' ),
            'type'              => 'number',
            'desc'              => __( 'Weight of the empty kit box for the outbound label. Kits are never insured.', 'gyta-buyback' ),
            'id'                => 'wcpti_settings_kit_weight_oz',
            'default'           => '16',
            'custom_attributes' => array(
                'min'  => '1',
                'step' => '1',
            ),
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'     => __( 'QR drop-off codes', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Also generate a QR code with each inbound label — customers show it at the carrier counter instead of printing.', 'gyta-buyback' ),
            'desc_tip' => __( 'EasyPost issues QR codes for USPS, CanadaPost, Evri and UPS only. If you have not pinned a Carrier/Service above, the cheapest QR-capable carrier is chosen automatically so customers always get a code — otherwise the cheapest rate is often one that cannot produce one. The printed label always remains available, and if a QR code cannot be issued the reason is added to the order notes.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_easypost_qr_dropoff',
            'default'  => 'no',
        ) );
        $settings[] = array(
            'name'     => __( 'Skip Easypost Address Validation', 'gyta-buyback' ),
            'type'     => 'checkbox',
            'desc'     => __( 'Disable Easypost Address Validation before creating shipping labels', 'gyta-buyback' ),
            'desc_tip' => __( 'Enable this option only if you are having repeated problems with EasyPost failing address verification. Using unvalidated addresses may cause shipping label errors.', 'gyta-buyback' ),
            'id'       => 'wcpti_settings_easypost_skip_address_validation',
            'default'  => 'no',
        );
        $settings[] = array(
            'name'    => __( 'Royal Mail Predefined Package', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                ''             => __( 'Please Select', 'gyta-buyback' ),
                'LARGELETTER'  => 'LARGELETTER',
                'SMALLPARCEL'  => 'SMALLPARCEL',
                'MEDIUMPARCEL' => 'MEDIUMPARCEL',
                'LETTER'       => 'LETTER',
                'PRINTEDPAPER' => 'PRINTEDPAPER',
            ),
            'desc'    => __( 'For Royal Mail ONLY - Select a default package size for shipping label generation', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_royal_mail_predefined_package_size',
        );
        $settings[] = array(
            'name'    => __( 'Label Format', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                ''     => __( 'Default (carrier default)', 'gyta-buyback' ),
                'PNG'  => __( 'PNG (Image)', 'gyta-buyback' ),
                'PDF'  => __( 'PDF (Document)', 'gyta-buyback' ),
                'ZPL'  => __( 'ZPL (Thermal Printer)', 'gyta-buyback' ),
                'EPL2' => __( 'EPL2 (Thermal Printer)', 'gyta-buyback' ),
            ),
            'desc'    => __( 'Preferred format for shipping labels. Leave at default to use the carrier\'s standard format.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_label_format',
            'default' => '',
        );
        $settings[] = array(
            'name'    => __( 'Enable Shipping Insurance', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Automatically add shipping insurance to labels.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_enable_insurance',
            'default' => 'no',
        );
        $settings[] = array(
            'name'    => __( 'Insurance Amount', 'gyta-buyback' ),
            'type'    => 'select',
            'options' => array(
                'order_total' => __( 'Use Order Total', 'gyta-buyback' ),
                'custom'      => __( 'Custom Amount (enter below)', 'gyta-buyback' ),
            ),
            'desc'    => __( 'How to calculate the insurance value.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_easypost_insurance_amount',
            'default' => 'order_total',
        );
        $settings[] = array(
            'name'              => __( 'Custom Insurance Amount ($)', 'gyta-buyback' ),
            'type'              => 'number',
            'desc'              => __( 'Fixed insurance amount when "Custom Amount" is selected above.', 'gyta-buyback' ),
            'id'                => 'wcpti_settings_easypost_insurance_custom_amount',
            'default'           => '100',
            'custom_attributes' => array(
                'min'  => '0',
                'step' => '0.01',
            ),
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_easypost_advanced_end',
        );
        $settings[] = array(
            'name' => __( 'Email Content', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Additional customization to emails.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_email_options',
        );
        $settings[] = array(
            'name' => __( 'Local Drop Off Instructions', 'gyta-buyback' ),
            'type' => 'textarea',
            'desc' => __( 'Custom information for local drop-off customers. Default is "Thanks for your order.  Please drop off your item(s) during our normal business hours."', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_order_placed_local_drop_off',
        );
        $settings[] = array(
            'name' => __( 'Order Completed', 'gyta-buyback' ),
            'type' => 'textarea',
            'desc' => __( 'Email sent when status is changed to "Completed".  Default is "We have finished processing your order and your payment has been sent."', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_order_complete_email_content',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_email_options_end',
        );
        // ── Notifications (Pro) — SMS + follow-up automation ──
        $settings[] = array(
            'name' => __( 'Notifications', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Automatic follow-ups and SMS updates. The email content itself is edited under WooCommerce → Settings → Emails.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_notifications',
        );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Abandoned-quote email', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Send ONE follow-up when someone gets a trade-in quote but doesn\'t check out (logged-in customers, or guests who typed their email at checkout)', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_abandoned_quote_enabled',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'              => __( 'Send after (hours)', 'gyta-buyback' ),
            'type'              => 'number',
            'id'                => 'wcpti_settings_abandoned_quote_hours',
            'default'           => '4',
            'custom_attributes' => array(
                'min'  => '1',
                'step' => '1',
            ),
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'              => __( 'Kit reminder after (days)', 'gyta-buyback' ),
            'type'              => 'number',
            'desc'              => __( 'Days after the shipping kit is delivered before reminding the customer to send their device.', 'gyta-buyback' ),
            'id'                => 'wcpti_settings_kit_reminder_days',
            'default'           => '3',
            'custom_attributes' => array(
                'min'  => '1',
                'step' => '1',
            ),
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name' => __( 'Twilio Account SID', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'From your Twilio console. Leave empty to disable SMS.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_twilio_sid',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name' => __( 'Twilio Auth Token', 'gyta-buyback' ),
            'type' => 'password',
            'id'   => 'wcpti_settings_twilio_token',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'        => __( 'Twilio From number', 'gyta-buyback' ),
            'type'        => 'text',
            'placeholder' => '+15551234567',
            'id'          => 'wcpti_settings_twilio_from',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'SMS: label / kit ready', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Text the customer when their prepaid label (or shipping kit) is ready', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_sms_on_label',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'SMS: device received', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Text the customer when their device arrives at your store', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_sms_on_received',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'SMS: payment sent', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Text the customer when their payout goes out', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_sms_on_paid',
            'default' => 'no',
        ) );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_notifications_end',
        );
        // ── Design (customer-facing) — free; rendered on its own tab ──
        $settings[] = array(
            'name' => __( 'Design', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'How Gyta Buyback looks to your customers. Pick a template and an accent color — that\'s it.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_design',
        );
        $settings[] = array(
            'name' => __( 'Style template', 'gyta-buyback' ),
            'type' => 'wcpti_style_picker',
            'id'   => 'wcpti_settings_customer_style',
        );
        $settings[] = array(
            'name'    => __( 'Accent color', 'gyta-buyback' ),
            'type'    => 'text',
            'class'   => 'wcpti-color-picker',
            'desc'    => __( 'Used for buttons, credit amounts, and progress dots.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_accent_color',
            'default' => '#1f7a4d',
        );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_design_end',
        );
        // ── Payouts (Pro) — rendered on the Payouts tab above the queue ──
        $settings[] = array(
            'name' => __( 'Payout providers', 'gyta-buyback' ),
            'type' => 'title',
            'desc' => __( 'Send trade-in payouts automatically. PayPal pays orders whose customers chose PayPal at checkout; Wise pays UK Bank Transfer orders from your Wise balance.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_tab_section_title_payouts_options',
        );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'PayPal Payouts', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Enable sending payouts through the PayPal Payouts API', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_paypal_payouts_enabled',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name' => __( 'PayPal Client ID', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'From your REST app on developer.paypal.com (the app needs "Payouts" enabled).', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_paypal_client_id',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name' => __( 'PayPal Client Secret', 'gyta-buyback' ),
            'type' => 'password',
            'id'   => 'wcpti_settings_paypal_client_secret',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'PayPal sandbox mode', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Use the sandbox (test) environment. Turn off to send real money.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_paypal_sandbox',
            'default' => 'yes',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Wise', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Enable sending UK Bank Transfer payouts from your Wise balance', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_wise_enabled',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name' => __( 'Wise API token', 'gyta-buyback' ),
            'type' => 'password',
            'desc' => __( 'A full-access personal API token from your Wise business account.', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_wise_api_token',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name' => __( 'Wise profile ID', 'gyta-buyback' ),
            'type' => 'text',
            'desc' => __( 'Your Wise business profile ID (Settings → Business profile in Wise).', 'gyta-buyback' ),
            'id'   => 'wcpti_settings_wise_profile_id',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Wise sandbox mode', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Use the sandbox (test) environment. Turn off to send real money.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_wise_sandbox',
            'default' => 'yes',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Send automatically on completion', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Queue the payout as soon as an order is marked Completed. Off = you send from the queue below or the order screen.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_payouts_send_on_complete',
            'default' => 'no',
        ) );
        $settings[] = wcpti_settings_lock( array(
            'name'    => __( 'Complete order when paid', 'gyta-buyback' ),
            'type'    => 'checkbox',
            'desc'    => __( 'Mark the order Completed once the provider confirms the money was sent.', 'gyta-buyback' ),
            'id'      => 'wcpti_settings_payouts_complete_on_success',
            'default' => 'yes',
        ) );
        $settings[] = array(
            'type' => 'sectionend',
            'id'   => 'wcpti_settings_tab_section_payouts_end',
        );
        return apply_filters( 'wcpti_settings_tab_settings', $settings );
    }

}

WCPTI_Settings_Tab::init();
/**
 * End: Settings tab
 */