<?php
/**
 * Condition-quiz quoting engine (Pro).
 *
 * Apple/Gazelle-style assessment: the merchant defines questions with
 * percentage price modifiers (one per line, `Question | Answer: pct | …`);
 * the customer answers on the trade-in surface; the quote becomes
 * base price × (1 + Σ selected pct / 100), floored at 0.
 *
 * OPT-IN: when the quiz is off (default) every hook here early-returns and the
 * classic one-variation-per-condition pricing is untouched. SERVER-
 * AUTHORITATIVE: clients only ever send answer KEYS; percentages and the
 * arithmetic live here, and a SNAPSHOT of the answered labels/pcts is stored
 * on the cart/order so later question edits never rewrite history.
 *
 * @package GytaBuyback
 * @since   1.6.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether quiz pricing is active (Pro + setting enabled).
 *
 * @return bool
 */
function wcpti_quiz_enabled() {
	if ( ! function_exists( 'wcpti_fs' ) || ! wcpti_fs()->can_use_premium_code__premium_only() ) {
		return false;
	}
	return 'yes' === get_option( 'wcpti_settings_quiz_enabled', 'no' );
}

/**
 * The translatable default question set (textarea DSL).
 *
 * @return string
 */
function wcpti_quiz_default_questions() {
	return __( "Does it power on? | Yes: 0 | No: -40\nScreen condition | Perfect: 0 | Scratched: -15 | Cracked: -35", 'gyta-buyback' );
}

/**
 * Parse the textarea DSL into a structured question list. Pure function.
 *
 * Line format: `Question label | Answer label: pct | Answer label: pct …`
 * Keys are sanitize_title() of the labels (stable across renders; the stored
 * snapshot protects history from later edits).
 *
 * @param string $raw Raw option value.
 * @return array[] [ ['key','label','answers'=>[ ['key','label','pct'], … ]], … ]
 */
function wcpti_quiz_parse( $raw ) {
	$questions = array();
	foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}
		$parts = array_map( 'trim', explode( '|', $line ) );
		$label = array_shift( $parts );
		if ( '' === $label || empty( $parts ) ) {
			continue;
		}
		$answers   = array();
		$used_keys = array();
		foreach ( $parts as $part ) {
			// "Answer label: pct" — split on the LAST colon so labels may contain colons.
			$pos = strrpos( $part, ':' );
			if ( false === $pos ) {
				continue;
			}
			$a_label = trim( substr( $part, 0, $pos ) );
			$a_pct   = trim( substr( $part, $pos + 1 ) );
			// The settings field is labelled "Answer: percent", so "-35%" is the
			// natural thing to type — and is_numeric() rejects it. That silently
			// dropped the answer, and dropping below 2 answers deleted the WHOLE
			// question, quoting every device at 100% of base.
			$a_pct = rtrim( $a_pct, " \t%" );
			if ( '' === $a_label || ! is_numeric( $a_pct ) ) {
				continue;
			}
			// Keys are sanitize_title() of the label, so "A+" and "A" both collapse
			// to "a" (likewise "Yes!"/"Yes"). The matcher takes the first answer
			// with a given key, so a collision quotes one price and charges another
			// and records the wrong condition. Keep keys unique per question.
			$a_key = sanitize_title( $a_label );
			if ( '' === $a_key ) {
				$a_key = 'answer';
			}
			if ( isset( $used_keys[ $a_key ] ) ) {
				$suffix = 2;
				while ( isset( $used_keys[ $a_key . '-' . $suffix ] ) ) {
					++$suffix;
				}
				$a_key = $a_key . '-' . $suffix;
			}
			$used_keys[ $a_key ] = true;
			$answers[]           = array(
				'key'   => $a_key,
				'label' => $a_label,
				'pct'   => (float) $a_pct,
			);
		}
		if ( count( $answers ) >= 2 ) {
			$questions[] = array(
				'key'     => sanitize_title( $label ),
				'label'   => $label,
				'answers' => $answers,
			);
		}
	}
	return $questions;
}

