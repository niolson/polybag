# Record what imports change on a Shipment

Status: done
Category: enhancement
Repo: `polybag`

> *Part of [`audit-log-coverage`](../PRD.md). Builds on
> [`01`](01-audit-conventions-and-hand-edits-to-shipments.md) (done), and reuses its
> Shipment field lists and diff helper, `ShipmentAuditDiff`.*

## Problem

A later import can write a connection's address back over a Manager's fix. Which one
wins is the connection's existing-imports setting, by design. The Audit Log cannot show
that it happened. With `shipment-holds/04` the Shipment can be held again for the same
address problem, and nobody can tell why.

Imports write a `ShipmentUpdated` row for every existing Shipment they touch.
`ImportRunRecorder::recordShipmentEvent()` dispatches an event, and
`AuditLogListener::handleShipmentUpdated()` handles it. Each row has:

- empty `old_values`, `new_values`, and `metadata`, even when nothing in the row changed
  (under `on_existing = update`)
- no connection named
- no `system: true`. **Run Import Now** queues the import, so nobody is signed in and the
  row already has no user, but it records the worker's `127.0.0.1` as an IP. An import
  run inside a signed-in request would be credited to that person
- its own insert: one per Shipment, through an event that only this listener handles

The other writes that happen during an import, closing a Shipment at its source and
repointing a Shopify fulfillment order, also leave out `system: true`, and name no
`source` or connection.

## Shipment actions

| Action | Written by | Logged today | Change |
|---|---|---|---|
| Imported (new Shipment) | `ShipmentImportService` → `ImportRunRecorder` | Yes: one insert each, no connection | `ShipmentImported`, `system`, connection named, batched. `shipment_reference` stays in `new_values` |
| Changed by an import: allow-listed fields | `ShipmentBatchWriter` | Empty row, even when nothing changed | `ShipmentUpdated` with old and new values |
| Address, recipient, or contact changed by an import | `ShipmentBatchWriter` | Same | `pii_fields_changed`: field names only |
| Items changed by an import: a line created or removed, or its product, quantity, value, or transparency changed | `ShipmentItemImporter` | Same | `items_changed: true` |
| Re-read with no change (formatting-only differences included) | — | Empty row | Nothing |
| Closed because it left the source feed | `SourceClosureApplier` | Yes, without `system` | Add `system: true`, `source: import`, and the connection |
| Shopify fulfillment order repointed during an import | `ShopifyFulfillmentOrderRepointer` | Yes, without `system` | Add `system: true`, `source: import`, and the connection |

## Sketch

- **Compute the diff where the existing rows are already loaded.** `ShipmentBatchWriter`
  loads `$existing` before `Shipment::upsert()`. Diff each existing row against what will
  be written, using `01`'s helper and its normalization. Address fields compare ignoring
  case and whitespace, so a source that sends `123 MAIN ST` where PolyBag holds
  `123 Main St` logs nothing, matching what validation already does. One catch:
  `status_origin` is written in a separate query after the upsert when
  `$row['status'] !== 'open'`, so include it in the diff. Return the pending audit rows on
  the write result rather than writing them now.
- **Have `ShipmentItemImporter` report whether items changed.** It already loads the
  existing items, so it knows: a line was created, a line was removed by the bulk delete,
  or an updated line's `wasChanged(['product_id', 'quantity', 'value', 'transparency'])`
  is true. These are the item fields `01` logs for a hand edit, so an import that writes
  over a Manager's transparency or value fix is recorded too. A line that only gains its
  `source_item_id` has not changed. Return this apart from the stats, because
  `ImportRunRecorder::addStats()` accepts only its own keys. If items changed on an
  existing Shipment, mark its row `items_changed: true`, adding a row if items were the
  only change. Two signals not to use: the `items_updated` counter counts no-ops and
  misses removed lines, and `items_version` ignores value and transparency (it tracks
  what a pack slip prints, and stays as it is).
- **Drop no-ops.** An existing Shipment with no field change and no item change gets no
  row.
- **Write once per batch.** Add `AuditLog::recordMany()`, sharing row assembly with
  `record()`. `insert()` skips what Eloquent does on `create()`, so `recordMany()` must do
  three things itself:
  - set **`created_at => now()`**. The column is nullable with no default, so a missing
    timestamp would land `NULL` and break sorting, date filters, and `PurgeData`
    retention
  - JSON-encode `old_values`, `new_values`, and `metadata` once (the casts would encode
    them on `create()`)
  - write enum scalar values

  Write the batch's `ShipmentImported` and `ShipmentUpdated` rows in one call, inside the
  batch's transaction. Bursty imports of around 3,000 orders are mostly new Shipments,
  so this matters for import speed.
