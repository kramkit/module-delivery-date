# Delivery workload

Vehicle and service limits apply to the total shipment mass and handling minutes booked on a delivery day or in a delivery window. Stop limits also apply. When stores share a fleet, the fleet owner's workload rules apply to all fleet members.

## Vehicle and service limits

Enter one rule per line in the **Vehicle and service limits** field.

```text
day|250.5|480
*|90|150
09:00-12:00|75|100
09:00-12:00|60|90|1,3,5
```

- The first field selects the whole day (`day`), any timed window (`*`), or the exact `HH:MM-HH:MM` identifier from the delivery schedule. For dates with an all-day option, use a `day` rule.
- The second field is mass in the fleet owner's Magento weight unit. Enter up to four decimal places using a period for the decimal separator.
- The third field is whole handling minutes. An empty or zero field leaves that limit unlimited. Both fields are required, so `day||480` limits handling only and `day|250.5|` limits mass only.
- The optional fourth field is a comma-separated list of ISO weekdays. Monday is `1` and Sunday is `7`. An omitted, empty, or `*` fourth field makes the rule the fallback for its selector.
- A weekday rule replaces the fallback for that selector. An exact window selector takes precedence over the wildcard rule. Both limits come from the same matching row. A day rule and a timed-window rule each apply independently to a timed booking.
- Each selector can have one fallback and one rule per weekday. Duplicate rules and invalid times or amounts are rejected with their line number.

## Handling minutes

Enter one rule per line in the **Handling minutes** field.

```text
*|10
SOFA-*|15
SOFA-CORNER-*|20
SOFA-CORNER-XL|25
```

The `*` rule adds a base time once per physical order. The other rules add time per unit of the matching sales item SKU. Matching is case-sensitive. An exact SKU takes precedence over prefixes, and the longest matching prefix wins. An unmatched SKU adds zero minutes. A zero-minute exact rule can exempt a SKU from its prefix rule. Handling amounts use non-negative whole minutes. Fractional quantities contribute proportionally, and the order's total is rounded up to a whole minute.

## Shipment mass and composite products

Each physical top-level Magento quote or order item contributes its configured unit weight multiplied by its quantity. For a configurable product the configured parent weight represents the selection. A fixed-weight bundle uses its fixed parent weight. A dynamic-weight bundle uses the combined weight Magento calculated for the chosen components on its parent item. The quote-to-order conversion stores this parent weight even for bundles that ship separately. The children add no further mass.

For handling, an item shipped together uses the parent's sales item SKU and quantity. A bundle shipped separately uses its physical children's sales item SKUs and total quantities. Quote child quantities are per parent, and Magento stores total quantities on the converted order items. Virtual and deleted items add no mass or handling. An empty item weight contributes zero mass, so enter accurate Magento weights for products you want vehicle limits to cover.

Magento provides each storefront's weight unit when calculating the order. The module converts source weights and fleet-owner limits to integers in increments of 10^-12 kg, using 0.45359237 kg per pound. Weights expressed to four decimal places in either unit convert exactly. Fractional quantity calculations retain their precision until the order total is rounded to the nearest stored unit. This allows mixed kg and lb storefronts to share a fleet without accumulating unit-conversion error for four-decimal shipment weights.

## Enable limits on an existing fleet

1. Back up the store and apply the [upgrade steps](../README.md). Clean `db_ddl` on every application node after the schema upgrade. Confirm that the order weight and minute fields exist before opening checkout.
2. Review product weights, store units, fleet membership and handling rules. Make the change in a quiet window. Use [Schedule Preview](Editor.md) to test a sample weight and total handling time against the draft. Look for commitments that need measuring.
3. Save the owner’s limits and handling times. Refresh the configuration cache. When a measurement is missing, the affected day or window with a workload limit stays unavailable. A window with an independent limit can remain available when another window needs review.
4. Run the read-only command for one active view in the fleet. It checks today through 89 days ahead in the schedule’s time zone. For a single day, add `--date=YYYY-MM-DD` within that range.

```sh
php bin/magento kramkit:delivery:measure --store=default
```

Review the proposed amounts. They use the original order items, each source store’s current weight unit and the owner’s current handling rules. Reconcile historical changes in units or item data before applying. Once satisfied, save missing measurements and check again.

```sh
php bin/magento kramkit:delivery:measure --store=default --apply
php bin/magento kramkit:delivery:measure --store=default
```

The write pass uses the shared date lock and verifies the order revision, date, store and cancellation state. It skips already measured orders. A changed or unreadable row produces a nonzero result. Check its order ID, resolve the missing item or configuration issue and repeat the preview. On a complete fleet, the preview finds zero missing measurements. Review the weekly [dispatch board](Operations.md) for excess commitments before opening checkout. Reducing a limit leaves existing appointments in place.

## New bookings and changes

The saved weight and service time represent the commitment made when an order was placed under workload rules. Moving that booking uses its saved measurements, even after handling rules change. Cancellations release capacity. Partial refunds and shipments do not release a fraction of the booking. After a period with workload tracking disabled, measure missing upcoming bookings again before opening a limited calendar.

The checkout checks both the whole day and the selected window. For example, a vehicle with 3 lb of morning capacity and 2 lb already booked can take one more pound. A 2 lb shipment needs a different window even if seven stops remain. A date-only opening uses only the daily limits.

## Developer reference

`Model\Load\Policy` accepts the limit text, handling text, and fleet-owner weight unit (`kgs` or `lbs`). Its `dayLimits($date)` and `windowLimits($date, $slot)` return nullable `mass` and `minutes` limits. `Policy::fits($limits, $requested, $used)` compares the proposed total with a selected limit, including exact fits. Count and historical data checks belong to the booking caller. `formatMass($mass)` returns an unlocalized number in the policy's weight unit.

`Model\Load\Demand` exposes immutable integer `mass` and `minutes` values. Pass complete item lists to `fromQuote()` or `fromOrder()`, with the source store's weight unit. `forProduct()` estimates the supplied physical SKU, unit weight, and optional quantity. Product callers need a specific selection to estimate a composite's workload. Missing parent items, invalid numeric inputs, unsupported units, and amounts exceeding the integer range raise `InvalidArgumentException`.
