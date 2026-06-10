<?php
/**
 * Gyta BuyBack — Standalone Settings Page
 *
 * Renders the same WooCommerce admin fields used by the WC Settings Tab,
 * but under the dedicated Gyta BuyBack admin menu instead.
 *
 * @package GytaBuyBack
 * @since   2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Handle save action
if ( isset( $_POST['wcpti_save_settings'] ) && check_admin_referer( 'wcpti_settings_save', 'wcpti_settings_nonce' ) ) {
    woocommerce_update_options( WCPTI_Settings_Tab::get_settings() );
    echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Settings saved.', 'gyta-buyback' ) . '</strong></p></div>';
}

// Detect EasyPost key mode
$client   = new WCPTI_EasyPost_Client();
$key_mode = $client->get_key_mode();
$sdk_on   = $client->is_sdk_active();
?>

<div class="wrap woocommerce">
    <h1><?php esc_html_e( 'Gyta BuyBack Settings', 'gyta-buyback' ); ?></h1>

    <?php if ( $key_mode === 'test' ) : ?>
        <div class="notice notice-warning"><p>
            <strong>⚠️ <?php esc_html_e( 'EasyPost Test Mode', 'gyta-buyback' ); ?></strong> — <?php esc_html_e( 'You are using a test API key. Labels and tracking will use test endpoints.', 'gyta-buyback' ); ?>
        </p></div>
    <?php elseif ( $key_mode === 'production' ) : ?>
        <div class="notice notice-info"><p>
            <strong>✅ <?php esc_html_e( 'EasyPost Production Mode', 'gyta-buyback' ); ?></strong> — <?php esc_html_e( 'API calls will create real shipments and charges.', 'gyta-buyback' ); ?>
        </p></div>
    <?php endif; ?>

    <?php if ( $sdk_on ) : ?>
        <div class="notice notice-info"><p>
            <strong>🚀 <?php esc_html_e( 'EasyPost SDK Active', 'gyta-buyback' ); ?></strong> — <?php printf( /* translators: %s: EasyPost SDK version */ esc_html__( 'Using the official EasyPost PHP SDK v%s for enhanced reliability.', 'gyta-buyback' ), esc_html( \EasyPost\EasyPostClient::VERSION ?? '7.x' ) ); ?>
        </p></div>
    <?php endif; ?>

    <form method="post" action="" enctype="multipart/form-data">
        <?php
        wp_nonce_field( 'wcpti_settings_save', 'wcpti_settings_nonce' );
        woocommerce_admin_fields( WCPTI_Settings_Tab::get_settings() );
        ?>
        <p class="submit">
            <button type="submit" name="wcpti_save_settings" class="button-primary woocommerce-save-button" value="1">
                <?php esc_html_e( 'Save changes', 'gyta-buyback' ); ?>
            </button>
        </p>
    </form>
</div>
