# Payment facts

Back to the [README](../README.md). All options: [Configuration reference](configuration.md).

## Facts

Every payment (donation, subscription payment, commission, shop order) becomes an aFina canonical fact (provider `kofi`, kind `captured`) keyed by family and Ko-fi transaction id, so a resend under a new message id is the same fact.

- The amount is Ko-fi's decimal string in the currency's minor units (`"3.00"` USD is 300, `"500"` JPY is 500), in exactly the currency Ko-fi sent.
- Each new fact is announced as a `PaymentCaptured` event (no allocations, no fees, its environment).
- `extras` carry only the family, the tier and first-payment flag of a subscription, and the shop items' `direct_link_code`, `variation_name` and `quantity`.
- Names, emails, messages, the URL, shipping addresses and Discord ids never reach a fact or an event.
- Each dashboard test send is its own `test` fact, announced with environment `test`, which only consumers that declared the test environment receive.

## Drain

`php artisan afinakofi:drain` processes pending events (scheduled every minute). An event the fact handler refuses (unknown currency, invalid amount) is quarantined at once; one whose processing keeps failing is quarantined after `events.max_attempts` (5) tries, so it never holds up the others. A failed event is retried after 1, 2, 4... minutes (at most `events.max_backoff_minutes`, 60); the drain skips it until then. `php artisan afinakofi:requeue --id=12 --id=13`, `--connection=<id>` or `--all-quarantined` returns quarantined events to pending with a fresh attempt count (`--dry-run` only counts; no filter is refused). Events whose body was erased or scrubbed, and test-environment events, are not returned and are reported. Connection health names the pending and quarantined counts.

## Scrub

`php artisan afinakofi:scrub-events` (scheduled hourly) removes the supporter details from processed events after `events.scrub_processed_after_days` (30). The payment fields stay, so a redelivery is still recognised. Pending and quarantined events are left as they are.

## Manual refunds

Ko-fi does not report refunds or chargebacks. If you refund a supporter in Ko-fi or PayPal/Stripe, record the refund by hand in aFina if your books need it.
