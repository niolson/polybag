# Audit log conventions, and hand edits to Shipments

Status: done
Category: enhancement
Repo: `polybag`

> *Part of [`audit-log-coverage`](../PRD.md). Builds the conventions every other issue
> in it follows. Blocks `02`, `03`, and `04`.*

## Problem

A Manager can change a Shipment's address, method, dates, duties terms, or line items,
and the Audit Log records none of it. `EditShipment` logs only a status change. So when
an import later writes the source's address back over a Manager's fix, nothing shows
that the Manager made the fix (`02` covers the import side). The Audit Log also has no
exact way to filter to one record: `auditable_id` is only `->searchable()`, a substring
`LIKE`, so searching for `42` also finds `142` and `420`.

## Shipment actions

| Action | Written by | Logged today | Change |
|---|---|---|---|
| Created by hand | `CreateShipment` | No | `ModelCreated`, `source: edit`, with `shipment_reference` |
| Edited by hand: any field on the value allow-list (below) | `EditShipment` | Status only (`auditStatusChange()`) | One `ShipmentUpdated` row per save, with old and new values for the allow-listed fields that changed. This replaces `auditStatusChange()` |
| Address, recipient, or contact edited by hand | `EditShipment` | No | The same row, with `pii_fields_changed: [...]` listing field names only |
| Line item added, edited, or removed | `ShipmentItemsRelationManager`: create, edit, delete, `DeleteBulkAction` | No | `ShipmentUpdated` under the **Shipment**: product ID, SKU, product name, quantity, value, and transparency before and after |
| Deleted | `EditShipment` `DeleteAction` | No | `ModelDeleted` with `shipment_reference` in `old_values` and the IDs of the Packages deleted with it in `metadata['deleted_package_ids']`, written in `->after()` |
| Held, or hold released (single and bulk) | `ShipmentHoldService` | Yes | None |
| Closed at its source | `SourceClosureApplier` | Yes, but without `system` | `system: true` → [`02`](02-record-what-imports-change-on-a-shipment.md) |
| Address validation failed | `AuditLogListener` | Yes | None |
| Shopify fulfillment order repointed, replaced, or canceled | Repointer, replacer, canceller services | Yes | Repointer gets `system: true` → `02` |
| Imported, or changed by an import | `ShipmentImportService` | Noisy and empty | → `02` |
| Package actions | Several | Mostly | → [`03`](03-record-package-actions.md) |

Out of scope: validation attempts that succeed (`AddressValidationAnswer` already records
them), pick batch membership, pack slip printing (print receipts record that), and
Shipments re-pointed in bulk when an Unmapped reference is mapped (`04` records the count
on the Shipping Method).

## Sketch

**Conventions in `AuditLog::record()`:**

- `system: true` sets `ip_address = null` as well as `user_id = null`.
- Write `auditable_id` as `$auditable !== null ? (string) $auditable->getKey() : null`.
  The column is `VARCHAR(255)` because `Setting` has a string key. Keep `null` as `null`,
  or entries with no record (such as `ImportCompleted`) become `""`.

**Shipment field lists, kept on `Shipment` next to `PII_FIELDS` and `CUSTOMS_FIELDS`:**

- **Value allow-list** (old and new values are logged): `shipment_reference`,
  `channel_id`, `status`, `status_origin`, `shipping_method_id`, `location_id`, `ship_by`,
  `deliver_by`, `duties_terms`, `value`, `currency`, `seller_tax_regime`,
  `seller_tax_number`, `export_itn`. The seller's tax registration belongs to the client,
  not the customer, and is not in `PII_FIELDS`. `shipment_reference` and `channel_id` are
  both editable on the form and neither is PII.
- **Name-only list** (logged under `pii_fields_changed`): `Shipment::ADDRESS_FIELDS`,
  plus `first_name`, `last_name`, `company`, `phone`, `phone_extension`, `email`,
  `recipient_tax_id`, `recipient_tax_id_type`, and `residential`.
