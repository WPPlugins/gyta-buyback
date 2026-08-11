<?php

/**
 * Catalog CSV import (Pro) — bulk-load the trade-in device catalog.
 *
 * CSV columns (header row required, case-insensitive, BOM-tolerant):
 *   model      (required) product title
 *   sku        preferred match key (else exact-title match)
 *   condition  distinct values become variations of a local "Condition"
 *              attribute; empty everywhere = simple product
 *   price      (required) the buyback price for that row
 *   category   "Parent > Child" — created if missing, APPENDED (never replaces)
 *   capability sell | buyback | both | '' (dual-mode per-product override)
 *
 * Import is ADDITIVE + IDEMPOTENT: rows group by sku (else lowercased model);
 * matches update prices/stock-of-truth fields, misses create; variations
 * match by Condition value, missing ones are created, and NOTHING is ever
 * deleted. Ambiguous title matches and simple↔variable shape conflicts skip
 * with a per-row error. Dry-run (default ON) runs the identical pipeline
 * without saving. 500-row cap per file; errors land in a 15-minute
 * user-scoped transient shown after redirect.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Catalog CSV importer: parses the uploaded file, groups rows per device, and
 * creates/updates simple or variable products additively (never deleting).
 */
class WCPTI_Catalog_Import {
    const MAX_ROWS = 500;

    /**
     * Register the admin-post handlers for the import and the sample-CSV download.
     */
    public static function init() {
        add_action( 'admin_post_wcpti_catalog_import', array(__CLASS__, 'handle_import') );
        add_action( 'admin_post_wcpti_catalog_sample', array(__CLASS__, 'handle_sample_csv') );
    }

    /* ────────────────────────────── Parsing ────────────────────────────── */
    /**
     * Parse an uploaded CSV into row arrays keyed by canonical column names.
     *
     * @param string $path Local file path.
     * @return array|WP_Error { rows: array[], skipped_over_cap: int }
     */
    public static function parse_file( $path ) {
        $handle = fopen( $path, 'r' );
        // phpcs:ignore WordPress.WP.AlternativeFunctions
        if ( !$handle ) {
            return new WP_Error('wcpti_import_open', __( 'Could not read the uploaded file.', 'gyta-buyback' ));
        }
        $header = fgetcsv(
            $handle,
            0,
            ',',
            '"',
            '\\'
        );
        if ( !is_array( $header ) ) {
            fclose( $handle );
            // phpcs:ignore WordPress.WP.AlternativeFunctions
            return new WP_Error('wcpti_import_empty', __( 'The file is empty.', 'gyta-buyback' ));
        }
        // BOM-tolerant, case-insensitive header.
        $header[0] = preg_replace( '/^\\xEF\\xBB\\xBF/', '', (string) $header[0] );
        $map = array();
        foreach ( $header as $i => $col ) {
            $map[strtolower( trim( (string) $col ) )] = $i;
        }
        foreach ( array('model', 'price') as $required ) {
            if ( !isset( $map[$required] ) ) {
                fclose( $handle );
                // phpcs:ignore WordPress.WP.AlternativeFunctions
                return new WP_Error('wcpti_import_header', sprintf( 
                    /* translators: %s: column name */
                    __( 'Missing required column "%s". Download the sample CSV for the expected format.', 'gyta-buyback' ),
                    $required
                 ));
            }
        }
        $rows = array();
        $skipped = 0;
        $line = 1;
        while ( false !== ($data = fgetcsv(
            $handle,
            0,
            ',',
            '"',
            '\\'
        )) ) {
            // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
            ++$line;
            if ( array(null) === $data ) {
                continue;
                // blank line.
            }
            if ( count( $rows ) >= self::MAX_ROWS ) {
                ++$skipped;
                continue;
            }
            $cell = function ( $key ) use($map, $data) {
                return ( isset( $map[$key], $data[$map[$key]] ) ? trim( (string) $data[$map[$key]] ) : '' );
            };
            $rows[] = array(
                'line'       => $line,
                'model'      => $cell( 'model' ),
                'sku'        => $cell( 'sku' ),
                'condition'  => $cell( 'condition' ),
                'price'      => $cell( 'price' ),
                'category'   => $cell( 'category' ),
                'capability' => strtolower( $cell( 'capability' ) ),
            );
        }
        fclose( $handle );
        // phpcs:ignore WordPress.WP.AlternativeFunctions
        return array(
            'rows'             => $rows,
            'skipped_over_cap' => $skipped,
        );
    }

