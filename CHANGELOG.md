# Changelog

## Unreleased

- Changed: aFina 0.1.68 or newer is required; the suite does not pass on an older one.
- Fixed: `afinakofi:import` refuses an export where two columns match the same field (`ambiguous_column_amount`, for example `Received` and `Total`) instead of using whichever comes first. Ko-fi may reorder columns, so the recorded amount could depend on their order.
- Changed: The docs say where Ko-fi's CSV export is, and what Ko-fi support confirmed about webhook retries, cancellations, refunds and the export format.
- Added: The connection form asks for a short account name and checks the page and the verification token before anything is stored (with aFina 0.1.72).
- Added: `afinakofi:import` reconciles a Ko-fi CSV export with the recorded facts: a payment missed by the webhooks becomes a fact with evidence `import`, known payments stay as they are, and amount or currency differences and facts missing from the export are reported (command output, `kofi_reconciliations`, a health warning) without any correction. The export format is not documented by Ko-fi, so the columns are unverified (`docs/reconciliation.md`).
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
- Fixed: A data subject request that names only a Ko-fi transaction id finds, exports and erases the subscription state after the retention scrub removed the email: `kofi_applied_transactions.subscriber_key` keeps the subscriber key (the HMAC, never the email) of each counted transaction, filled for older rows when their event is scrubbed and every delivery of the transaction carries the same email. Erasure clears the key and keeps the row as the replay guard.
- Fixed: A data subject request by transaction id for a deleted connection now finds, exports and erases all of the subscriber's stored events, not only the named one: the events of the subscriber's linked transactions, and other events carrying the email of a linked transaction whose deliveries all share one email, are found without the connection's key secret, before the erasure clears the links. An unlinked event is then found only while a linked event still holds the email (see Known limits).
- Fixed: After an erasure, the retention scrub no longer restores the erased subscriber's link on their other transactions: `kofi_erased_subscribers` keeps an opaque digest of the erased subscriber key, and the scrub skips any key found there.
- Fixed: The silence warning no longer disappears during a long outage once every subscription has lapsed: it holds until any Ko-fi event arrives. A subscription counts as active at the last event through its period end plus `subscriptions.grace_days`, so one kept active only by its grace keeps the warning too.
- Added: `afinakofi:dismiss-silence {connection}` hides the silence warning of a connection until its next Ko-fi event (`kofi_activity.silence_dismissed_for`); `subscriptions.silence_warning = false` turns it off everywhere. The health message names that command with the connection id.
- Added: Configuration reference (`docs/configuration.md`), with a test that it lists every config key and environment variable.
- Changed: README shortened, docs pages added (button, known limits).

## 0.1.0

- Package skeleton: service provider, config, English messages.
- Ko-fi connector: encrypted verification token, live/test environments, webhook address, Ko-fi page link, local health.
