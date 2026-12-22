# Record what imports change on a Shipment

Status: needs-triage
Category: enhancement
Repo: `polybag`

> *Part of [`audit-log-coverage`](../PRD.md). Blocked by
> [`01`](01-audit-conventions-and-hand-edits-to-shipments.md), and reuses its Shipment
> field lists and diff helper.*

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
- no `system: true`, so an import started by **Run Import Now** is credited to the
  person who clicked it
- its own insert: one per Shipment, through an event that only this listener handles

The other writes that happen during an import, closing a Shipment at its source and
repointing a Shopify fulfillment order, also leave out `system: true`.

## Shipment actions

| Action | Written by | Logged today | Change |
|---|---|---|---|
| Imported (new Shipment) | `ShipmentImportService` → `ImportRunRecorder` | Yes: one insert each, no connection | `ShipmentImported`, `system`, connection named, batched |
| Changed by an import: allow-listed fields | `ShipmentBatchWriter` | Empty row, even when nothing changed | `ShipmentUpdated` with old and new values |
| Address, recipient, or contact changed by an import | `ShipmentBatchWriter` | Same | `pii_fields_changed`: field names only |
| Items changed by an import | `ShipmentItemImporter` | Same | `items_changed: true` |
| Re-read with no change (formatting-only differences included) | — | Empty row | Nothing |
| Closed because it left the source feed | `SourceClosureApplier` | Yes, without `system` | Add `system: true` |
| Shopify fulfillment order repointed during an import | `ShopifyFulfillmentOrderRepointer` | Yes, without `system` | Add `system: true` |

## Sketch

- **Compute the diff where the existing rows are already loaded.** `ShipmentBatchWriter`
  loads `$existing` before `Shipment::upsert()`. Diff each existing row against what will
  be written, using `01`'s helper and its normalization. Address fields compare ignoring
  case and whitespace, so a source that sends `123 MAIN ST` where PolyBag holds
  `123 Main St` logs nothing, matching what validation already does. One catch:
  `status_origin` is written in a separate query after the upsert when
  `$row['status'] !== 'open'`, so include it in the diff. Return the pending audit rows on
  the write result rather than writing them now. Also snapshot each existing Shipment's
  `items_version`.
- **Use `items_version` to detect item changes.** `ShipmentItem::booted()` bumps it on
  product, quantity, and Shipment changes, and a bulk delete bumps it explicitly. It is
  already the exact signal that items changed and a printed pack slip is out of date.
  Do not use `ShipmentItemImporter`'s `items_updated` counter: it counts no-ops and
  misses removed lines. `items_version` ignores `value` and `transparency`, which matches
  pack slip invalidation and is fine here. After the items loop in
  `ShipmentImportService`, read the new versions in one query
  (`Shipment::whereKey($ids)->pluck('items_version', 'id')`). If a version went up, mark
  that row `items_changed: true`, adding a row if items were the only change.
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

  Write the batch's `ShipmentImported` and `ShipmentUpdated` rows in one call. Bursty
  imports of around 3,000 orders are mostly new Shipments, so this matters for import
  speed.
- **Stamp each row** with `system: true`, `source: import`, `data_source_id`,
  `data_source_name`, and a `reason` such as *"Updated by import from Shopify
  connection"*.
- **Add `system: true`** to the `AuditLog::record()` calls in `SourceClosureApplier` and
  `ShopifyFulfillmentOrderRepointer`.
- **Remove the old path:** `recordShipmentEvent()`, the `ShipmentImported` and
  `ShipmentUpdated` events, and their listener methods. Nothing else listens to them.

## Tests

- **Update** `tests/Feature/Events/ShipmentImportEventsTest.php`: it asserts per-row
  event dispatch, so assert batched `audit_logs` rows instead.
- **Update** `tests/Feature/ShipmentHoldsValidationGateTest.php`: a no-op re-import
  under `on_existing = update` now writes `0` rows, not `1`.
- A re-import that changes the address records field names, `system`, and the
  connection. A re-import that changes only the address's case or spacing records
  nothing. A re-import that changes only items records `items_changed`. A change to a
  closed status records `status_origin`.
- A Run Import Now import by a signed-in user records no user and no IP, for import rows,
  closures, and repoints alike.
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
