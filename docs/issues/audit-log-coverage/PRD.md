# Audit log coverage

Status: reference

> *Opened 2026-12-19 as `shipment-edit-history` while triaging
> [`shipment-holds/04`](../archive/shipment-holds/issues/04-post-import-validation-gate-and-auto-hold.md).
> Refocused 2026-12-21: get the right data into `audit_logs` first; how it is shown
> comes later.*

## Goal

An Admin can filter the Audit Log to one Shipment, Package, Shipping Method, or Shipping
Rule and see every major action taken on it: who or what did it, when, and in a sentence
what changed.

## Scope

Each issue lists the **major actions** for one kind of record in a table: the action,
the code that writes it, whether it is logged today, and what to change. That table is
the scope. An action that is not in a table is out of scope, however easy it looks.

| Issue | Record | Size |
|---|---|---|
| [`01`](issues/01-audit-conventions-and-hand-edits-to-shipments.md) | The shared conventions, and Shipments edited by hand | Small |
| [`02`](issues/02-record-what-imports-change-on-a-shipment.md) | Shipments changed by an import | Medium, the riskiest piece |
| [`03`](issues/03-record-package-actions.md) | Packages | Small: most is already logged |
| [`04`](issues/04-record-shipping-method-and-shipping-rule-changes.md) | Shipping Methods and Shipping Rules | Medium |

`02`, `03`, and `04` are blocked only by `01`, and not by each other.

## Conventions (built in `01`, followed by every issue)

1. **Log under the main record.** An entry about a Shipment, Package, Shipping Method,
   or Shipping Rule is keyed to that record's `(auditable_type, auditable_id)`. So is a
   change to one of its children: line items, Package items, postage sources, pivots,
   rule actions, aliases. Child rows logged under their own class would scatter one
   record's history across types, and the per-record filter would miss them.
2. **Explicit calls at the code that writes, not observers.** Use `AuditLog::record()`
   in the page action or service that makes the change. `AuditableObserver` stays only
   for flat config columns. `Shipment`, `ShipmentItem`, `Package`, and `PackageItem` are
   never put on it: imports, Pack, and Batch Ship write them in volume, and much of that
   is not a meaningful action. Rejected: an observer that maps children to their parent.
   Bulk writes, pivot syncs, and `replaceActions()` skip model events, so it needed
   suppression flags and still missed changes.
3. **Log actions, with a few safe values.** Each entry carries `metadata['source']`
   (where it came from: `edit`, `import`, and so on), a short plain-English
   `metadata['reason']`, and old and new values only for an **allow-list** of non-PII
   fields. For address and contact fields, log **only the names of the fields that
   changed**, under `pii_fields_changed`. Compare values after normalizing them the way
   the app already does (address case and whitespace as `Shipment::normalizeAddressValue()`
   does), so formatting alone never reads as a change. `PurgeData` keeps `audit_logs` on its own retention clock (default 365
   days), separate from `PurgePiiCommand`. So PII must never get into `audit_logs` in the
   first place, and then the PII purge never has to touch it. A test asserts that no
   allow-list overlaps `Shipment::PII_FIELDS`.
4. **Changes PolyBag makes are not a person's.** `system: true` gives `user_id = null`
   and `ip_address = null`. Today `AuditLog::record()` still takes `request()->ip()` when
   `system` is set, and in console and queue runs that returns `127.0.0.1`. An import
   started with **Run Import Now** must not be credited to the person who clicked it.
5. **No new `AuditAction` cases unless the existing ones read wrong.** Use
   `ModelCreated`, `ModelUpdated`, and `ModelDeleted` with a `reason`, and the existing
   Shipment and Package cases. Add a case only when the Audit Log's Action column would
   otherwise mislead. `03` adds `PackageExported` and `PackageExportFailed` for this
   reason: an export changes nothing a person edited.
6. **Filament hooks.** Snapshot old values in `->before()` on every edit action. After
   save, Eloquent has synced the original values, and a pivot keeps no previous values at
   all. Record in `->after()`, deletes included. Filament keeps only one closure for each
   hook, so extend an existing `->before()` or `->after()` rather than chaining a second
   one. Chaining a second `->before()` on a delete would silently replace the guards
   against deleting a shipped Package. `auditable_id` is written as a string, and as
   `null` when there is no record.

## Deferred (not part of this feature)

Kept so the findings are not lost when a UI is picked up:

- **Admin deep links** from record pages to a filtered Audit Log: a reusable header
  action plus `AuditLogResource::forRecordUrl()`, and a Summary column. Findings:
  - Gate the action with `->authorize(fn () => AuditLogResource::canAccess())`, not
    `->visible()`. `tests/Feature/AuthorizationTest.php` asserts that Managers have no
    authorized header actions on `EditCarrierAccount`, `EditDataSource`, `EditUser`, and
    `EditShippingMethod`.
  - The `auditable_type` filter builds its options from distinct values already in
    `audit_logs`, so a deep link to a type with no rows shows a blank filter.
  - `getAuditableUrl()` does not cover `ShippingRule`, `DataSource`, `CarrierAccount`,
    or `Client`.
  - Add a composite index `(auditable_type, auditable_id, created_at)`, but only when a
    per-record UI makes per-record lookups common.
- **Manager History slide-overs.** `AuditLogResource` stays Admin-only. Findings:
  - Authorize on `Role::Manager` or higher **and** `can('view', $record)`.
    `ShipmentPolicy::view()` and `PackagePolicy::view()` return `true` for Packers.
  - Show Managers only an allow-list of `AuditAction`s for each model, never raw
    `metadata` or `ip_address`. `DataSourceQueryExecuted` carries a SQL preview.
  - Never put the slide-over on `EditShippingMethod` (`AuthorizationTest` again).
  - Open question: should a Shipment's history merge in its Packages' entries?
- **Connections and Clients.** `DataSourceQueryExecuted` and `ImportCompleted` pass
  `auditable: null` and name the connection only in `metadata`. `Client` is not on
  `AuditableObserver`, so changes to its return address, duties policy, and reference
  are not logged. When this is picked up, hand those events the `DataSource`, keeping
  `null` while an unsaved `CreateDataSource` previews a query.
- **Morph map.** Rejected. `auditable_type` stays the class name. A morph map also
  affects `notifications`, and it only pays off if a model is renamed, which a one-line
  migration can handle.

## Comments

- **2026-12-19**: Opened as `shipment-edit-history/01`, about a Manager's address fix
  that a later import writes back over.
- **2026-12-20**: Expanded into four issues (Shipment recording; other models; Admin
  deep links; Manager slide-overs), simplified, and checked against the codebase.
- **2026-12-21**: Refocused on recording, and renamed `audit-log-coverage`. Each issue
  is now bounded by its record's table of actions. The UI issues and the Connection and
  Client gaps moved to Deferred. Package actions and Shipping Rules got their own
  issues.
- **2026-12-21 (review)**: Folded in a code review checked against the codebase:
  Shipping Rule deletes snapshot in `deleting()` because the child tables cascade; edit
  actions snapshot in `->before()`; `recordMany()` sets `created_at`; the audit diff
  reuses address normalization; and two missed Package edit paths were added. Added
  conventions 6 and the two Package export actions.
