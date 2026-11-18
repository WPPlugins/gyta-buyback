<?php

if ( !defined( 'ABSPATH' ) ) {
    die( 'No cheating!' );
}
// Current tab — Checkout is the default/first tab.
$current_tab = ( isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'checkout' );
// Tab definitions — each lists the setting section IDs it contains.
$wcpti_tabs = array(
    'checkout' => __( 'Checkout', 'gyta-buyback' ),
    'design'   => __( 'Design', 'gyta-buyback' ),
    'general'  => __( 'Address', 'gyta-buyback' ),
    'shipping' => __( 'EasyPost', 'gyta-buyback' ),
    'email'    => __( 'Email', 'gyta-buyback' ),
    'batch'    => __( 'Batch Labels', 'gyta-buyback' ),
    'import'   => __( 'Import', 'gyta-buyback' ),
    'payouts'  => __( 'Payouts', 'gyta-buyback' ),
    'reports'  => __( 'Reports', 'gyta-buyback' ),
);
// Map setting section title IDs to tabs.
$tab_sections = array(
    'general'  => array('wcpti_settings_tab_section_title_mailing_address'),
    'checkout' => array('wcpti_settings_tab_section_title_checkout_options', 'wcpti_settings_tab_variable_product_options'),
    'shipping' => array('wcpti_settings_tab_section_title_easypost_options', 'wcpti_settings_tab_section_title_easypost_advanced', 'wcpti_settings_tab_section_title_webhooks'),
    'email'    => array('wcpti_settings_tab_section_title_email_options', 'wcpti_settings_tab_section_title_notifications'),
    'design'   => array('wcpti_settings_tab_section_title_design'),
    'payouts'  => array('wcpti_settings_tab_section_title_payouts_options'),
);
// Build the settings that belong to the current tab — used for BOTH save and
// render, so saving one tab never blanks fields on the others.
$tab_settings = array();
if ( wcpti_isWooCommerceActivated() ) {
    $all_settings = WCPTI_Settings_Tab::get_settings();
    $tab_field_ids = ( isset( $tab_sections[$current_tab] ) ? $tab_sections[$current_tab] : array() );
    $in_tab = false;
    foreach ( $all_settings as $field ) {
        if ( isset( $field['type'], $field['id'] ) && 'title' === $field['type'] && in_array( $field['id'], $tab_field_ids, true ) ) {
            $in_tab = true;
        }
        if ( isset( $field['type'] ) && 'sectionend' === $field['type'] && $in_tab ) {
            $tab_settings[] = $field;
            $in_tab = false;
            continue;
        }
        if ( $in_tab ) {
            $tab_settings[] = $field;
        }
    }
}
// Handle save — only the current tab's settings.
if ( isset( $_POST['wcpti_save_settings'] ) && check_admin_referer( 'wcpti_settings_save', 'wcpti_settings_nonce' ) ) {
    woocommerce_update_options( $tab_settings );
    delete_transient( 'wcpti_checklist_cache' );
    // settings affect checklist state.
    echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Settings saved.', 'gyta-buyback' ) . '</strong></p></div>';
    // Free plan tried to save Dual/Net: the sanitize filter stored 'buyback'
    // and flagged the block (see wcpti_sanitize_store_mode in settings.php).
    if ( get_transient( 'wcpti_store_mode_blocked' ) ) {
        delete_transient( 'wcpti_store_mode_blocked' );
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Dual / Net store modes are Pro features', 'gyta-buyback' ) . '</strong> — ' . esc_html__( 'your store stays in Buyback mode.', 'gyta-buyback' ) . ' <a href="' . esc_url( wcpti_upgrade_url() ) . '">' . esc_html( wcpti_upgrade_cta_text() ) . '</a></p></div>';
    }
}
// EasyPost status.
$ep_client = new WCPTI_EasyPost_Client();
$key_mode = $ep_client->get_key_mode();
?>
<style>
	.gytah1label {
		background-image: url(<?php 
echo esc_url( plugin_dir_url( __FILE__ ) . '../images/Gyta-Buyback-Logo-2.png' );
?>);
	}
</style>