    /**
     * Resolve (creating as needed) a "Parent > Child" category path.
     *
     * @param string $path Category path.
     * @return int Term id (0 when empty/invalid).
     */
    public static function resolve_category( $path ) {
        $path = trim( (string) $path );
        if ( '' === $path ) {
            return 0;
        }
        $parent = 0;
        foreach ( array_map( 'trim', explode( '>', $path ) ) as $name ) {
            if ( '' === $name ) {
                continue;
            }
            $existing = term_exists( $name, 'product_cat', ( $parent ? $parent : null ) );
            if ( $existing ) {
                $parent = (int) (( is_array( $existing ) ? $existing['term_id'] : $existing ));
                continue;
            }
            $created = wp_insert_term( $name, 'product_cat', array(
                'parent' => $parent,
            ) );
            if ( is_wp_error( $created ) ) {
                return 0;
            }
            $parent = (int) $created['term_id'];
        }
        return $parent;
    }

    /* ───────────────────────────── Processing ───────────────────────────── */
    /**
     * Process one device group (all rows sharing a sku / model).
     *
     * @param string  $key     Group key (informational).
     * @param array[] $rows    Rows in the group.
     * @param bool    $dry_run True = full pipeline, no saves.
     * @return array { created: int, updated: int, errors: string[] }
     */
    public static function process_group( $key, $rows, $dry_run ) {
        $result = array(
            'created' => 0,
            'updated' => 0,
            'errors'  => array(),
        );
        $first = $rows[0];
        $model = $first['model'];
        // Validate rows up front.
        $valid = array();
        foreach ( $rows as $row ) {
            if ( '' === $row['model'] ) {
                /* translators: %d: CSV line number */
                $result['errors'][] = sprintf( __( 'Line %d: missing model.', 'gyta-buyback' ), $row['line'] );
                continue;
            }
            if ( '' === $row['price'] || !is_numeric( $row['price'] ) || (float) $row['price'] < 0 ) {
                /* translators: 1: CSV line number, 2: model */
                $result['errors'][] = sprintf( __( 'Line %1$d (%2$s): invalid price.', 'gyta-buyback' ), $row['line'], $row['model'] );
                continue;
            }
            if ( '' !== $row['capability'] && !in_array( $row['capability'], array('sell', 'buyback', 'both'), true ) ) {
                /* translators: 1: CSV line number, 2: capability value */
                $result['errors'][] = sprintf( __( 'Line %1$d: unknown capability "%2$s" (use sell, buyback, both, or leave empty).', 'gyta-buyback' ), $row['line'], $row['capability'] );
                continue;
            }
            $valid[] = $row;
        }
        if ( empty( $valid ) ) {
            return $result;
        }
        $conditions = array_values( array_unique( array_filter( wp_list_pluck( $valid, 'condition' ) ) ) );
        $wants_var = !empty( $conditions );
        // Match: SKU first, exact title second (ambiguous title = skip).
        $product = null;
        if ( '' !== $first['sku'] ) {
            $product_id = wc_get_product_id_by_sku( $first['sku'] );
            $product = ( $product_id ? wc_get_product( $product_id ) : null );
            if ( $product && $product->is_type( 'variation' ) ) {
                $product = wc_get_product( $product->get_parent_id() );
            }
        }
        if ( !$product ) {
            $matches = get_posts( 
                // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- exact-title lookup during an admin-only import run; caching is irrelevant here.
                array(
                    'post_type'      => 'product',
                    'post_status'    => array(
                        'publish',
                        'draft',
                        'pending',
                        'private'
                    ),
                    'title'          => $model,
                    'posts_per_page' => 2,
                    'fields'         => 'ids',
                )
             );
            if ( count( $matches ) > 1 ) {
                /* translators: %s: model name */
                $result['errors'][] = sprintf( __( '"%s": multiple products share this exact title — add a sku column to disambiguate. Skipped.', 'gyta-buyback' ), $model );
                return $result;
            }
            $product = ( $matches ? wc_get_product( $matches[0] ) : null );
        }
        // Shape conflicts skip — the import NEVER converts or deletes.
        if ( $product && $wants_var && !$product->is_type( 'variable' ) ) {
            /* translators: %s: model name */
            $result['errors'][] = sprintf( __( '"%s": the CSV has conditions but the existing product is simple — convert it manually or drop the condition column. Skipped.', 'gyta-buyback' ), $model );
            return $result;
        }
        if ( $product && !$wants_var && $product->is_type( 'variable' ) ) {
            /* translators: %s: model name */
            $result['errors'][] = sprintf( __( '"%s": the existing product has condition variations but the CSV row has none — add condition values. Skipped.', 'gyta-buyback' ), $model );
            return $result;
        }
        $is_new = null === $product;
        if ( $is_new ) {
            $product = ( $wants_var ? new WC_Product_Variable() : new WC_Product_Simple() );
            $product->set_name( $model );
            $product->set_status( 'publish' );
        }
        if ( '' !== $first['sku'] && $product->get_sku() !== $first['sku'] ) {
            $product->set_sku( $first['sku'] );
        }
        // Category: resolved + APPENDED (existing assignments are kept).
        $term_id = self::resolve_category( $first['category'] );
        if ( $term_id ) {
            $cats = $product->get_category_ids();
            if ( !in_array( $term_id, $cats, true ) ) {
                $cats[] = $term_id;
                $product->set_category_ids( $cats );
            }
        }
        if ( '' !== $first['capability'] ) {
            $product->update_meta_data( '_wcpti_product_capability', $first['capability'] );
        }
        if ( !$wants_var ) {
            $product->set_regular_price( $valid[0]['price'] );
            $product->set_price( $valid[0]['price'] );
            if ( !$dry_run ) {
                $product->save();
            }
            ++$result[( $is_new ? 'created' : 'updated' )];
            return $result;
        }
        // Variable path: a LOCAL "Condition" attribute + one variation per value.
        $attributes = $product->get_attributes();
        $attr_name = 'Condition';
        $existing = ( isset( $attributes[sanitize_title( $attr_name )] ) ? $attributes[sanitize_title( $attr_name )] : null );
        $options = ( $existing ? $existing->get_options() : array() );
        $merged = array_values( array_unique( array_merge( $options, $conditions ) ) );
        $attribute = new WC_Product_Attribute();
        $attribute->set_name( $attr_name );
        $attribute->set_options( $merged );
        $attribute->set_visible( true );
        $attribute->set_variation( true );
        $attributes[sanitize_title( $attr_name )] = $attribute;
        $product->set_attributes( $attributes );
        if ( !$dry_run ) {
            $product->save();
        }
        // Existing variations by Condition value (NEVER deleted).
        $by_condition = array();
        if ( !$is_new ) {
            foreach ( $product->get_children() as $child_id ) {
                $child = wc_get_product( $child_id );
                if ( !$child ) {
                    continue;
                }
                $attrs = $child->get_attributes();
                $value = ( isset( $attrs[sanitize_title( $attr_name )] ) ? $attrs[sanitize_title( $attr_name )] : '' );
                if ( '' !== $value ) {
                    $by_condition[strtolower( $value )] = $child;
                }
            }
        }
        $touched = false;
        foreach ( $valid as $row ) {
            if ( '' === $row['condition'] ) {
                /* translators: 1: CSV line number, 2: model */
                $result['errors'][] = sprintf( __( 'Line %1$d (%2$s): mixed rows — this device has conditions, so every row needs one.', 'gyta-buyback' ), $row['line'], $row['model'] );
                continue;
            }
            $lookup = strtolower( $row['condition'] );
            if ( isset( $by_condition[$lookup] ) ) {
                $variation = $by_condition[$lookup];
                $variation->set_regular_price( $row['price'] );
                $variation->set_price( $row['price'] );
                if ( !$dry_run ) {
                    $variation->save();
                }
                $touched = true;
                continue;
            }
            $variation = new WC_Product_Variation();
            $variation->set_parent_id( $product->get_id() );
            $variation->set_attributes( array(
                sanitize_title( $attr_name ) => $row['condition'],
            ) );
            $variation->set_regular_price( $row['price'] );
            $variation->set_price( $row['price'] );
            $variation->set_status( 'publish' );
            if ( !$dry_run ) {
                $variation->save();
            }
            $by_condition[$lookup] = $variation;
            $touched = true;
        }
        if ( $touched ) {
            ++$result[( $is_new ? 'created' : 'updated' )];
        }
        if ( !$dry_run && !$is_new ) {
            // Refresh price ranges/lookups after variation edits.
            WC_Product_Variable::sync( $product->get_id() );
        }
        return $result;
    }