- A test asserts that the value allow-list and `Shipment::PII_FIELDS` do not overlap.
- `residential` is not on the edit form, so a hand edit never changes it. It is on the
  name-only list for `02`'s imports.

**`metadata` on every row:** `source: edit` and a `reason`, per the PRD. The reasons are
`Created by hand`, `Edited by hand`, `Deleted by hand`, `Item added by hand`,
`Item edited by hand`, and `Item removed by hand`.

**One comparison helper, also used by `02`.** One option is
`ShipmentAuditDiff::between(array $before, array $after)`. Normalize both sides before
comparing, or the same value reads as a change:

- Address fields: the normalization `Shipment::addressChanges()` uses, which ignores
  case and collapses whitespace. Validation already treats `123 MAIN ST` and
  `123 Main St` as the same address. The audit diff must too, or every
  `on_existing = update` import logs a change. `addressChanges()` returns four buckets of
  booleans, not field names, so pull its normalizer out to share rather than calling it.
- Other name-only fields: trim, blank to `null`; `residential` as `?bool`.
- Values: enums to `->value`, dates to `Y-m-d`, IDs to `?int`. Decimals become a
  fixed two-place string (`number_format((float) $v, 2, '.', '')` when not `null`).
  `value` is cast `decimal:2` (`'12.50'`), but an import passes raw input (`12.5` or
  `'12.5'`), so plain string casting would log a change on every re-import.

**`EditShipment`:** snapshot the tracked fields before saving, and diff in `afterSave()`
against the saved model. `Shipment::saving()` normalizes `country` and
`state_or_province` and trims `phone`, so diffing against the form data would log
changes that never happened. (`saving()` does not reformat `phone`; the parsed form goes
to `phone_e164`. A reformatted phone number is a real change to `phone` and is logged by
name.) If nothing tracked changed, write nothing. Record first in `afterSave()`, where
`auditStatusChange()` runs today, before `validateChangedAddress()` revalidates and
refreshes the Shipment.

**`ShipmentItemsRelationManager`:** snapshot the item in `->before()` on the
`EditAction`. After save, Eloquent has already synced the original values, so
`->after()` alone cannot see the old quantity. Record in `->after()` on every action
(create, edit, delete, bulk delete), one row under the parent Shipment each time. Every
row names the item in `metadata` by its SKU and product name, so an edit to quantity
alone still says which item it was. The tracked values are the product (ID, SKU and name),
`quantity`, `value`, and `transparency`. A create puts them all in `new_values` and a
delete in `old_values`. An edit puts only the ones that changed in `old_values` and
`new_values`, compared with the same normalization (`value` as a two-place string,
`transparency` as `bool`). An edit that changes none of them writes nothing.

**Deletes (`EditShipment`, and every delete in `03`):** record in `->after()`. Filament
keeps only one `->before()` closure, so chaining a second would silently replace the
existing guards. `->after()` also means a delete that fails writes nothing. The record
is still in memory there, so its attributes can be read.

**Packages deleted with a Shipment:** `packages.shipment_id` cascades on delete, so
deleting a Shipment also deletes its Packages (the guard allows this only when none is
shipped). By `->after()` they are gone from the database. Extend the existing
`->before()` closure to note their IDs once both guards have passed (it already loads
`packages`), and put them in the delete row as `metadata['deleted_package_ids']`, an
empty list when there were none. The Packages' own audit rows stay keyed to those IDs,
so they can still be found. No separate row is written per Package. Whether such a delete
should be allowed at all, since it also takes voided Labels with it, is
[`package-label-history/06`](../../package-label-history/issues/06-keep-label-history-when-a-package-is-deleted.md).

**Audit Log filter:** add an exact `auditable_id` filter next to the `auditable_type`
filter, and bind its value as a string. Together the two filters show "everything for
this record", which is the goal of this feature.

## Tests

- Editing an address records field names and no address values. Editing method,
  location, dates, or customs values records old and new values. A save that changes
  nothing records nothing.
- A change that normalization undoes records nothing: country case, an address differing
  only in case or spacing, a phone number with trailing spaces.
