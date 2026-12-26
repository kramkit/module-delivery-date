# Recurring closures and weekday stop limits

Open **Stores > Configuration > Sales > KramKit Delivery Date > Delivery schedule** and choose the configuration scope. Recurring rules follow the calendar owner's local dates and apply to calendar members that share its capacity.

## Annual closures

In **Blackout Dates**, choose **Annual date** or **Annual date range** and enter dates as `MM-DD`. Both ends of a range are included. A range whose end comes earlier in the year continues across New Year.

Open **Edit or import closures as text** to enter annual and dated closures together. Separate entries with newlines or commas. Use the same date format for both endpoints of a range.

```text
12-25
12-29..01-02
02-29
2027-05-03
```

These rules close December 25 each year, December 29 through January 2 each year, February 29 in leap years, and May 3 in 2027. When a range includes February 29, it closes every date that exists within the range that year. For example, `02-29..03-02` closes March 1 and 2 in a non-leap year.

A blackout closes any matching special opening. Blacked-out dates do not count as working days toward lead time.

## Weekday stop limits

Enter one `ISO weekday|limit` row per weekday in **Weekday stop limits**. Monday is `1` and Sunday is `7`. A limit can be any whole number from `0` through `100000`. Enter `0` for unlimited stops on that weekday or omit the row to use **Daily Capacity**.

```text
1|20
5|12
6|0
```

The limit applies to each individual date of that weekday across all its delivery windows. Window limits still apply. Setting a weekday limit does not open the weekday. A [Special Date](SpecialDates.md) with a blank daily limit inherits the limit for its weekday, even when it opens a normally closed day. An explicit special-date daily limit, including `0`, takes precedence over the weekday and daily limits.

Use **Schedule Preview** to check the resulting calendar and **Existing bookings** to review closures or orders above the proposed limits. Saving leaves existing bookings on their assigned dates and windows.
