# Checkout adapters

Enable a checkout module through its normal installation and configuration. Delivery Date uses the active store's scheduling settings on eligible shipping methods. Its optional integrations register when their respective checkout renders. A store using standard Magento checkout can install Delivery Date on its own.

## KramKit Checkout

The Delivery Date selector appears during order review, after Magento has selected and saved the shipping method and address. The selector lists available dates and time windows. On an eligible method it replaces KramKit Checkout's optional Preferred delivery date or Preferred pickup date question. Other order questions continue to use their own settings. Unsubmitted choices stay selected across review updates when the method and availability still match.

The checkout validates and saves the selection and its optional delivery instructions when the shopper submits the review. This also covers payment handoffs that begin before Magento creates an order. Delivery Date shows its selector before payment verification for those handoffs. It saves the encrypted quote draft before calling the payment method. Review rules and payment checks still apply. A fresh review can display valid selections from a previous attempt.

Compatibility checks used KramKit Checkout 0.6.2 and included a guest order using the offline check payment method. Test each installed hosted payment flow before requiring scheduling for it. The integration relies on the provider using the same quote and completing the order through Magento's quote submission and order placement services.

## Hyvä Checkout

The Magewire component appears below shipping methods in Hyvä's standard one-page and multistep layouts. A custom checkout layout needs to render the `checkout.shipping.methods.after` container. Choose an available option and select **Save delivery selection**. To remove an optional selection, clear the date and instructions and save again. Hyvä checks that a required selection is still valid as part of shipping step evaluation.

The picker reads the session's active quote on shipping method or address updates. A date and time remain selected only if the same method still supports them under the current destination and cart rules. An expired or replaced selection can be corrected by returning to the shipping step.

Compatibility checks used Hyvä Checkout 1.3.16 and its installed Magewire dependency. These checks covered the component and layout contract. On the installed default checkout, a guest saved and reloaded a window. A separate guest completed a test order with the offline check payment method. Other layouts still need separate acceptance.

## Shared validation

The final Magento order submission rechecks delivery eligibility, the quote's current route and its capacity. By default, saving a checkout choice leaves capacity available to other shoppers. With [temporary checkout holds](CheckoutHolds.md) enabled, KramKit Checkout can acquire a hold when it saves the review selection before payment. Hyvä Checkout can acquire one on **Save delivery selection**. The live payment countdown ships with Luma. Repeat the adapter checks with holds enabled before rollout. An option that becomes unavailable must be replaced before the order can be created.

For storefront acceptance, test a guest and a signed-in customer, a date-only schedule, schedules with windows, changing shipping methods and postcode rules, an optional clear, a required selection, and capacity that fills after the selection is saved. Complete an order and compare the saved method, date, slot and time zone with the shopper's choice. Run the same checks with checkout modules disabled or absent to verify Magento's standard checkout remains usable.
