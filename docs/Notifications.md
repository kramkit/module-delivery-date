# Delivery change confirmations

For advance notice before an appointment and customer responses, see [delivery reminders](Reminders.md). The two email switches and queues are independent.

Enable **Email Delivery Changes** in the delivery date settings for the order's store view. Magento cron runs `kramkit_delivery_date_send_changes` every minute in the `default` group. The worker processes up to 20 due notices per run. Each message uses the order's store view, the configured Magento order email sender, and the recipient recorded on that order.

The confirmation shows the order number, updated delivery date, time window when applicable, and time zone. Magento's frontend email theme provides the header and footer. The template ID is `kramkit_delivery_date_change_confirmation`.

Each change has a notice state in its history row.

| State | Meaning |
| --- | --- |
| `off` | Email confirmations were disabled when the delivery changed. |
| `pending` | The first attempt or a preparation retry is due at the scheduled time. |
| `sending` | The cron worker has claimed the notice. |
| `sent` | Magento's mail transport completed the handoff. |
| `skipped` | The revision is superseded, the order is canceled or unavailable, the recipient changed during preparation, or email is disabled. |
| `failed` | Four preparation attempts failed before handoff. |
| `uncertain` | The mail handoff could not be confirmed, or a worker claim expired. Check Magento and mail-provider records before any manual follow-up. |

The worker checks the latest revision, date, window, time zone, and recipient under an order row lock immediately before handoff. The claim is committed before preparation begins, so an interrupted worker leaves a durable `sending` state. After 30 minutes that claim becomes `uncertain`. Preparation failures retry after five, ten, and twenty minutes. `uncertain` is terminal for automatic delivery. Worker warnings contain the change ID and a generic failure message.

## Verify with a test transport

1. Configure a test mailbox or replace Magento's transport with a local test double. Enable delivery change emails on a disposable store and reschedule a test order. Check that the change starts as `pending`, then run the cron job and confirm a single handoff with the updated schedule.
2. Reschedule an order twice before cron runs. Confirm the earlier notice becomes `skipped` and the newer notice becomes `sent`. Cancel an order or disable delivery change emails before cron processes another change and confirm that notice becomes `skipped`.
3. Simulate a preparation error and verify the retry schedule and `failed` state after the fourth attempt. Simulate a transport error or an interrupted claim and verify the `uncertain` state after handoff failure or claim expiry. Run the job again and confirm no additional handoff for that notice.
