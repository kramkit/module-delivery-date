# Delivery schedule editor

Open **Stores → Configuration → Sales → KramKit Delivery Date**. Choose the scope you want to change. Set **Delivery Weekdays** first, then add a window for each set of hours you offer. Enter a start and end time, set the order limit, and choose the days for that window. A blank limit or zero allows unlimited bookings in the window. The daily limit still applies across all windows. **All delivery weekdays** follows the current Delivery Weekdays setting. Leave the window list empty to offer dates without time windows.

Use **Blackout Dates** to add a single date or an inclusive date range. Choose **Annual date** or **Annual date range** for repeating closures. See [recurring closures and weekday stop limits](Recurring.md) for ranges that cross the year boundary. The holiday presets fill in editable dates for New Year’s Day, Christmas Day or a year-end closure. Review the year and dates before choosing **Add closure**. Each preset adds a specific date or range to the configuration once. To omit a particular holiday, remove its closure entry.

Use [Special Dates](SpecialDates.md) to open a normally closed day or replace one day's hours, window limits or daily capacity. Closures take precedence.

The text editors accept the same format as previous versions. Open **Edit or import windows as text** or **Edit or import closures as text** to paste or copy a schedule. Window lines use `09:00-12:00|8|1,2,3,4,5` with optional capacity and weekdays. A closure can be `2027-12-25` or `2027-12-24..2028-01-02`. Separate closure entries with newlines or commas. Correct invalid text before using the visual controls again.

## Preview and existing bookings

Choose **Preview schedule** in **Schedule Preview** to run the first check. Opening configuration alone sends no preview request. After you start the preview, it updates when you pause while editing schedule rules or sample details. Use **Refresh preview** to check fresh bookings without editing a field. Choose a **Store View** in the preview toolbar to review scope inheritance, the store clock, its existing bookings and the calendar it would offer after saving. Website and default previews retain saved overrides at narrower scopes. For a shared fleet member, the preview uses the fleet owner's base timetable and the member's Enabled setting. To preview changes to fleet membership itself, save the membership setting and reload the configuration page.

The panel reports the first available day and why dates are closed, outside lead time, at cutoff, full, or lacking usable windows. It shows currently bookable windows and remaining capacity, limited by both the day and the window. The calendar simulation uses the current instant and the effective base schedule. Method, destination and product overrides can change the options a shopper sees.

## Try a customer and a mixed cart

Select **Test a delivery for a customer group, route and cart**. Use the store’s shipping method code, a two-letter country code, a sample postcode and a customer group from the list. Enter the sales item SKUs one per line. Repeat a line to represent multiple units. Use representative values, without real customer details. These inputs apply only to the preview.

The result applies draft [customer and item schedules](ServiceRules.md), preparation and route rules from the chosen store view to the fleet calendar. The summary shows the effective preparation minimum, cutoff and any restricted weekdays or start times. The table also accounts for holidays, actual window hours and capacity. A conflict means that no weekday or start time is shared by all the rules. If the rules do intersect, the current timetable or booking horizon can still leave the shopper without a date.

To compare two customer groups, leave the sample cart and destination unchanged and switch the group. Clear the checkbox to return to the base timetable. The sample does not request live rates, resolve product options or check stock. Earlier commitments in **Existing bookings** are still compared against the calendar as a whole.

## Check vehicle capacity

When you enter [vehicle and service limits](Workload.md), the preview also checks a sample shipment. Enter its total weight in the displayed fleet unit and its total handling minutes. A blank weight means zero. Blank minutes use the base time once and include per-unit handling for the sample SKU lines when the customer simulation is active. Enter total minutes to override that calculation. The inputs affect this preview only. The number of stops left does not indicate how many copies of the sample would fit.

The workload warnings compare booked shipments with the proposed limits over the next 90 days. These include existing overloads and missing measurements. The preview reports missing measurements once per day. Recorded weights and times stay fixed when you edit handling rules. To simulate routing, item preparation and handling for specific SKUs, use the [CLI preview](Operations.md) with saved settings.

For website or default changes, the save check also validates affected store views with their own overrides. If a newly open weekday would activate overlapping windows, correct the indicated timetable first.

Review **Existing bookings** before saving changes. The preview checks orders from today through the next 89 days, including booked dates outside a shorter draft horizon. It flags days newly closed, previously offered windows that were changed or removed, and additional bookings above reduced limits. A date-only booking is flagged if its date starts requiring a window. Capacity figures can overlap with other impacts. The preview uses aggregate order counts and leaves existing appointments on their saved dates. Use **Sales → Orders** to inspect bookings on affected dates before changing the timetable. After saving, use [Upcoming conflicts](Review.md) to see outstanding exceptions across the fleet.
