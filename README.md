# aFinaKoFi

aFinaKoFi helps Evolution CMS site owners receive Ko-fi support, membership and shop notifications by registering a Ko-fi connector on the [aFina](https://github.com/elcreator/aFina) integration kernel with an encrypted verification token and a ready webhook address.

It needs aFina only: no sCommerce, no Finance layer.

## Features

- `kofi` connector (notifications only, no operations) with `live` and `test` environments, each with its own webhook address.
- Verification token stored encrypted; never shown in logs, health reports or API responses.
- Webhook address and Ko-fi page link ready to copy.
- [Donation button snippet](docs/button.md) without third-party requests before a click.

- Receives Ko-fi webhooks through the aFina intake: checks the verification token, answers 200 once the delivery is recorded, takes a retried delivery once, and quarantines an authentic event of an unknown type instead of failing it (Ko-fi would keep retrying).
- Keeps every accepted event, verification token removed, in `afina_kofi_events` (run the migrations after install). Events stay `pending` until an event handler processes them, so nothing received before the fact-building release is lost. An authentic event that cannot be processed (unknown type, missing id) is answered 200 and kept as `quarantined` for recovery. The body aFina keeps on its webhook receipt (with `webhooks.store_body` or the queued handoff) is token-free as well.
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

## Documentation

- [Donation button](docs/button.md): the `kofiButton` snippet and Content Security Policy.
- [Known limits](docs/known-limits.md): what Ko-fi does not report.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evo/core pest --no-coverage
```

## License

GPL-3.0-or-later.
