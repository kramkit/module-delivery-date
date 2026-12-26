# Follow up on delivery reminders

Open **Sales → Delivery Schedule** and choose a store view. **Upcoming delivery help requests** lists the dates with open shopper requests in the shared delivery fleet, from today through 89 days after today in the calendar's time zone. Select a date to open its bookings and reminder summary.

The **Delivery reminders** summary and **Reminder** order column appear when the selected day has at least one reminder for a current booking. The reminder follows its store view and booked date, window, and time zone. An order without a matching reminder on a mixed day shows **No reminder recorded**. Canceled orders and reminders for superseded appointments are excluded.

| Reminder status | Meaning |
| --- | --- |
| Queued or Sending | Magento has work pending or is processing the reminder. |
| Awaiting reply | Magento handed the reminder to its mail transport and has no recorded reply. |
| Confirmed | The shopper confirmed the delivery. |
| Help requested | The shopper asked for help with their delivery. |
| Contacted | An administrator recorded staff follow-up. |
| Send skipped, Send failed, or Send uncertain | Magento skipped the reminder, recorded a preparation failure, or could not confirm the handoff. |

Contact the shopper through your store's usual support channel. Then select **Mark contacted** on their order to close the help request. This action records staff follow-up. Changing the delivery or emailing the shopper requires a separate action. Staff need Magento order viewing, **View Delivery Schedule**, and **Reschedule Deliveries** to mark a request as contacted.

To verify the workflow, use a test store and mailbox. Request help through a test reminder and check that the date appears in the fleet's upcoming list and the order shows **Help requested**. Mark the request as contacted and check the order status and count on that date. Check that a user with view-only permissions can read the status and that the action requires **Reschedule Deliveries**. Change a test booking after requesting help and verify that its old request is excluded from both views.
