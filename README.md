# aFinaKoFi

aFinaKoFi helps Evolution CMS site owners receive Ko-fi support, membership and shop notifications by registering a Ko-fi connector on the [aFina](https://github.com/elcreator/aFina) integration kernel with an encrypted verification token and a ready webhook address.

It needs aFina only: no sCommerce, no Finance layer.

## Features

- `kofi` connector (notifications only, no operations) with `live` and `test` environments, each with its own webhook address.
- Verification token stored encrypted; never shown in logs, health reports or API responses.
- Webhook address and Ko-fi page link ready to copy.
- [Donation button snippet](docs/button.md) without third-party requests before a click.
- Receives Ko-fi webhooks through the aFina intake: verification token check, answered 200 once recorded, a retried delivery taken once, unknown types quarantined. Accepted events are kept token-free in `afina_kofi_events` (run the migrations after install) and answer aFina's data subject requests.
- Turns every payment (donation, subscription, commission, shop order) into an aFina canonical fact and a `PaymentCaptured` event without personal data; see [Payment facts](docs/payment-facts.md).
- Dashboard test sends go to the `test` environment only: a `live` connection refuses them.

## Install

```
cd core
php artisan package:installrequire elcreator/afinakofi "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

aFina (>= 0.1.68) and Evolution CMS ^3.5.9 are required.

## Set up in Ko-fi

1. In Ko-fi open Settings, API, Webhooks and copy the verification token. In aFina, add a Ko-fi connection with a short account name (such as `main`), the page name and that token.
2. Get the webhook address: the connection health message shows it, or run `php artisan afinakofi:webhook-url <connection id>`.
3. Paste the address (https only) into the same page in Ko-fi.
4. If you regenerate the token in Ko-fi, the old one stops working: update it in the connection.

## Documentation

- [Configuration reference](docs/configuration.md): every option of this package and where it is set.
- [Donation button](docs/button.md): the `kofiButton` snippet and Content Security Policy.
- [Payment facts](docs/payment-facts.md): facts, drain, scrub and manual refunds.
- [Known limits](docs/known-limits.md): what Ko-fi does not report.
- [Reconciliation](docs/reconciliation.md): check payments against a Ko-fi CSV export.

## Turning the package off

Set `AFINAKOFI_ENABLED=false` (or `enabled` in the config file). The package then registers nothing in the core except its data subject listener: the connector, webhook intake, payment facts, schedules, commands and the `kofiButton` snippet stop. Migrations, config and language files stay. Find, export and erase still cover the events stored while the package was on.

Webhooks that arrive while the package is off are not stored or queued for it and are not delivered after it is turned on again. The package has no event consumer of its own, so there is no lossless temporary stop: to keep the events, leave it on and pause the consumers that use them. For a staging copy of a site, set `AFINAKOFI_ENABLED=false`.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evo/core pest --no-coverage
```

## License

GPL-3.0-or-later.