- **Mark orders exported last.** `importBatch()` marks each order exported at the source
  inside the items loop. Split that into a second loop: import every Shipment's items,
  write the audit rows, then mark orders exported, skipped ones included. Otherwise a
  failed audit insert would roll the batch back here after a Database source had marked
  its orders exported, and the source might never offer them again.
- **Stamp each row** with `system: true`, `source: import`, `data_source_id`,
  `data_source_name`, and a `reason`: *"Imported from {connection name}"* for a new
  Shipment, *"Updated by import from {connection name}"* for a changed one. All but
  `system` go in `metadata`.
- **Closures and repoints:** pass `system: true` to the `AuditLog::record()` calls in
  `SourceClosureApplier` and `ShopifyFulfillmentOrderRepointer`, and add the same
  `source`, `data_source_id`, and `data_source_name` to their `metadata`. Keep their
  existing reasons and other metadata. Pass the `DataSource` in from the callers, which
  already hold it, rather than loading it for each Shipment.
- **Remove the old path:** `recordShipmentEvent()`, the `ShipmentImported` and
  `ShipmentUpdated` events, and their listener methods. Nothing else listens to them.

## Tests

- **Update** `tests/Feature/Events/ShipmentImportEventsTest.php`: it asserts per-row
  event dispatch, so assert batched `audit_logs` rows instead.
- **Update** `tests/Feature/ShipmentHoldsValidationGateTest.php`: a no-op re-import
  under `on_existing = update` now writes `0` rows, not `1`.
- A re-import that changes the address records field names, `system`, and the
  connection. A re-import that changes only the address's case or spacing records
  nothing. A re-import that changes only items records `items_changed`, whether a
  line was added or removed, or only its quantity, value, or transparency changed. A
  re-import with the same items does not. A change to a closed status records
  `status_origin`.
- A new Shipment's row has `shipment_reference` in `new_values`, the connection, and its
  reason.
- An import run by calling `ShipmentImportService` directly while signed in records no
  user and no IP, for import rows, closures, and repoints alike. Going through the queued
  job would not test this, because nobody is signed in there. Closures and repoints name
  the connection.
- If writing the audit rows fails, the batch rolls back and no order in it is marked
  exported.
- `recordMany()` rows have `created_at` set, and round-trip through the `AuditLog` casts
  (no double-encoded JSON, enums read back as enums).
- Check the closure tests (`ShopifyClosesShipmentsOnImportTest`,
  `AmazonClosesShipmentsOnImportTest`) for assertions on `user_id`.

## Comments

- **2026-12-20**: Written into `shipment-edit-history/01` and checked against the
  codebase. That found the `status_origin` write after the upsert, the mixed value types
  that need normalizing, the double-encoding risk in `insert()`, and that
  `items_version` is the right item signal.
- **2026-12-21**: Split out of `01` as its own issue. It is the largest and riskiest
  piece of the feature.
- **2026-12-21 (review)**: `recordMany()` must set `created_at` itself. Formatting-only
  address differences must not log, so the diff uses `addressChanges()`'s
  normalization. Closures and repoints during an import get `system: true`.
- **2026-12-22 (triage)**: Item changes now include value and transparency, which `01`
  logs for hand edits, so `ShipmentItemImporter` reports them and `items_version` is no
  longer the signal. Closures and repoints also name the connection. Orders are marked
  exported only after the audit rows are written. Corrected the claim that Run Import Now
  credits the person who clicked it: the import is queued, so nobody is signed in. Ready
  for an agent.
- **2026-12-22 — Done.** `ShipmentBatchWriter` diffs each rewritten Shipment with
  `ShipmentAuditDiff` and returns the diffs on `ShipmentBatchWriteResult::$auditDiffs`.
  `ShipmentItemImporter::import()` returns a `ShipmentItemImportResult` (stats and
  `itemsChanged`). It compares the lines before and after the whole item import rather
  than calling `wasChanged()` on each write, so two source rows for one line that end
  where they started are not a change. `ShipmentImportService::auditBatch()` writes the
  batch through `AuditLog::recordMany()`, and orders are marked exported after it.
  `DataSource::importAuditMetadata()` is the `source` and connection shared by import
  rows, closures, and repoints. The two events, their listener methods, and
  `recordShipmentEvent()` are gone. Tests: `tests/Feature/AuditShipmentImportsTest.php`,
  and assertions added to the closure and repoint tests.
- **2026-12-22 (review)**: Three fixes. A Shipment with two source rows in one batch, one
  written and one skipped, now records its change. A Shipment whose record ID comes back
  in another case is no longer recorded as imported; the mismatch behind it is
  [`database-record-id-case/01`](../../archive/database-record-id-case/issues/01-match-record-ids-the-way-mysql-does.md).
  A padded item value is trimmed and a blank one becomes `null`, rather than stopping the
  import.
