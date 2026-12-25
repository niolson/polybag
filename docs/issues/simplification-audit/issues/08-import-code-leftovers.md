# 08 — Import code leftovers

Status: done

## Problem

Several defensive pieces and small leftovers remained in `app/Services/ShipmentImport/`
after the `00cfc28a` write-path simplification and the `AGENTS.md` real-world trigger
guardrail:

- **PostgreSQL `bytea` and `DOUBLE` ID handling:** `AGENTS.md` states pathological ID
  types belong as a one-line requirement in `docs/data-sources/database.md` rather than
  runtime code. The `bytea` handling in `DatabaseSource` also carried a 181-line test
  file.
- **`StoredOrderCheck`:** Re-read every written order (`shipment_items JOIN products`)
  to verify stored unit totals.
- **Small leftovers:**
  - `ShipmentWriteOutcome::isUpdated()` and `isSkipped()` had no callers.
  - `ShipmentImportService::forSource()` and `forRecord()` duplicated their setup.
  - `ShipmentItemImporter`'s inner `DB::transaction()` was redundant inside the per-order
    transaction in `ShipmentImportService::runOrderTransaction()`.

## Resolution

- **Moved `bytea` and `DOUBLE` ID constraints to docs:**
  - Removed `DatabaseSource::readable()` (5 call sites) and deleted
    `tests/Feature/DatabaseImportByteaTest.php`.
  - Removed `SourceRecordId::losesDigits()` and the float-rounding test in
    `tests/Feature/ImportSharedRecordIdTest.php`.
  - Documented in `docs/data-sources/database.md` that ID/text columns must be integer or
    text types (cast `DOUBLE`/`FLOAT` and PostgreSQL `bytea` in SQL) and that `quantity`
    must be a whole number.
- **Replaced `StoredOrderCheck` with in-memory reporting:**
  - Deleted `app/Services/ShipmentImport/StoredOrderCheck.php` (eliminating the extra
    post-write `shipment_items JOIN products` query per written order).
  - `ShipmentItemImporter` now collects missing-SKU and unknown-SKU (when
    `auto_update_products=false`) warnings in memory on `ShipmentItemImportResult::$warnings`
    (deduplicating barcode-repeated rows) and `ShipmentImportService` records them with
    the same error message format.
  - Hardened `ShipmentItemImporter::refuseSharedLineIds()` to also refuse orders that mix
    ID'd and ID-less lines for the same SKU (which `StoredOrderCheck` previously only
    spotted after overwriting the ID'd line's quantity).
  - Removed `StoredOrderCheck`-only tests (fractional-quantity MySQL rounding and direct
    missing-reference check) from `tests/Feature/ImportStoresWhatTheSourceSentTest.php`,
    and added barcode-deduplication coverage.
- **Cleaned up small leftovers:**
  - Removed unused `ShipmentWriteOutcome::isUpdated()`, `isSkipped()`, and `hasPackages`
    (only used by `StoredOrderCheck`).
  - Simplified `ShipmentImportService::forRecord()` to delegate to `forSource()`.
  - Removed the redundant inner `DB::transaction()` from `ShipmentItemImporter::import()`
    and updated the two rollback tests in `tests/Feature/ShipmentItemsVersionTest.php` to
    run through `ShipmentImportService::forSource()`.

## Comments

- 2026-12-25: Confirmed moving `bytea`/`DOUBLE` to docs, dropping the `StoredOrderCheck`
  DB re-read in favor of in-memory missing/unknown-SKU warnings in `ShipmentItemImporter`,
  and cleaning up all three small leftovers. Verified with import test suite, Pint, and
  PHPStan.