/**
 * The active parsed question set (memoized per request).
 *
 * @return array[]
 */
function wcpti_quiz_questions() {
	static $memo = null;
	if ( null !== $memo ) {
		return $memo;
	}
	$raw  = get_option( 'wcpti_settings_quiz_questions', '' );
	$raw  = '' !== trim( (string) $raw ) ? $raw : wcpti_quiz_default_questions();
	$memo = wcpti_quiz_parse( $raw );
	return $memo;
}

/**
 * Whitelist raw submitted answers to known question/answer keys.
 *
 * @param mixed $raw Submitted map (question key => answer key).
 * @return array Sanitized [qkey => akey].
 */
function wcpti_quiz_sanitize_answers( $raw ) {
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$clean = array();
	foreach ( wcpti_quiz_questions() as $q ) {
		// is_scalar guard: $raw comes straight from $_REQUEST on a PUBLIC product
		// page, so a visitor can send wcpti_quiz[<key>][]=x. sanitize_title() ->
		// remove_accents() -> preg_match() throws a TypeError on an array, which
		// is an uncaught fatal (HTTP 500) for any anonymous caller.
		$value     = isset( $raw[ $q['key'] ] ) && is_scalar( $raw[ $q['key'] ] ) ? $raw[ $q['key'] ] : '';
		$submitted = '' === $value ? '' : sanitize_title( wp_unslash( (string) $value ) );
		foreach ( $q['answers'] as $a ) {
			if ( $a['key'] === $submitted ) {
				$clean[ $q['key'] ] = $submitted;
				break;
			}
		}
	}
	return $clean;
}

/**
 * Whether every active question has been answered.
 *
 * @param array $answers Sanitized [qkey => akey].
 * @return bool
 */
function wcpti_quiz_is_complete( $answers ) {
	foreach ( wcpti_quiz_questions() as $q ) {
		// NOT empty(): an answer key of "0" is falsy but perfectly valid, and
		// "0" is a natural label ("How many cracks | 0 | 1 | 2 or more"). Using
		// empty() here meant the best-condition customer could answer every
		// question and still never be allowed to add the item to the cart.
		if ( ! isset( $answers[ $q['key'] ] ) || '' === $answers[ $q['key'] ] ) {
			return false;
		}
	}
	return true;
}

/**
 * Sum the percentage modifiers of the selected answers.
 *
 * @param array $answers Sanitized [qkey => akey].
 * @return float Summed percentage modifier (e.g. -55.0).
 */
function wcpti_quiz_modifier_pct( $answers ) {
	$pct = 0.0;
	foreach ( wcpti_quiz_questions() as $q ) {
		$akey = isset( $answers[ $q['key'] ] ) ? $answers[ $q['key'] ] : '';
		foreach ( $q['answers'] as $a ) {
			if ( $a['key'] === $akey ) {
				$pct += $a['pct'];
				break;
			}
		}
	}
	return $pct;
}

/**
 * Apply the quiz modifier to a base price.
 *
 * @param float $base    Base price (the priced product/variation price).
 * @param array $answers Sanitized answers.
 * @return float Quote, floored at 0, rounded to price decimals.
 */
function wcpti_quiz_apply( $base, $answers ) {
	$quote = (float) $base * ( 1 + ( wcpti_quiz_modifier_pct( $answers ) / 100 ) );
	return max( 0.0, round( $quote, wc_get_price_decimals() ) );
}

/**
 * Human snapshot of the answered quiz — survives later question edits.
 *
 * @param array $answers Sanitized answers.
 * @return array[] [ ['q'=>label,'a'=>label,'pct'=>float], … ]
 */
function wcpti_quiz_snapshot( $answers ) {
	$snap = array();
	foreach ( wcpti_quiz_questions() as $q ) {
		$akey = isset( $answers[ $q['key'] ] ) ? $answers[ $q['key'] ] : '';
		foreach ( $q['answers'] as $a ) {
			if ( $a['key'] === $akey ) {
				$snap[] = array(
					'q'   => $q['label'],
					'a'   => $a['label'],
					'pct' => $a['pct'],
				);
				break;
			}
		}
	}
	return $snap;
}

