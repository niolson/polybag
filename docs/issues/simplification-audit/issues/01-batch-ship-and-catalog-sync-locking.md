# 01 — Batch Ship and Product Catalog Sync locking

Status: done

## Problem

Two locking/coordination spots stood out after `00cfc28a` simplified order imports to
one short transaction per order:

1. **`BatchLabelService::createBatch()`** ran a separate
   `Shipment::query()->forceIndex('PRIMARY')->whereKey(...)->orderBy('id')->lockForUpdate()->pluck('id')`
   pre-lock before drafting Shipments (`import-reopens-shipped/01`). That prevented both
   the old opposite-order import batch deadlock and an AB/BA deadlock with changed orders
   sharing a `Product` (drafting Shipment 1 takes an InnoDB FK shared lock on its
   `products` row before locking Shipment 2, while an import updating Shipment 2 locks
   Shipment 2 before taking an exclusive lock on that `products` row). However, it left a
   MySQL-specific `forceIndex('PRIMARY')` hint and locked every Shipment twice.
2. **`ProductCatalogSync`** combines `PreventOverlappingImports`, `ProductCatalogSyncRuns`
   (`lockForUpdate()` on `data_sources.product_catalog_sync`), 1-minute job slicing,
   `ProductCatalogSyncSuperseded`, and `DB::transaction(..., attempts: 3)`. Needed a check
   to separate what the single-worker `import-queue` genuinely needs from what is
   overbuilt or based on stale assumptions.

## Resolution

- **`BatchLabelService::createBatch()`:** Removed the `forceIndex('PRIMARY')` pre-lock.
  Drafts Shipments in the caller's selected order, collects `$skipped` inside the
  transaction closure so retries never duplicate skips, creates `LabelBatch` only when at
  least one Shipment drafts, and wraps the transaction with `attempts: 3` to recover
  cleanly from deadlocks against concurrent imports or overlapping batches. Replaced the
  MySQL-only `forceIndex` assertion in `BatchLabelServiceTest` with a selected-order test,
  and added one for the retry.
- **`EloquentPackageDraftWorkflow::createBatchReadyDraft()`:** Reads the Shipment's items and
  their Products after locking the Shipment, with shared locks, instead of using the items
  loaded before it. A draft that waited for an import now packs the lines the import wrote.
- **`ProductCatalogSync`:** Kept the slicing and `ProductCatalogSyncRuns` (79 lines) as-is
  — on-prem runs a single `import-queue` worker for both order imports and catalog syncs,
  so 1-minute slicing is what keeps order imports from stalling behind a large catalog
  sync, and atomic page + cursor commits make failed runs resumable. Tightened stale
  comments in `ProductCatalogSync.php` and `PreventOverlappingImports.php` that described
  a nonexistent opposite lock order on `data_sources` during order imports.

## Comments

- 2026-12-24: First draft sorted Shipments by ID without the pre-lock or `attempts: 3`;
  review raced it on MySQL 8.4 and caught the shared-`Product` FK deadlock against a large
  import (3/3 Batch Ship failures). Replaced with drafting in selected order, collecting
  `$skipped` inside the closure, and `DB::transaction(..., attempts: 3)`.
- 2026-12-24: The first race of that version selected orders newest first, which never
  deadlocks with an import, so its clean result showed nothing about the retry. Raced again
  in both orders, with an import adding 40 lines to a selected order: the retry worked, but
  4 of 12 Batch Ships failed with "Some items are not packed yet" and 5 drafted the order
  with its old line. The items were loaded before the Shipment was locked. The failure
  predates this work; drafting the old lines was not seen with the pre-lock. With the items
  read after the lock, all 12 succeeded.
