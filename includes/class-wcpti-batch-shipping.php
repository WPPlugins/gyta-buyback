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
    /** Action Scheduler hook for a single queued label purchase. */
    const HOOK_LABEL = 'wcpti_batch_create_label';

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
        // Report the result back on the Orders screen the bulk action returns to.
        add_action( 'admin_notices', array(__CLASS__, 'render_bulk_action_notice') );
        add_action( self::HOOK_LABEL, array(__CLASS__, 'create_label_for_order') );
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
        $results = self::queue_batch_labels( $order_ids );
        $redirect_url = add_query_arg( array(
            'wcpti_batch_queued'  => $results['queued'],
            'wcpti_batch_skipped' => $results['skipped'],
        ), $redirect_url );
        return $redirect_url;
    }

    /**
     * Render the batch result on the WooCommerce Orders screen.
     *
     * handle_bulk_action() puts the counts in the redirect URL, but only the
     * plugin's own Batch Labels page rendered them — so a merchant who used the
     * Orders-screen bulk action saw the page reload completely unchanged: no
     * count, no "queued", no error. Since 1.6.x buys labels in the background
     * there is nothing else on screen to confirm anything happened.
     */
    public static function render_bulk_action_notice() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only counters from our own redirect.
        if ( !isset( $_GET['wcpti_batch_queued'] ) ) {
            return;
        }
        // Only on the Orders list. The plugin's own Batch Labels page already
        // renders these same counters inline, and would otherwise show them twice.
        $screen = ( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
        if ( !$screen || !in_array( $screen->id, array('edit-shop_order', 'woocommerce_page_wc-orders'), true ) ) {
            return;
        }
        $queued = (int) $_GET['wcpti_batch_queued'];
        $skipped = ( isset( $_GET['wcpti_batch_skipped'] ) ? (int) $_GET['wcpti_batch_skipped'] : 0 );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', ( $queued > 0 ? 'success' : 'warning' ), esc_html( sprintf( 
            /* translators: 1: number of orders queued, 2: number skipped */
            __( 'Gyta BuyBack: %1$d shipping label(s) queued in the background, %2$d skipped (already labelled, local pickup, or a shipping kit awaiting dispatch). Labels appear on the orders as each purchase completes.', 'gyta-buyback' ),
            $queued,
            $skipped
         ) ) );
    }

    /**
     * Queue one background label purchase per order.
     *
     * Buying labels inline meant one EasyPost round trip (create + rate + buy,
     * several seconds each) per selected order inside a single admin request —
     * 30 orders reliably hit max_execution_time and the merchant got a blank
     * screen with an unknown number of labels actually bought. Each order now
     * gets its own Action Scheduler job.
     *
     * @param array $order_ids Selected order IDs.
     * @return array{queued: int, skipped: int}
     */
    public static function queue_batch_labels( $order_ids ) {
        $queued = 0;
        $skipped = 0;
        foreach ( (array) $order_ids as $order_id ) {
            $order_id = (int) $order_id;
            if ( 'skipped' === self::precheck( $order_id ) ) {
                $skipped++;
                continue;
            }
            if ( !function_exists( 'as_enqueue_async_action' ) ) {
                // No Action Scheduler (WooCommerce always ships it, but a
                // stripped install might not) — fall back to inline.
                ( 'success' === self::create_label_for_order( $order_id ) ? $queued++ : $skipped++ );
                continue;
            }
            if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_LABEL, array($order_id), 'gyta-buyback' ) ) {
                $skipped++;
                // already queued — never buy a second label.
                continue;
            }
            as_enqueue_async_action( self::HOOK_LABEL, array($order_id), 'gyta-buyback' );
            $queued++;
        }
        WCPTI_Logger::info( "Batch labels queued: {$queued} queued, {$skipped} skipped" );
        return array(
            'queued'  => $queued,
            'skipped' => $skipped,
        );
    }

    /**
     * Cheap "would this order be skipped?" check, shared by the queue and the
     * worker so a skip costs no API call.
     *
     * @param int $order_id Order ID.
     * @return string '' if it should proceed, 'skipped' otherwise.
     */
    private static function precheck( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( !$order ) {
            return 'skipped';
        }
        if ( !empty( $order->get_meta( '_wcpti_easypost_shipment_id' ) ) ) {
            return 'skipped';
            // already has a label.
        }
        // A shipping-kit order deliberately has NO inbound label until the
        // merchant marks the kit sent — that is what buys it, so the label can
        // travel in the box. Batch-buying it here would both jump the gun and
        // permanently block "Mark kit sent" (kits.php bails once the shipment
        // id exists), stranding the kit flow.
        if ( function_exists( 'wcpti_order_is_kit' ) && wcpti_order_is_kit( $order ) ) {
            return 'skipped';
        }
        if ( function_exists( 'isLocalPickup' ) && isLocalPickup( $order ) ) {
            return 'skipped';
        }
        return '';
    }

    /**
     * Buy the label for ONE order. Also the Action Scheduler worker.
     *
     * @param int $order_id Order ID.
     * @return string 'success' | 'failed' | 'skipped'.
     */
    public static function create_label_for_order( $order_id ) {
        $order_id = (int) $order_id;
        if ( 'skipped' === self::precheck( $order_id ) ) {
            return 'skipped';
        }
        $order = wc_get_order( $order_id );
        try {
            $result = WCPTI_EasyPost::createLabel( array(
                'orderObj' => $order,
                'order_id' => $order_id,
            ) );
            if ( true === $result ) {
                WCPTI_Logger::info( "Batch label created for order #{$order_id}" );
                return 'success';
            }
            WCPTI_Logger::error( "Batch label failed for order #{$order_id}" );
        } catch ( \Exception $e ) {
            WCPTI_Logger::error( "Batch label exception for order #{$order_id}: " . $e->getMessage() );
        }
        $order->add_order_note( __( 'Batch shipping: the label could not be created. Try again from the Batch labels screen.', 'gyta-buyback' ) );
        return 'failed';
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
        foreach ( (array) $order_ids as $order_id ) {
            switch ( self::create_label_for_order( $order_id ) ) {
                case 'success':
                    $success++;
                    break;
                case 'skipped':
                    $skipped++;
                    break;
                default:
                    $failed++;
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
    public static function create_scan_form( $shipment_ids, $carriers = array() ) {
        if ( empty( $shipment_ids ) ) {
            return array(
                'success' => false,
                'error'   => __( 'No shipment IDs provided', 'gyta-buyback' ),
            );
        }
        $client = new WCPTI_EasyPost_Client();
        if ( !$client->is_sdk_active() ) {
            return array(
                'success' => false,
                'error'   => __( 'EasyPost SDK not available', 'gyta-buyback' ),
            );
        }
        // EasyPost refuses a scan form whose shipments span carriers ("Unable to
        // create a ScanForm from a batch that was not bought from the same
        // carrier"). Since the cheapest rate is picked per order, a normal
        // selection is routinely mixed — so group and produce ONE form per
        // carrier instead of surfacing a raw API error.
        $groups = array();
        foreach ( $shipment_ids as $sid ) {
            $key = ( isset( $carriers[$sid] ) && '' !== $carriers[$sid] ? (string) $carriers[$sid] : '_unknown' );
            $groups[$key][] = $sid;
        }
        $forms = array();
        $errors = array();
        foreach ( $groups as $carrier => $ids ) {
            try {
                $scan_form = $client->get_client()->scanForm->create( array(
                    'shipments' => array_map( function ( $id ) {
                        return array(
                            'id' => $id,
                        );
                    }, $ids ),
                ) );
                WCPTI_Logger::info( 'Scan form created: ' . $scan_form->id . ' (' . $carrier . ', ' . count( $ids ) . ' shipments)' );
                $forms[] = array(
                    'carrier'       => ( '_unknown' === $carrier ? '' : $carrier ),
                    'count'         => count( $ids ),
                    'scan_form_id'  => $scan_form->id,
                    'scan_form_url' => $scan_form->form_url,
                );
            } catch ( \Exception $e ) {
                WCPTI_Logger::error( 'Scan form creation failed (' . $carrier . '): ' . $e->getMessage() );
                $errors[] = (( '_unknown' === $carrier ? '' : $carrier . ': ' )) . $e->getMessage();
            }
        }
        // `forms` and `errors` are ALWAYS present so callers never index a
        // missing key, whichever branch they take.
        if ( empty( $forms ) ) {
            return array(
                'success' => false,
                'forms'   => array(),
                'errors'  => $errors,
                'error'   => implode( ' | ', $errors ),
            );
        }
        return array(
            'success'       => true,
            'forms'         => $forms,
            'errors'        => $errors,
            'scan_form_id'  => $forms[0]['scan_form_id'],
            'scan_form_url' => $forms[0]['scan_form_url'],
        );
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
            $carriers = array();
            foreach ( $order_ids as $oid ) {
                $order = wc_get_order( $oid );
                if ( $order ) {
                    $sid = $order->get_meta( '_wcpti_easypost_shipment_id' );
                    if ( $sid ) {
                        $shipment_ids[] = $sid;
                        // Carrier the label was actually bought from — used to
                        // group scan forms (EasyPost requires one carrier each).
                        $rate = $order->get_meta( 'wcpti_easypost_selected_rate' );
                        $carriers[$sid] = ( is_array( $rate ) && !empty( $rate['carrier'] ) ? $rate['carrier'] : '' );
                    }
                }
            }
            if ( !empty( $shipment_ids ) ) {
                $scan_form_result = self::create_scan_form( $shipment_ids, $carriers );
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
            // Kit orders are excluded for the same reason as in precheck(): their
            // inbound label belongs to "Mark kit sent", not to batch.
            $is_pending_kit = function_exists( 'wcpti_order_is_kit' ) && wcpti_order_is_kit( $order );
            if ( empty( $sid ) && !$is_pending_kit && (!function_exists( 'isLocalPickup' ) || !isLocalPickup( $order )) ) {
                $candidates[] = $order;
            }
        }
        ?>
        <div class="wrap">
            <h1><?php 
        esc_html_e( 'Batch Labels', 'gyta-buyback' );
        ?></h1>

            <?php 
        if ( $scan_form_result ) {
            ?>
                <?php 
            if ( $scan_form_result['success'] ) {
                ?>
                    <div class="notice notice-success">
                        <?php 
                $wcpti_forms = ( isset( $scan_form_result['forms'] ) ? $scan_form_result['forms'] : array() );
                if ( count( $wcpti_forms ) > 1 ) {
                    echo '<p>' . esc_html__( 'Your selection spans multiple carriers, so one scan form was created per carrier:', 'gyta-buyback' ) . '</p>';
                }
                foreach ( $wcpti_forms as $wcpti_form ) {
                    ?>
                            <p>
                                <?php 
                    printf(
                        /* translators: 1: carrier name + shipment count, 2: opening link tag, 3: closing link tag */
                        esc_html__( 'Scan form created%1$s — %2$sDownload Scan Form (PDF)%3$s', 'gyta-buyback' ),
                        esc_html( ( $wcpti_form['carrier'] ? ' (' . $wcpti_form['carrier'] . ', ' . $wcpti_form['count'] . ')' : '' ) ),
                        '<a href="' . esc_url( $wcpti_form['scan_form_url'] ) . '" target="_blank">',
                        '</a>'
                    );
                    ?>
                            </p>
                        <?php 
                }
                ?>
                        <?php 
                if ( !empty( $scan_form_result['errors'] ) ) {
                    ?>
                            <p><?php 
                    esc_html_e( 'Some carriers could not be processed:', 'gyta-buyback' );
                    ?> <?php 
                    echo esc_html( implode( ' | ', $scan_form_result['errors'] ) );
                    ?></p>
                        <?php 
                }
                ?>
                    </div>
                <?php 
            } else {
                ?>
                    <div class="notice notice-error"><p>
                        <?php 
                esc_html_e( 'Scan form error:', 'gyta-buyback' );
                ?> <?php 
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
        if ( isset( $_GET['wcpti_batch_queued'] ) ) {
            ?>
                <?php 
            $wcpti_queued = intval( $_GET['wcpti_batch_queued'] );
            $wcpti_skipped = intval( $_GET['wcpti_batch_skipped'] ?? 0 );
            // Roughly 4-8s per label, and Action Scheduler processes a queue
            // for at most 30s per pass on a 1-minute cron. Telling a merchant
            // "refresh in a minute" for a 30-order batch sets them up to
            // think it failed. Give them a real number.
            $wcpti_eta = max( 1, (int) ceil( $wcpti_queued * 6 / 60 ) );
            ?>
                <div class="notice notice-success is-dismissible"><p>
                    <?php 
            printf( 
                /* translators: 1: queued count, 2: skipped count */
                esc_html__( '%1$d label(s) queued, %2$d skipped.', 'gyta-buyback' ),
                $wcpti_queued,
                $wcpti_skipped
             );
            ?>
                    <?php 
            if ( $wcpti_queued > 0 ) {
                ?>
                        <?php 
                printf( 
                    /* translators: %d: estimated minutes */
                    esc_html( _n(
                        'They are bought in the background — this usually takes about %d minute. Reload this page to see them arrive; any failure is written to the order as a note.',
                        'They are bought in the background — this usually takes about %d minutes. Reload this page to see them arrive; any failure is written to the order as a note.',
                        $wcpti_eta,
                        'gyta-buyback'
                    ) ),
                    $wcpti_eta
                 );
                ?>
                    <?php 
            }
            ?>
                </p></div>
            <?php 
        }
        ?>
            <?php 
        // Live progress: how many of OUR label jobs are still pending?
        $wcpti_pending = ( function_exists( 'as_get_scheduled_actions' ) ? count( as_get_scheduled_actions( array(
            'hook'     => self::HOOK_LABEL,
            'status'   => ActionScheduler_Store::STATUS_PENDING,
            'group'    => 'gyta-buyback',
            'per_page' => 200,
        ), 'ids' ) ) : 0 );
        if ( $wcpti_pending > 0 ) {
            ?>
                <div class="notice notice-info"><p>
                    <span class="spinner is-active" style="float:none;margin:0 6px 0 0;"></span>
                    <?php 
            printf( 
                /* translators: %d: number of labels still queued */
                esc_html( _n(
                    '%d label is still being bought in the background.',
                    '%d labels are still being bought in the background.',
                    $wcpti_pending,
                    'gyta-buyback'
                ) ),
                (int) $wcpti_pending
             );
            ?>
                    <a href="<?php 
            echo esc_url( admin_url( 'admin.php?page=wcpti-menu&tab=batch' ) );
            ?>"><?php 
            esc_html_e( 'Reload', 'gyta-buyback' );
            ?></a>
                </p></div>
            <?php 
        }
        ?>

            <h2><?php 
        printf( 
            /* translators: %d: number of orders */
            esc_html__( 'Orders Needing Labels (%d)', 'gyta-buyback' ),
            count( $candidates )
         );
        ?></h2>
            <?php 
        if ( empty( $candidates ) ) {
            ?>
                <p><?php 
            esc_html_e( 'No pending orders need shipping labels.', 'gyta-buyback' );
            ?></p>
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
                                <th><?php 
            esc_html_e( 'Order', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Date', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Customer', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Status', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Total', 'gyta-buyback' );
            ?></th>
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
                        <button type="submit" class="button-primary"><?php 
            esc_html_e( 'Create Labels for Selected Orders', 'gyta-buyback' );
            ?></button>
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
            <h2><?php 
        esc_html_e( 'Recent Orders with Labels', 'gyta-buyback' );
        ?></h2>
            <?php 
        if ( empty( $orders_with_labels ) ) {
            ?>
                <p><?php 
            esc_html_e( 'No orders with shipping labels yet.', 'gyta-buyback' );
            ?></p>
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
                                <th><?php 
            esc_html_e( 'Order', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Date', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Tracking', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Carrier', 'gyta-buyback' );
            ?></th>
                                <th><?php 
            esc_html_e( 'Label', 'gyta-buyback' );
            ?></th>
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
                    ?>" target="_blank"><?php 
                    esc_html_e( 'View', 'gyta-buyback' );
                    ?></a><?php 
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
                        <button type="submit" name="wcpti_create_scan_form" value="1" class="button-secondary"><?php 
            esc_html_e( 'Generate Scan Form for Selected', 'gyta-buyback' );
            ?></button>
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
