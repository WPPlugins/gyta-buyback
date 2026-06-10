/**
 * WooCommerce Block Checkout – Payment Method Registration
 *
 * This script registers each WCPTI payment gateway with the block-based
 * checkout so they render correctly. The PHP class sends per-gateway data
 * via wc.wcSettings.getSetting( '{gatewayId}_data' ).
 *
 * @package GytaBuyBack
 * @since   1.5.0
 */

(function () {
    'use strict';

    var registerPaymentMethod = wc.wcBlocksRegistry.registerPaymentMethod;
    var createElement = wp.element.createElement;
    var decodeEntities = wp.htmlEntities.decodeEntities;

    /**
     * List of gateway IDs we want to register. Must match the IDs
     * registered server-side in class-wcpti-blocks-support.php.
     */
    var gateways = [
        'wcpti_check',
        'wcpti_paypal',
        'wcpti_amazon_gift_card',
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
         * The label component shown in the gateway list.
         */
        var Label = function (props) {
            return createElement('span', null, title);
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
