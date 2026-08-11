/**
 * Net settlement — Cart/Checkout block trade-in selector.
 *
 * Renders into the blocks' Discounts slot (ExperimentalDiscountsMeta) via a
 * @wordpress/plugins fill. Reads the static catalog from WCPTINetBlock and the
 * applied state from the cart store's `wcpti_net` extension data; apply/remove
 * go through extensionCartUpdate('wcpti-net') which mutates the server cart and
 * triggers a cart refresh (so the virtual-coupon discount appears).
 *
 * @package GytaBuyback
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
		var ext = useSelect( function ( select ) {
			var store = select( 'wc/store/cart' );
			if ( ! store ) { return null; }
			var data = store.getCartData();
			return ( data && data.extensions && data.extensions.wcpti_net ) ? data.extensions.wcpti_net : null;
		}, [] );
		var items = ( ext && ext.items ) ? ext.items : [];

		var s1 = useState( '' ), item = s1[0], setItem = s1[1];
		var s2 = useState( '' ), imei = s2[0], setImei = s2[1];
		var s3 = useState( false ), busy = s3[0], setBusy = s3[1];
		var s4 = useState( {} ), answers = s4[0], setAnswers = s4[1];
		var s5 = useState( '' ), msg = s5[0], setMsg = s5[1];

		var quiz = ( cfg.quiz && cfg.quiz.enabled && cfg.quiz.questions && cfg.quiz.questions.length ) ? cfg.quiz.questions : null;

		function run( data ) {
			setBusy( true );
			setMsg( '' );
			extensionCartUpdate( { namespace: 'wcpti-net', data: data } ).then( function () {
				setBusy( false ); setItem( '' ); setImei( '' ); setAnswers( {} );
			} ).catch( function ( err ) {
				setBusy( false );
				setMsg( ( err && err.message ) ? err.message : ( ( cfg.i18n && cfg.i18n.error ) || __( 'Could not apply the trade-in credit. Please try again.', 'gyta-buyback' ) ) );
			} );
		}

		// Applied items — one removable row each.
		var appliedRows = items.map( function ( it, i ) {
			return el( 'div', { key: 'ai' + i, style: { padding: '4px 0', display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } },
				el( 'span', null, el( 'strong', null, __( 'Trade-in applied: ', 'gyta-buyback' ) ),
					decode( it.label || '' ) + ( it.condition ? ' (' + decode( it.condition ) + ')' : '' ) ),
				el( 'button', { type: 'button', disabled: busy, className: 'wc-block-components-button wc-block-components-button--text', style: { textDecoration: 'underline' }, onClick: function () { run( { action: 'remove', item_id: it.id } ); } }, __( 'Remove', 'gyta-buyback' ) )
			);
		} );

		var groups = cfg.catalog || [];
		if ( ! groups.length && ! items.length ) { return null; }
		if ( ! groups.length ) {
			return el( 'div', { className: 'wcpti-net-block', style: { padding: '8px 0' } }, appliedRows );
		}

		var opts = [ el( 'option', { key: 'x', value: '' }, __( 'Select a device & condition…', 'gyta-buyback' ) ) ];
		groups.forEach( function ( g, gi ) {
			var children = ( g.options || [] ).map( function ( o, oi ) {
				return el( 'option', { key: 'o' + gi + '-' + oi, value: o.value }, decode( o.label ) );
			} );
			opts.push( el( 'optgroup', { key: 'g' + gi, label: decode( g.name ) }, children ) );
		} );

		// Quiz pricing: radio groups appear once a device is chosen; Apply stays
		// disabled until every question is answered (server re-validates anyway).
		var quizRows = null;
		if ( quiz && item ) {
			quizRows = quiz.map( function ( q, qi ) {
				var radios = ( q.answers || [] ).map( function ( a, ai ) {
					return el( 'label', { key: 'a' + ai, style: { marginRight: '12px', whiteSpace: 'nowrap', fontSize: '13px' } },
						el( 'input', { type: 'radio', name: 'wcpti-net-quiz-' + q.key, checked: answers[ q.key ] === a.key, disabled: busy, onChange: function () { var next = Object.assign( {}, answers ); next[ q.key ] = a.key; setAnswers( next ); }, style: { marginRight: '4px' } } ),
						decode( a.label )
					);
				} );
				return el( 'div', { key: 'q' + qi, style: { marginBottom: '6px' } },
					el( 'span', { style: { display: 'block', fontWeight: 600, fontSize: '13px', marginBottom: '2px' } }, decode( q.label ) ),
					radios
				);
			} );
		}
		var quizComplete = ! quiz || ! item || quiz.every( function ( q ) { return !! answers[ q.key ]; } );

		return el( 'div', { className: 'wcpti-net-block', style: { padding: '8px 0' } },
			appliedRows,
			el( 'p', { style: { margin: '0 0 6px', fontWeight: 600 } },
				items.length ? __( 'Add another device', 'gyta-buyback' ) : ( '📱 ' + decode( cfg.cta || __( 'Have a device to trade in?', 'gyta-buyback' ) ) ) ),
			el( 'select', { value: item, disabled: busy, onChange: function ( e ) { setItem( e.target.value ); setAnswers( {} ); setMsg( '' ); }, style: { width: '100%', marginBottom: '6px', padding: '6px' } }, opts ),
			quizRows,
			el( 'input', { type: 'text', value: imei, placeholder: __( 'IMEI / Serial (optional)', 'gyta-buyback' ), onChange: function ( e ) { setImei( e.target.value ); }, style: { width: '100%', marginBottom: '6px', padding: '6px' } } ),
			el( 'button', { type: 'button', disabled: busy || ! item || ( quiz && ! quizComplete ), className: 'wc-block-components-button', onClick: function () { if ( item ) { run( { action: 'apply', item: item, imei: imei, answers: answers } ); } } }, __( 'Apply trade-in credit', 'gyta-buyback' ) ),
			msg ? el( 'p', { style: { color: '#cc1818', margin: '6px 0 0', fontSize: '13px' } }, msg ) : null
		);
	}

	function Fill() {
		return el( DiscountsMeta, null, el( TradeIn ) );
	}

	wp.plugins.registerPlugin( 'wcpti-net-tradein-checkout', { render: Fill, scope: 'woocommerce-checkout' } );
	wp.plugins.registerPlugin( 'wcpti-net-tradein-cart', { render: Fill, scope: 'woocommerce-cart' } );
})();
