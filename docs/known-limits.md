# Known limits

Back to the [README](../README.md).

Ko-fi has no REST API and sends webhooks only when a payment is made. Therefore:

- cancelling a subscription is not reported: a subscriber stays active until the last payment plus one month plus `subscriptions.grace_days` (default 3), then lapses; the next payment makes them active again. Subscribers are told apart by the email Ko-fi sends, so a supporter who pays with another email counts as a new subscriber, and a deleted connection loses the key secret;
- refunds and chargebacks are not reported: if you refund a supporter in Ko-fi or PayPal/Stripe, record the refund by hand in aFina if your books need it;
- fees are not reported;
- past transactions cannot be read back; only a CSV export from the Ko-fi dashboard is available.
