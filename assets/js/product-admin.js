/**
 * Gyta Buyback — Products list Quick Edit.
 * Pre-selects the "Buy / Trade-in" dropdown from the row's hidden value when the
 * Quick Edit form opens.
 *
 * @package GytaBuyBack
 */
(function ($) {
	'use strict';
	$(function () {
		$('.wp-list-table').on('click', '.editinline', function () {
			var val = $.trim($(this).closest('tr').find('.wcpti-cap-value').first().text());
			setTimeout(function () {
				$('.inline-edit-row').find('select[name="_wcpti_product_capability"]').val(val);
			}, 60);
		});
	});
})(jQuery);
