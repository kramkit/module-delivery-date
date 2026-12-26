define([
    'KramKit_DeliveryDate/js/model/delivery-hold'
], function (hold) {
    'use strict';

    return function (original) {
        if (!hold.enabled) {
            return original;
        }

        return function () {
            return hold.observeShippingSave(original.apply(this, arguments));
        };
    };
});
