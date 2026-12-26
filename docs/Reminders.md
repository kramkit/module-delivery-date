# Delivery reminders and replies

Go to **Stores → Configuration → Sales → KramKit Delivery Date → Routes, capacity and order changes**. For the store views that should send reminders, enable **Email Delivery Reminders**, set **Reminder Days Before Delivery** to 1–7 calendar days, and enter **Reminder Send Time** in 24-hour `HH:MM` format. Reminders are off by default. The default timing is two days before delivery at 09:00 in the store time zone. Store views can inherit website or default values. Each store view uses its own reminder settings even when it shares a calendar.

An active delivery schedule is required. Magento's `default` cron group checks every five minutes. Each delivery revision can send one reminder for an eligible, unshipped order in the new or processing state. On the configured local calendar day, the reminder becomes due at the configured local time and can send on any subsequent run that day. For example, a Friday appointment with a two-day lead and a 09:00 send time becomes due on Wednesday at 09:00. If Magento cron misses that local day, it skips the reminder.

The Magento frontend email template `kramkit_delivery_date_reminder` uses the store's transactional email header and footer. The reminder shows the order number, date, any booked window and the delivery time zone. It requires no module-provided assets. The email contains a one-time code in `XXXXX-XXXXX-XXXXX-XXXXX` format and a separate link to the store's delivery reply page. Keep the code out of URLs when adapting the template.

The customer pastes the code on the reply page to confirm availability or request contact. The code can be used once before the window begins, or before local midnight at the start of a date-only delivery. A reply records the customer's response and leaves the delivery schedule in place. Staff can follow up on contact requests and use the usual rescheduling workflow when needed.

## Check the volume before enabling reminders

From the Magento root, preview the current run or choose a delivery date from tomorrow through 89 days ahead. Replace `default` with the order store's code. Choose a date in the current planning period.

```sh
php bin/magento kramkit:delivery:reminders --store=default
php bin/magento kramkit:delivery:reminders --store=default --date=2027-01-08
```

Both commands are read-only. A simulated date ignores the send time and email switches. The candidate count includes orders with no reminder record for the current revision. It excludes canceled and shipped orders and checks the shipping method, store, recorded time zone and recipient presence. The count cannot predict address deliverability or a subsequent order change.

A closed date or removed window puts a new candidate on hold. Check [Upcoming conflicts](Review.md). Reopening the original window while the send day is still active allows the next run to pick it up. A full window remains valid for customers already booked into it. Capacity warnings still require dispatch review. Today’s clock or checkout lead time does not invalidate an existing reservation.

## How mail is processed

The `kramkit_delivery_date_send_reminders` job processes up to 20 new reminders per active store view every five minutes, plus up to 20 due retries across stores. Keep Magento cron and a shared lock backend running. Confirm adequate throughput for your busiest send day before rollout. A spring clock jump advances the send time to the first available minute. A repeated time uses its first occurrence.

The worker saves one claim per order revision before preparing the email. It locks the order and verifies the appointment, store, recipient and shipment again before handoff. Preparation failures retry after 5, 10 and 20 minutes while the appointment is still due. A fourth failure ends automatic attempts. An interrupted claim becomes uncertain after 30 minutes. An exception during handoff also becomes uncertain and does not trigger an automatic resend. Check the mail provider's records before contacting the customer. A handoff does not prove receipt.

The sales table keeps a code digest and a binding to the order recipient until the code is used or expires. Cron clears expired credentials. The entry retains its appointment snapshot, status, response timestamps and the ID of the staff member who recorded follow-up. Review access, retention and backup policies. Deleting the order removes its reminder history. A new appointment revision cannot reuse a previous code or inherit a previous confirmation. The new revision is eligible for a separate reminder on its own send day.

See [reply handling](Reply.md) and [staff follow-up](FollowUp.md). Disabling reminders prevents new replies. Contact shoppers through an appropriate support channel before disabling a store with outstanding reminders.

## Verify in a test store

1. With a test mailbox or transport, enable reminders and create a new or processing unshipped order whose reminder date is today. Run Magento cron before and after the configured local time. Verify one email with the current appointment and run cron again to check it stays at one.
2. Open the storefront reply link and verify that its URL contains no code. Paste the code and submit a response. Verify that the appointment stays in place and the same code cannot be used again.
3. Check that a reminder due on an earlier local date is skipped. Verify that a shipped order or a store with reminders disabled produces no reminder. Repeat with a date-only order and confirm the email omits the window and gives the local midnight deadline.
