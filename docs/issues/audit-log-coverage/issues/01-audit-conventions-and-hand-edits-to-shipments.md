# Audit log conventions, and hand edits to Shipments

Status: needs-triage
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
| Line item added, edited, or removed | `ShipmentItemsRelationManager`: create, edit, delete, `DeleteBulkAction` | No | `ShipmentUpdated` under the **Shipment**: SKU, product name, quantity before and after |
| Deleted | `EditShipment` `DeleteAction` | No | `ModelDeleted` with `shipment_reference` in `old_values`, written in `->after()` |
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

- **Value allow-list** (old and new values are logged): `status`, `status_origin`,
  `shipping_method_id`, `location_id`, `ship_by`, `deliver_by`, `duties_terms`, `value`,
  `currency`, `seller_tax_regime`, `seller_tax_number`, `export_itn`. The seller's tax
  registration belongs to the client, not the customer, and is not in `PII_FIELDS`.
  `shipment_reference` and `channel_id` are left out.
- **Name-only list** (logged under `pii_fields_changed`): `Shipment::ADDRESS_FIELDS`,
  plus `first_name`, `last_name`, `company`, `phone`, `phone_extension`, `email`,
  `recipient_tax_id`, `recipient_tax_id_type`, and `residential`.
- A test asserts that the value allow-list and `Shipment::PII_FIELDS` do not overlap.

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
name.) If nothing tracked changed, write nothing.

**`ShipmentItemsRelationManager`:** snapshot the item in `->before()` on the
`EditAction`. After save, Eloquent has already synced the original values, so
`->after()` alone cannot see the old quantity. Record in `->after()` on every action
(create, edit, delete, bulk delete), one row under the parent Shipment each time.

**Deletes (`EditShipment`, and every delete in `03`):** record in `->after()`. Filament
keeps only one `->before()` closure, so chaining a second would silently replace the
existing guards. `->after()` also means a delete that fails writes nothing. The record
is still in memory there, so its attributes can be read.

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
  record a row under the Shipment.
- Creating and deleting a Shipment by hand are recorded. A delete blocked by the existing
  guard records nothing.
- `system: true` records no user and no IP, even inside an authenticated request. An
  entry with no record stores `auditable_id` as `null`.
- The value allow-list does not overlap `PII_FIELDS`.
- The `auditable_id` filter matches `42` and not `142`.
- `ShipmentStatusOriginTest` keeps passing.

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
