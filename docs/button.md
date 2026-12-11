# Donation button

Back to the [README](../README.md). All options: [Configuration reference](configuration.md).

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

## Content Security Policy

Before a click the page needs only the inline loader: allow it with a nonce (`&nonce=`) or a hash. After a click the Ko-fi
widget needs `script-src https://storage.ko-fi.com`, `frame-src https://ko-fi.com`, `img-src https://*.ko-fi.com` and
`style-src 'unsafe-inline'`. The widget is third-party code (unverified list): check the browser console and allow only what it reports.
