# Temporary delivery holds

A shopper can reach payment just as another shopper takes the last opening. An optional checkout hold gives the first cart that saves a valid choice time to pay. It protects delivery capacity. Product stock and payment authorization follow the store's usual rules.

## Configure a pilot

1. Upgrade the database and rebuild Magento as described in the [installation guide](../README.md). Check that all checkout workers share a lock backend, a consistent sales connection and synchronized clocks.
2. Open **Stores → Configuration → Sales → KramKit Delivery Date → Routes, capacity and order changes**. Select the [calendar owner](Operations.md) for the participating stores.
3. Set **Checkout Hold Minutes** to a whole number from `1` through `30`. The default `0` leaves holds off. Start with a short period on one limited service. Review how long payments actually take and how often shoppers abandon a held window.
4. Refresh the configuration cache. Use two test carts with eligible physical products. Give one upcoming window a single remaining stop. Save that window in one cart and refresh the other. The first cart should still see its own choice. The second should regain access when the hold expires or the first shopper saves another choice.

A date-only service can use a daily stop, weight or handling limit. A timed delivery can also use limits for its window. An unlimited choice needs no hold. Separate fleets retain independent capacity.

## What happens at checkout

| Action | Result |
| --- | --- |
| View a product estimate, open a picker or request availability | No capacity is taken. |
| Save an eligible limited choice | One cart holds one stop and the applicable weight and handling minutes. Each linked store sees the reduced capacity. |
| Reload payment or read the cart API | The current deadline stays in place. The timer appears only for a matching saved choice and measured demand. |
| Save another eligible limited choice before expiry | The hold moves to the new date or window with the original deadline. A shorter configured interval can reduce the deadline on save. |
| Clear an optional choice and save, or save native shipping with an ineligible method | The cart gives up its hold. |
| Fail payment before an order exists | The active hold can be used for another attempt until its deadline. |
| Reach the deadline | Capacity becomes available immediately. The draft may still be valid. A new explicit save can acquire another hold if the choice remains available. |
| Place the order | Magento checks the latest schedule and cart under the shared date lock. A committed order replaces the hold. Cancellation releases its capacity. |

A hold cannot override a cutoff, a closure, changed items, a new address or a different shipping method. A cart merge, direct cart edit or an integration that bypasses the supported save paths can leave the original hold until timeout. Always save a revised choice after such changes. An ineligible or full selection needs to be refreshed. Checkout never substitutes a different appointment.

Standard Luma checkout shows the time left on the payment step. The countdown resumes from server data on reload. After expiry the shopper can try to place the order or use **Return to shipping** to select a different opening. The displayed time is advisory. The server decides availability.

[KramKit Checkout and Hyvä Checkout](Adapters.md) save through their own adapters. Their save points differ from Luma. Custom storefronts can use [the cart API](Api.md) to display the time left. Show a countdown only for a positive server value. Avoid refreshing by repeatedly saving the same option.

## Operations

The [schedule](Operations.md) shows holds alongside booked stops. Remaining weight and handling capacity include holds. Refresh the page to see changes. A held cart has no delivery order, packing sheet, reminder, calendar export or conflict record. The schedule preview accounts for held capacity when showing availability and compares timetable changes against actual orders. Both individual moves and [batch recovery](Recovery.md) recheck available capacity.

Each constrained availability request adds one grouped sales read for the requested period when holds are enabled. The checkout selection can also require a single expiry lookup. The `kramkit_delivery_hold` table uses the internal quote ID, store view, local date and window, applicable workload and UTC expiry. It stores no address, email, instructions or payment data. The default cron group runs `kramkit_delivery_date_purge_holds` every minute, deleting up to 500 expired rows per run. Expired rows are excluded even if cron is delayed.

Use the same traffic controls as for cart creation and shipping writes. The limit is per cart. A shopper with several carts can temporarily consume several stops. Keep the duration short and monitor abandoned carts before increasing it. Test third-party payment redirects, delayed callbacks and restored quotes in a sandbox. The local pilot used a single database for sales and checkout.

To stop issuing and counting holds, set **Checkout Hold Minutes** to `0` and refresh configuration. Allow the previous interval to elapse before re-enabling if old holds should stay inactive. To roll back, pause checkout writes, allow outstanding holds to drain, retain all order data, restore matching module files and rebuild generated code and static assets.

## Verify a staging cart

After saving a limited choice, run this read-only check from the test Magento root. Use the internal quote ID of a synthetic active cart, its date and its window. Use `-` for date-only delivery. Keep other writes to the test interval paused during the comparison.

```sh
php app/code/KramKit/DeliveryDate/Test/Integration/VerifyHold.php 123 2027-01-12 09:00-12:00
```

The check compares the shopper's active selection, the scheduled totals with and without this cart and the dispatch counts. After checkout, use [the order verifier](Verification.md) to check the committed order and hold cleanup.
