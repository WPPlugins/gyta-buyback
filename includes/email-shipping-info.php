<?php
/**
 * Email Shipping Info
 *
 * Hooks into WooCommerce emails to display shipping label, tracking,
 * and shipment details after the order table.
 *
 * @package GytaBuyBack
 * @since   2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Add shipping label and tracking info to customer-facing emails.
 * Hooked via woocommerce_email_after_order_table.
 *
 * @param WC_Order $order         Order object.
 * @param bool     $sent_to_admin Whether the email is for admin.
 * @param bool     $plain_text    Whether it's a plain text email.
 * @param object   $email         Email object.
 */
function wcpti_email_shipping_info( $order, $sent_to_admin, $plain_text, $email ) {
    // Only show in customer-facing emails, not admin
    if ( $sent_to_admin ) {
        return;
    }

    // Only for trade-in orders. (Normal purchases in a dual store never have an
    // inbound label, so the label/tracking checks below would already bail —
    // this is an explicit, cheap guard.)
    if ( function_exists( 'wcpti_order_is_tradein' ) && ! wcpti_order_is_tradein( $order ) ) {
        return;
    }

    // Skip if local pickup
    if ( function_exists( 'isLocalPickup' ) && isLocalPickup( $order ) ) {
        return;
    }

    $label_url     = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
    $tracking_code = $order->get_meta( '_wcpti_easypost_tracking_code' );
    $tracking_data = $order->get_meta( '_wcpti_easypost_tracking' );
    $public_url    = is_array( $tracking_data ) && isset( $tracking_data['public_url'] ) ? $tracking_data['public_url'] : '';

    // Nothing to show
    if ( empty( $label_url ) && empty( $tracking_code ) ) {
        return;
    }

    if ( $plain_text ) {
        // Plain text version
        echo "\n";
        echo "==========\n";
        echo esc_html__( 'Shipping Information', 'gyta-buyback' ) . "\n";
        echo "==========\n";
        if ( $label_url ) {
            echo esc_html__( 'Shipping Label:', 'gyta-buyback' ) . ' ' . esc_url( $label_url ) . "\n";
        }
        if ( $tracking_code ) {
            echo esc_html__( 'Tracking Number:', 'gyta-buyback' ) . ' ' . esc_html( $tracking_code ) . "\n";
            if ( $public_url ) {
                echo esc_html__( 'Track Package:', 'gyta-buyback' ) . ' ' . esc_url( $public_url ) . "\n";
            }
        }
        echo "\n";
        return;
    }

    // HTML version
    ?>
    <div style="margin-bottom: 30px; padding: 15px; background: #f8f9fa; border-left: 4px solid #0073aa; border-radius: 4px;">
        <h3 style="margin: 0 0 10px 0; font-size: 16px; color: #333;">
            <?php esc_html_e( 'Shipping Information', 'gyta-buyback' ); ?>
        </h3>
        <?php if ( $label_url ) : ?>
            <p style="margin: 5px 0;">
                <strong><?php esc_html_e( 'Shipping Label:', 'gyta-buyback' ); ?></strong>
                <a href="<?php echo esc_url( $label_url ); ?>" style="color: #0073aa; text-decoration: none;" target="_blank">
                    <?php esc_html_e( 'Download / Print Label', 'gyta-buyback' ); ?>
                </a>
            </p>
        <?php endif; ?>
        <?php if ( $tracking_code ) : ?>
            <p style="margin: 5px 0;">
                <strong><?php esc_html_e( 'Tracking Number:', 'gyta-buyback' ); ?></strong>
                <?php if ( $public_url ) : ?>
                    <a href="<?php echo esc_url( $public_url ); ?>" style="color: #0073aa; text-decoration: none;" target="_blank">
                        <?php echo esc_html( $tracking_code ); ?>
                    </a>
                <?php else : ?>
                    <?php echo esc_html( $tracking_code ); ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </div>
    <?php
}

add_action( 'woocommerce_email_after_order_table', 'wcpti_email_shipping_info', 20, 4 );
