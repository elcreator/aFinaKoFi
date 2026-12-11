# Changelog

## Unreleased

- Changed: The on/off switch is now `enabled` (`AFINAKOFI_ENABLED`), replacing `enable` (`AFINAKOFI_ENABLE`). When off, only the data subject listener is registered; commands and the `kofiButton` snippet are no longer registered either.
- Added: Webhook intake: form `data` payload, verification token check, test sends bound to the test environment, dedup by message id (the id Ko-fi retries under), quarantine of unknown types.
- Added: Accepted events are kept token-free in `afina_kofi_events` until an event handler processes them (`KofiEventStore::drain()` for the backlog). Quarantined events are kept there too, as `quarantined`.
- Added: Data subject find, export and erase of the stored events through aFina's `evo.SubjectData`.
- Added: The verifier hands aFina a token-free copy of the payload (`VerifiedWebhook::$storedBody`), so receipt bodies kept under `webhooks.store_body`, the queued handoff or quarantine never hold the verification token. The copy is the bare JSON object, so aFina's subject search finds and erases a buyer's email in it. Requires `elcreator/afina` ^0.1.27.
- Added: Payment facts for donations, subscription payments, commissions and shop orders, keyed by Ko-fi transaction id, announced as `PaymentCaptured` events without personal data. A resend that conflicts with the recorded fact is quarantined (`fact_conflict`), not announced.
- Added: `afinakofi:drain` (every minute) for the pending backlog; failing events are counted and quarantined after `events.max_attempts`; health shows pending and quarantined counts.
- Added: `afinakofi:scrub-events` (hourly) minimises processed events after `events.scrub_processed_after_days`.
- Added: Subscription state from payments (Ko-fi reports no cancellation): a subscriber is active until the last payment plus one month plus `subscriptions.grace_days`, lapsed after, active again on a later payment; announced as `SupportStatusChanged`. The subscriber is an HMAC of the email under a per-connection secret kept with the connection's encrypted credentials, so no email is stored; erasure recomputes the key from the subject's email. `afinakofi:lapse-subscriptions` runs hourly; health warns when active subscriptions see no webhook for `subscriptions.silent_days`.
- Added: A failed event waits 1, 2, 4... minutes (up to `events.max_backoff_minutes`, 60) before the drain retries it (`afina_kofi_events.next_attempt_at`); health counts events waiting for a retry separately. `afinakofi:requeue` returns quarantined events to pending (`--id`, `--connection`, `--all-quarantined`, `--dry-run`; refuses to run without a filter); erased, scrubbed and test events are not returned and are reported.
- Added: Configuration reference (`docs/configuration.md`), with a test that it lists every config key and environment variable.
- Changed: README shortened, docs pages added (button, known limits).

## 0.1.0

- Package skeleton: service provider, config, English messages.
- Ko-fi connector: encrypted verification token, live/test environments, webhook address, Ko-fi page link, local health.
