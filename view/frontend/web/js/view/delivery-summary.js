define([
    'uiComponent',
    'ko',
    'mage/translate',
    'KramKit_DeliveryDate/js/model/delivery-date',
    'KramKit_DeliveryDate/js/format-delivery'
], function (Component, ko, $t, delivery, format) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'KramKit_DeliveryDate/delivery-summary'
        },

        initialize: function () {
            this._super();
            this.summaryText = ko.pureComputed(this.getSummaryText, this);

            return this;
        },

        getSummaryText: function () {
            var date,
                slot,
                timezone,
                summary;

            if (!delivery.hasSelection()) {
                return '';
            }

            date = format.date(delivery.date());
            slot = delivery.slot();
            timezone = delivery.timezone();
            summary = slot ? format.phrase($t('%1, %2'), date, format.window(slot)) : date;

            return timezone ? format.phrase($t('%1 (%2)'), summary, timezone) : summary;
        }
    });
});
