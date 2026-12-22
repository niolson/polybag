# Record Shipping Method and Shipping Rule changes

Status: needs-triage
Category: enhancement
Repo: `polybag`

> *Part of [`audit-log-coverage`](../PRD.md). Blocked by
> [`01`](01-audit-conventions-and-hand-edits-to-shipments.md). Can be split in two
> (Shipping Method, then Shipping Rule) if it runs long. Both halves follow the same
> conventions and do not depend on each other.*

## Problem

A method's allowance (what automation may buy) and its rules decide which label a
Package gets. When a label comes out wrong, the first question is *"did someone change
the method or a rule?"* The Audit Log mostly cannot answer it:

- **`ShippingMethod`** is on `AuditableObserver`, which sees only `name`,
  `commitment_days`, `active`, and `excludes_late_rates`. Nothing else that makes up
  the allowance is recorded: postage sources, carrier services, special services, and
  aliases.
- **`ShippingRule`** is on `AuditableObserver`, which sees only the columns on
  `shipping_rules`. Nothing that makes a rule do something is recorded: its actions and
  targets (replaced wholesale by `replaceActions()`), its method and client scope
  (pivots), and drag-to-reorder priority changes (written without model events).

## Shipping Method actions

All rows are keyed to the **`ShippingMethod`**.

| Action | Written by | Logged today | Change |
|---|---|---|---|
| Created, renamed, or deleted; commitment days, active, or late-rate setting changed | Create and Edit pages | Yes (observer) | None |
| Postage source added, changed (`unlisted_services`, `otdr_protection_orders`), or removed | `PostageSourcesRelationManager`: create, edit, delete | No | `ModelUpdated`, `reason` such as *"Allowed Amazon Buy Shipping"*, with old and new values |
| Carrier service added or removed | `CarrierServicesRelationManager`: attach, detach, `DetachBulkAction` | No | `reason` naming the carrier and service |
| Special service added, mode changed, or removed | `SpecialServicesRelationManager`: attach, pivot `EditAction` (the form edits only `mode`), detach, `DetachBulkAction` | No | `reason` naming the service, and old and new `mode` |
| Alias added, changed, or removed | `AliasesRelationManager`: create, edit, delete, `DeleteBulkAction` | No | `reason` with the reference and client. Create and edit also record `shipments_mapped: N` (both already call `mapWaitingShipments()` in `->after()`) |
| Alias added from Unmapped | `UnmappedShippingReferences` (`ShippingMethodAlias::create()` and then `mapUnmappedShipments()`) | No | The same, with `shipments_mapped: N`. No row on each Shipment it re-points |

## Shipping Rule actions

All rows are keyed to the **`ShippingRule`**. A rule's history lives under the rule.
Its snapshot names its methods, so it is not copied under each method.

