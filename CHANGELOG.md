# Release notes

## 1.0.0

Shoppers can reserve an available delivery window while they pay. Dispatchers can preview schedule changes and review busy days in pages of 50 orders. See the [test matrix](docs/Verification.md) and [upgrade and performance guide](docs/Performance.md). Run the schema upgrade and redeploy generated code and theme assets together.

- Check deployed Luma checkout files and their integrity metadata with the read-only `VerifyLumaAssets.php` command.
- Keep the estimate near the purchase controls on the default Hyvä product page.
- Check one delivery date when validating a selection. Start estimates with a short date range and search the remaining calendar only when needed.
- Cover the capacity query with a wider sales order index. Retain live checks for active holds and committed orders.
- Skip the estimate script when the widget is unavailable. Consolidate checkout address edits and ignore superseded replies.
- Start the Admin calendar preview on request. Refresh it after relevant schedule and sample changes.
- Show 50 dispatch orders per page with whole-day totals and full calendar exports. Batch selection stays on one page.
- Add a read-only CLI measurement for an active test cart.

## 0.10.0-beta.1

Local beta for Magento Open Source 2.4.9. [Upgrade the database](README.md) and refresh generated code and static assets before enabling [checkout holds](docs/CheckoutHolds.md).

- Let a calendar owner hold a limited choice for 1 to 30 minutes during checkout. The feature is off by default.
- Share held stops, vehicle weight and handling time across participating store views. Changing the saved window before expiry retains the original deadline.
- Show the time left at payment in Luma and expose remaining seconds to REST and GraphQL carts. Recheck capacity before payment and release expired capacity independently of cron.
- Distinguish held capacity from booked stops in the schedule and preview. Protect active holds during both single and batch rescheduling.
- Add read-only integration checks for the active hold and its removal on conversion.

## 0.9.0-beta.1

Local beta for Magento Open Source 2.4.9. Adds the `kramkit_delivery_reminder` sales table. Follow the [upgrade steps](README.md) before enabling reminders.

- Preview reminder counts for a future delivery date without sending messages. Identify bookings on closed days or removed windows.
- Enable timed delivery reminders independently by store view. Use the original appointment time zone and the store's transactional email sender.
- Let guests and account holders confirm availability or request contact through a single-use reply code. No order information is exposed on the public page.
- Review open requests for the next 90 days and record staff follow-up in the shared dispatch schedule. A reply never moves an order.

## 0.8.0-beta.1

Local beta for Magento Open Source 2.4.9. No schema change from 0.7.0-beta.1. Clear the configuration cache before dependency injection compilation and deploy updated Admin assets. See [installation and upgrade](README.md).

- Select up to 25 deliveries on one day. Preview alternative dates across the fleet, prefer existing windows or search for the earliest options. Widen the date range without selecting the orders again.
- Block incomplete proposals. Apply a reviewed plan in a single transaction with ordered date locks, revision checks, workload revalidation, order history, grid updates and per-store notifications.
- Let signed-in customers view their store-specific delivery appointment, retrieve alternatives and request a change through REST or GraphQL. Check the original revision under the order lock and reject stale changes.

## 0.7.0-beta.1

Local beta for Magento Open Source 2.4.9. No database schema changes from 0.6.0-beta.1. Follow the [upgrade steps](README.md) to rebuild classes and assets.

- Limit delivery by customer group, item SKU or prefix, route, weekday, window start, lead time and cutoff. Check that all physical items can travel together.
- Schedule annual closures including year-end ranges and set weekday stop limits. One-off dates can override those limits.
- Try a shipping method, destination, customer group and mixed cart against unsaved settings. Preview handling time and identify conflicting service rules before saving.
- Review upcoming timetable and capacity conflicts in one list covering the next 90 days. Open an affected date to inspect bookings.
- Download an individual delivery appointment as a private calendar event from confirmation or a signed-in order. Updated downloads preserve the event identifier across rescheduling.
- Combine older empty and null date-only window values in stop, weight and handling totals.

## 0.6.0-beta.1

Local beta for Magento Open Source 2.4.9. Follow the [upgrade steps](README.md) and [measurement procedure](docs/Workload.md) before enabling vehicle limits on an existing calendar.

- Browse a week of dates in standard checkout, jump to another week or choose the earliest available window with the keyboard.
- Open a normally closed day, shorten delivery hours, change a daily limit or offer date-only delivery on a single date.
- Check simple-product quantities and cart estimates on Luma and Hyvä Theme.
- Limit stops, weight and handling minutes by fleet, day and window. Freeze measurements at placement and protect concurrent submissions through the final order save.
- Simulate weight and time against draft settings. Flag excess or unmeasured bookings over the next 90 days. Review the dispatch week, with remaining capacity and measurements for each delivery.
- Recover older bookings with `kramkit:delivery:measure`. The command previews changes unless `--apply` is supplied. The sales order schema now includes two nullable workload fields.

## 0.5.0-beta.1

Local beta for Magento Open Source 2.4.9. The [upgrade guide](README.md) describes the additional schema and permissions.

- Build weekly windows and holiday closures visually. Preview unsaved changes and see the impact on existing orders.
- Share a calendar and booking limits across store views. Apply method, postcode, country, weekday, cutoff and SKU rules.
- Show estimated delivery dates before checkout and the saved appointment on the success page. Offer one selector in KramKit Checkout and save a selection in Hyvä Checkout.
- Read and save cart choices through REST and GraphQL for guests and signed-in shoppers.
- Review daily capacity, export calendar events and print packing sheets.
- Move an unshipped booking through the customer account or Admin order page, with deadlines, history and optional email confirmations.

## 0.1.0-alpha.1

Initial development build for isolated Magento Open Source testing.

- Added store-scoped delivery schedules, holidays, working-day preparation, daily cutoffs and optional time windows.
- Added the Luma shipping picker, payment review summary and plain-text delivery instructions.
- Added server checks at shipping and order placement, serialized booking for limited days, cancellation reuse and cleanup of submitted cart drafts.
- Added order details for customers and staff, optional grid columns, order confirmation details and a read-only schedule preview.

See [verification](docs/Verification.md) for tested scenarios and remaining acceptance work.
