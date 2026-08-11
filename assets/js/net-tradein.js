/**
 * Net settlement — integrated trade-in selector (classic cart + checkout).
 *
 * Applies/removes the trade-in credit via admin-ajax, then refreshes totals:
 * on checkout it triggers WooCommerce's update_checkout (no reload); on the cart
 * it reloads so the totals + applied state re-render.
 *
 * @package GytaBuyback
 */
(function ($) {
	'use strict';

	function refresh() {
		if ($('form.woocommerce-checkout').length) {
			$(document.body).trigger('update_checkout');
		} else {
			window.location.reload();
		}
	}

	// Quiz pricing: reveal the shared question block once a device is chosen
	// (fresh answers per device — a different device is a different assessment).
	$(document).on('change', '.wcpti-net-item', function () {
		var $quiz = $(this).closest('.wcpti-net-credit').find('.wcpti-net-quiz');
		if ($quiz.length) {
			$quiz.toggle(!!$(this).val());
			$quiz.find('input[type="radio"]').prop('checked', false);
		}
	});

	$(document).on('click', '.wcpti-net-apply', function (e) {
		e.preventDefault();
		var $box = $(this).closest('.wcpti-net-credit');
		var $btn = $(this);
		var item = $box.find('.wcpti-net-item').val();
		var imei = $box.find('.wcpti-net-imei').val() || '';
		var $msg = $box.find('.wcpti-net-msg');
		$msg.text('');
		if (!item) {
			$msg.text(WCPTINet.i18n.choose);
			return;
		}
		// Collect quiz answers (inputs are named wcpti_net_quiz[qkey]) into
		// answers[qkey] — the server whitelists the keys and computes the quote.
		var answers = {};
		$box.find('.wcpti-net-quiz input[type="radio"]:checked').each(function () {
			var m = ($(this).attr('name') || '').match(/\[([^\]]+)\]$/);
			if (m) {
				answers[m[1]] = $(this).val();
			}
		});
		$btn.prop('disabled', true);
		$.post(WCPTINet.ajax_url, {
			action: 'wcpti_net_apply',
			nonce: WCPTINet.nonce,
			item: item,
			imei: imei,
			answers: answers
		}).done(function (r) {
			if (r && r.success) {
				refresh();
			} else {
				$msg.text((r && r.data && r.data.message) ? r.data.message : WCPTINet.i18n.error);
				$btn.prop('disabled', false);
			}
		}).fail(function () {
			$msg.text(WCPTINet.i18n.error);
			$btn.prop('disabled', false);
		});
	});

	$(document).on('click', '.wcpti-net-remove', function (e) {
		e.preventDefault();
		$(this).prop('disabled', true);
		$.post(WCPTINet.ajax_url, {
			action: 'wcpti_net_remove',
			nonce: WCPTINet.nonce,
			item_id: $(this).data('item-id') || ''
		}).always(function () {
			refresh();
		});
	});
})(jQuery);
