# aFinaKoFi

Ko-fi support, membership and shop notifications for Evolution CMS, built on the [aFina](https://github.com/elcreator/aFina) integration kernel.
It needs aFina only: no sCommerce, no Finance layer.

## What it does

- Registers the `kofi` connector (notifications only, no operations).
- Stores the Ko-fi verification token encrypted; the token is never shown in logs, health reports or API responses.
- Gives you the webhook address to copy into Ko-fi and the link to your Ko-fi page (`ko-fi.com/<page>`).
- Supports `live` and `test` environments, each with its own webhook address.

- Receives Ko-fi webhooks through the aFina intake: checks the verification token, answers 200 once the delivery is recorded, takes a retried delivery once, and quarantines an authentic event of an unknown type instead of failing it (Ko-fi would keep retrying).
- Keeps every accepted event, verification token removed, in `afina_kofi_events` (run the migrations after install). Events stay `pending` until an event handler processes them, so nothing received before the fact-building release is lost. An authentic event that cannot be processed (unknown type, missing id) is answered 200 and kept as `quarantined` for recovery.
- Answers aFina's data subject requests (`afina:subject:find|export|erase`, event `evo.SubjectData`) for these events, matched by the payload email or a Ko-fi transaction id among the external ids. Export and erase follow aFina's `privacy.shared_subject` switch. Erasure keeps only the payment fields of the payload (type, ids, amount, currency, tier, shop items), so a redelivery cannot restore the data and a pending event is still processed.
- Ko-fi dashboard test sends go to the `test` environment only: a `live` connection refuses them, so test them on a `test` connection.

Turning payments (donations, subscriptions, commissions, shop orders) into facts arrives in the next releases.

## Install

```
composer require elcreator/afinakofi
```

aFina (>= 0.1.20) and Evolution CMS ^3.5.9 are required.

## Set up in Ko-fi

1. In aFina, add a Ko-fi connection and set the page name and, once copied, the verification token.
2. Get the webhook address: the connection health message shows it, or run `php artisan afinakofi:webhook-url <connection id>`.
3. In Ko-fi open Settings, API, Webhooks. Paste the address (https only) and copy the verification token into the connection.
4. If you regenerate the token in Ko-fi, the old one stops working: update it in the connection.

## Known limits

Ko-fi has no REST API and sends webhooks only when a payment is made. Therefore:

- cancelling a subscription is not reported;
- refunds and chargebacks are not reported;
- fees are not reported;
- past transactions cannot be read back; only a CSV export from the Ko-fi dashboard is available.
- while `webhooks.store_body` is on, aFina keeps raw receipt bodies (fixed by aFina K57); erasure of this package does not reach them, and health already warns.

Ko-fi sends its verification token inside the webhook body. aFina's `webhooks.store_body` setting (also required by the `queued` handoff) stores raw bodies, and aFina cannot yet redact them per connector, so the token would be stored in plain text. Keep body storage off: the connection health turns degraded with a warning while it is on. Deliveries are still accepted, so no payment is lost.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evo/core pest --no-coverage
```

## License

GPL-3.0-or-later.
