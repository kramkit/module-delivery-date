# Customer delivery appointments

A signed-in customer can read and reschedule an appointment on their own order within the store view where the order was placed. For changes, enable **Allow Customer Rescheduling** and check the [change deadline and order requirements](Operations.md). Use a Magento customer access token. The request's store view and the authenticated customer determine access.

The appointment includes the store-local `date` (`YYYY-MM-DD`), `slot` (`HH:MM-HH:MM`, or an empty string for date-only delivery), IANA `timezone`, numeric `revision`, and `can_reschedule`. A customer can read their appointment after it becomes ineligible for changes. The options response contains the appointment revision, timezone, and any alternative bookable dates and slots. An empty `days` array means a change is unavailable or there are no alternatives.

To reschedule, pass the revision from the options response, a date, a slot from that date, and a plain-text reason of up to 250 characters. Omit the slot or send an empty string for a date-only option. The server rechecks eligibility, revision, and capacity when saving. On a revision conflict, reload the appointment and its options before submitting a new choice.

## REST

Use `Authorization: Bearer <customer_token>` and the originating store code in the REST URL. The order ID is the Magento sales order entity ID. These examples use entity ID `44` and store code `en_us`.

| Method | URL | Result |
| --- | --- | --- |
| GET | `/rest/en_us/V1/orders/mine/44/kramkit-delivery-appointment` | Current appointment |
| GET | `/rest/en_us/V1/orders/mine/44/kramkit-delivery-appointment/options` | Alternative dates and slots |
| PUT | `/rest/en_us/V1/orders/mine/44/kramkit-delivery-appointment` | Saved appointment with updated revision |

Send the PUT body as JSON. Use the integer revision from the latest options response. Fractional numbers and quoted revision values are rejected.

```json
{
  "revision": 3,
  "date": "2030-10-12",
  "slot": "09:00-10:00",
  "reason": "Please deliver after our move."
}
```

An unavailable date or invalid reason returns HTTP 400. A stale revision on an eligible booking returns HTTP 409. For an authenticated customer, missing appointments, guest orders, another customer's orders and orders outside the current store view all return HTTP 404. Magento may reject the request earlier with HTTP 401 when a token is missing or belongs to another website. The endpoints send `Cache-Control: private, no-store`.

## GraphQL

Use the customer bearer token, the `Store` header for the originating store, and the `CustomerOrder.id` from Magento's `customer.orders` query.

```graphql
query Appointment($orderId: ID!) {
  kramkitDeliveryAppointment(order_id: $orderId) {
    date
    slot
    timezone
    revision
    can_reschedule
  }
  kramkitDeliveryAppointmentOptions(order_id: $orderId) {
    timezone
    revision
    days {
      date
      slots { id }
    }
  }
}
```

```graphql
mutation ChangeAppointment($input: KramKitDeliveryAppointmentInput!) {
  rescheduleKramKitDeliveryAppointment(input: $input) {
    date
    slot
    timezone
    revision
    can_reschedule
  }
}
```

Example mutation variables for Magento order UID `NDQ=`.

```json
{
  "input": {
    "order_id": "NDQ=",
    "revision": 3,
    "date": "2030-10-12",
    "slot": "09:00-10:00",
    "reason": "Please deliver after our move."
  }
}
```

The appointment queries are non-cacheable. An inaccessible appointment produces a `graphql-no-such-entity` error. A stale revision produces a `graphql-input` error asking the customer to reload the order.
