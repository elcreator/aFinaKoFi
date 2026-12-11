# Known limits

Back to the [README](../README.md).

Ko-fi has no REST API and sends webhooks only when a payment is made. Therefore:

- cancelling a subscription is not reported;
- refunds and chargebacks are not reported: if you refund a supporter in Ko-fi or PayPal/Stripe, record the refund by hand in aFina if your books need it;
- fees are not reported;
- past transactions cannot be read back; only a CSV export from the Ko-fi dashboard is available.
