<?php

/**
 * Batch Shipping
 *
 * Provides batch label creation and scan form generation for high-volume merchants.
 *
 * @package GytaBuyBack
 * @since   2.0.0
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
class WCPTI_Batch_Shipping {
    /**
     * Register hooks.
     */
    public static function init() {
        add_filter( 'bulk_actions-edit-shop_order', array(__CLASS__, 'add_bulk_action') );
        add_filter( 'bulk_actions-woocommerce_page_wc-orders', array(__CLASS__, 'add_bulk_action') );
        add_filter(
            'handle_bulk_actions-edit-shop_order',
            array(__CLASS__, 'handle_bulk_action'),
            10,
            3
        );
        add_filter(
            'handle_bulk_actions-woocommerce_page_wc-orders',
            array(__CLASS__, 'handle_bulk_action'),
            10,
            3
        );
    }

    /**
     * Add batch labels admin page under Gyta menu.
     */
    public static function register_admin_page() {
        add_submenu_page(
            'wcpti-menu',
            'Batch Labels',
            'Batch Labels',
            'manage_options',
            'wcpti-batch-labels',
            array(__CLASS__, 'render_page')
        );
    }

    /**
     * Add bulk action to WooCommerce orders list.
     *
     * @param array $actions Existing bulk actions.
     * @return array
     */
    public static function add_bulk_action( $actions ) {
        return $actions;
    }

    /**
     * Handle the bulk action.
     *
     * @param string $redirect_url Redirect URL.
     * @param string $action       Action name.
     * @param array  $order_ids    Selected order IDs.
     * @return string
     */
    public static function handle_bulk_action( $redirect_url, $action, $order_ids ) {
        if ( $action !== 'wcpti_create_labels' ) {
            return $redirect_url;
        }
        $results = self::create_batch_labels( $order_ids );
        $redirect_url = add_query_arg( array(
            'wcpti_batch_success' => $results['success'],
            'wcpti_batch_failed'  => $results['failed'],
            'wcpti_batch_skipped' => $results['skipped'],
        ), $redirect_url );
        return $redirect_url;
    }

    /**
     * Create labels for multiple orders.
     *
     * @param array $order_ids Array of WC order IDs.
     * @return array Counts of success, failed, skipped.
     */
    public static function create_batch_labels( $order_ids ) {
        $success = 0;
        $failed = 0;
        $skipped = 0;
        foreach ( $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( !$order ) {
                $failed++;
                continue;
            }
            // Skip if already has a label
            $existing = $order->get_meta( '_wcpti_easypost_shipment_id' );
            if ( !empty( $existing ) ) {
                $skipped++;
                continue;
            }
            // Skip local pickup
            if ( function_exists( 'isLocalPickup' ) && isLocalPickup( $order ) ) {
                $skipped++;
                continue;
            }
            try {
                $result = WCPTI_EasyPost::createLabel( array(
                    'orderObj' => $order,
                    'order_id' => $order_id,
                ) );
                if ( $result === true ) {
                    $success++;
                    WCPTI_Logger::info( "Batch label created for order #{$order_id}" );
                } else {
                    $failed++;
                    WCPTI_Logger::error( "Batch label failed for order #{$order_id}" );
                }
            } catch ( \Exception $e ) {
                $failed++;
                WCPTI_Logger::error( "Batch label exception for order #{$order_id}: " . $e->getMessage() );
            }
        }
        WCPTI_Logger::info( "Batch label creation complete: {$success} success, {$failed} failed, {$skipped} skipped" );
        return array(
            'success' => $success,
            'failed'  => $failed,
            'skipped' => $skipped,
        );
    }

    /**
     * Generate a scan form for a set of shipments.
     *
     * @param array $shipment_ids Array of EasyPost shipment IDs.
     * @return array Result with scan_form_url or error.
     */
    public static function create_scan_form( $shipment_ids ) {
        if ( empty( $shipment_ids ) ) {
            return array(
                'success' => false,
                'error'   => 'No shipment IDs provided',
            );
        }
        $client = new WCPTI_EasyPost_Client();
        if ( !$client->is_sdk_active() ) {
            return array(
                'success' => false,
                'error'   => 'EasyPost SDK not available',
            );
        }
        try {
            $scan_form = $client->get_client()->scanForm->create( array(
                'shipments' => array_map( function ( $id ) {
                    return array(
                        'id' => $id,
                    );
                }, $shipment_ids ),
            ) );
            WCPTI_Logger::info( 'Scan form created: ' . $scan_form->id );
            return array(
                'success'       => true,
                'scan_form_id'  => $scan_form->id,
                'scan_form_url' => $scan_form->form_url,
            );
        } catch ( \Exception $e ) {
            WCPTI_Logger::error( 'Scan form creation failed: ' . $e->getMessage() );
            return array(
                'success' => false,
                'error'   => $e->getMessage(),
            );
        }
    }

    /**
     * Render the batch labels admin page.
     */
    public static function render_page() {
        // Handle scan form creation
        $scan_form_result = null;
        if ( isset( $_POST['wcpti_create_scan_form'] ) && check_admin_referer( 'wcpti_scan_form', 'wcpti_scan_form_nonce' ) ) {
            $order_ids = ( isset( $_POST['wcpti_scan_form_orders'] ) ? array_map( 'intval', (array) $_POST['wcpti_scan_form_orders'] ) : array() );
            $shipment_ids = array();
            foreach ( $order_ids as $oid ) {
                $order = wc_get_order( $oid );
                if ( $order ) {
                    $sid = $order->get_meta( '_wcpti_easypost_shipment_id' );
                    if ( $sid ) {
                        $shipment_ids[] = $sid;
                    }
                }
            }
            if ( !empty( $shipment_ids ) ) {
                $scan_form_result = self::create_scan_form( $shipment_ids );
            }
        }
        // Get recent orders with labels
        $orders_with_labels = wc_get_orders( array(
            'meta_key'     => '_wcpti_easypost_shipment_id',
            'meta_compare' => 'EXISTS',
            'limit'        => 50,
            'orderby'      => 'date',
            'order'        => 'DESC',
        ) );
        // Get orders without labels (candidates for batch)
        $orders_without_labels = wc_get_orders( array(
            'status'  => array('wc-processing', 'wc-on-hold'),
            'limit'   => 50,
            'orderby' => 'date',
            'order'   => 'DESC',
        ) );
        $candidates = array();
        foreach ( $orders_without_labels as $order ) {
            $sid = $order->get_meta( '_wcpti_easypost_shipment_id' );
            if ( empty( $sid ) && (!function_exists( 'isLocalPickup' ) || !isLocalPickup( $order )) ) {
                $candidates[] = $order;
            }
        }
        ?>
        <div class="wrap">
            <h1>Batch Labels</h1>

            <?php 
        if ( $scan_form_result ) {
            ?>
                <?php 
            if ( $scan_form_result['success'] ) {
                ?>
                    <div class="notice notice-success"><p>
                        Scan form created! <a href="<?php 
                echo esc_url( $scan_form_result['scan_form_url'] );
                ?>" target="_blank">Download Scan Form (PDF)</a>
                    </p></div>
                <?php 
            } else {
                ?>
                    <div class="notice notice-error"><p>
                        Scan form error: <?php 
                echo esc_html( $scan_form_result['error'] );
                ?>
                    </p></div>
                <?php 
            }
            ?>
            <?php 
        }
        ?>

            <?php 
        if ( isset( $_GET['wcpti_batch_success'] ) ) {
            ?>
                <div class="notice notice-success is-dismissible"><p>
                    Batch complete: <?php 
            echo intval( $_GET['wcpti_batch_success'] );
            ?> labels created,
                    <?php 
            echo intval( $_GET['wcpti_batch_failed'] ?? 0 );
            ?> failed,
                    <?php 
            echo intval( $_GET['wcpti_batch_skipped'] ?? 0 );
            ?> skipped.
                </p></div>
            <?php 
        }
        ?>

            <h2>Orders Needing Labels (<?php 
        echo count( $candidates );
        ?>)</h2>
            <?php 
        if ( empty( $candidates ) ) {
            ?>
                <p>No pending orders need shipping labels.</p>
            <?php 
        } else {
            ?>
                <form method="post" action="<?php 
            echo esc_url( admin_url( 'admin-post.php' ) );
            ?>">
                    <?php 
            wp_nonce_field( 'wcpti_batch_create', 'wcpti_batch_nonce' );
            ?>
                    <input type="hidden" name="action" value="wcpti_batch_create_labels">
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th><input type="checkbox" id="wcpti-select-all"></th>
                                <th>Order</th>
                                <th>Date</th>
                                <th>Customer</th>
                                <th>Status</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php 
            foreach ( $candidates as $order ) {
                ?>
                            <tr>
                                <td><input type="checkbox" name="order_ids[]" value="<?php 
                echo esc_attr( $order->get_id() );
                ?>"></td>
                                <td><a href="<?php 
                echo esc_url( $order->get_edit_order_url() );
                ?>">#<?php 
                echo esc_html( $order->get_order_number() );
                ?></a></td>
                                <td><?php 
                echo esc_html( $order->get_date_created()->date_i18n( 'M j, Y' ) );
                ?></td>
                                <td><?php 
                echo esc_html( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
                ?></td>
                                <td><?php 
                echo esc_html( wc_get_order_status_name( $order->get_status() ) );
                ?></td>
                                <td><?php 
                echo wp_kses_post( $order->get_formatted_order_total() );
                ?></td>
                            </tr>
                        <?php 
            }
            ?>
                        </tbody>
                    </table>
                    <p class="submit">
                        <button type="submit" class="button-primary">Create Labels for Selected Orders</button>
                    </p>
                </form>
                <script>
                jQuery('#wcpti-select-all').on('change', function() {
                    jQuery('input[name="order_ids[]"]').prop('checked', this.checked);
                });
                </script>
            <?php 
        }
        ?>

            <hr>
            <h2>Recent Orders with Labels</h2>
            <?php 
        if ( empty( $orders_with_labels ) ) {
            ?>
                <p>No orders with shipping labels yet.</p>
            <?php 
        } else {
            ?>
                <form method="post" action="">
                    <?php 
            wp_nonce_field( 'wcpti_scan_form', 'wcpti_scan_form_nonce' );
            ?>
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th><input type="checkbox" id="wcpti-scan-select-all"></th>
                                <th>Order</th>
                                <th>Date</th>
                                <th>Tracking</th>
                                <th>Carrier</th>
                                <th>Label</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php 
            foreach ( $orders_with_labels as $order ) {
                ?>
                            <?php 
                $tracking = $order->get_meta( '_wcpti_easypost_tracking_code' );
                $label = $order->get_meta( '_wcpti_easypost_postage_label_png_url' );
                $rate = $order->get_meta( 'wcpti_easypost_selected_rate' );
                $carrier = ( is_array( $rate ) && isset( $rate['carrier'] ) ? $rate['carrier'] : 'N/A' );
                ?>
                            <tr>
                                <td><input type="checkbox" name="wcpti_scan_form_orders[]" value="<?php 
                echo esc_attr( $order->get_id() );
                ?>"></td>
                                <td><a href="<?php 
                echo esc_url( $order->get_edit_order_url() );
                ?>">#<?php 
                echo esc_html( $order->get_order_number() );
                ?></a></td>
                                <td><?php 
                echo esc_html( $order->get_date_created()->date_i18n( 'M j, Y' ) );
                ?></td>
                                <td><?php 
                echo esc_html( ( $tracking ?: '—' ) );
                ?></td>
                                <td><?php 
                echo esc_html( $carrier );
                ?></td>
                                <td><?php 
                if ( $label ) {
                    ?><a href="<?php 
                    echo esc_url( $label );
                    ?>" target="_blank">View</a><?php 
                } else {
                    ?>—<?php 
                }
                ?></td>
                            </tr>
                        <?php 
            }
            ?>
                        </tbody>
                    </table>
                    <p class="submit">
                        <button type="submit" name="wcpti_create_scan_form" value="1" class="button-secondary">Generate Scan Form for Selected</button>
                    </p>
                </form>
                <script>
                jQuery('#wcpti-scan-select-all').on('change', function() {
                    jQuery('input[name="wcpti_scan_form_orders[]"]').prop('checked', this.checked);
                });
                </script>
            <?php 
        }
        ?>
        </div>
        <?php 
    }

}
