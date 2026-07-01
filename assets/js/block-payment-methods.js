/**
 * WooCommerce Block Checkout – Payment Method Registration
 *
 * This script registers each WCPTI payment gateway with the block-based
 * checkout so they render correctly. The PHP class sends per-gateway data
 * via wc.wcSettings.getSetting( '{gatewayId}_data' ).
 *
 * The custom payout-destination fields (e.g. PayPal email, Zelle ID) are
 * captured into component state and emitted to the server via the block
 * checkout's onPaymentSetup event as `paymentMethodData`. The PHP bridge in
 * class-wcpti-blocks-support.php copies that data into $_POST so the legacy
 * gateway process_payment() persists it. (Previously these inputs were never
 * submitted, so block-checkout orders had no payout destination.)
 *
 * @package GytaBuyBack
 * @since   1.5.0
 */

(function () {
    'use strict';

    var registerPaymentMethod = wc.wcBlocksRegistry.registerPaymentMethod;
    var createElement = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var useRef = wp.element.useRef;
    var decodeEntities = wp.htmlEntities.decodeEntities;
    var __ = ( wp.i18n && wp.i18n.__ ) ? wp.i18n.__ : function ( s ) { return s; };

    /**
     * List of gateway IDs we want to register. Must match the IDs
     * registered server-side in class-wcpti-blocks-support.php.
     */
    var gateways = [
        'wcpti_check',
        'wcpti_paypal',
        'wcpti_amazon_giftcard',
        'wcpti_store_credit',
        'wcpti_zelle',
        'wcpti_venmo',
        'wcpti_interac',
        'wcpti_ach_no_input',
        'wcpti_uk_bank_transfer',
        'wcpti_crypto',
    ];

    gateways.forEach(function (gatewayId) {
        var data = wc.wcSettings.getSetting(gatewayId + '_data', null);

        // If the server didn't provide data for this gateway, skip it.
        if (!data) {
            return;
        }

        var title = data.title ? decodeEntities(data.title) : gatewayId;
        var description = data.description ? decodeEntities(data.description) : '';
        var fields = data.fields || [];

        /**
         * Build the content component displayed when the gateway is selected.
         */
        var Content = function (props) {
            var eventRegistration = props.eventRegistration;
            var emitResponse = props.emitResponse;

            var valuesState = useState({});
            var values = valuesState[0];
            var setValues = valuesState[1];

            // Keep the latest values in a ref so the onPaymentSetup callback
            // (subscribed once) always reads current input, never a stale copy.
            var valuesRef = useRef({});
            valuesRef.current = values;

            // Subscribe to the checkout's payment-setup event: validate required
            // fields and hand the values to the server as paymentMethodData.
            useEffect(function () {
                if (!eventRegistration || !eventRegistration.onPaymentSetup || !emitResponse) {
                    return;
                }

                var unsubscribe = eventRegistration.onPaymentSetup(function () {
                    var paymentMethodData = {};
                    var missing = [];

                    fields.forEach(function (field) {
                        var fieldName = gatewayId + '-' + field.key;
                        var val = valuesRef.current[field.key] || '';
                        paymentMethodData[fieldName] = val;
                        if (field.required && val.trim() === '') {
                            missing.push(field.label);
                        }
                    });

                    if (missing.length) {
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message: __('Please fill in: ', 'gyta-buyback') + missing.join(', '),
                            messageContext: emitResponse.noticeContexts
                                ? emitResponse.noticeContexts.PAYMENTS
                                : undefined,
                        };
                    }

                    return {
                        type: emitResponse.responseTypes.SUCCESS,
                        meta: { paymentMethodData: paymentMethodData },
                    };
                });

                return function () {
                    unsubscribe();
                };
            }, [eventRegistration, emitResponse]);

            var children = [];

            // Description text
            if (description) {
                children.push(
                    createElement('p', { key: 'desc' }, description)
                );
            }

            // Custom input fields (e.g., PayPal address, Zelle ID)
            fields.forEach(function (field, i) {
                var fieldName = gatewayId + '-' + field.key;
                var isRequired = !!field.required;

                children.push(
                    createElement('div', { key: 'field-' + i, className: 'wc-block-components-text-input', style: { marginBottom: '12px' } },
                        createElement('label', { htmlFor: fieldName },
                            field.label + (isRequired ? ' *' : '')
                        ),
                        createElement('input', {
                            id: fieldName,
                            name: fieldName,
                            type: 'text',
                            required: isRequired,
                            autoComplete: 'off',
                            className: 'wc-block-components-text-input__input',
                            style: { width: '100%', padding: '8px', marginTop: '4px', border: '1px solid #8c8f94', borderRadius: '4px' },
                            value: values[field.key] || '',
                            onChange: function (e) {
                                var newValue = e.target.value;
                                setValues(function (prev) {
                                    var next = Object.assign({}, prev);
                                    next[field.key] = newValue;
                                    return next;
                                });
                            },
                        })
                    )
                );
            });

            if (children.length === 0) {
                return null;
            }

            return createElement('div', null, children);
        };

        /**
         * The label component shown in the gateway list (+ optional bonus badge).
         */
        var Label = function (props) {
            var children = [title];
            if (data.badge_text) {
                children.push(createElement('span', {
                    key: 'wcpti-badge',
                    style: {
                        display: 'inline-block',
                        background: data.badge_color || '#2e7d32',
                        color: '#fff',
                        fontSize: '11px',
                        fontWeight: 700,
                        padding: '1px 6px',
                        borderRadius: '3px',
                        marginLeft: '6px',
                        verticalAlign: 'middle'
                    }
                }, decodeEntities(data.badge_text)));
            }
            return createElement('span', null, children);
        };

        registerPaymentMethod({
            name: gatewayId,
            label: createElement(Label, null),
            content: createElement(Content, null),
            edit: createElement(Content, null),
            canMakePayment: function () { return true; },
            ariaLabel: title,
            supports: {
                features: data.supports || ['products'],
            },
        });
    });
})();
