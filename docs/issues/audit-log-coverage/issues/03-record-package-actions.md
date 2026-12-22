# Record Package actions

Status: needs-triage
Category: enhancement
Repo: `polybag`

> *Part of [`audit-log-coverage`](../PRD.md). Blocked by
> [`01`](01-audit-conventions-and-hand-edits-to-shipments.md).*

## Problem

The label lifecycle of a Package is already in the Audit Log. What is missing are the
hand actions around it: a Manager changes a Package's weight, dimensions, or items after
it was packed, or deletes an unshipped Package. Also missing is whether tracking ever
reached the order's connection. Both matter when a carrier adjustment or a customer's
missing tracking is being investigated.

## Package actions

| Action | Written by | Logged today | Change |
|---|---|---|---|
| Created (packed) | `EloquentPackageDraftWorkflow`, `PackagingService` → `PackageCreated` | Yes, with source Pack, Ship, Manual Ship, or Batch Ship | None |
| Label bought | `PackageShipped` | Yes | None |
| Label voided (in PolyBag, or reconciled from Shopify) | `PackageCancelled`, `ShopifyFulfillmentSynchronizer` | Yes | None |
| Label printed or reprinted | `EloquentPackageLabelWorkflow` | Yes | None |
| Unresolved purchase settled by hand | `UnresolvedPurchaseResolver`, `ShopifyShippingLabelService` | Yes | None |
| Weight, dimensions, or `exported` edited by hand | `EditPackage`; `PackagesRelationManager` `EditAction` (on the Shipment page, same five fields) | No | `ModelUpdated`, `source: edit`, old and new `length`, `width`, `height`, `weight`, `exported` |
| Package item added, edited, or removed by hand | `PackageItemsRelationManager`: create, edit, delete, `DeleteBulkAction` | No | `ModelUpdated` under the **Package**, `source: edit`: SKU, product name, quantity before and after |
| Deleted (unshipped only) | `EditPackage` `DeleteAction`; `PackagesRelationManager` delete and `DeleteBulkAction` | No | `ModelDeleted` with `shipment_id`, `shipment_reference`, and the dimensions in `old_values` (as `AuditableObserver::deleted()` does), written in `->after()` |
| Tracking sent to every connection | `PackageExportService::markPackageExportedWhenAllDestinationsSettled()` | No (only the `package_exports` rows) | New `PackageExported`, `system`, `source: export`. `metadata` lists the connections sent to and those skipped. Written once, when `exported` turns true |
| Export to a connection failed for good | `PackageExportService`, when the `PackageExport` row becomes `PermanentlyFailed` | No | New `PackageExportFailed`, `system`, `source: export`, with the connection and the error |

Out of scope:

- **Draft saves on the Pack page.** Each scan and weight reading saves the draft. Logging
  every save would be noise, and the Package's final state is in `PackageCreated` and
  `PackageShipped`.
- **Retryable export failures.** They repeat every five minutes until they settle.
- **Packages removed by `ArchiveShipments`**, a retention job.

## Sketch

- **New `AuditAction` cases: `PackageExported` and `PackageExportFailed`.** Under the
  PRD's convention 5, `ModelUpdated` ("Updated") would mislead for both. Nothing a person
  edited changed; an export happened or failed.
- **Edits:** one small helper takes the five fields before saving and diffs them after.
  `EditPackage` calls it from `beforeSave()` and `afterSave()`. The `PackagesRelationManager`
  `EditAction` calls it from `->before()` and `->after()`. Write a row only if something
  changed.
- **Package items:** snapshot in `->before()` on the `EditAction` (after save, the old
  quantity is gone), and record in `->after()` on every action.
- **Deletes:** one helper called from `->after()` on the three delete actions. Do not
  chain a second `->before()`: Filament keeps only one, and the existing shipped and
  unresolved-purchase guards live there. `->after()` also means a delete that fails or is
  canceled by a guard writes nothing. The record is still in memory, so `shipment_id` and
  the dimensions can be read.
- **Export success:** replace `$package->update(['exported' => true])` with a
  conditional update,
  `Package::whereKey($package->id)->where('exported', false)->update(['exported' => true]) === 1`,
  and write the row only when it returns true. Two export workers racing on the same
  Package then write one row, and a re-run against an exported Package writes none.
  `PackageExportStatus::settled()` counts `Skipped` (Demo writes nothing to a live store)
  as settled, so build the `reason` from the statuses: *"Tracking sent to Shopify"*,
  *"Skipped in Demo: Shopify"*, or both.
- **Export failure:** write the row where the status is set to `PermanentlyFailed`, and
  only on the transition to it.

## Tests

- Editing weight on either edit path records old and new values. A save with no change
  records nothing.
- Adding, editing (with the old and new quantity), deleting, and bulk-deleting Package
  items each record a row under the Package.
- Each of the three delete paths records one row with `shipment_id` in `old_values`. A
  delete blocked by a guard records nothing, and the guards still block.
- A successful export records one `PackageExported` row. Re-running the export adds none.
  A Demo export names the skipped connection as skipped.
- A permanent failure records one `PackageExportFailed` row naming the connection. A
  retryable failure records none.

## Comments

- **2026-12-21**: Opened when the feature was refocused on recording. This was a triage
  question in the old `02` ("are manual Package edits worth auditing?"), answered yes for
  hand edits and deletes, and no for draft saves.
- **2026-12-21 (review)**: Added the `PackagesRelationManager` `EditAction` and
  `PackageItemsRelationManager`, both missed before. The export entries get their own
  `AuditAction` cases, tell skipped from sent, and use a conditional update so racing
  workers write one row. Deletes record in `->after()` with `old_values`.