/**
 * One-line summary from a snapshot: "Powers on: Yes · Screen: Cracked (−35%)".
 *
 * @param array $snapshot Snapshot rows.
 * @return string
 */
function wcpti_quiz_summary( $snapshot ) {
	$bits = array();
	foreach ( (array) $snapshot as $row ) {
		$bit = $row['q'] . ': ' . $row['a'];
		if ( 0.0 !== (float) $row['pct'] ) {
			$bit .= ' (' . ( $row['pct'] > 0 ? '+' : '−' ) . rtrim( rtrim( number_format( abs( (float) $row['pct'] ), 2, '.', '' ), '0' ), '.' ) . '%)';
		}
		$bits[] = $bit;
	}
	return implode( ' · ', $bits );
}

/**
 * Render the quiz radio groups (design-system markup).
 *
 * @param string $name_base Input name base — fields post as {name_base}[qkey].
 * @param array  $values    Pre-selected answers [qkey => akey].
 */
function wcpti_quiz_render_fields( $name_base, $values = array() ) {
	foreach ( wcpti_quiz_questions() as $q ) {
		echo '<p class="wcpti-quiz-question" style="margin:0 0 8px;"><span style="display:block;font-size:13px;font-weight:600;margin-bottom:3px;">' . esc_html( $q['label'] ) . '</span>';
		foreach ( $q['answers'] as $a ) {
			$checked = isset( $values[ $q['key'] ] ) && $values[ $q['key'] ] === $a['key'];
			echo '<label style="margin-right:14px;font-size:13px;white-space:nowrap;">';
			echo '<input type="radio" name="' . esc_attr( $name_base . '[' . $q['key'] . ']' ) . '" value="' . esc_attr( $a['key'] ) . '" data-pct="' . esc_attr( $a['pct'] ) . '"' . checked( $checked, true, false ) . '> ';
			echo esc_html( $a['label'] );
			echo '</label>';
		}
		echo '</p>';
	}
}

/* ───────────────────── Buyback/Dual: PDP capture & pricing ───────────────────── */

/**
 * Is this product's add-to-cart a TRADE-IN under the current mode?
 * Buyback: every product. Dual: only eligible products (server-checked).
 *
 * @param int $product_id Product ID.
 * @return bool
 */
function wcpti_quiz_applies_to_product( $product_id ) {
	$mode = wcpti_store_mode();
	if ( 'buyback' === $mode ) {
		return true;
	}
	if ( 'dual' === $mode ) {
		return function_exists( 'wcpti_product_allows_tradein' ) && wcpti_product_allows_tradein( $product_id );
	}
	return false; // net uses the credit selector, not the cart path.
}

// PDP: render the quiz above the add-to-cart button (prio 15 — after the
// device-details card at 10).
add_action( 'woocommerce_before_add_to_cart_button', 'wcpti_quiz_render_pdp', 15 );
/**
 * Render the quiz box on the product page (quiz-applicable products only).
 */
function wcpti_quiz_render_pdp() {
	if ( ! wcpti_quiz_enabled() ) {
		return;
	}
	global $product;
	if ( ! $product instanceof WC_Product || ! wcpti_quiz_applies_to_product( $product->get_id() ) ) {
		return;
	}
	echo '<div class="wcpti-quiz wcpti-box ' . esc_attr( function_exists( 'wcpti_style_class' ) ? wcpti_style_class() : '' ) . '">';
	echo '<p style="margin:0 0 8px;"><strong>' . esc_html__( 'Tell us about your device', 'gyta-buyback' ) . '</strong></p>';
	wcpti_quiz_render_fields( 'wcpti_quiz' );
	echo '<p class="wcpti-quiz-estimate" style="margin:4px 0 0;font-size:15px;display:none;"><strong>' . esc_html__( 'Your quote:', 'gyta-buyback' ) . '</strong> <span class="wcpti-quiz-estimate-amount wcpti-credit-amount"></span></p>';
	echo '</div>';
}

