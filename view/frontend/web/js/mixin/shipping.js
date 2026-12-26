define([
    'KramKit_DeliveryDate/js/model/delivery-date',
    'KramKit_DeliveryDate/js/model/delivery-hold'
], function (delivery, hold) {
    'use strict';

    return function (target) {
        if (!delivery.enabled && !hold.enabled) {
            return target;
        }

        return target.extend({
            initialize: function () {
                this._super();

                if (hold.enabled) {
                    if (this.visible()) {
                        hold.clear();
                    }

                    this.visible.subscribe(function (visible) {
                        if (visible) {
                            hold.clear();
                        }
                    });
                }

                return this;
            },

            validateShippingInformation: function () {
                var field;

                if (!this._super()) {
                    return false;
                }

                if (delivery.validate()) {
                    return true;
                }

                field = document.getElementById('kramkit-delivery-' + delivery.invalidField());

                if (field) {
                    field.focus();
                }

                return false;
            }
        });
    };
});
