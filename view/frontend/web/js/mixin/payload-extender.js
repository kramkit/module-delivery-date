define([
    'KramKit_DeliveryDate/js/model/delivery-date'
], function (delivery) {
    'use strict';

    return function (original) {
        if (!delivery.enabled) {
            return original;
        }

        return function (payload) {
            var result = original.apply(this, arguments),
                addressInformation = (result || payload).addressInformation,
                attributes = addressInformation.extension_attributes || {},
                method = addressInformation.shipping_carrier_code + '_' + addressInformation.shipping_method_code,
                selection = delivery.getSelection(method);

            attributes.kramkit_delivery_date = selection.date;
            attributes.kramkit_delivery_slot = selection.slot;
            attributes.kramkit_delivery_note = selection.note;
            addressInformation.extension_attributes = attributes;

            return result;
        };
    };
});