    /* ────────────────────────────── Handlers ────────────────────────────── */
    /** The import (or dry-run) submission. */
    public static function handle_import() {
        if ( !current_user_can( 'manage_options' ) || !check_admin_referer( 'wcpti_catalog_import', 'wcpti_import_nonce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
        }
        wp_die( esc_html__( 'Catalog import is a Pro feature.', 'gyta-buyback' ), 403 );
        $dry_run = !empty( $_POST['wcpti_dry_run'] );
        $file = ( isset( $_FILES['wcpti_catalog_csv'] ) ? $_FILES['wcpti_catalog_csv'] : null );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $back = admin_url( 'admin.php?page=wcpti-menu&tab=import' );
        if ( !$file || UPLOAD_ERR_OK !== (int) $file['error'] ) {
            wp_safe_redirect( add_query_arg( 'wcpti_import_error', 'nofile', $back ) );
            exit;
        }
        $parsed = self::parse_file( $file['tmp_name'] );
        if ( is_wp_error( $parsed ) ) {
            set_transient( 'wcpti_catalog_import_report_' . get_current_user_id(), array(
                'errors' => array($parsed->get_error_message()),
            ), 15 * MINUTE_IN_SECONDS );
            wp_safe_redirect( add_query_arg( 'wcpti_import_error', 'parse', $back ) );
            exit;
        }
        // Group rows by sku (preferred) else lowercased model.
        $groups = array();
        foreach ( $parsed['rows'] as $row ) {
            $key = ( '' !== $row['sku'] ? 's:' . $row['sku'] : 'm:' . strtolower( $row['model'] ) );
            $groups[$key][] = $row;
        }
        wp_defer_term_counting( true );
        $created = 0;
        $updated = 0;
        $errors = array();
        foreach ( $groups as $key => $rows ) {
            $r = self::process_group( $key, $rows, $dry_run );
            $created += $r['created'];
            $updated += $r['updated'];
            $errors = array_merge( $errors, $r['errors'] );
        }
        wp_defer_term_counting( false );
        if ( $parsed['skipped_over_cap'] > 0 ) {
            /* translators: 1: cap, 2: number of skipped rows */
            $errors[] = sprintf( __( 'File exceeds the %1$d-row cap — %2$d row(s) were not processed. Split the file and import again.', 'gyta-buyback' ), self::MAX_ROWS, $parsed['skipped_over_cap'] );
        }
        if ( !empty( $errors ) ) {
            set_transient( 'wcpti_catalog_import_report_' . get_current_user_id(), array(
                'errors' => $errors,
            ), 15 * MINUTE_IN_SECONDS );
        }
        wp_safe_redirect( add_query_arg( array(
            'wcpti_import_created' => $created,
            'wcpti_import_updated' => $updated,
            'wcpti_import_errors'  => count( $errors ),
            'wcpti_import_dry'     => ( $dry_run ? 1 : 0 ),
        ), $back ) );
        exit;
    }

    /** Stream the sample CSV. */
    public static function handle_sample_csv() {
        if ( !current_user_can( 'manage_options' ) || !check_admin_referer( 'wcpti_catalog_sample', 'wcpti_sample_nonce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'gyta-buyback' ), 403 );
        }
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=trade-in-catalog-sample.csv' );
        $out = fopen( 'php://output', 'w' );
        // phpcs:ignore WordPress.WP.AlternativeFunctions
        fputcsv(
            $out,
            array(
                'model',
                'sku',
                'condition',
                'price',
                'category',
                'capability'
            ),
            ',',
            '"',
            '\\'
        );
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- sample-CSV download writes to php://output, not the filesystem.
        fputcsv(
            $out,
            array(
                'Nova Phone 15',
                'NOVA15',
                'Like new',
                '320',
                'Phones > Nova',
                'both'
            ),
            ',',
            '"',
            '\\'
        );
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- sample-CSV download writes to php://output, not the filesystem.
        fputcsv(
            $out,
            array(
                'Nova Phone 15',
                'NOVA15',
                'Good',
                '260',
                'Phones > Nova',
                'both'
            ),
            ',',
            '"',
            '\\'
        );
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- sample-CSV download writes to php://output, not the filesystem.
        fputcsv(
            $out,
            array(
                'Nova Phone 15',
                'NOVA15',
                'Cracked',
                '140',
                'Phones > Nova',
                'both'
            ),
            ',',
            '"',
            '\\'
        );
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- sample-CSV download writes to php://output, not the filesystem.
        fputcsv(
            $out,
            array(
                'Nova Tablet 9',
                'NOVAT9',
                '',
                '80',
                'Tablets',
                'buyback'
            ),
            ',',
            '"',
            '\\'
        );
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- sample-CSV download writes to php://output, not the filesystem.
        fclose( $out );
        // phpcs:ignore WordPress.WP.AlternativeFunctions
        exit;
    }

    /* ─────────────────────────────── Page ──────────────────────────────── */
    /**
     * Render the Import tab: result notices, error report, and the upload form.
     */
    public static function render_page() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only counters from our own redirect.
        if ( isset( $_GET['wcpti_import_created'] ) ) {
            $dry = !empty( $_GET['wcpti_import_dry'] );
            echo '<div class="notice ' . (( $dry ? 'notice-info' : 'notice-success' )) . ' is-dismissible"><p><strong>';
            echo ( $dry ? esc_html__( 'Dry run complete (nothing was saved):', 'gyta-buyback' ) . ' ' : '' );
            echo esc_html( sprintf(
                /* translators: 1: created count, 2: updated count, 3: error count */
                __( '%1$d device(s) would be created, %2$d updated, %3$d error(s).', 'gyta-buyback' ),
                (int) $_GET['wcpti_import_created'],
                ( isset( $_GET['wcpti_import_updated'] ) ? (int) $_GET['wcpti_import_updated'] : 0 ),
                ( isset( $_GET['wcpti_import_errors'] ) ? (int) $_GET['wcpti_import_errors'] : 0 )
            ) );
            echo '</strong>';
            if ( !$dry ) {
                echo ' ' . esc_html__( 'Changes are live.', 'gyta-buyback' );
            }
            echo '</p></div>';
        }
        if ( isset( $_GET['wcpti_import_error'] ) && 'nofile' === $_GET['wcpti_import_error'] ) {
            echo '<div class="notice notice-error"><p>' . esc_html__( 'No file was uploaded — choose a CSV and try again.', 'gyta-buyback' ) . '</p></div>';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $report = get_transient( 'wcpti_catalog_import_report_' . get_current_user_id() );
        if ( is_array( $report ) && !empty( $report['errors'] ) ) {
            echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Rows that need attention:', 'gyta-buyback' ) . '</strong></p><ul style="list-style:disc;margin-left:20px;">';
            foreach ( array_slice( $report['errors'], 0, 25 ) as $error ) {
                echo '<li>' . esc_html( $error ) . '</li>';
            }
            if ( count( $report['errors'] ) > 25 ) {
                /* translators: %d: number of additional errors */
                echo '<li>' . esc_html( sprintf( __( '… and %d more.', 'gyta-buyback' ), count( $report['errors'] ) - 25 ) ) . '</li>';
            }
            echo '</ul></div>';
            delete_transient( 'wcpti_catalog_import_report_' . get_current_user_id() );
        }
        ?>
		<h2><?php 
        esc_html_e( 'Catalog import', 'gyta-buyback' );
        ?></h2>
		<p style="color:#646970;max-width:640px;">
			<?php 
        esc_html_e( 'Load your whole trade-in price list from a CSV: one row per device + condition. Matching products (by sku, or exact title) are updated, new ones are created, and nothing is ever deleted. Start with a dry run — it shows exactly what would happen.', 'gyta-buyback' );
        ?>
		</p>
		<p>
			<a href="<?php 
        echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcpti_catalog_sample' ), 'wcpti_catalog_sample', 'wcpti_sample_nonce' ) );
        ?>" class="button">
				<?php 
        esc_html_e( 'Download sample CSV', 'gyta-buyback' );
        ?>
			</a>
		</p>
		<form method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>" enctype="multipart/form-data" style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;max-width:560px;">
			<?php 
        wp_nonce_field( 'wcpti_catalog_import', 'wcpti_import_nonce' );
        ?>
			<input type="hidden" name="action" value="wcpti_catalog_import">
			<p><input type="file" name="wcpti_catalog_csv" accept=".csv,text/csv" required></p>
			<p><label><input type="checkbox" name="wcpti_dry_run" value="1" checked> <strong><?php 
        esc_html_e( 'Dry run', 'gyta-buyback' );
        ?></strong> — <?php 
        esc_html_e( 'preview the result without saving anything', 'gyta-buyback' );
        ?></label></p>
			<p class="submit" style="margin:0;">
				<button type="submit" class="button button-primary"><?php 
        esc_html_e( 'Import catalog', 'gyta-buyback' );
        ?></button>
			</p>
		</form>
		<?php 
    }

}
