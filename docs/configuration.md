# Configuration reference

Back to the [README](../README.md).

Every option of this package, in one place. Options of the aFina kernel (webhooks, queues, retention, privacy) are in the
[aFina configuration reference](https://github.com/elcreator/aFina/blob/main/docs/configuration.md); they are not repeated here.

## Where options are set

| Place | What lives there |
| --- | --- |
| `config/aFinaKoFi.php` and environment variables | Package behaviour: switch, event retry and scrub, button defaults. |
| `core/custom/config/cms/settings/aFinaKoFi.php` | Site overrides of the same keys. |
| Manager: aFina connection form | The Ko-fi connection: name, page, environment, verification token. |
| Snippet parameters | The `kofiButton` snippet, per page. |

The package registers no manager module tabs, no EVO system settings and no permissions of its own. Access to the
connection form follows aFina's permissions.

## Package options (`config/aFinaKoFi.php`)

The file is merged under `cms.settings.aFinaKoFi`. To override a key, return only that key from
`core/custom/config/cms/settings/aFinaKoFi.php`. Keys without an environment variable can only be set in that file.

The merge is shallow: only the top-level keys (`enabled`, `events`, `button`) are merged. If your file returns `events` or
`button`, that whole group replaces the package default, and the sibling keys you leave out are gone. Return every key of
the group:

```php
return [
    'button' => [
        'slug' => 'myname',
        'text' => '',
        'color' => '#FF5E5B',
    ],
];
```

A `button` group without `slug` renders no button, even if `AFINAKOFI_BUTTON_SLUG` is set.

| Key | Environment variable | Type, default | Meaning | Details |
| --- | --- | --- | --- | --- |
| `enabled` | `AFINAKOFI_ENABLED` | bool, `true` | Turns the package on. When off, nothing is registered in the core except the data subject listener: no connector, webhook intake, payment fact handler, schedules, commands or `kofiButton` snippet. Migrations, config and language files stay. Stored events stay subject to find, export and erase. | [Payment facts](payment-facts.md) |
| `events.max_attempts` | none | int, `5` | Failed handler runs before a stored event is quarantined. Values below 1 count as 1. | [Payment facts](payment-facts.md#drain) |
| `events.max_backoff_minutes` | none | int, `60` | A failed event is retried after 1, 2, 4... minutes, up to this many. | [Payment facts](payment-facts.md#drain) |
| `events.scrub_processed_after_days` | none | int, `30` | Days after which a processed event loses the supporter's name, email, message, shipping and Discord ids. Payment fields stay. Values below 1 count as 1. | [Payment facts](payment-facts.md#scrub) |
| `subscriptions.grace_days` | none | int, `3` | Days a subscription stays active after its monthly period ended without a new payment. | [Payment facts](payment-facts.md#facts) |
| `subscriptions.silent_days` | none | int, `35` | Days without any webhook, while subscriptions are active, before health warns. | [Known limits](known-limits.md) |
| `subscriptions.silence_warning` | none | bool, `true` | Shows the silence warning in health. `false` turns it off for every connection; `afinakofi:dismiss-silence {connection}` hides it for one connection until its next Ko-fi event. | [Known limits](known-limits.md) |
| `button.slug` | `AFINAKOFI_BUTTON_SLUG` | string, empty | Default Ko-fi page name for the button. | [Donation button](button.md) |
| `button.text` | `AFINAKOFI_BUTTON_TEXT` | string, empty | Default button label. Empty uses the translated default; the label is cut at 60 characters. | [Donation button](button.md) |
| `button.color` | `AFINAKOFI_BUTTON_COLOR` | string, `#00B9FE` | Default button colour: `#rgb` or `#rrggbb`. Anything else falls back to `#00B9FE`. | [Donation button](button.md) |

The verification token is not a config option. It is stored encrypted with the connection.

## Connection form fields

Set in the manager when you add or edit a Ko-fi connection in aFina.

| Field | Kind | Required | Meaning |
| --- | --- | --- | --- |
| Display name (`label`) | public | no | Name shown in the connection list. Up to 100 characters. |
| Ko-fi page name (`page`) | public | no | Name of your Ko-fi page. A pasted `ko-fi.com/<name>` address is reduced to the name. Letters, digits, `_`, `.`, `-`; up to 64 characters. Used for the page link. |
| Environment | aFina connection setting | yes | `live` or `test`. Test sends from Ko-fi are accepted only on a `test` connection. |
| Verification token | secret, write-only | yes | The token from Ko-fi (Settings, API, Webhooks). 1 to 256 characters, no whitespace or control characters. Never shown again after saving. |

## Snippet parameters

`[[kofiButton? &slug=`name` &text=`Support me` &color=`#00B9FE` &nonce=`...`]]`

| Parameter | Default | Meaning |
| --- | --- | --- |
| `&slug=` | `button.slug` | Ko-fi page name. An invalid name renders nothing. |
| `&text=` | `button.text`, then the translated default | Button label. |
| `&color=` | `button.color` | Button colour. |
| `&nonce=` | none | Copied onto the inline loader script for a Content Security Policy with nonces. Needs an uncached call. |

## Precedence

- Button: a snippet parameter wins over `button.*`. An empty parameter counts as not set.
- `button.*` and `enabled`: an environment variable sets the default in `config/aFinaKoFi.php`; the file under
  `core/custom/config/cms/settings/` overrides it.

## Commands

These take no config keys beyond the table above. The scheduled ones are scheduled by the package when `enabled` is on.

| Command | Schedule | Option |
| --- | --- | --- |
| `afinakofi:drain` | every minute | `--limit` (default 500): most events attempted per run. |
| `afinakofi:scrub-events` | hourly | `--limit` (default 500): most events scrubbed per batch. |
| `afinakofi:lapse-subscriptions` | hourly | Marks subscriptions lapsed after the period end plus `subscriptions.grace_days`. |
| `afinakofi:requeue` | manual | Returns quarantined events to pending: `--id`, `--connection`, `--all-quarantined`, `--dry-run`; refuses to run without a filter. |
| `afinakofi:webhook-url {connection}` | manual | Prints the webhook address of a connection. |

## When a change takes effect

- `enabled` is read when the package boots. Changing it needs a restart of long-running workers (queue workers, Octane)
  and a config cache clear if the config is cached.
- `events.*` are read on each run of the command. A scheduler worker that stays alive between runs needs a restart after a
  config cache change.
- `button.*` are read on each render. A cached `[[kofiButton]]` call keeps the old output until the page cache is cleared.
- Connection fields apply on save.
