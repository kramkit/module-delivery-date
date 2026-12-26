# Verification and acceptance

## 1.0.0 installed store checks

The module was installed on a second Magento Open Source 2.4.9 development store with nginx, PHP-FPM 8.4, MySQL 8.4 and Magento database locks. Two store views used a 28-day calendar for Flat Rate, one working day of preparation, a limit of eight stops per day and four per window. Vehicle weight, handling time and 15-minute holds were enabled. Tests used synthetic shoppers and offline payments with outgoing mail disabled.

- An initial Luma checkout stalled because the integrity entry for the generated RequireJS configuration was stale. Static deployment and cache refresh restored checkout without disabling integrity checks. The new [asset check](#verify-the-deployed-checkout) accepted the deployed files and rejected a deliberately changed copy.
- On Luma a guest chose a date and window by keyboard. The payment screen showed the time left on the hold. The success page confirmed 2 January 2027, 09:00–12:00 in Europe/Kyiv. The order retained the accented delivery note.
- On Hyvä Checkout 1.3.16 the guest saved 3 January 2027, 14:00–17:00 and reached the payment step. The browser connection timed out before dispatching the final click. After confirming that no order existed, the default Hyvä order service completed the same cart with its saved offline payment method. Exactly one order was created. The earlier isolated browser check below covered the confirmation screen.
- A required blank selection was rejected. Cart REST and GraphQL returned the same calendar and a live reservation with non-cacheable responses. The KramKit Checkout review and payment services accepted a final window change, saved the updated appointment and removed the hold.
- A preview of a longer lead time moved the first offered date by one day without changing saved settings. Both store views showed the same order in the shared dispatch schedule. See [installed store measurements](Performance.md#installed-store-comparison) for calculation and API timings.

All three orders passed the order, grid, cleared cart, hold removal, history, dispatch, packing and capacity checks. No checkout holds remained. Scheduling was returned to optional and the prior mail settings were restored.

## 1.0.0 isolated acceptance record

On 26 December 2026 the local package was tested on isolated copies of Magento Open Source 2.4.9 with PHP 8.4.18, KramKit Core 0.1.0, MySQL 8.4.8 and Magento database locks. Two store views shared a delivery calendar. New test carts and orders used synthetic data. Outgoing mail was disabled. Payment used the offline Check / Money order method. See [performance and rollout](Performance.md) for the workload, service and HTTP distributions and upgrade precautions.

| Check | Observed result |
| --- | --- |
| Clean install | A separate Magento database began with no Delivery Date order columns. Schema installation added seven order fields, the covering index and an empty hold table. Magento reported the schema up to date. With scheduling disabled or the estimate method blank, a product response had no estimate markup or script. Enabling both produced exactly one widget and script. |
| Upgrade and code rollback | Created an order and a held cart on 0.10.0-beta.1. Applied the new schema. Rehearsed the previous code against the wider index, checked the original order and held cart, and placed a new order. Restored 1.0.0 and converted the preserved cart. No database restoration was needed. |
| Compilation and assets | Dependency injection compilation and `en_US` static deployment succeeded for Magento backend, Luma and Hyvä default. All 42 deployed module asset copies matched the source. |
| Luma browser | Product and cart estimates matched. A guest selected 27 December, 09:00–12:00 using the keyboard. The payment page displayed the remaining hold time. The success page confirmed the selected date, time and Europe/Kyiv zone. |
| Hyvä browser | Hyvä Checkout 1.3.16 accepted a saved selection for 27 December, 14:00–17:00. Guest checkout confirmed the same date, window and zone. After both orders, the morning stop was taken and the afternoon had 15 minutes left for a 20-minute shipment. A fresh product estimate returned 28 December. Following a layout correction, one estimate appeared near Add to Cart and neither theme logged a new Delivery Date layout warning. |
| KramKit Checkout | A guest passed the 0.6.2 review and payment services with an updated window. The order held the submitted afternoon window in place of the morning draft. This check ran through Magento services. |
| Registered shopper | Created a customer order through Magento services. The owner changed the window, increasing the appointment revision once. Retrying with the old revision preserved the new appointment. |
| Simultaneous holds | Two PHP workers saved choices from different stores against the same fleet. Each of four scenarios ran 100 paired saves. The last window stop, service minutes, date-only capacity and weight each produced exactly one successful save and one matching hold per pair. |
| Payment interruption | An injected exception at payment placement left no order, preserved the active cart and original hold expiry, released the date lock and kept a competitor out. A fresh process retried successfully, creating one order and removing its hold. |
| Async grid and cron | A committed order consumed the last stop before the asynchronous sales grid caught up. Grid refresh preserved its delivery. Two cleanup runs removed 500 then one of 501 expired holds, retaining a live hold. With reminders disabled, the workers created no reminders. |
| Admin browser | The configuration page waited for **Preview schedule**. Editing lead time from one to two days moved the first date from 27 to 28 December without a save. An overloaded route showed the same stop, weight and time totals on pages 1–50 and 51–91. Service checks confirmed a high page number was clamped, the ordered pages had no gaps or duplicates and full-day reminder totals and export data matched. |
| Regression tests | 556 PHP tests with 2,705 assertions and 53 JavaScript tests passed. The optimized calendar agreed with the previous implementation across 31,178 date, time zone and preparation comparisons. |

The final order check compared nine conversions across the order repository, sales grid, cleared quote and hold, change history, dispatch board, packing sheet and capacity totals. All nine passed.

### Before public rollout

The tested scope covers Magento Open Source 2.4.9, MySQL 8.4, database locks and offline payments. Verify each target theme, shipping method, payment provider and checkout with the store's own data distribution, peak traffic and session/cache configuration. Exercise declined, delayed and repeated provider callbacks in a sandbox. Confirm email handoff, keyboard and screen-reader use, mobile layout and dispatcher tasks on the merchant's installation. No live payment, production traffic or merchant usability study is included.

## Verify the deployed checkout

For a standard unbundled Luma deployment on Magento Open Source 2.4.9, run the following from the Magento root. Use the installed module path and the exact deployed theme and locale.

```sh
php app/code/KramKit/DeliveryDate/Test/Integration/VerifyLumaAssets.php Magento/luma en_US
```

This read-only check verifies three enabled mixins and the deployed SHA-256 entries for their scripts and the RequireJS configuration. A mismatch can leave checkout loading indefinitely. Deploy the current static files with their integrity manifest and clear Magento caches. Repeat the check and complete a test order. For a CDN, check the delivered files as well. The command reads local files only. Use the storefront's own build checks for custom bundles or other loaders.

## Repeat the automated checks

From the Magento root, with this module installed under `app/code/KramKit/DeliveryDate` and development dependencies available, run the following. The unit suite uses PHPUnit attributes. The browser model tests use Node's built-in test runner and require no package installation.

```sh
module=app/code/KramKit/DeliveryDate
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap "$module/Test/bootstrap.php" "$module/Test/Unit"
node --test "$module"/Test/Frontend/*.test.js
```

For an external module working directory, set `MAGENTO_ROOT` to the Magento root before starting PHPUnit. The test bootstrap loads the module's local source first.

## Repeat the booking checks

Use an isolated test store, synthetic data, disabled outbound mail and an offline payment method. Do not use a production inventory pool or real payment gateway.

1. Set **Checkout Hold Minutes** to `0` for this order-placement exercise. Set the selected store view to require delivery on `flatrate_flatrate`. Enable every weekday, one working day of lead time, a ten-day horizon, no cutoff and a daily limit of two.
2. Use morning window `09:00-12:00|1` and afternoon window `14:00-17:00|2`. Choose an empty future day. Check that a different store view remains unaffected.
3. In separate guest sessions add a physical product and select the same morning appointment. Verify that saving shipping information does not change the preview's booking count.
4. Submit the two carts concurrently using independent clients. Expect one order, one actionable rejection and one active cart. Check the primary order table and the diagnostic preview. Do not rely on an asynchronously refreshed grid to decide availability.
5. Cancel the successful test order. Retry the active cart. Expect the morning appointment to be available again. With that new booking in place, repeat the race in the afternoon. The daily limit must prevail even though the window has spare capacity.
6. Repeat on another date with a registered customer. Remove all windows and check a date-only order. Try a changed method, an old time, a closure, a missing required date and a note exceeding 250 characters.
7. Inspect the sales grid, order snapshots, customer order page and confirmation block. Run the read-only verifier below after the grid has refreshed. It also checks the change history, dispatch board, calendar revision and packing sheet. For a canceled order it checks that the board omits the booking. Replace the sample entity ID, local date, window and time zone. Use `-` for a date-only order.
8. Remove the disposable store and its fixtures after the exercise.

```sh
php app/code/KramKit/DeliveryDate/Test/Integration/VerifyOrder.php 42 2027-01-11 09:00-12:00 Europe/Paris
```

## Repeat the hold checks

Enable [checkout holds](CheckoutHolds.md) on the calendar owner. With a one-minute setting, use a new day and the two test sessions from the booking exercise. Save shipping in one cart. Verify its countdown and run the active hold verifier before expiry. The second cart should be unable to save the same final stop. Edit the first choice, compare the deadline and refresh the second cart. Wait for expiry without starting cron and retry. Repeat once with a signed-in customer and a date-only service.

For concurrency checks, use independent workers on the same lock backend and two stores sharing one calendar. Give each worker an active cart with a saved shipping method. Simultaneously submit the same choice to both [cart APIs](Api.md). Require one success and one availability error. Compare the stored hold with the winner. Clear the optional choice on each cart before repeating. Isolate each resource in the matrix above by leaving sufficient room on the other limits.

For the next release, repeat the acceptance checks under representative load and record concurrent limits, payment duration, failures and observed lock wait times.
