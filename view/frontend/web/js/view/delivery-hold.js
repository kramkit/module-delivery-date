define([
    'uiComponent',
    'ko',
    'Magento_Checkout/js/model/step-navigator',
    'mage/translate',
    'KramKit_DeliveryDate/js/model/delivery-hold',
    'KramKit_DeliveryDate/js/format-delivery'
], function (Component, ko, stepNavigator, $t, hold, format) {
    'use strict';

    var locale = document.documentElement.lang.replace(/_/g, '-') || undefined,
        digits = new Intl.NumberFormat(locale, { minimumIntegerDigits: 2, useGrouping: false });

    return Component.extend({
        defaults: {
            template: 'KramKit_DeliveryDate/delivery-hold'
        },

        remaining: hold.remaining,

        initialize: function () {
            this._super();
            this.expiryMessage = ko.pureComputed(function () {
                return hold.remaining() === 0 ? $t(
                    'Your hold expired. We will recheck your delivery window when you order. If unavailable, return to shipping.'
                ) : '';
            });

            return this;
        },

        timerText: function () {
            var seconds = hold.remaining();

            return format.phrase($t('%1:%2'), digits.format(Math.floor(seconds / 60)), digits.format(seconds % 60));
        },

        timerLabel: function () {
            var seconds = hold.remaining();

            return format.phrase($t('%1 min %2 sec'), digits.format(Math.floor(seconds / 60)), digits.format(seconds % 60));
        },

        returnToShipping: function () {
            var pickerHeading = document.getElementById('kramkit-delivery-picker-heading'),
                focusTarget = pickerHeading || document.querySelector('#shipping [data-role="title"]');

            stepNavigator.navigateTo('shipping', pickerHeading ? pickerHeading.id : null);

            if (focusTarget) {
                focusTarget.setAttribute('tabindex', '-1');
                focusTarget.focus({ preventScroll: true });
            }
        }
    });
});
