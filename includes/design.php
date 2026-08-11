<?php
/**
 * Customer-facing design: style templates + accent color.
 *
 * One tiny design system for every classic-checkout customer surface (trade-in
 * selector, thank-you label/approval actions, status timeline, net summary).
 * The admin picks a template (Classic / Card / Minimal) and an accent color on
 * the Design tab; surfaces carry `wcpti-box wcpti-style-{template}` classes and
 * assets/css/frontend.css does the rest. The block checkout intentionally uses
 * WooCommerce's native block components, so it always matches the theme.
 *
 * Free feature — no gating.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read the active customer-facing style template.
 *
 * @return string Active customer-facing style template: classic|card|minimal.
 */
function wcpti_customer_style() {
	$s = get_option( 'wcpti_settings_customer_style', 'classic' );
	return in_array( $s, array( 'classic', 'card', 'minimal' ), true ) ? $s : 'classic';
}

/**
 * Read the configured accent color for customer-facing UI.
 *
 * @return string Accent color (hex) for customer-facing UI.
 */
function wcpti_accent_color() {
	$c = sanitize_hex_color( (string) get_option( 'wcpti_settings_accent_color', '' ) );
	return $c ? $c : '#1f7a4d';
}

/**
 * Build the style class for a customer-facing surface root element.
 *
 * @return string Class string for a customer-facing surface root element.
 */
function wcpti_style_class() {
	return 'wcpti-style-' . wcpti_customer_style();
}

/**
 * Front-end stylesheet + the accent custom property.
 * Enqueued on all front-end pages: the plugin renders UI across product, cart,
 * checkout, thank-you and My-Account surfaces, and an unconditional enqueue of
 * a ~4 KB file stays correct under full-page caching.
 */
add_action( 'wp_enqueue_scripts', 'wcpti_enqueue_frontend_style' );
/**
 * Enqueue the front-end stylesheet and inject the accent custom property.
 *
 * @return void
 */
function wcpti_enqueue_frontend_style() {
	wp_enqueue_style( 'wcpti-frontend', WCPTI_PLUGIN_URL . 'assets/css/frontend.css', array(), WCPTI_VERSION );
	wp_add_inline_style( 'wcpti-frontend', ':root{--wcpti-accent:' . wcpti_accent_color() . ';}' );
}

/* ───────────────────── Settings: template picker field ───────────────────── */

/**
 * Renderer for the visual template chooser (settings field type
 * `wcpti_style_picker`): three radio cards with pure-CSS mini previews.
 *
 * @param array $field WooCommerce settings field definition.
 */
add_action( 'woocommerce_admin_field_wcpti_style_picker', 'wcpti_render_style_picker' );
/**
 * Render the visual style-picker control on the Design settings tab.
 *
 * @param array $field WooCommerce settings field definition.
 * @return void
 */
function wcpti_render_style_picker( $field ) {
	$current   = wcpti_customer_style();
	$templates = array(
		'classic' => array(
			'label' => __( 'Classic', 'gyta-buyback' ),
			'desc'  => __( 'Soft boxed panels — the familiar look.', 'gyta-buyback' ),
		),
		'card'    => array(
			'label' => __( 'Card', 'gyta-buyback' ),
			'desc'  => __( 'Elevated cards with rounded corners and pill buttons.', 'gyta-buyback' ),
		),
		'minimal' => array(
			'label' => __( 'Minimal', 'gyta-buyback' ),
			'desc'  => __( 'No boxes — a slim accent line and your theme\'s typography.', 'gyta-buyback' ),
		),
	);
	?>
	<tr valign="top">
		<th scope="row" class="titledesc">
			<label><?php echo esc_html( $field['name'] ); ?></label>
		</th>
		<td class="forminp">
			<div class="wcpti-style-picker">
				<?php foreach ( $templates as $key => $t ) : ?>
					<label class="wcpti-style-option <?php echo $current === $key ? 'is-selected' : ''; ?>">
						<input type="radio" name="wcpti_settings_customer_style" value="<?php echo esc_attr( $key ); ?>" <?php checked( $current, $key ); ?>>
						<span class="wcpti-style-thumb wcpti-style-thumb-<?php echo esc_attr( $key ); ?>" aria-hidden="true">
							<span class="wcpti-thumb-panel"><span class="wcpti-thumb-line"></span><span class="wcpti-thumb-line short"></span><span class="wcpti-thumb-btn"></span></span>
						</span>
						<strong><?php echo esc_html( $t['label'] ); ?></strong>
						<span class="wcpti-style-desc"><?php echo esc_html( $t['desc'] ); ?></span>
					</label>
				<?php endforeach; ?>
			</div>
			<p class="description"><?php esc_html_e( 'Applies to what your customers see: the trade-in picker, order actions, and status timeline.', 'gyta-buyback' ); ?></p>
		</td>
	</tr>
	<?php
}

// Whitelist the template value; sanitize the accent color on save.
add_filter( 'woocommerce_admin_settings_sanitize_option_wcpti_settings_customer_style', 'wcpti_sanitize_customer_style' );
/**
 * Whitelist the saved style-template value.
 *
 * @param mixed $value Submitted setting value.
 * @return string One of classic|card|minimal.
 */
function wcpti_sanitize_customer_style( $value ) {
	return in_array( $value, array( 'classic', 'card', 'minimal' ), true ) ? $value : 'classic';
}

add_filter( 'woocommerce_admin_settings_sanitize_option_wcpti_settings_accent_color', 'wcpti_sanitize_accent_color' );
/**
 * Sanitize the saved accent color to a hex value.
 *
 * @param mixed $value Submitted setting value.
 * @return string Sanitized hex color, or '' when invalid.
 */
function wcpti_sanitize_accent_color( $value ) {
	$c = sanitize_hex_color( (string) $value );
	return $c ? $c : '';
}
