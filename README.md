# aFinaKoFi

aFinaKoFi helps Evolution CMS site owners receive Ko-fi support, membership and shop notifications by registering a Ko-fi connector on the [aFina](https://github.com/elcreator/aFina) integration kernel with an encrypted verification token and a ready webhook address.

It needs aFina only: no sCommerce, no Finance layer.

## Features

- `kofi` connector (notifications only, no operations) with `live` and `test` environments, each with its own webhook address.
- Verification token stored encrypted; never shown in logs, health reports or API responses.
- Webhook address and Ko-fi page link ready to copy.
- [Donation button snippet](docs/button.md) without third-party requests before a click.

Receiving payments (donations, subscriptions, commissions, shop orders) arrives in the next releases.

## Install

```
composer require elcreator/afinakofi
```

aFina (>= 0.1.20) and Evolution CMS ^3.5.9 are required.

## Set up in Ko-fi

1. In aFina, add a Ko-fi connection and set the page name and, once copied, the verification token.
2. Get the webhook address: the connection health message shows it, or run `php artisan afinakofi:webhook-url <connection id>`. The connection reports not ready until the webhook intake is installed.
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
