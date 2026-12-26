# Delivery reminder replies

Customers open the reply page linked in the latest delivery reminder email, check the scheduled delivery date and time, and submit the email’s code before its reply deadline. The page accepts guest and registered shoppers without requiring sign-in. The code can be used once. It can be pasted with spaces or hyphens, or entered as 20 consecutive characters. Lowercase also works.

- **I will be available** records the customer's availability for the scheduled delivery.
- **Please contact me** records a request for the store to contact the customer.

The shopper must select a reply and submit it explicitly. The delivery stays scheduled. The customer can contact the store to change or cancel the delivery or correct a submitted reply.

Link to `kramkitdelivery/reminder/index` in the reminder's store view. The page uses a standalone Magento layout with server-rendered feedback and a same-origin form action. Keep the email link free of order, customer and reply-code parameters. A valid Magento form key is required on `POST kramkitdelivery/reminder/reply`. The reply endpoint redirects back to the form with a short-lived status message. The page and redirect declare `no-store` and `noindex`.

When configuring request capture, body logging or session replay in a proxy, WAF or monitoring service, exclude the reply endpoint and form. Keep the storefront and its form action on HTTPS.
