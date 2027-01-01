# KramKit Delivery Date

> [Guide](https://kramkit.com/extensions/delivery-date/#guide-1.0.0) · [Screenshots](https://kramkit.com/extensions/delivery-date/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/delivery-date/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=delivery-date)

**Version 1.0.0** · Magento Open Source 2.4.9 · Disabled by default

Let shoppers choose a delivery date and time that fits your route, vehicle capacity and preparation schedule.

## What it does

Show the earliest delivery date on product and cart pages. At checkout, apply customer group, item and destination rules. Count stops, shipment weight and handling time across all store views that share a fleet.

With [temporary delivery holds](docs/CheckoutHolds.md) enabled, a shopper can keep the last available opening while paying. Luma displays the time left. Dispatchers can see how much capacity is held by active carts and how much is booked by orders.

Dispatchers can schedule annual closures, open a holiday with shorter hours and simulate a mixed cart before saving changes. The weekly board links directly to dates with conflicting commitments in the next 90 days. Shoppers can download a private calendar event for their appointment. Signed-in customers can move eligible deliveries before a deadline. If a route closes after orders have been placed, dispatchers can review and move up to 25 bookings together. A store using a custom storefront can offer the same customer rescheduling rules through REST and GraphQL.

Before delivery, the store can send a reminder. A guest or signed-in shopper can confirm availability or ask for contact. Dispatchers can track open requests across the fleet and record follow-up on the schedule.

[Email reminders](docs/Reminders.md) · [Customer replies](docs/Reply.md) · [Dispatch follow-up](docs/FollowUp.md)

[Plan delivery changes](docs/Recovery.md) · [How orders are assigned](docs/Allocation.md) · [Customer appointment APIs](docs/OrderApi.md)

[Customer group and item schedules](docs/ServiceRules.md) · [Recurring closures and weekday limits](docs/Recurring.md) · [Upcoming conflicts](docs/Review.md) · [Add to calendar](docs/ShopperCalendar.md)

[Weekly checkout picker](docs/Picker.md) · [Special dates](docs/SpecialDates.md) · [Vehicle weight and handling time](docs/Workload.md)

[Schedule editor](docs/Editor.md) · [Routes and dispatch](docs/Operations.md) · [Estimates](docs/Estimates.md) · [Checkout adapters](docs/Adapters.md) · [Cart APIs](docs/Api.md) · [Packing sheets](docs/Packing.md) · [Change emails](docs/Notifications.md)

[Rollout plan](docs/Plan.md) · [Verification and acceptance](docs/Verification.md) · [Performance and rollout](docs/Performance.md) · [Release notes](CHANGELOG.md)

## Installation and upgrade

Start on a staging store. The tested platform is Magento Open Source 2.4.9 on PHP 8.4 with MySQL 8.4 and database locks. Use a PHP version supported by Magento. Delivery Date depends on KramKit Core and the quote locking services in `magento/module-quote` 101.2.9. Check [Composer requirements](composer.json) and the [test matrix](docs/Verification.md) for your installation.

For a manual installation, install KramKit Core and its dependencies first. Extract the module contents into `app/code/KramKit/DeliveryDate`. Keep only one installation of the module. Run the Magento commands from the store root in a clean build directory.

```sh
php bin/magento module:enable KramKit_DeliveryDate
php bin/magento setup:upgrade
php bin/magento cache:clean config db_ddl
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f --theme Magento/backend --theme Magento/luma en_US
php bin/magento cache:clean
```

Back up the database before upgrading. Replace the module files, apply the same setup steps and confirm `php bin/magento setup:db:status` reports all modules up to date. Version 1.0.0 replaces the delivery date index on `sales_order` with a wider index covering the availability query. The index uses more space and affects writes. Rehearse the change with a recent copy of the sales database, measure the build time and allow a maintenance window. No booking or hold data conversion is required from 0.10.0-beta.1. Follow the [rollout and rollback checks](docs/Performance.md) before enabling delivery dates.

Upgrading from 0.9.0-beta.1 adds the `kramkit_delivery_hold` sales table, a cleanup job and an extension attribute on the payment details response. Apply the schema before serving checkout traffic or restarting cron. Build from empty generated and static asset directories, including the preprocessed view cache. Checkout holds default to off. Existing orders and drafts keep their dates. Earlier drafts acquire a hold only after another eligible save.

Upgrading from 0.8.0-beta.1 adds the `kramkit_delivery_reminder` sales table. Run the schema upgrade before enabling the updated dispatch page or cron. Start from a clean build without generated classes or metadata from the previous version. Reminders default to off. Existing bookings are eligible when the store enables reminders and their send day arrives. Check the volume, sender, storefront HTTPS URLs and cron on a test store before enabling live delivery.

The 0.7 to 0.8 upgrade needs no database migration. Clear the configuration cache before compiling to refresh REST service bindings and plugins. Review the staff roles with both schedule and rescheduling access. The existing customer change setting also controls API writes. The customer can read their own recorded appointment even when changes are disabled.

Upgrading from 0.6.0-beta.1 requires no new database columns. Customer group and item schedules and weekday limits start empty. Existing dated closures stay in place. Rebuild generated code, deploy the current assets and review open carts after changing service rules. New or edited restrictions can invalidate an earlier choice. The upgrade from 0.5.0-beta.1 adds two nullable sales order fields. Keep the database schema cache current on every application node. A stale table description can prevent Magento from storing new order fields. Order placement using workload rules pauses when the measurements cannot be stored.

Existing bookings keep their dates. Vehicle and service limits are off by default. Before enabling these limits for shoppers, follow the [measurement procedure](docs/Workload.md) for upcoming orders in the fleet. For upgrades from 0.1.0-alpha.1, also review the change history schema, dispatch permissions, rescheduling and notification controls.

Include the active storefront theme in static deployment. Use a clean build directory when upgrading. Deploy matching generated classes, static files and integrity hashes together. After installation, keep scheduling off until you have reviewed the preview and completed a test checkout.

For an unbundled Luma deployment, verify the deployed RequireJS configuration, mixins and integrity hashes before opening checkout. For a Composer installation, substitute `vendor/kramkit/module-delivery-date` for the module directory.

```sh
php app/code/KramKit/DeliveryDate/Test/Integration/VerifyLumaAssets.php Magento/luma en_US
```

A failed check can mean that a deployment refreshed scripts without refreshing integrity metadata. Rebuild and deploy the theme files together and repeat the check. Keep integrity enforcement enabled.

## Configuration

Open **Stores → Configuration → Sales → KramKit Delivery Date** and select a store view. Start with one shipping method and optional dates. Choose the open weekdays, preparation time, capacity and delivery windows. Leave the windows blank for date-only delivery.

| Setting | Example | Meaning |
| --- | --- | --- |
| Shipping Methods | `flatrate_flatrate` | Use exact carrier and method codes joined by an underscore. Separate multiple codes with commas. A blank field covers all methods. |
| Require Delivery Date | Yes | Blocks covered shoppers until a valid date and any required window are chosen. With No, an unscheduled order consumes no delivery capacity. |
| Allow Delivery Note | Yes | Permit up to 250 plain-text characters with a date. |
| Delivery Weekdays | Monday to Friday | Open weekdays count toward preparation even when all windows are sold out. |
| Blackout Dates | `2027-01-01, 2027-04-02..2027-04-05` | Exclude single dates or inclusive ranges from preparation and delivery. Dates can also be on separate lines. |
| Weekday stop limits | Eight stops every Saturday | Override the daily limit for a weekday. A specific date with its own limit takes priority. |
| Special Dates | January 3, 2027 | Open a Sunday with six stops across two custom windows. Blackouts still take precedence. |
| Lead Time | `1` | Count one open preparation day before delivery. Zero allows today when the cutoff and windows permit. |
| Checkout Hold Minutes | `0` | The calendar owner can set 1 to 30 minutes for limited choices. Use [two test carts](docs/CheckoutHolds.md) before rollout. |
| Booking Horizon | `21` | Show 21 calendar dates starting today, including unavailable dates. |
| Daily Cutoff | `14:00` | At this store-local time on an open day, add one more preparation day. Blank disables the cutoff. |
| Daily Capacity | `12` | All eligible shipping methods in this store view share this limit. Zero means unlimited. |

For date-only delivery, leave **Delivery Windows** empty. Otherwise use the weekly editor or enter one window per line in text mode. For example, offer eight morning stops on every open day and six afternoon stops from Monday through Thursday.

```text
09:00-12:00|8
14:00-17:00|6|1,2,3,4
```

The first field is the same-day window in 24-hour time. The second is an optional order limit, with zero meaning unlimited. The last field lists ISO weekdays from Monday (1) to Sunday (7). Use `14:00-17:00||5` for an unlimited Friday window. Intersecting windows on the same active weekday are invalid. The daily limit still applies. If eight morning stops are booked, only four afternoon stops remain in this example.

With Monday to Friday open and a one-day lead, an order placed on Friday before the cutoff can arrive on Monday. At the cutoff the earliest day becomes Tuesday. If Monday is a holiday it becomes Wednesday. A weekend order starts preparation on the next open day.

## First run

Choose **Preview schedule** and check that the first open day is correct. Place one test order, compare its date and time on the confirmation page and under **Sales → Delivery Schedule**, then check the remaining capacity in a second cart.

## Verification

In **Schedule Preview**, choose **Preview schedule** to start the calculation. Select **Test a delivery for a customer group, route and cart**. Choose the group, enter a method such as `flatrate_flatrate`, and add the destination and one physical SKU per unit. Check the first eligible date and working days, then change the group or add a second item. The preview flags incompatible weekday or window rules. Enter shipment weight separately when using [workload limits](docs/Workload.md). See the [editor guide](docs/Editor.md) for store scope and capacity details.

## Preview and dispatch

Use the store view code and full shipping method. The first command uses the current time. The second simulates a clock instant with an explicit offset while still reading current bookings.

```sh
php bin/magento kramkit:delivery:preview --store=default --method=flatrate_flatrate
php bin/magento kramkit:delivery:preview --store=default --method=flatrate_flatrate --at=2027-01-08T14:00:00+01:00
```

With workload rules enabled, try an example shipment in the selected store’s Magento weight unit. The command accepts a total weight and a total handling time in whole minutes.

```sh
php bin/magento kramkit:delivery:preview --store=default --method=flatrate_flatrate --weight=2 --minutes=30
```

Add `--group` to model an existing customer group ID. The default of `0` simulates a guest. Repeat `--sku` for additional items.

```sh
php bin/magento kramkit:delivery:preview --store=default --method=flatrate_flatrate --group=2 --country=US --postcode=78701 --sku=FRESH-CAKE
```

The preview reports the store clock, each unavailable reason, used daily capacity and remaining bookable windows. It checks the configured method filter. Magento determines whether that shipping rate is offered to a particular address. Choose a horizon that leaves bookable dates after closures and preparation.

In **Sales → Delivery Schedule**, the weekly view highlights dates needing attention. Open [Upcoming conflicts](docs/Review.md) to review existing deliveries on closed dates or over capacity. Select a day to see booked stops, remaining weight and service time by window and the orders on each route. Use [Plan delivery changes](docs/Recovery.md) to search for alternatives for up to 25 orders from that day. Review all destinations before applying the plan. See [dispatch and booking changes](docs/Operations.md) for permissions and export options.

Under **Sales → Orders → Columns**, enable **Delivery Date** and **Delivery Window**. Filter by the local date in `YYYY-MM-DD` format. Open an order to see its recorded time zone and note. The customer order view and the standard order confirmation items block use the same snapshot. The checkout success page shows the date, window and time zone while keeping instructions private. [Add to calendar](docs/ShopperCalendar.md) downloads the current appointment as a private event. A guest needs the original checkout session within 15 minutes. Signed-in customers can download again from their own order view. A custom email template must include the native order items block for these details to appear.

## Before delivery

Enable [Email Delivery Reminders](docs/Reminders.md) independently for each participating store view. Start with the read-only count for a future local date. The preview sends no email and lists no customer information.

```sh
php bin/magento kramkit:delivery:reminders --store=default --date=2027-01-08
```

A single-use code lets a shopper respond without signing in. An answer never changes a reservation. Use **Upcoming delivery help requests** on the schedule to find shoppers who asked for assistance. Record contact after following up through the store's usual channel.

## How bookings work

- The shipping step displays the first available choice and lets the shopper decide. A time window disappears when it starts. Windows with missing clock endpoints during a daylight-saving gap are skipped. A repeated clock time uses its first occurrence.
- The shipping-information request sends `kramkit_delivery_date`, `kramkit_delivery_slot` and `kramkit_delivery_note` under `addressInformation.extension_attributes`. Send an ISO date, the exact window ID such as `09:00-12:00`, and plain text. An optional blank choice uses three empty strings.
- Saving shipping information validates availability and stores an encrypted cart draft scoped to store, time zone and shipping method. By default, capacity stays open until placement. An enabled checkout hold temporarily consumes the applicable delivery capacity. Refresh a stale selection at shipping.
- Order placement checks the schedule again before payment. Limited schedules use a Magento lock per calendar owner and delivery date through the order save. A lock timeout returns a retry message after five seconds. All checkout workers must share a functioning lock backend and see committed orders on the sales connection.
- A non-canceled order consumes one stop, including pending and refunded orders. Canceling an order frees its stop and associated workload. A move retains the recorded workload even if handling rules have changed. A failed payment can leave a temporary hold in place until expiry. Confirmation clears the cart draft and its hold.
- Order dates, time zones, windows and notes are stored as ordinary sales fields. Notes appear in order details and emails. Avoid access codes, payment data or other sensitive information. Review retention and email access before enabling notes.

## Compatibility and limitations

Delivery Date targets single-address physical carts. Standard Luma checkout includes a shipping picker. KramKit Checkout uses a review selector. Hyvä Checkout uses a Magewire component with an explicit save action. Headless clients can read and save choices using the cart APIs. Signed-in shoppers can also use the [customer appointment APIs](docs/OrderApi.md) for their own placed orders. Validate every active checkout, payment method and theme before requiring delivery dates. A required date blocks clients that submit a covered order without a valid choice.

Virtual carts, multishipping and Admin order creation do not participate. This build schedules one stop per order. It does not price premium windows, split capacity across shipments, guarantee carrier transit, or manage pickup location inventory. The packing sheet is a separate printable order document. Magento's native shipment PDF stays unchanged.

To stop taking new selections, set **Enabled** to No and refresh the configuration cache. Keep the module installed to retain historical order displays. Back up order data before any schema removal. If a release rollback is needed, preserve change history and reminder responses and reconcile future bookings, open requests and pending emails before reverting application files.