// Enqueue the live-estimate JS on quiz-enabled PDPs.
add_action( 'wp_enqueue_scripts', 'wcpti_quiz_enqueue' );
/**
 * Enqueue and localize the live-estimate script on quiz-enabled product pages.
 */
function wcpti_quiz_enqueue() {
	if ( ! wcpti_quiz_enabled() || ! function_exists( 'is_product' ) || ! is_product() ) {
		return;
	}
	$product = wc_get_product( get_the_ID() );
	if ( ! $product || ! wcpti_quiz_applies_to_product( $product->get_id() ) ) {
		return;
	}
	wp_enqueue_script( 'wcpti-quiz', WCPTI_PLUGIN_URL . 'assets/js/quiz.js', array( 'jquery' ), WCPTI_VERSION, true );
	$variations = array();
	if ( $product->is_type( 'variable' ) ) {
		foreach ( $product->get_children() as $vid ) {
			$vp = wc_get_product( $vid );
			if ( $vp ) {
				$variations[ $vid ] = (float) $vp->get_price();
			}
		}
	}
	wp_localize_script(
		'wcpti-quiz',
		'WCPTIQuiz',
		array(
			'base'       => (float) $product->get_price(),
			'variations' => $variations,
			'decimals'   => wc_get_price_decimals(),
			'symbol'     => get_woocommerce_currency_symbol(),
		) 
	);
}

// Capture answers into the cart item (prio 30 — after the trade-in flag at 10
// and device details at 20). Trade-in adds only.
add_filter( 'woocommerce_add_cart_item_data', 'wcpti_quiz_capture_cart_item', 30, 3 );
/**
 * Capture the answered quiz into the cart item data (answers, snapshot, locked quote).
 *
 * @param array $cart_item_data Cart item data so far.
 * @param int   $product_id     Product ID.
 * @param int   $variation_id   Variation ID (0 for simple products).
 * @return array
 */
function wcpti_quiz_capture_cart_item( $cart_item_data, $product_id, $variation_id ) {
	if ( ! wcpti_quiz_enabled() || ! wcpti_quiz_applies_to_product( $product_id ) ) {
		return $cart_item_data;
	}
	// In dual mode only flagged trade-in adds carry the quiz.
	if ( 'dual' === wcpti_store_mode() && empty( $cart_item_data['_wcpti_is_tradein'] ) ) {
		return $cart_item_data;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce's own add-to-cart request; keys unslashed + whitelisted per-answer inside wcpti_quiz_sanitize_answers().
	$answers = wcpti_quiz_sanitize_answers( isset( $_REQUEST['wcpti_quiz'] ) ? (array) $_REQUEST['wcpti_quiz'] : array() );
	if ( ! wcpti_quiz_is_complete( $answers ) ) {
		return $cart_item_data; // validation (below) already blocked this add.
	}
	$priced = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );
	$base   = $priced ? (float) $priced->get_price() : 0.0;
	$snap   = wcpti_quiz_snapshot( $answers );

	$cart_item_data['_wcpti_quiz'] = array(
		'answers' => $answers,
		'summary' => $snap,
		'base'    => $base,
		'pct'     => wcpti_quiz_modifier_pct( $answers ),
		'quote'   => wcpti_quiz_apply( $base, $answers ),
	);
	return $cart_item_data;
}

// Block incomplete/tampered adds with a notice.
add_filter( 'woocommerce_add_to_cart_validation', 'wcpti_quiz_validate_add', 11, 2 );
/**
 * Block trade-in adds whose quiz is incomplete or tampered with.
 *
 * @param bool $passed     Validation result so far.
 * @param int  $product_id Product ID.
 * @return bool
 */