<div class='wrap woocommerce'>
	<div class='gytah1label'>
		<h1>Gyta Buyback</h1>
	</div>

	<?php 
if ( 'test' === $key_mode ) {
    ?>
		<div class="notice notice-warning"><p><strong>⚠️ <?php 
    esc_html_e( 'EasyPost Test Mode', 'gyta-buyback' );
    ?></strong> — <?php 
    esc_html_e( 'Test API key active. Labels use test endpoints.', 'gyta-buyback' );
    ?></p></div>
	<?php 
} elseif ( 'production' === $key_mode ) {
    ?>
		<div class="notice notice-info"><p><strong>✅ <?php 
    esc_html_e( 'EasyPost Production Mode', 'gyta-buyback' );
    ?></strong> — <?php 
    esc_html_e( 'Live shipments and charges.', 'gyta-buyback' );
    ?></p></div>
	<?php 
}
?>

	<?php 
if ( function_exists( 'wcpti_render_onboarding_checklist' ) ) {
    wcpti_render_onboarding_checklist();
}
?>

	<nav class="nav-tab-wrapper woo-nav-tab-wrapper">
		<?php 
foreach ( $wcpti_tabs as $tab_id => $tab_label ) {
    ?>
			<a href="<?php 
    echo esc_url( add_query_arg( 'tab', $tab_id, admin_url( 'admin.php?page=wcpti-menu' ) ) );
    ?>"
				class="nav-tab <?php 
    echo ( $current_tab === $tab_id ? 'nav-tab-active' : '' );
    ?>">
				<?php 
    echo esc_html( $tab_label );
    ?>
			</a>
		<?php 
}
?>
	</nav>

	<?php 
