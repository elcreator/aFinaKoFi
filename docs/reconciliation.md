# Reconciliation with a Ko-fi export

Back to the [README](../README.md).

Ko-fi retries an unanswered webhook only a limited number of times and has no way to read past payments, so after a longer outage the transaction export (CSV) from your Ko-fi account is the only way to find what was missed.

In Ko-fi open Payments & Orders and use the CSV button above the list, on the right. It appears only once your page has a transaction.

```
php artisan afinakofi:import {connection} {file.csv} [--dry-run]
```

- A payment in the export with no recorded fact becomes a fact (same identity as a webhook payment: family and Ko-fi transaction id) with `evidence_ref` `import`, and is announced as `PaymentCaptured` like any other.
- A payment already recorded stays as it is. Repeating the import, or a webhook arriving later, adds nothing.
- Differences are only reported, never corrected: a payment whose amount or currency differs from its fact (`mismatched`), and a fact inside the export's period that the export lacks (`missing_in_export`). The command prints their Ko-fi transaction ids, the last report per connection is kept in `kofi_reconciliations` (counts and ids only), and connection health shows a warning (`checks.reconciliation`) until a later import finds none.
- Dashboard test transactions and rows that do not fit (bad transaction id, unknown type, invalid amount) are skipped and counted.
- Names, emails, messages and addresses in the file are never read or stored.
- `--dry-run` reads and reports without recording anything.

## Unverified export format

Ko-fi publishes no schema for the export file, and its support confirmed (2026-12-16) that columns may be added or reordered; it includes a tax breakdown. Headers, date format, gross or net amounts, and how refunds appear are not confirmed. The reader therefore matches columns by name (case and punctuation ignored) and treats these as unverified guesses; check them against your own export:

| Field | Header names accepted | Notes |
| --- | --- | --- |
| Transaction id | `TransactionId`, `Transaction Id`, `Ko-fi Transaction Id`, `TxId` | required |
| Type | `TransactionType`, `Type` | required; Donation, Tip, Subscription, Membership, Commission, Shop Order, Shop item |
| Amount | `Received`, `Amount`, `Total` | required; decimal with a dot, as in webhooks |
| Currency | `Currency` | required; ISO 4217 |
| Time | `DateTime (UTC)`, `DateTime`, `Date`, `Timestamp` | optional, taken as UTC; without times for every row `missing_in_export` is not checked |

The delimiter (comma or semicolon) is detected. A file missing a required column is refused with its name (`missing_column_amount`). A file where two columns match the same field, such as `Received` and `Total`, is refused too (`ambiguous_column_amount`), because the amounts may differ: check which one equals the amount in your webhooks and remove the other from a copy of the file. Facts first seen in an export carry only the family: the subscription first-payment flag and tier, and shop items, are known only from webhooks, and an import does not change subscription state: a subscriber whose renewal webhook was lost still lapses, until their next payment arrives by webhook.
