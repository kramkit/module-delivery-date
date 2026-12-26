# Delivery date API

This guide covers carts. After placement, use the [customer appointment API](OrderApi.md) to review or reschedule an existing delivery.

REST and GraphQL use the shipping address and method currently saved on the active cart. Set both with the standard Magento checkout APIs before requesting delivery options. Use the same store view throughout checkout. Availability and the saved selection apply to that store view only.

The server reads the customer group and physical items from the cart. Guest carts use group `0`. No group parameter is needed. Requery after customer login, a cart merge, item changes or shipping method changes. An ineligible saved selection disappears from the current response. The calendar does not disclose group rules, SKU lists or fleet totals.

Save a date as `YYYY-MM-DD`. Copy a slot ID from the response, including the empty ID returned for date-only delivery. The store's delivery policy controls required dates and optional delivery instructions. The saved selection is a cart draft. Capacity is checked again when Magento places the order.

### Time left on a saved choice

When [checkout holds](CheckoutHolds.md) are enabled, saving an eligible choice can reserve delivery capacity. REST and GraphQL return `selection.hold_seconds` as a non-negative integer. A positive value is the remaining lifetime at response time. Zero means there is no matching live hold. Requery after changing the cart. A read never starts or extends a hold. Changing the selection before expiry keeps its deadline. A fresh save after expiry can acquire a new hold.

Magento's native shipping-information response can also include `extension_attributes.kramkit_delivery_hold_seconds` on payment details. Clear any displayed timer if that field is absent or zero. At expiry, let the shopper request fresh options or try to place the order. The server still checks the current cart and schedule. Keep these responses private to the cart.

## REST

| Shopper | Availability | Save or clear |
| --- | --- | --- |
| Signed in | `GET /rest/{storeCode}/V1/carts/mine/kramkit-delivery-date` | `PUT /rest/{storeCode}/V1/carts/mine/kramkit-delivery-date` |
| Guest | `GET /rest/{storeCode}/V1/guest-carts/{maskedCartId}/kramkit-delivery-date` | `PUT /rest/{storeCode}/V1/guest-carts/{maskedCartId}/kramkit-delivery-date` |

Use a Magento customer bearer token for the signed-in endpoints. Magento resolves the customer's cart from the token. For guests, use the masked ID returned by `POST /rest/{storeCode}/V1/guest-carts`. Treat masked IDs as credentials because anyone with an active guest cart's ID can access that cart in its store view.

An available date includes its selectable `slots`. A date that cannot be selected has an empty slot array and one of these `reason` codes.

| Code | Meaning |
| --- | --- |
| `closed` | The store does not deliver on that weekday or the local calendar skips the date. |
| `blackout` | The date is configured as a blackout. |
| `route` | The shipping method, postcode, group or items restrict service on this weekday. |
| `incompatible` | The applicable rules have no common weekday or window start. Suggest another method or store assistance. |
| `cutoff` | The store's cut-off for today's delivery has passed. |
| `lead` | The date is within the configured lead time. |
| `full` | The date or available windows have reached the stop limit. |
| `mass` | The shipment does not fit the remaining weight allowance for the day or any eligible window. |
| `handling` | Handling time exceeds the remaining service allowance. |
| `capacity_review` | A booking still needs a workload measurement. Offer another date or a later refresh. |
| `no_slots` | The configured windows do not apply on this date. |
| `elapsed` | The applicable windows have already started. |

An available date has an empty `reason`. When delivery scheduling is ineligible, `enabled` is `false` and `days` is empty. When there is no current valid draft, REST omits `selection` and GraphQL returns `null`.

Example REST availability response with an optional date and note saved on the cart.

```json
{
  "enabled": true,
  "required": false,
  "allow_note": true,
  "timezone": "Europe/Paris",
  "days": [
    {"date": "2027-03-01", "reason": "", "slots": [{"id": "09:00-12:00"}]},
    {"date": "2027-03-02", "reason": "route", "slots": []}
  ],
  "selection": {
    "date": "2027-03-01",
    "slot": "09:00-12:00",
    "note": "Entrée côté jardin",
    "method": "flatrate_flatrate",
    "hold_seconds": 276
  }
}
```

Send `Content-Type: application/json` for PUT. Use an available date from the GET response.

```json
{"date":"2027-03-01","slot":"09:00-12:00","note":"Entrée côté jardin"}
```

The response is `true` when the draft saves. For an optional delivery date, send `{"date":"","slot":"","note":""}` to clear the draft. The `slot` and `note` fields default to empty strings. Validation errors preserve the existing draft.

## GraphQL

Send requests to `/graphql` with the Magento `Store` header set to the cart's store code. Use the masked ID from `customerCart { id }` with a customer bearer token, or the guest cart ID from the native cart creation mutation without a token.

```graphql
query DeliveryDateOptions($cartId: String!) {
  kramkitDeliveryDateOptions(cart_id: $cartId) {
    enabled
    required
    allow_note
    timezone
    days {
      date
      reason
      slots { id }
    }
    selection { date slot note method hold_seconds }
  }
}
```

```graphql
mutation SaveDeliveryDate($input: KramKitDeliveryDateInput!) {
  setKramKitDeliveryDate(input: $input)
}
```

```json
{
  "input": {
    "cart_id": "MASKED_CART_ID",
    "date": "2027-03-01",
    "slot": "09:00-12:00",
    "note": "Entrée côté jardin"
  }
}
```

The mutation returns `true` on success. For an optional delivery date, repeat it with `date`, `slot` and `note` set to empty strings to clear the draft.

## Verification on a test store

1. Enable delivery dates for an available shipping method and allow optional delivery notes. Create a guest cart and two customer carts in the test store. Add a physical item and save a shipping address and method on each. Run both API reads with the appropriate credentials and compare the eligible dates, time zone and slot IDs.
2. On the same guest cart, save a listed option using REST and read the draft through GraphQL. Clear it using GraphQL and confirm the REST response omits `selection`. Repeat with a customer cart. Check that REST availability sends `Cache-Control: private, no-store`.
3. Try a closed date or an unavailable slot and confirm the API returns a validation error and preserves the existing draft. Change the shipping method and confirm the previous draft disappears. Enable required selection and confirm that clearing the date is rejected.
4. Repeat guest availability and selection with a numeric quote ID, a customer cart's masked ID, an inactive cart, and a valid guest mask in a different store view. Repeat the GraphQL customer operations with the other customer's token. Confirm reads and writes fail, the response contains no selection, and the original cart's store and draft are unchanged.
5. Place an offline test order through native checkout after saving an eligible selection. Verify the order snapshot and clear the fixture using the test store's standard cleanup procedure.