if ( !wcpti_isWooCommerceActivated() ) {
    ?>
		<div class="notice notice-error"><p><strong><?php 
    esc_html_e( 'WooCommerce must be installed and activated', 'gyta-buyback' );
    ?></strong> <?php 
    esc_html_e( 'to configure Gyta Buyback settings.', 'gyta-buyback' );
    ?></p></div>
	<?php 
} elseif ( 'batch' === $current_tab ) {
    ?>
		<?php 
    ?>
			<?php 
    // Free plan: grayed-out preview + upgrade CTA.
    ?>
			<div class="wcpti-batch-upgrade-wrap">
				<div class="wcpti-batch-upgrade-cta">
					<span class="dashicons dashicons-lock"></span>
					<div>
						<h3><?php 
    esc_html_e( 'Batch Labels is a Premium Feature', 'gyta-buyback' );
    ?></h3>
						<p><?php 
    esc_html_e( 'Create shipping labels in bulk, generate scan forms for carrier pickup, and manage high-volume orders with ease.', 'gyta-buyback' );
    ?></p>
						<a href="<?php 
    echo esc_url( wcpti_upgrade_url() );
    ?>" class="button button-primary">
							<?php 
    echo esc_html( wcpti_upgrade_cta_text() );
    ?>
						</a>
					</div>
				</div>
				<div class="wcpti-batch-upgrade-overlay">
					<div class="wcpti-batch-preview">
						<h2><?php 
    esc_html_e( 'Orders Without Shipping Labels', 'gyta-buyback' );
    ?></h2>
						<table class="widefat striped">
							<thead><tr>
								<th><input type="checkbox" disabled></th>
								<th><?php 
    esc_html_e( 'Order', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Date', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Status', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Customer', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Total', 'gyta-buyback' );
    ?></th>
							</tr></thead>
							<tbody>
								<tr><td colspan="6" style="text-align:center;padding:20px;color:#999;"><?php 
    esc_html_e( 'Upgrade to view and manage orders here', 'gyta-buyback' );
    ?></td></tr>
							</tbody>
						</table>
						<br>
						<h2><?php 
    esc_html_e( 'Recent Orders with Labels', 'gyta-buyback' );
    ?></h2>
						<table class="widefat striped">
							<thead><tr>
								<th><input type="checkbox" disabled></th>
								<th><?php 
    esc_html_e( 'Order', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Date', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Label', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Tracking', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Carrier', 'gyta-buyback' );
    ?></th>
							</tr></thead>
							<tbody>
								<tr><td colspan="6" style="text-align:center;padding:20px;color:#999;"><?php 
    esc_html_e( 'Upgrade to view label history here', 'gyta-buyback' );
    ?></td></tr>
							</tbody>
						</table>
					</div>
				</div>
			</div>
		<?php 
    ?>
	<?php 
} elseif ( 'import' === $current_tab ) {
    ?>
		<?php 
    ?>
			<div class="wcpti-batch-upgrade-wrap">
				<div class="wcpti-batch-upgrade-cta">
					<span class="dashicons dashicons-lock"></span>
					<div>
						<h3><?php 
    esc_html_e( 'Catalog Import is a Premium Feature', 'gyta-buyback' );
    ?></h3>
						<p><?php 
    esc_html_e( 'Load your whole trade-in price list from a CSV — devices, conditions, prices, and categories in one upload, with a safe dry-run preview.', 'gyta-buyback' );
    ?></p>
						<a href="<?php 
    echo esc_url( wcpti_upgrade_url() );
    ?>" class="button button-primary">
							<?php 
    echo esc_html( wcpti_upgrade_cta_text() );
    ?>
						</a>
					</div>
				</div>
				<div class="wcpti-batch-upgrade-overlay">
					<div class="wcpti-batch-preview">
						<h2><?php 
    esc_html_e( 'Catalog import', 'gyta-buyback' );
    ?></h2>
						<table class="widefat striped">
							<thead><tr>
								<th>model</th><th>sku</th><th>condition</th><th>price</th><th>category</th>
							</tr></thead>
							<tbody>
								<tr><td>Nova Phone 15</td><td>NOVA15</td><td>Like new</td><td>320</td><td>Phones</td></tr>
								<tr><td>Nova Phone 15</td><td>NOVA15</td><td>Good</td><td>260</td><td>Phones</td></tr>
								<tr><td colspan="5" style="text-align:center;padding:14px;color:#999;"><?php 
    esc_html_e( 'Upgrade to import your price list here', 'gyta-buyback' );
    ?></td></tr>
							</tbody>
						</table>
					</div>
				</div>
			</div>
		<?php 
    ?>
	<?php 
} elseif ( 'payouts' === $current_tab ) {
    ?>
		<?php 
    ?>
			<div class="wcpti-batch-upgrade-wrap">
				<div class="wcpti-batch-upgrade-cta">
					<span class="dashicons dashicons-lock"></span>
					<div>
						<h3><?php 
    esc_html_e( 'Automatic Payouts is a Premium Feature', 'gyta-buyback' );
    ?></h3>
						<p><?php 
    esc_html_e( 'Send trade-in payouts through PayPal Payouts or Wise in one click — with batch sending, automatic status tracking, and a QuickBooks-friendly accounting export.', 'gyta-buyback' );
    ?></p>
						<a href="<?php 
    echo esc_url( wcpti_upgrade_url() );
    ?>" class="button button-primary">
							<?php 
    echo esc_html( wcpti_upgrade_cta_text() );
    ?>
						</a>
					</div>
				</div>
				<div class="wcpti-batch-upgrade-overlay">
					<div class="wcpti-batch-preview">
						<h2><?php 
    esc_html_e( 'Ready to pay', 'gyta-buyback' );
    ?></h2>
						<table class="widefat striped">
							<thead><tr>
								<th><input type="checkbox" disabled></th>
								<th><?php 
    esc_html_e( 'Order', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Customer', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Provider', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Destination', 'gyta-buyback' );
    ?></th>
								<th><?php 
    esc_html_e( 'Payout', 'gyta-buyback' );
    ?></th>
							</tr></thead>
							<tbody>
								<tr><td colspan="6" style="text-align:center;padding:20px;color:#999;"><?php 
    esc_html_e( 'Upgrade to send payouts from here', 'gyta-buyback' );
    ?></td></tr>
							</tbody>
						</table>
					</div>
				</div>
			</div>
		<?php 
    ?>
	<?php 
} elseif ( 'reports' === $current_tab ) {
    ?>
		<?php 
    ?>
			<div class="wcpti-batch-upgrade-wrap">
				<div class="wcpti-batch-upgrade-cta">
					<span class="dashicons dashicons-lock"></span>
					<div>
						<h3><?php 
    esc_html_e( 'Buyback Reports is a Premium Feature', 'gyta-buyback' );
    ?></h3>
						<p><?php 
    esc_html_e( 'See total paid out, pending payouts, and devices awaiting action at a glance — without WooCommerce sales reports miscounting payouts as revenue.', 'gyta-buyback' );
    ?></p>
						<a href="<?php 
    echo esc_url( wcpti_upgrade_url() );
    ?>" class="button button-primary">
							<?php 
    echo esc_html( wcpti_upgrade_cta_text() );
    ?>
						</a>
					</div>
				</div>
				<div class="wcpti-batch-upgrade-overlay">
					<div class="wcpti-batch-preview">
						<div style="display:flex;gap:16px;flex-wrap:wrap;">
							<?php 
    foreach ( array(
        __( 'Total paid out', 'gyta-buyback' ),
        __( 'Pending payouts', 'gyta-buyback' ),
        __( 'Devices awaiting action', 'gyta-buyback' ),
        __( 'Completed this month', 'gyta-buyback' )
    ) as $wcpti_card ) {
        ?>
								<div style="flex:1;min-width:150px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;">
									<div style="font-size:12px;color:#787c82;text-transform:uppercase;letter-spacing:.03em;"><?php 
        echo esc_html( $wcpti_card );
        ?></div>
									<div style="font-size:26px;font-weight:700;color:#c3c4c7;margin-top:6px;">&mdash;</div>
								</div>
							<?php 
    }
    ?>
						</div>
					</div>
				</div>
			</div>
		<?php 
    ?>
	<?php 
} else {
    ?>
		<?php 
    // $tab_settings was built above (shared with the save + render).
    // Address tab: prefill empty plugin address fields from the WooCommerce
    // store base address (as placeholders / pre-selected option), and warn
    // cleanly if the store address itself is not set.
    if ( 'general' === $current_tab ) {
        $wc_country_raw = (string) get_option( 'woocommerce_default_country' );
        $wc_country = $wc_country_raw;
        $wc_state = '';
        if ( false !== strpos( $wc_country_raw, ':' ) ) {
            list( $wc_country, $wc_state ) = array_pad( explode( ':', $wc_country_raw, 2 ), 2, '' );
        }
        $wc_store = array(
            'wcpti_settings_company_name' => (string) get_option( 'blogname' ),
            'wcpti_settings_address_1'    => (string) get_option( 'woocommerce_store_address' ),
            'wcpti_settings_address_2'    => (string) get_option( 'woocommerce_store_address_2' ),
            'wcpti_settings_city'         => (string) get_option( 'woocommerce_store_city' ),
            'wcpti_settings_postal_code'  => (string) get_option( 'woocommerce_store_postcode' ),
            'wcpti_settings_state'        => (string) $wc_state,
            'wcpti_settings_country'      => (string) $wc_country,
        );
        foreach ( $tab_settings as &$f ) {
            if ( !isset( $f['id'] ) || !isset( $wc_store[$f['id']] ) ) {
                continue;
            }
            $val = $wc_store[$f['id']];
            if ( '' === $val || '' !== (string) get_option( $f['id'], '' ) ) {
                continue;
            }
            if ( isset( $f['type'] ) && 'select' === $f['type'] ) {
                $f['default'] = $val;
                // pre-select (e.g. country).
            } else {
                $f['custom_attributes'] = ( isset( $f['custom_attributes'] ) ? $f['custom_attributes'] : array() );
                $f['custom_attributes']['placeholder'] = $val;
            }
        }
        unset($f);
    }
    ?>

		<?php 
    if ( 'general' === $current_tab ) {
        ?>
			<?php 
        if ( '' === (string) get_option( 'woocommerce_store_address' ) && '' === (string) get_option( 'wcpti_settings_address_1', '' ) ) {
            ?>
				<div class="notice notice-warning inline"><p><?php 
            esc_html_e( 'Your store address is not set yet. Add it below so shipping labels can be generated.', 'gyta-buyback' );
            ?></p></div>
			<?php 
        } else {
            ?>
				<div class="notice notice-info inline"><p><?php 
            esc_html_e( 'Grayed values are prefilled from your WooCommerce store address — fill in and Save changes to use them on shipping labels.', 'gyta-buyback' );
            ?></p></div>
			<?php 
        }
        ?>
		<?php 
    }
    ?>

		<form method="post" action="" enctype="multipart/form-data">
			<?php 
    wp_nonce_field( 'wcpti_settings_save', 'wcpti_settings_nonce' );
    woocommerce_admin_fields( $tab_settings );
    ?>
			<p class="submit">
				<button type="submit" name="wcpti_save_settings" class="button-primary woocommerce-save-button" value="1">
					<?php 
    esc_html_e( 'Save changes', 'gyta-buyback' );
    ?>
				</button>
			</p>
		</form>
	<?php 
}
?>

	<?php 
if ( 'checkout' === $current_tab && function_exists( 'wcpti_render_payout_methods_card' ) ) {
    wcpti_render_payout_methods_card();
}
?>

	<?php 
?>
		<div class='postbox' style="margin-top: 20px;">
			<div class="postbox-header"><h2 class="hndle"><?php 
esc_html_e( 'Upgrade', 'gyta-buyback' );
?></h2></div>
			<div class='inside'>
								<ul style="list-style: disc; margin-left: 20px;">
					<li><strong><?php 
esc_html_e( 'Store Modes', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'Dual (buy + trade-in) and Net settlement (trade in toward a purchase)', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'More payout methods', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'Store Credit (with bonus %), Venmo, Zelle, Interac, ACH, UK Bank Transfer, Crypto / Stablecoin', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Trade-in device details', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'capture condition, IMEI / serial and notes', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Re-quote &amp; counter-offer', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'adjust the offer after inspection, with photos and customer approval', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Automatic payouts', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'send real money via PayPal Payouts or Wise in one click, with an accounting CSV export', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Condition quiz', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'Apple-style instant quotes: customers answer a few questions, the price adjusts automatically', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Shipping kits &amp; QR drop-off', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'mail an empty prepaid box first, or let customers ship with a QR code — no printer needed', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Catalog CSV import', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'load your whole device price list in one upload', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'SMS &amp; follow-up emails', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'Twilio texts at every milestone, kit reminders, and abandoned-quote recovery', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Resale &amp; margin tracking', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'convert received devices to stock with cost tracking, margin reports, and VAT margin-scheme flags', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'My Trade-ins portal', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'a dedicated account tab with live status, labels, and one-click offer approval', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Customer status timeline', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'a live progress tracker on the order page', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Buyback Reports', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'total paid out, pending payouts and devices awaiting action', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Shipping labels &amp; tracking', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'view / download labels and real-time tracking in the admin order view', 'gyta-buyback' );
?></li>
					<li><strong><?php 
esc_html_e( 'Batch Labels &amp; Scan Forms', 'gyta-buyback' );
?></strong> &mdash; <?php 
esc_html_e( 'create shipping labels in bulk for high-volume days', 'gyta-buyback' );
?></li>
					<li><?php 
esc_html_e( 'Hide unneeded product variation fields', 'gyta-buyback' );
?></li>
					<li><?php 
esc_html_e( 'Premium support', 'gyta-buyback' );
?></li>
				</ul>
				<p>
					<a href="<?php 
echo esc_url( wcpti_upgrade_url() );
?>" class="button button-primary"><?php 
echo esc_html( wcpti_upgrade_cta_text() );
?></a>
					<a href="admin.php?page=wcpti-menu-pricing" class="button"><?php 
esc_html_e( 'See pricing', 'gyta-buyback' );
?></a>
				</p>
			</div>
		</div>
	<?php 
?>

	<?php 
if ( class_exists( 'WCPTI_Error_Reports' ) ) {
    WCPTI_Error_Reports::renderSettingsCard();
}
?>
</div>
