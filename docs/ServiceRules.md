# Customer group and item schedules

In Magento Admin, open **Stores > Configuration > Sales > KramKit Delivery Date > Routes, capacity and order changes** and select the store view you want to configure. Use **Customer group schedules** to set service restrictions for customer groups and **Item schedules** to set them for physical SKUs.

Enter one rule per line in either field. The customer group list in [Schedule Preview](Editor.md) shows the IDs for this installation. Use the sample delivery controls to compare groups or run `kramkit:delivery:preview` with `--group`, the shipping method and physical SKUs.

Product estimates read the group from the customer session. Booking reads the active quote. Placement and later changes use the group stored on the order. Customer groups affect availability only. They do not establish separate quotas, add charges or bypass route restrictions.

```text
selector|lead_days|weekdays|window_starts|cutoff
```

| Field | Accepted value |
| --- | --- |
| Customer group selector | The numeric Magento customer group ID without leading zeros. Use `0` for guests. Use `*` as the fallback for groups without an exact rule. |
| Item selector | An exact, case-sensitive SKU or a prefix followed by `*`, such as `FRESH-*`. Use `*` as the fallback for physical SKUs without an exact or prefix rule. |
| Lead days | A whole number from 0 to 90, measured in store working days. |
| Weekdays | Distinct ISO weekday numbers separated by commas, with Monday as 1 and Sunday as 7. |
| Window starts | Distinct start times separated by commas, in 24-hour `HH:MM` format. Use the start time of the configured delivery window. |
| Cutoff | A store-local time in 24-hour `HH:MM` format. |

Omit optional fields at the end of a row or use `*` in any optional field to leave that part of the schedule unrestricted by the rule. A blank field leaves that rule invalid. Blank rows are allowed. Each field accepts up to 500 rules and 65,535 UTF-8 bytes. Use each selector once per field. Item selectors support up to 64 SKU characters before the optional trailing wildcard. The pipe character separates fields and the asterisk marks wildcards.

For example, the guest rule below allows Friday delivery only and sets a 12:00 cutoff. Other customer groups get a one-working-day minimum.

```text
0|2|5|*|12:00
*|1
```

These item rules allow SKUs starting with `FRESH-` on Wednesday and Friday, in delivery windows starting at 09:00 or 14:00. The exact SKU `FRESH-CAKE` has its own rule for Friday windows starting at 14:00.

```text
FRESH-*|2|3,5|09:00,14:00|11:30
FRESH-CAKE|3|5|14:00|10:00
```

Magento applies one customer group rule and one item rule per physical SKU. An exact match takes priority over a prefix. The longest matching prefix takes priority among prefixes. A fallback applies only when a more specific rule does not match.

The order needs a date and window that all applicable rules allow. The store calendar, route, SKU preparation, customer group, and all physical items combine using the longest preparation time, earliest cutoff, and shared weekdays and window starts. For a guest ordering `FRESH-CAKE` in this example, the combined group and item rules require at least three working days and a Friday window starting at 14:00, with a 10:00 cutoff. Availability still depends on the underlying calendar, route, blackouts, applicable [Special Dates](SpecialDates.md), and capacity. If the restrictions have no date or window in common, no delivery choice is available.
