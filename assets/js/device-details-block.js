/**
 * Gyta Buyback — Device details in the Cart/Checkout block.
 *
 * Renders a per-trade-in-item condition / IMEI / notes card into the block order
 * meta area, reading current values from the `wcpti_device` cart extension data
 * and saving each change via extensionCartUpdate('wcpti-device').
 *
 * @package GytaBuyback
 */
(function () {
	'use strict';
	var wc = window.wc, wp = window.wp;
	if (!wc || !wc.blocksCheckout || !wp || !wp.element || !wp.plugins || !wp.data) {
		return;
	}
	var el                  = wp.element.createElement;
	var useState            = wp.element.useState;
	var useSelect           = wp.data.useSelect;
	var __                  = (wp.i18n && wp.i18n.__) ? wp.i18n.__ : function (s) { return s; };
	var decode              = (wp.htmlEntities && wp.htmlEntities.decodeEntities) ? wp.htmlEntities.decodeEntities : function (s) { return s; };
	var Slot                = wc.blocksCheckout.ExperimentalOrderMeta || wc.blocksCheckout.ExperimentalDiscountsMeta;
	var extensionCartUpdate = wc.blocksCheckout.extensionCartUpdate;
	if (!Slot || !extensionCartUpdate) {
		return;
	}

	function DeviceItem(props) {
		var item = props.item;
		var s1 = useState(item.condition || ''), cond = s1[0], setCond = s1[1];
		var s2 = useState(item.imei || ''),      imei = s2[0], setImei = s2[1];
		var s3 = useState(item.notes || ''),     notes = s3[0], setNotes = s3[1];
		var s4 = useState(false),                busy = s4[0], setBusy = s4[1];

		function save(data) {
			setBusy(true);
			extensionCartUpdate({ namespace: 'wcpti-device', data: data })
				.then(function () { setBusy(false); })
				.catch(function () { setBusy(false); });
		}

		var condOpts = [el('option', { key: 'x', value: '' }, __('Select condition…', 'gyta-buyback'))];
		(props.conditions || []).forEach(function (c, i) {
			condOpts.push(el('option', { key: 'c' + i, value: c }, decode(c)));
		});

		return el('div', { className: 'wcpti-device-card', style: { margin: '10px 0', padding: '12px 14px', border: '1px solid #e0e0e0', borderRadius: '6px' } },
			el('div', { style: { fontWeight: 600, marginBottom: '8px' } }, decode(item.name || '')),
			el('label', { style: { display: 'block', fontSize: '13px', margin: '0 0 3px' } }, __('Condition', 'gyta-buyback')),
			el('select', {
				value: cond, disabled: busy, style: { width: '100%', marginBottom: '8px' },
				onChange: function (e) { var v = e.target.value; setCond(v); save({ key: item.key, condition: v, imei: imei, notes: notes }); }
			}, condOpts),
			el('label', { style: { display: 'block', fontSize: '13px', margin: '0 0 3px' } }, __('IMEI / Serial', 'gyta-buyback') + (props.required ? ' *' : '')),
			el('input', {
				type: 'text', value: imei, disabled: busy, autoComplete: 'off', style: { width: '100%', marginBottom: '8px' },
				onChange: function (e) { setImei(e.target.value); },
				onBlur: function (e) { save({ key: item.key, condition: cond, imei: e.target.value, notes: notes }); }
			}),
			el('label', { style: { display: 'block', fontSize: '13px', margin: '0 0 3px' } }, __('Notes (optional)', 'gyta-buyback')),
			el('textarea', {
				rows: 2, value: notes, disabled: busy, style: { width: '100%' },
				onChange: function (e) { setNotes(e.target.value); },
				onBlur: function (e) { save({ key: item.key, condition: cond, imei: imei, notes: e.target.value }); }
			})
		);
	}

	function DeviceDetails() {
		var ext = useSelect(function (select) {
			var s = select('wc/store/cart');
			if (!s) { return null; }
			var d = s.getCartData();
			return (d && d.extensions && d.extensions.wcpti_device) ? d.extensions.wcpti_device : null;
		}, []);
		if (!ext || !ext.active || !ext.items || !ext.items.length) {
			return null;
		}
		var children = [el('h3', { key: 'h', style: { margin: '0 0 8px' } }, __('Device Details', 'gyta-buyback'))];
		ext.items.forEach(function (item) {
			children.push(el(DeviceItem, { key: item.key, item: item, conditions: ext.conditions, required: ext.required }));
		});
		return el('div', { className: 'wcpti-device-block' }, children);
	}

	function Fill() {
		return el(Slot, null, el(DeviceDetails));
	}

	wp.plugins.registerPlugin('wcpti-device-details-checkout', { render: Fill, scope: 'woocommerce-checkout' });
	wp.plugins.registerPlugin('wcpti-device-details-cart', { render: Fill, scope: 'woocommerce-cart' });
})();
