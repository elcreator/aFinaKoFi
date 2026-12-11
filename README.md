# aFinaKoFi

Ko-fi support, membership and shop notifications for Evolution CMS, built on the [aFina](https://github.com/elcreator/aFina) integration kernel.
It needs aFina only: no sCommerce, no Finance layer.

## What it does

- Registers the `kofi` connector (notifications only, no operations).
- Stores the Ko-fi verification token encrypted; the token is never shown in logs, health reports or API responses.
- Gives you the webhook address to copy into Ko-fi and the link to your Ko-fi page (`ko-fi.com/<page>`).
- Supports `live` and `test` environments, each with its own webhook address.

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

## Button snippet

```
[[kofiButton? &slug=`your-page` &text=`Support me` &color=`#00B9FE`]]
```

Defaults come from `cms.settings.aFinaKoFi.button` (`slug`, `text`, `color`); snippet parameters override them.
Optional `&nonce=` is copied onto the inline loader script for a CSP that uses nonces. A per-request nonce needs the uncached
call `[!kofiButton? &slug=`your-page` &nonce=`...`!]`: a cached `[[...]]` call would replay the first request's nonce and the CSP would block the loader. The snippet needs no aFina connection.

- Without JavaScript the button is a plain link to `https://ko-fi.com/<page>`. An invalid page name renders nothing.
- Before the visitor clicks, the page makes no request to any `*.ko-fi.com` host and sets no cookie.
- A click loads the Ko-fi widget script once. The floating widget belongs to one page name: clicking a button of another page replaces it. Dispatching a `kofi:consent` event on `document` (for example from a consent
  banner) loads it as well. If the script cannot be loaded, the link opens in a new tab.
- The loader is a few lines of inline script; no third-party code is bundled.

### Content Security Policy

Before a click the page needs only the inline loader: allow it with a nonce (`&nonce=`) or a hash. After a click the Ko-fi
widget needs `script-src https://storage.ko-fi.com`, `frame-src https://ko-fi.com`, `img-src https://*.ko-fi.com` and
`style-src 'unsafe-inline'`. The widget is third-party code (unverified list): check the browser console and allow only what it reports.

## Known limits

Ko-fi has no REST API and sends webhooks only when a payment is made. Therefore:

- cancelling a subscription is not reported;
- refunds and chargebacks are not reported;
- fees are not reported;
- past transactions cannot be read back; only a CSV export from the Ko-fi dashboard is available.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evo/core pest --no-coverage
```

## License

GPL-3.0-or-later.
