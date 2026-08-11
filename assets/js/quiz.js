/**
 * Condition quiz — live quote estimate on the product page (display only; the
 * authoritative quote is recomputed server-side from the answer keys).
 *
 * @package GytaBuyback
 */
(function ($) {
	'use strict';
	var cfg = window.WCPTIQuiz || {};

	function currentBase() {
		var $form = $('form.variations_form');
		if ($form.length && cfg.variations) {
			var vid = parseInt($form.find('input[name="variation_id"]').val(), 10) || 0;
			if (vid && typeof cfg.variations[vid] !== 'undefined') {
				return parseFloat(cfg.variations[vid]);
			}
			return NaN; // variable product, nothing chosen yet.
		}
		return parseFloat(cfg.base);
	}

	function update() {
		var $quiz = $('.wcpti-quiz');
		if (!$quiz.length) { return; }
		var questions = {};
		var complete = true;
		$quiz.find('input[type="radio"]').each(function () {
			questions[this.name] = true;
		});
		var pct = 0;
		Object.keys(questions).forEach(function (name) {
			var $sel = $quiz.find('input[name="' + name.replace(/([\[\]])/g, '\\$1') + '"]:checked');
			if (!$sel.length) { complete = false; return; }
			pct += parseFloat($sel.data('pct')) || 0;
		});
		var base = currentBase();
		var $row = $quiz.find('.wcpti-quiz-estimate');
		if (!complete || isNaN(base)) {
			$row.hide();
			return;
		}
		var quote = Math.max(0, base * (1 + pct / 100));
		$row.find('.wcpti-quiz-estimate-amount').text(cfg.symbol + quote.toFixed(cfg.decimals || 2));
		$row.show();
	}

	$(function () {
		$(document).on('change', '.wcpti-quiz input[type="radio"]', update);
		$(document).on('found_variation reset_data', 'form.variations_form', update);
		update();
	});
})(jQuery);
