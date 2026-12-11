# Changelog

## 0.1.0

- Package skeleton: service provider, config, English messages.
- Ko-fi connector: encrypted verification token, live/test environments, webhook address, Ko-fi page link, local health.
- Webhook intake: form `data` payload, verification token check, test sends bound to the test environment, dedup by message id (the id Ko-fi retries under), quarantine of unknown types.
- Accepted events are kept token-free in `afina_kofi_events` until an event handler processes them (`KofiEventStore::drain()` for the backlog). Quarantined events are kept there too, as `quarantined`.
- Data subject find, export and erase of the stored events through aFina's `evo.SubjectData`.
- Health turns degraded with a warning while aFina stores raw webhook bodies (`webhooks.store_body` or the queued handoff), as they would hold the verification token.
