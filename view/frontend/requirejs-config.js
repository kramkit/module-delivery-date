var config = {
    config: {
        mixins: {
            'Magento_Checkout/js/view/shipping': {
                'KramKit_DeliveryDate/js/mixin/shipping': true
            },
            'Magento_Checkout/js/action/set-shipping-information': {
                'KramKit_DeliveryDate/js/mixin/set-shipping-information': true
            },
            'Magento_Checkout/js/model/shipping-save-processor/payload-extender': {
                'KramKit_DeliveryDate/js/mixin/payload-extender': true
            }
        }
    }
};
