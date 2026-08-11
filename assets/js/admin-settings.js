/**
 * Gyta Buyback — settings page admin JS.
 *
 * - Initializes the WordPress color picker on `.wcpti-color-picker` fields.
 * - Shows/hides settings rows by the selected Store Mode (values stay in the
 *   DOM, so switching modes preserves edits and one Save submits everything).
 * - On the free plan, disables the Dual/Net options so they read as locked.
 *
 * @package GytaBuyback
 */
(function ($) {
	'use strict';

	// Which Store Modes each field is relevant to. Fields not listed always show.
	var FIELD_MODES = {
		wcpti_settings_tradein_categories:         ['dual', 'net'],
		wcpti_settings_tradein_devices_sellable:   ['dual', 'net'],
		wcpti_settings_tradein_button_label:       ['dual'],
		wcpti_settings_buyback_button_label:          ['buyback'],
		wcpti_settings_buyback_checkout_button_label: ['buyback'],
		wcpti_settings_collect_device_details:     ['buyback', 'dual'],
		wcpti_settings_device_details_placement:   ['buyback', 'dual'],
		wcpti_settings_device_conditions:          ['buyback', 'dual'],
		wcpti_settings_device_imei_required:       ['buyback', 'dual'],
		wcpti_settings_store_credit_bonus_percent: ['buyback', 'dual'],
		wcpti_settings_store_credit_badge_color:   ['buyback', 'dual'],
		wcpti_settings_net_return_label_mode:      ['net'],
		wcpti_settings_net_return_days:            ['net'],
		wcpti_settings_net_selector_placement:     ['net'],
		wcpti_settings_net_selector_on_product:    ['net'],
		wcpti_settings_quiz_enabled:               ['buyback', 'dual', 'net'],
		wcpti_settings_quiz_questions:             ['buyback', 'dual', 'net'],
		wcpti_settings_net_tradein_label:          ['net'],
		wcpti_settings_net_excess_handling:        ['net'],
		wcpti_settings_net_reconcile_higher:       ['net'],
		wcpti_settings_kit_enabled:                ['buyback', 'dual'],
		wcpti_settings_kit_inbound_label:          ['buyback', 'dual'],
		wcpti_settings_kit_weight_oz:              ['buyback', 'dual'],
		wcpti_settings_kit_reminder_days:          ['buyback', 'dual']
	};

	// Human-readable flow names for the badges.
	var FLOW_LABELS = { buyback: 'Buyback', dual: 'Dual', net: 'Net' };

	$(function () {
		if ($.fn.wpColorPicker) {
			$('.wcpti-color-picker').wpColorPicker();
		}

		// Enhance the trade-in categories multiselect (WooCommerce select2), if loaded.
		$(document.body).trigger('wc-enhanced-select-init');

		// Design tab: highlight the selected style card.
		$(document).on('change', '.wcpti-style-picker input[type="radio"]', function () {
			$('.wcpti-style-option').removeClass('is-selected');
			$(this).closest('.wcpti-style-option').addClass('is-selected');
		});

		var $mode = $('#wcpti_settings_store_mode');
		if (!$mode.length) {
			return;
		}

		// Tag every flow-scoped setting with its flow(s) so it's obvious which
		// switch governs it. Global (untagged) settings apply to all flows.
		$.each(FIELD_MODES, function (id, modes) {
			var $label = $('#' + id).closest('tr').find('th label').first();
			if (!$label.length || $label.find('.wcpti-flow-badge').length) {
				return;
			}
			$.each(modes, function (i, m) {
				$label.append(' <span class="wcpti-flow-badge wcpti-flow-' + m + '">' + (FLOW_LABELS[m] || m) + '</span>');
			});
		});

		// Free plan: lock the premium modes in the dropdown. Note wcptiAdmin.isPremium
		// arrives as a STRING ("0"/"1") from wp_localize_script, so a bare
		// `!isPremium` is always false ("0" is truthy) — compare explicitly.
		if (window.wcptiAdmin && String(wcptiAdmin.isPremium) !== '1') {
			$mode.find('option[value="dual"], option[value="net"]').prop('disabled', true);
		}

		function applyVisibility() {
			var mode = $mode.val();
			$.each(FIELD_MODES, function (id, modes) {
				var $row = $('#' + id).closest('tr');
				if ($row.length) {
					$row.toggle($.inArray(mode, modes) !== -1);
				}
			});
		}

		$mode.on('change', applyVisibility);
		applyVisibility();
	});
})(jQuery);
