<?php

if ( !defined( 'ABSPATH' ) ) {
    die( "No cheating!" );
}
// Handle save action
if ( isset( $_POST['wcpti_save_settings'] ) && check_admin_referer( 'wcpti_settings_save', 'wcpti_settings_nonce' ) ) {
    woocommerce_update_options( WCPTI_Settings_Tab::get_settings() );
    echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Settings saved.', 'gyta-buyback' ) . '</strong></p></div>';
}
// Current tab
$current_tab = ( isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'general' );
// Tab definitions — each lists the setting section IDs it contains
$tabs = array(
    'general'  => __( 'General', 'gyta-buyback' ),
    'checkout' => __( 'Checkout', 'gyta-buyback' ),
    'shipping' => __( 'EasyPost', 'gyta-buyback' ),
    'email'    => __( 'Email', 'gyta-buyback' ),
    'batch'    => __( 'Batch Labels', 'gyta-buyback' ),
);
// Map setting section title IDs to tabs
$tab_sections = array(
    'general'  => array('wcpti_settings_tab_section_title_mailing_address'),
    'checkout' => array('wcpti_settings_tab_section_title_checkout_options', 'wcpti_settings_tab_section_title_variable_products'),
    'shipping' => array('wcpti_settings_tab_section_title_easypost_options', 'wcpti_settings_tab_section_title_easypost_advanced', 'wcpti_settings_tab_section_title_webhooks'),
    'email'    => array('wcpti_settings_tab_section_title_email_options'),
);
// EasyPost status
$ep_client = new WCPTI_EasyPost_Client();
$key_mode = $ep_client->get_key_mode();
$sdk_on = $ep_client->is_sdk_active();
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
if ( $key_mode === 'test' ) {
    ?>
		<div class="notice notice-warning"><p><strong>⚠️ <?php 
    esc_html_e( 'EasyPost Test Mode', 'gyta-buyback' );
    ?></strong> — <?php 
    esc_html_e( 'Test API key active. Labels use test endpoints.', 'gyta-buyback' );
    ?></p></div>
	<?php 
} elseif ( $key_mode === 'production' ) {
    ?>
		<div class="notice notice-info"><p><strong>✅ <?php 
    esc_html_e( 'EasyPost Production Mode', 'gyta-buyback' );
    ?></strong> — <?php 
    esc_html_e( 'Live shipments and charges.', 'gyta-buyback' );
    ?></p></div>
	<?php 
}
?>

	<nav class="nav-tab-wrapper woo-nav-tab-wrapper">
		<?php 
foreach ( $tabs as $tab_id => $tab_label ) {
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
    esc_html_e( 'to configure Gyta BuyBack settings.', 'gyta-buyback' );
    ?></p></div>
	<?php 
} elseif ( $current_tab === 'batch' ) {
    ?>
		<?php 
    ?>
			<?php 
    // Free plan: grayed-out preview + upgrade CTA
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
    echo esc_url( admin_url( 'admin.php?page=wcpti-menu-pricing' ) );
    ?>" class="button button-primary">
							<?php 
    esc_html_e( 'Upgrade to Pro →', 'gyta-buyback' );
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
} else {
    ?>
		<?php 
    // Filter settings to only show fields belonging to the current tab's sections
    $all_settings = WCPTI_Settings_Tab::get_settings();
    $tab_field_ids = ( isset( $tab_sections[$current_tab] ) ? $tab_sections[$current_tab] : array() );
    // Walk through settings and extract only fields within our tab's sections
    $tab_settings = array();
    $in_tab = false;
    foreach ( $all_settings as $field ) {
        // Check if this is a section title that belongs to this tab
        if ( $field['type'] === 'title' && isset( $field['id'] ) && in_array( $field['id'], $tab_field_ids, true ) ) {
            $in_tab = true;
        }
        // Check if this is a sectionend that closes a section we're in
        if ( $field['type'] === 'sectionend' && $in_tab ) {
            $tab_settings[] = $field;
            $in_tab = false;
            continue;
        }
        if ( $in_tab ) {
            $tab_settings[] = $field;
        }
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
if ( wcpti_fs()->is_free_plan() ) {
    ?>
		<div class='postbox' style="margin-top: 20px;">
			<div class="postbox-header"><h2 class="hndle"><?php 
    esc_html_e( 'Upgrade', 'gyta-buyback' );
    ?></h2></div>
			<div class='inside'>
				<p><?php 
    esc_html_e( "Features you're missing out on:", 'gyta-buyback' );
    ?></p>
				<ul style="list-style: disc; margin-left: 20px;">
					<li><?php 
    esc_html_e( 'Premium Support', 'gyta-buyback' );
    ?></li>
					<li><?php 
    esc_html_e( 'Venmo Payment Method', 'gyta-buyback' );
    ?></li>
					<li><?php 
    esc_html_e( 'Zelle Payment Method', 'gyta-buyback' );
    ?></li>
					<li><?php 
    esc_html_e( 'Interac eTransfer Payment Method', 'gyta-buyback' );
    ?></li>
					<li><?php 
    esc_html_e( 'Tracking Number in admin order-view', 'gyta-buyback' );
    ?></li>
					<li><?php 
    esc_html_e( 'Link to Shipping Label in admin order-view', 'gyta-buyback' );
    ?></li>
					<li><?php 
    esc_html_e( 'Batch Labels &amp; Scan Forms', 'gyta-buyback' );
    ?></li>
					<li><?php 
    esc_html_e( 'Hide unneeded product variation fields', 'gyta-buyback' );
    ?></li>
				</ul>
				<p><a href="admin.php?page=wcpti-menu-pricing" class="button"><?php 
    esc_html_e( 'Upgrade now', 'gyta-buyback' );
    ?></a></p>
			</div>
		</div>
	<?php 
}
?>
</div>
