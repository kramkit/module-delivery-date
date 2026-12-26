# Standard checkout delivery picker

The delivery picker appears below the shipping methods in Magento's standard checkout when the chosen method supports scheduling. It displays up to seven consecutive dates at a time. Each date shows its weekday, calendar date, and availability. Use Earlier, Later, or Jump to week to browse. Jump to week appears when the schedule spans three or more weeks. On narrow screens, swipe the date row to see the rest of the week.

Choose an available date, then select a delivery window if the date offers timed delivery. Use earliest available selects the first available date and its first available window, when applicable. The picker displays the scheduling time zone and keeps the chosen date visible in the selection summary while you browse. A store that allows optional scheduling lets you clear the date, window, and note together. An optional delivery note is available after a date is chosen when the store enables notes.

If the store enables [temporary checkout holds](CheckoutHolds.md), a saved limited choice can display a countdown at payment. The timer starts on a successful save. Returning to shipping to change the choice keeps the original deadline. A shopper who sees the expiry notice can return to shipping or continue and let Magento check availability again.

Tab first enters the date row at the selected date or the first available date of the displayed week. If the week has no availability, Tab enters at its first date. Use the Left and Right arrows to move through the dates and Home or End to reach the ends of the row. Focus can reach unavailable dates so their reasons can be read. Press Enter or Space on an available date to choose it. Tab reaches the delivery windows, note, and refresh control. If checkout requires a missing choice, Next moves focus to the corresponding control and displays the validation message.

Date and time names use the storefront locale. Dates use the scheduling calendar's civil date and windows use the scheduling time zone. Refresh and destination updates recheck the current choice. The picker reports if that choice becomes unavailable and shows choices from the updated schedule.

## Verify on Luma

Use an isolated store with an eligible shipping method and a schedule of at least 15 days. Include closed and full days, at least two windows on one available date, and a date on a later week. Verify both required and optional scheduling. Run the same checks in a second storefront locale and with a browser time zone different from the store time zone.

1. Select the eligible shipping method and wait for availability. Confirm there is one picker and the selection starts empty on a fresh cart. Verify each unavailable date displays its reason and cannot change the selection. If using fleet limits, verify the weight, handling, and capacity confirmation messages against their respective constraints.
2. At desktop and narrow mobile widths, browse earlier and later weeks, jump beyond the second week, and horizontally scroll to the end of the date row. Confirm the checkout page fits the viewport and the day row keeps its own horizontal scroll.
3. Use only the keyboard to browse the week, inspect unavailable reasons, and select a date and window. With a screen reader, confirm the date, availability, pressed state, week range, and validation error are announced. Verify the focus outline is visible in standard and forced-color modes.
4. In required mode, try Next with no preference. Confirm focus moves to an available date or the earliest shortcut when the viewed week has no available dates. Choose a date and try Next again. Confirm focus moves to the first available window. Choose a window and confirm the payment summary matches the choice.
5. Use earliest available when its date is outside the current week. Confirm the picker displays that week and selects the earliest date and window. Browse to a different week and confirm the displayed selection remains the same.
6. Choose an optional date, window, and note, then clear the preference. Confirm the choice and note are removed and Next is available. Repeat with a date-only schedule and verify that no window choice is required.
7. Refresh, change the address, and change the shipping method. Verify any response for an earlier request cannot replace the current calendar. Verify refresh preserves a choice that is still available and clears an unavailable window or date with the appropriate message.

The frontend regression suite uses Node's built-in runner.

```sh
node --test Test/Frontend/*.test.js
```