function wcpti_quiz_validate_add( $passed, $product_id ) {
	if ( ! $passed || ! wcpti_quiz_enabled() || ! wcpti_quiz_applies_to_product( $product_id ) ) {
		return $passed;
	}
	// Dual BUY adds skip the quiz entirely.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce add-to-cart request.
	if ( 'dual' === wcpti_store_mode() && empty( $_REQUEST['wcpti_tradein'] ) ) {
		return $passed;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce add-to-cart request; keys unslashed + whitelisted per-answer inside wcpti_quiz_sanitize_answers().
	$answers = wcpti_quiz_sanitize_answers( isset( $_REQUEST['wcpti_quiz'] ) ? (array) $_REQUEST['wcpti_quiz'] : array() );
	if ( ! wcpti_quiz_is_complete( $answers ) ) {
		wc_add_notice( __( 'Please answer the device-condition questions to get your quote.', 'gyta-buyback' ), 'error' );
		return false;
	}
	return $passed;
}

// Store API adds (block-theme product buttons) carry no quiz answers, so in
// buyback mode they'd create a full-price trade-in line — block them and route
// the customer to the product page instead. Dual-mode Store API adds are
// always BUY adds (the trade-in flag only rides the classic form), so they
// pass through untouched.
add_action( 'woocommerce_store_api_validate_add_to_cart', 'wcpti_quiz_validate_store_api_add', 10, 1 );
/**
 * Reject buyback-mode Store API adds (no quiz answers possible) with a routed error.
 *
 * @param WC_Product $product Product being added.
 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the quiz is required but unanswerable.
 */
function wcpti_quiz_validate_store_api_add( $product ) {
	if ( ! wcpti_quiz_enabled() || ! $product instanceof WC_Product || ! wcpti_quiz_applies_to_product( $product->get_id() ) ) {
		return;
	}
	if ( 'dual' === wcpti_store_mode() ) {
		return;
	}
	throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
		'wcpti_quiz_required',
		esc_html__( 'Please answer the device-condition questions to get your quote.', 'gyta-buyback' ),
		400
	);
}

// The locked quote IS the cart line price.
add_action( 'woocommerce_before_calculate_totals', 'wcpti_quiz_price_cart_items', 10, 1 );
/**
 * Apply the locked quiz quote as each trade-in cart line's price.
 *
 * @param WC_Cart $cart Cart.
 */
function wcpti_quiz_price_cart_items( $cart ) {
	if ( ! wcpti_quiz_enabled() ) {
		return;
	}
	foreach ( $cart->get_cart() as $item ) {
		if ( isset( $item['_wcpti_quiz']['quote'], $item['data'] ) && is_object( $item['data'] ) ) {
			$item['data']->set_price( (float) $item['_wcpti_quiz']['quote'] );
		}
	}
}

// Show the assessment on cart/checkout line items.
add_filter( 'woocommerce_get_item_data', 'wcpti_quiz_cart_item_rows', 10, 2 );
/**
 * Show the condition assessment as cart/checkout line-item rows.
 *
 * @param array $item_data Display rows so far.
 * @param array $cart_item Cart item.
 * @return array
 */
function wcpti_quiz_cart_item_rows( $item_data, $cart_item ) {
	if ( empty( $cart_item['_wcpti_quiz']['summary'] ) ) {
		return $item_data;
	}
	foreach ( (array) $cart_item['_wcpti_quiz']['summary'] as $row ) {
		$item_data[] = array(
			'key'   => $row['q'],
			'value' => $row['a'],
		);
	}
	return $item_data;
}

// Persist to the order line: visible summary + hidden full record.
add_action( 'woocommerce_checkout_create_order_line_item', 'wcpti_quiz_save_line_item', 20, 3 );
/**
 * Persist the quiz record to the order line item (visible summary + hidden full record).
 *
 * @param WC_Order_Item_Product $item          Order line item.
 * @param string                $cart_item_key Cart item key.
 * @param array                 $values        Cart item values.
 */
function wcpti_quiz_save_line_item( $item, $cart_item_key, $values ) {
	if ( empty( $values['_wcpti_quiz'] ) ) {
		return;
	}
	$item->add_meta_data( __( 'Condition assessment', 'gyta-buyback' ), wcpti_quiz_summary( $values['_wcpti_quiz']['summary'] ), true );
	$item->add_meta_data( '_wcpti_quiz', $values['_wcpti_quiz'], true );
}