| Action | Written by | Logged today | Change |
|---|---|---|---|
| Created | `CreateShippingRule`; `ShippingRuleForm::createFromFormData()` (inline create on the method's Automation Playbook) | Root columns only | One `ModelCreated` with the full snapshot |
| Edited: conditions, actions and targets, method scope, client scope, name | `EditShippingRule`; `ShippingRuleForm::updateFromFormData()` (inline edit) | Root columns only | One `ModelUpdated` with the snapshot keys that changed |
| Enabled or disabled inline | `ToggleColumn::make('enabled')` in `ShippingRulesTable` and `AbstractMethodRuleTable` (all three method widgets) | Yes (observer) | The same snapshot path, so there is still exactly one row |
| Reordered | `ListShippingRules::reorderTable()` and `MethodRoutingRulesTable::reorderTable()` | No | One row per rule whose `priority` actually changed. Both rewrite more priorities than the one dragged, so both diff before and after |
| Deleted (single and bulk, list and inline) | `ShippingRulesTable`, `EditShippingRule`, `AlsoRateShopRulesTable`, `AbstractMethodRuleTable::makeInlineDeleteAction()` | Yes (observer), root columns only | `ModelDeleted` with the full snapshot, taken before the delete |

Out of scope: `SourceServiceMapping` (**Map Amazon Services**). It changes which catalog
service an Amazon offer counts as, not a method or a rule. Also out of scope:
`demo:provision`'s example rules, which a seeder writes.

## Sketch

**Shipping Method:** keep the observer on the root columns. Each relation manager action
listed above calls one small helper, such as
`ShippingMethodAudit::record($method, $reason, $old, $new)`, from `->after()`.

- **Edit actions take a snapshot first.** `PostageSourcesRelationManager`,
  `AliasesRelationManager`, and the `SpecialServicesRelationManager` pivot edit snapshot
  in `->before()`. Laravel's `getPrevious()` would cover plain models, but not the
  `mode` pivot. Snapshotting before every edit keeps one rule for all of them.
- **Do not replace existing hooks.** The alias create and edit actions already have an
  `->after()` that calls `mapWaitingShipments()`. Record the row inside
  `mapWaitingShipments()`, which already has the count from `mapUnmappedShipments()`,
  rather than chaining a second `->after()`. Filament keeps only the last closure.
- Pivot actions receive the related record, so `reason` can name the carrier service or
  special service without another query.

**Shipping Rule: one snapshot, one row per save.**

- `ShippingRuleAuditSnapshot::of(ShippingRule $rule): array` returns `name`, `group`,
  `priority`, `enabled`, `conditions`, the actions as readable specs (type, config, and
  every kind of target with names and IDs: `targetCarriers`, `targetServices`, and
  `targetSpecialServices` for `add_special_service`), method names with IDs, and client
  names with IDs. Do not include raw `shipping_rule_actions` IDs: `replaceActions()`
  deletes and recreates those rows, so the IDs would show as changed on every save.
- At each save path, take the snapshot before, save inside the existing transaction,
  take it again after, and record the keys that differ. Write nothing if none differ.
- Take `ShippingRule` **off** `AuditableObserver`. `observe()` registers created,
  updated, and deleted together, and keeping it would write a second, partial row for
  every save.
- **Deletes snapshot in `deleting()` and write in `deleted()`.**
  `shipping_rule_actions`, `shipping_rule_action_targets`, `shipping_method_shipping_rule`,
  and `client_shipping_rule` all cascade on delete. By the time `deleted()` fires, those
  rows are gone, and a snapshot taken there would show no actions or scope on any path
  that did not eager-load them, such as `EditShippingRule`'s `DeleteAction`. Register both
  hooks in `ShippingRule::booted()`. Keep the snapshot on the model instance between them,
  so a delete that fails or rolls back writes nothing. Hooking the model rather than the
  actions means no delete action, bulk or inline, can be missed.
- Pick one of two ways to cover the save paths, and decide during the build. Either
  route `CreateShippingRule` and `EditShippingRule` through `createFromFormData()` and
  `updateFromFormData()`, so the snapshot lives in two methods. Or call the snapshot
  from the four sites. The first is less code if the pages' extra handling (the client
  pre-fill and `hydrate()`) carries over cleanly.
- **Toggles:** route `updateStateUsing()` through the same before-and-after snapshot, so
  that taking the observer off does not lose toggles.
- **Reorders:** read `priority` before, read it again after, and record only the rules
  whose priority differs. The two overrides write different sets:
  - `ListShippingRules::reorderTable()` passes the filtered IDs to
    `parent::reorderTable()`. Diff those IDs.
  - `MethodRoutingRulesTable::reorderTable()` does not call the parent. Its own
    `DB::transaction()` rewrites every prioritized routing rule in `$mergedGlobal`,
    not just the IDs passed in. Diff against `$mergedGlobal`, inside or around that
    transaction.

## Tests

- Each Shipping Method relation manager action, bulk detach and bulk delete included,
  records one row under the method with a readable `reason`. Edits record the old value
  as well as the new one, the special service `mode` pivot included.
- Creating or editing an alias, from the relation manager or from Unmapped, records the
  count of Shipments mapped, and still maps them.
- Editing only a rule's actions records one row whose old and new values hold actions
  and nothing else. Saving with no change records nothing, even though
  `replaceActions()` recreated the rows.
- Changing only a rule's method scope records the method names.
- Deleting a rule from `EditShippingRule` records a snapshot that still lists its actions,
  methods, and clients.
- Dragging one rule, in `ListShippingRules` and in `MethodRoutingRulesTable`, records rows
  only for rules whose priority changed.
- An inline toggle records exactly one row. List, edit-page, inline, and bulk deletes
  each record the snapshot.

## Comments

- **2026-12-20**: Written as the old `02` and checked against the codebase. That found
  the toggle columns, that `MethodRoutingRulesTable` rewrites every priority, that
  `AuditableObserver` registers all its hooks at once, that
  `ClientShippingRulesRelationManager` is read-only (it links to the rule pages, so it
  needs nothing), and that `UnmappedShippingReferences` also creates aliases.
- **2026-12-21**: Narrowed to Shipping Methods and Shipping Rules. Connections and
  Clients moved to Deferred in the PRD.
- **2026-12-21 (review)**: The delete snapshot moved to `deleting()`, because the child
  tables cascade. Edit actions snapshot in `->before()`. The alias relation manager's
  existing `->after()` hooks are extended rather than replaced, and record
  `shipments_mapped`. `ListShippingRules::reorderTable()` diffs too. The special service
  pivot edit changes `mode` only.
- **2026-12-22 (review)**: The snapshot includes special service targets.
  `MethodRoutingRulesTable` diffs against `$mergedGlobal`, which covers every
  prioritized routing rule, not just the IDs passed in.
