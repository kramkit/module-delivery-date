# Special delivery dates

In Admin, open **Stores > Configuration > Sales > KramKit Delivery Date > Delivery schedule > Special Dates**. Add a date in the calendar owner’s time zone. A special date can open a normally closed weekday, replace the usual windows for a shortened day, or set a daily order limit for one date.

| Delivery choices | Behavior |
| --- | --- |
| Use weekly windows | Keep the windows assigned to the date’s ISO weekday. Choose this to change the daily order limit while keeping that weekday’s windows. |
| Date only | Allow shoppers to select the date without choosing a window. |
| Custom windows | Enter the windows and optional order limits for that date. Use same-day 24-hour times. Windows can touch at their boundaries. |

Leave the daily limit blank to inherit the [weekday stop limit](Recurring.md), falling back to **Daily Capacity**. Enter `0` for unlimited daily orders. A blank or zero custom window limit means unlimited orders in that window, subject to the daily limit. Daily and custom window limits can each be set from `0` to `100000`.

For a normally closed weekday with no weekly windows assigned to it, choose **Date only** or **Custom windows**. A calendar with no weekly windows already uses date-only delivery. Use **Blackout Dates** to close a date or a range. A blackout also closes matching special dates.

Special dates use the calendar owner’s timetable and shared capacity. They count as working days for lead time when the calendar is open. The booking horizon, cutoff, delivery routes, customer group, item schedules, preparation time and vehicle load rules still apply. If a route requires specific window start times, a date-only override is unavailable for that route.

## Text import

Open **Edit or import special dates as text** to paste one row per date. Each row has three fields separated by `|`. Use a valid `YYYY-MM-DD` date, an optional daily limit and the delivery choices. Use `regular`, `date-only`, or a comma-separated list of `HH:MM-HH:MM` windows. Append `@limit` to a window to limit orders for that window. Each date can appear once.

```text
2027-01-09|12|date-only
2027-01-11|10|09:00-11:00@4,11:00-13:00@6
2027-01-12|0|regular
2027-01-13||09:00-12:00
```

These examples open January 9 for up to 12 date-only orders, shorten January 11 to two windows, remove the daily order limit for January 12 while keeping its weekly timetable, and use the usual daily limit with a morning window on January 13.

## Preview and existing orders

Review **Schedule Preview** before saving. It shows each special date within the draft booking horizon, its bookable windows and remaining order capacity. Choose the store view to preview its effective schedule and inheritance. Fleet members use their owner’s calendar.

The **Existing bookings** summary compares the saved schedule with the draft for the next 90 calendar days, including dates beyond a shorter draft horizon. It reports closures, removed windows, and additional orders above lowered limits. A changed start or end time creates a new window, so review orders in the old window. Saving leaves those orders assigned to their original dates and windows.
