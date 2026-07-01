/**
 * Net settlement — integrated trade-in selector (classic cart + checkout).
 *
 * Applies/removes the trade-in credit via admin-ajax, then refreshes totals:
 * on checkout it triggers WooCommerce's update_checkout (no reload); on the cart
 * it reloads so the totals + applied state re-render.
 *
 * @package GytaBuyBack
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
		$btn.prop('disabled', true);
		$.post(WCPTINet.ajax_url, {
			action: 'wcpti_net_apply',
			nonce: WCPTINet.nonce,
			item: item,
			imei: imei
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
			nonce: WCPTINet.nonce
		}).always(function () {
			refresh();
		});
	});
})(jQuery);
