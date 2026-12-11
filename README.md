# aFinaKoFi

Ko-fi support, membership and shop notifications for Evolution CMS, built on the [aFina](https://github.com/elcreator/aFina) integration kernel.
It needs aFina only: no sCommerce, no Finance layer.

## What it does

- Registers the `kofi` connector (notifications only, no operations).
- Stores the Ko-fi verification token encrypted; the token is never shown in logs, health reports or API responses.
- Gives you the webhook address to copy into Ko-fi and the link to your Ko-fi page (`ko-fi.com/<page>`).
- Supports `live` and `test` environments, each with its own webhook address.

- Receives Ko-fi webhooks through the aFina intake: checks the verification token, answers 200 once the delivery is recorded, takes a retried delivery once, and quarantines an authentic event of an unknown type instead of failing it (Ko-fi would keep retrying).
- Keeps every accepted event, verification token removed, in `afina_kofi_events` (run the migrations after install). Events stay `pending` until an event handler processes them, so nothing received before the fact-building release is lost. An authentic event that cannot be processed (unknown type, missing id) is answered 200 and kept as `quarantined` for recovery. The body aFina keeps on its webhook receipt (with `webhooks.store_body` or the queued handoff) is token-free as well.
- Answers aFina's data subject requests (`afina:subject:find|export|erase`, event `evo.SubjectData`) for these events, matched by the payload email or a Ko-fi transaction id among the external ids. Export and erase follow aFina's `privacy.shared_subject` switch. Erasure keeps only the payment fields of the payload (type, ids, amount, currency, tier, shop items), so a redelivery cannot restore the data and a pending event is still processed.
- Ko-fi dashboard test sends go to the `test` environment only: a `live` connection refuses them, so test them on a `test` connection.

- Turns every payment (donation, subscription payment, commission, shop order) into an aFina canonical fact (provider `kofi`, kind `captured`) keyed by family and Ko-fi transaction id, so a resend under a new message id is the same fact. The amount is Ko-fi's decimal string in the currency's minor units (`"3.00"` USD is 300, `"500"` JPY is 500), in exactly the currency Ko-fi sent. Each new fact is announced as a `PaymentCaptured` event (no allocations, no fees, its environment); `extras` carry only the family, the tier and first-payment flag of a subscription, and the shop items' `direct_link_code`, `variation_name` and `quantity`. Names, emails, messages, the URL, shipping addresses and Discord ids never reach a fact or an event. Each dashboard test send is its own `test` fact, announced with environment `test`, which only consumers that declared the test environment receive.
- `php artisan afinakofi:drain` processes pending events (scheduled every minute). An event the fact handler refuses (unknown currency, invalid amount) is quarantined at once; one whose processing keeps failing is quarantined after `events.max_attempts` (5) tries, so it never holds up the others. Connection health names the pending and quarantined counts in its message.
- `php artisan afinakofi:scrub-events` (scheduled hourly) removes the supporter details from processed events after `events.scrub_processed_after_days` (30); the payment fields stay, so a redelivery is still recognised. Pending and quarantined events are left as they are.

## Install

```
composer require elcreator/afinakofi
```

aFina (>= 0.1.27) and Evolution CMS ^3.5.9 are required.

## Set up in Ko-fi

1. In aFina, add a Ko-fi connection and set the page name and, once copied, the verification token.
2. Get the webhook address: the connection health message shows it, or run `php artisan afinakofi:webhook-url <connection id>`.
3. In Ko-fi open Settings, API, Webhooks. Paste the address (https only) and copy the verification token into the connection.
4. If you regenerate the token in Ko-fi, the old one stops working: update it in the connection.

## Known limits

Ko-fi has no REST API and sends webhooks only when a payment is made. Therefore:

- cancelling a subscription is not reported;
- refunds and chargebacks are not reported: if you refund a supporter in Ko-fi or PayPal/Stripe, record the refund by hand in aFina if your books need it;
- fees are not reported;
- past transactions cannot be read back; only a CSV export from the Ko-fi dashboard is available.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evo/core pest --no-coverage
```

## License

GPL-3.0-or-later.
