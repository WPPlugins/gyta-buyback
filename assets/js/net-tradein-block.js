/**
 * Net settlement — Cart/Checkout block trade-in selector.
 *
 * Renders into the blocks' Discounts slot (ExperimentalDiscountsMeta) via a
 * @wordpress/plugins fill. Reads the static catalog from WCPTINetBlock and the
 * applied state from the cart store's `wcpti_net` extension data; apply/remove
 * go through extensionCartUpdate('wcpti-net') which mutates the server cart and
 * triggers a cart refresh (so the virtual-coupon discount appears).
 *
 * @package GytaBuyBack
 */
(function () {
	'use strict';
	var wc = window.wc, wp = window.wp;
	if ( ! wc || ! wc.blocksCheckout || ! wp || ! wp.element || ! wp.plugins || ! wp.data ) {
		return;
	}
	var cfg = window.WCPTINetBlock || {};
	if ( ! cfg.active ) {
		return;
	}

	var el                  = wp.element.createElement;
	var useState            = wp.element.useState;
	var useSelect           = wp.data.useSelect;
	var __                  = ( wp.i18n && wp.i18n.__ ) ? wp.i18n.__ : function ( s ) { return s; };
	var decode              = ( wp.htmlEntities && wp.htmlEntities.decodeEntities ) ? wp.htmlEntities.decodeEntities : function ( s ) { return s; };
	var DiscountsMeta       = wc.blocksCheckout.ExperimentalDiscountsMeta;
	var extensionCartUpdate = wc.blocksCheckout.extensionCartUpdate;
	if ( ! DiscountsMeta || ! extensionCartUpdate ) {
		return;
	}

	function TradeIn() {
		var applied = useSelect( function ( select ) {
			var store = select( 'wc/store/cart' );
			if ( ! store ) { return null; }
			var data = store.getCartData();
			return ( data && data.extensions && data.extensions.wcpti_net ) ? data.extensions.wcpti_net.applied : null;
		}, [] );

		var s1 = useState( '' ), item = s1[0], setItem = s1[1];
		var s2 = useState( '' ), imei = s2[0], setImei = s2[1];
		var s3 = useState( false ), busy = s3[0], setBusy = s3[1];

		function run( data ) {
			setBusy( true );
			extensionCartUpdate( { namespace: 'wcpti-net', data: data } ).then( function () { setBusy( false ); } ).catch( function () { setBusy( false ); } );
		}

		if ( applied && applied.quote ) {
			return el( 'div', { className: 'wcpti-net-block', style: { padding: '8px 0' } },
				el( 'span', null, el( 'strong', null, __( 'Trade-in applied: ', 'gyta-buyback' ) ),
					decode( applied.label || '' ) + ( applied.condition ? ' (' + decode( applied.condition ) + ')' : '' ) ),
				el( 'button', { type: 'button', disabled: busy, className: 'wc-block-components-button wc-block-components-button--text', style: { marginLeft: '8px', textDecoration: 'underline' }, onClick: function () { run( { action: 'remove' } ); } }, __( 'Remove', 'gyta-buyback' ) )
			);
		}

		var groups = cfg.catalog || [];
		if ( ! groups.length ) { return null; }

		var opts = [ el( 'option', { key: 'x', value: '' }, __( 'Select a device & condition…', 'gyta-buyback' ) ) ];
		groups.forEach( function ( g, gi ) {
			var children = ( g.options || [] ).map( function ( o, oi ) {
				return el( 'option', { key: 'o' + gi + '-' + oi, value: o.value }, decode( o.label ) );
			} );
			opts.push( el( 'optgroup', { key: 'g' + gi, label: decode( g.name ) }, children ) );
		} );

		return el( 'div', { className: 'wcpti-net-block', style: { padding: '8px 0' } },
			el( 'p', { style: { margin: '0 0 6px', fontWeight: 600 } }, '📱 ' + decode( cfg.cta || __( 'Have a device to trade in?', 'gyta-buyback' ) ) ),
			el( 'select', { value: item, disabled: busy, onChange: function ( e ) { setItem( e.target.value ); }, style: { width: '100%', marginBottom: '6px', padding: '6px' } }, opts ),
			el( 'input', { type: 'text', value: imei, placeholder: __( 'IMEI / Serial (optional)', 'gyta-buyback' ), onChange: function ( e ) { setImei( e.target.value ); }, style: { width: '100%', marginBottom: '6px', padding: '6px' } } ),
			el( 'button', { type: 'button', disabled: busy || ! item, className: 'wc-block-components-button', onClick: function () { if ( item ) { run( { action: 'apply', item: item, imei: imei } ); } } }, __( 'Apply trade-in credit', 'gyta-buyback' ) )
		);
	}

	function Fill() {
		return el( DiscountsMeta, null, el( TradeIn ) );
	}

	wp.plugins.registerPlugin( 'wcpti-net-tradein-checkout', { render: Fill, scope: 'woocommerce-checkout' } );
	wp.plugins.registerPlugin( 'wcpti-net-tradein-cart', { render: Fill, scope: 'woocommerce-cart' } );
})();
