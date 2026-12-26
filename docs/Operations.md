# From route setup to dispatch

## Share a calendar

Choose one store view for each vehicle pool. Leave **Calendar Owner** empty in that view. At store view scope, enter its code in **Calendar Owner** on every other view that uses the pool. Use the same Magento time zone throughout. Direct links only. An owner with dependent views must stay independent.

The owner defines open weekdays, closures, preparation time, cutoff, horizon, windows and limits. Each member keeps its own shipping method filter, destination and product rules, note policy, required selection, estimates, change deadline and email settings. An order consumes one stop on its delivery date. The capacity query includes non-canceled orders from inactive members. The locking key combines owner ID and local date, so two sites competing for the same route use the same lock.

Make membership changes during a quiet period. Current membership determines where existing commitments count. Review future dates for both calendars before a transfer, especially where the same window ID has different limits. Keep the original time zone and window IDs until outstanding orders have been reviewed. Changing configuration never sends a replacement appointment to the shopper.

The owner also controls [annual closures and weekday capacity](Recurring.md). Each member uses its own [group and item restrictions](ServiceRules.md). The selected customer's group determines their options at checkout. Rescheduling uses the group recorded on the order.

## Apply a route and preparation rules

In **Routes, capacity and order changes**, put the most specific lines first under **Delivery Routes**. This example sends one postcode area on Monday, Wednesday and Friday mornings. Other US destinations on the same method have a minimum lead of one working day.

```text
flatrate_flatrate|US|78|2|1,3,5|09:00|12:00
flatrate_flatrate|US|*|1
```

| Position | Meaning |
| --- | --- |
| 1 | Full shipping method code, or `*` for any eligible method |
| 2 | Two-letter country code, or `*` |
| 3 | Postcode prefix, or `*`. Matching ignores case, spaces and hyphens. |
| 4 | Minimum working days from 0 through 90 |
| 5 | Optional comma-separated ISO weekdays (Monday is 1), or `*` |
| 6 | Optional comma-separated window start times in `HH:MM`, or `*` |
| 7 | Optional local cutoff in `HH:MM`, or `*` |

The first matching line applies. With no match, the base timetable and product preparation still apply. Use Magento shipping rates to restrict service territory. The route intersects the available days and window start times. A 09:00 restriction with no 09:00 base window produces no selectable window. A route cutoff can move the base cutoff earlier. It cannot extend it.

Under **Product Preparation**, enter a case-sensitive SKU or a prefix ending in `*` followed by its minimum working days.

```text
SOFA-*|4
TABLE-10|2
```

The cart uses the largest minimum across physical items, the route and the base schedule. Preparation uses the owner's open days even when the final route delivers on fewer days. A holiday delays preparation. A full day still counts toward preparation. Both rule lists accept up to 500 lines each.

For a mixed cart, repeat the SKU option on the CLI. Pass `--group=2` to test customer group 2, or omit it for a guest. The example uses a hypothetical store code and shipping method. The command reads bookings and simulates availability without consuming a stop.

```sh
php bin/magento kramkit:delivery:preview --store=default --method=flatrate_flatrate --country=US --postcode=78701 --sku=SOFA-2 --sku=TABLE-10
```

With [vehicle and service limits](Workload.md), add `--weight` for the entire shipment in the selected store’s Magento unit. The CLI applies the base time plus per-item minutes for each `--sku` occurrence. Repeat the SKU once per unit or supply the total with `--minutes`. Without a weight it models a zero-weight delivery. Output uses the calendar owner’s weight unit. The remaining count is measured in stops.

```sh
php bin/magento kramkit:delivery:preview --store=default --method=flatrate_flatrate --weight=55.5 --sku=SOFA-2 --sku=SOFA-2
```

Use the [calendar preview](Editor.md) for unsaved timetable and load changes and the CLI for the effective saved rules. See [estimated dates](Estimates.md) for the product and cart widgets.

## Plan today's deliveries

Grant dispatch staff Magento order viewing and **View Delivery Schedule**. In **Sales → Delivery Schedule**, select a view and date. The board combines bookings across its fleet, shows usage by window, identifies appointments outside the current timetable, and links to the order and [packing sheet](Packing.md). Use Previous day and Next day to review adjacent runs. Canceled orders drop out of the count.

A busy day shows 50 orders per page. Use **Next orders** or **Previous orders** to move through the list for the same store and date. Capacity, reminders, follow-up totals and the calendar export cover the full day. Select up to 25 orders on the current page for a batch change. Finish your review before changing pages because the selection clears when you leave the page.

Open [Upcoming conflicts](Review.md) to find booked closures, removed windows and overloads across the next 90 days. The week runs Monday through Sunday. Choose a date to review the day's commitments. A warning can indicate a booking outside the active timetable, a reduced limit below current use or an unmeasured booking. The day and window panels show stops, weight and handling minutes. Each limit applies independently. A full weight allowance can block a delivery while the day still has several stops left.

The board withholds remaining weight and time when an order lacks measurements. Use the [measurement procedure](Workload.md) to review and fill these gaps. Existing measurements remain fixed when handling settings change. The board separates committed orders from [temporary checkout holds](CheckoutHolds.md). Holds reduce the remaining stop and workload allowances. Reload to refresh the counts. Only committed orders appear in delivery lists and exports. A shopper’s actual choices also depend on route, product preparation, cutoff, current time and order contents.

Grant **Export Delivery Calendar** separately to staff who need a calendar file. The daily `.ics` export contains order references and time information. It omits addresses, delivery notes and customer names. Timed events use UTC instants from the saved order time zone. Date-only bookings are all-day events. Revisions retain the event identifier on the same host. Export files are snapshots. Reconcile moved and canceled orders when importing another file into a calendar.

## Follow up before delivery

If [reminders](Reminders.md) are enabled, use [Upcoming delivery help requests](FollowUp.md) to find shoppers who asked for contact. Only the latest appointment appears. Staff can mark a request as contacted separately from any scheduling decision.

## Recover a route

When a holiday or disruption affects existing orders, open the affected date and [plan the changes together](Recovery.md). A preview uses the service rules for each order's store and the shared fleet capacity. Use a common lock backend that supports multiple concurrent date locks per request. The module acquires destination dates in chronological order and updates orders in ascending order ID within one sales transaction.

## Change a booking

Enable **Allow Customer Rescheduling** and set **Change Deadline in Hours** between 0 and 720. The default is 24. The deadline counts back from the currently booked window start, or midnight for a date-only booking. A signed-in shopper opens their own unshipped order and selects **Change delivery date**. Guest shoppers can contact staff. Staff with Magento order access and **Reschedule Deliveries** can act until the scheduled start.

Both paths require a new date or time and a short reason. The order must be new or processing, on an eligible method, without a shipment, and in the original store time zone. The new slot follows the current calendar, product and route rules. The system checks the revision, locks the destination day and order, and excludes the order itself when testing availability. A failed move leaves the original commitment intact. A successful move records the actor, previous and new appointment, reason and notification state. The Admin order page shows the latest 50 changes. The customer cannot see staff reasons or other history.

Review access and retention for notes and change reasons. Use plain text and keep private access codes out of these fields. See [change confirmations](Notifications.md) for the optional email queue and recovery steps.
