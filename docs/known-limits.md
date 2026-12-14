# Known limits

Back to the [README](../README.md).

Ko-fi has no REST API and sends webhooks only when a payment is made. Therefore:

- cancelling a subscription is not reported: a subscriber stays active until the last payment plus one month plus `subscriptions.grace_days` (default 3), then lapses; the next payment makes them active again. Subscribers are told apart by the email Ko-fi sends, so a supporter who pays with another email counts as a new subscriber, and a deleted connection loses the key secret;
- each counted subscription payment keeps its subscriber key (an HMAC, not the email) beside the transaction id, so a data subject request by transaction id still finds the subscription after the retention scrub; erasure clears it and also erases that subscriber's other stored events: those of their linked transactions and any other event with the same email, found even after the connection (and with it the key secret) was deleted. Erasure also keeps a SHA-256 digest of the erased subscriber key (no email, no transaction id) in `kofi_erased_subscribers`, so the scrub never ties that subscriber's other, not yet scrubbed transactions to them again, nor to a later subscription under the same email. A transaction counted before this link existed is tied back when its event is scrubbed, but only while that subscription state exists and every delivery of that transaction carries the same email and none was scrubbed or erased already; otherwise it stays untied;
- the silence warning starts when no webhook has arrived for `subscriptions.silent_days` while subscriptions were active at the last event (their period end plus `subscriptions.grace_days` not yet passed), and holds until any event arrives. As Ko-fi reports no cancellation, a page whose subscribers all left and that receives nothing else keeps the warning: hide it with `php artisan afinakofi:dismiss-silence {connection}` (the next Ko-fi event re-arms it), or turn it off for every connection with `subscriptions.silence_warning` set to `false`;
- refunds and chargebacks are not reported: if you refund a supporter in Ko-fi or PayPal/Stripe, record the refund by hand in aFina if your books need it;
- fees are not reported;
- past transactions cannot be read back; only a CSV export from the Ko-fi dashboard is available.
