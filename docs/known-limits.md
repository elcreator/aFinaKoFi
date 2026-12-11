# Known limits

Back to the [README](../README.md).

Ko-fi has no REST API and sends webhooks only when a payment is made. Therefore:

- cancelling a subscription is not reported;
- refunds and chargebacks are not reported;
- fees are not reported;
- past transactions cannot be read back; only a CSV export from the Ko-fi dashboard is available.
