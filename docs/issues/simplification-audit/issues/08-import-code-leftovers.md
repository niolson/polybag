# 08 — Import code leftovers

Status: needs-triage

## Problem

Several defensive pieces and small leftovers remain in `app/Services/ShipmentImport/`
after the `00cfc28a` write-path simplification and the `AGENTS.md` real-world trigger
guardrail:

- **PostgreSQL `bytea` and `DOUBLE` ID handling:** `AGENTS.md` now says pathological ID
  types belong as a one-line requirement in `docs/data-sources/database.md` rather than
  runtime code. The `bytea` handling in `DatabaseSource` also carries a 181-line test
  file.
- **`StoredOrderCheck`:** Re-reads every order just written to verify stored unit totals.
  The "no SKU" warning is useful; the post-write re-read check is worth questioning.
- **Small leftovers:**
  - `ShipmentWriteOutcome::isUpdated()` and `isSkipped()` have no callers.
  - `ShipmentImportService::forSource()` and `forRecord()` duplicate their setup.
  - `ShipmentItemImporter`'s inner transaction is now redundant inside the per-order
    transaction in `ShipmentImportService::runOrderTransaction()`.

## Questions to answer

- Move `bytea`/`DOUBLE` ID constraints to `docs/data-sources/database.md` and delete the
  runtime conversion/guards?
- Trim `StoredOrderCheck` down to the missing-SKU warning and clean up the three small
  leftovers?
