# Rollout plan

## Pick the first service

Choose a single-address shipping service and one store view. Identify who controls the calendar, prepares each order and resolves route changes. For stores using one fleet, set the owner once and check the time zone and weight units across [member stores](Operations.md). Keep scheduling optional until every active checkout for this service passes the checks below.

Use the [installation guide](../README.md) on a staging copy. Test the database upgrade and rehearse restoring the previous code. Record a [performance baseline](Performance.md) for the same cart and destination with scheduling off. Include a peak trading period.

## Rehearse a week

1. Set the working days, preparation time and cutoff. For date-only delivery, leave the windows blank. Add a holiday and a short working day. Compare dates offered just before and after the cutoff.
2. Open the [schedule preview](Editor.md) and test an ordinary cart, a mixed cart with a slow item and a destination outside the first route. Check which existing orders a closure affects. A preview leaves saved settings intact.
3. Check remaining stops, weight and handling time on a busy day. Reconcile [orders with missing measurements](Workload.md) before introducing workload limits. Confirm a linked store sees the same capacity.
4. If customers often lose their choice while paying, try a short [checkout hold](CheckoutHolds.md). Test expiry, a failed payment and a retry before enabling it across stores. Compare the share of holds that expire unused with the number of shoppers who need a replacement window.

## Decide when to enable required dates

| Test | Evidence to collect |
| --- | --- |
| Checkout | Verify every enabled storefront and API on desktop and mobile. Use the keyboard, a screen reader and high zoom. Change the address and shipping method. Correct an expired or unavailable choice. Complete guest and account orders. |
| Payment | Use each provider's sandbox for declines, abandoned handoffs, delayed callbacks and retries. Check that one successful payment creates one scheduled order and releases the hold. |
| Capacity | Race two carts for the last stop on the same day and window across stores. Repeat with weight and service limits. Investigate any overbooking before enabling more traffic. |
| Dispatch | Compare the confirmation, order view, sales grid, schedule, packing sheet and calendar. Reschedule one order, then [review a batch](Recovery.md). Confirm a failed move preserves the original booking. |
| Operations | Verify email transport, cron, reminder replies, queue lag and staff permissions. Test [rollback](Performance.md#upgrade-and-rollback) with a historical order and an open cart. |
| Performance | Compare checkout request times and failures against the baseline. Investigate slow queries, lock waits, repeated requests and payment delays. Verify deployed static content before accepting orders. |

Use the [repeatable checks](Verification.md) with synthetic data. Record the installed platform, extensions, themes and payment versions. Keep customer details, delivery notes and credentials out of measurements.

## Monitor rollout

Review checkout completion, staff corrections, rejected choices during payment and failed deliveries against comparable baseline days. Track the time needed to clear outstanding contact requests and reroute orders after a closure. Expand one service at a time. If a regression appears, pause new selections on the affected service and reconcile open appointments before changing its schedule.