- Adding, editing (with the old and new quantity), deleting, and bulk-deleting items each
  record a row under the Shipment. Editing only an item's value or transparency records
  it; an item edit that changes nothing records nothing.
- Editing `shipment_reference` or `channel_id` records old and new values.
- Creating and deleting a Shipment by hand are recorded. Deleting a Shipment with Package
  Drafts lists their IDs in `deleted_package_ids`. A delete blocked by either existing
  guard records nothing.
- `system: true` records no user and no IP, even inside an authenticated request. An
  entry with no record stores `auditable_id` as `null`.
- The value allow-list does not overlap `PII_FIELDS`.
- The `auditable_id` filter matches `42` and not `142`.
- `ShipmentStatusOriginTest`'s `leaves the origin alone when the status did not change`
  edits only `shipment_reference` and asserts that no `ShipmentUpdated` row exists. Now
  that the reference is logged, change it to assert one row holding `shipment_reference`
  and neither `status` nor `status_origin`. The file's other tests keep passing.

## Comments

- **2026-12-19**: Opened as `shipment-edit-history/01`.
- **2026-12-20**: Expanded and checked against the codebase. Found that
  `addressChanges()` returns booleans, that `EditShipment` must diff after
  normalization, that `DeleteBulkAction` on items needs covering, and that `system: true`
  still records an IP.
- **2026-12-21**: Refocused. This issue now holds the shared conventions and hand edits
  only. Import recording moved to `02`. Added hand creation and deletion and the exact ID
  filter. Recipient and contact fields are logged by name.
- **2026-12-21 (review)**: Corrected a wrong claim that `saving()` normalizes `phone` (it
  only trims). The diff now reuses `addressChanges()`'s case and whitespace
  normalization. Edit actions snapshot in `->before()`, and deletes record in `->after()`
  so the existing guards are not replaced. `auditable_id` stays `null` when there is no
  record. Added `location_id` and the non-PII customs fields to the allow-list.
  Renamed the key to `pii_fields_changed`.
- **2026-12-22 (review)**: Decimals compare as fixed two-place strings.
- **2026-12-22 (triage)**: Added `shipment_reference` and `channel_id` to the value
  allow-list. Item rows also carry `value` and `transparency`. The delete row lists the
  Packages deleted with the Shipment. Ready for an agent.
- **2026-12-22 (review)**: Item rows name the item in `metadata` on every action. Logging
  `shipment_reference` changes one assertion in `ShipmentStatusOriginTest`.
- **2026-12-22 (review)**: Named the `reason` for each row, placed the edit row before
  address revalidation in `afterSave()`, and noted that `residential` is not on the form.
- **2026-12-22 — Done.** `AuditLog::record()` drops the IP for `system: true` and writes
  `auditable_id` as a string (or `null`). `Shipment::AUDIT_VALUE_FIELDS` and
  `AUDIT_NAME_ONLY_FIELDS` hold the two lists, and `Shipment::normalizeAddressValue()` is
  the normalizer `addressChanges()` now shares. `App\Services\Audit\ShipmentAuditDiff`
  (`snapshot()`, `between()`, `item()`, `betweenItems()`) is the comparison `02` reuses.
  `pii_fields_changed` goes in `metadata`, beside `source` and `reason`. `EditShipment`
  snapshots in `beforeSave()` and records in `afterSave()`, replacing
  `auditStatusChange()`. `CreateShipment::afterCreate()` records the create. The items
  relation manager records all four actions. Its bulk delete snapshots in `->before()`
  and records only the items gone afterwards, because a bulk delete reports a failed item
  rather than throwing. The Audit Log has an exact **Record ID** filter. Tests:
  `tests/Feature/AuditShipmentHandEditsTest.php`,
  `tests/Unit/Services/Audit/ShipmentAuditDiffTest.php`, and the changed assertion in
  `ShipmentStatusOriginTest`.
- **2026-12-22 (review)**: Item rows also track `product_id`. A SKU is optional and a
  name is not unique, so a swap between two products of the same name with no SKU logged
  nothing.
