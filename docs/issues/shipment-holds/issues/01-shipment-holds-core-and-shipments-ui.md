# Shipment holds core, service, Shipments UI, and Dashboard card

Status: done

> *Implements [PRD](../PRD.md) decisions 1 and 2. Depends on nothing; `02`–`04` build on
> this.*

## Goal

Add the three hold/validation-gate columns to `shipments`, introduce `ShipmentHoldService`
with `AuditLog` tracking, and expose manual Manager/Admin hold and release controls on the
Shipments list, Shipment view, and Dashboard `ExceptionsWidget`.

## Plan

1. **Migration & Schema (3 columns on `shipments`):**
   - `on_hold` (`boolean`, default `false`) — the hold.
   - `hold_reason` (`string`, nullable) — human-readable reason for the hold (max 255
     characters); `null` when not held.
   - `awaiting_validation` (`boolean`, default `false`) — validation has not answered for
     the current address yet. Nothing sets it until Slice `04`.
   - Add one composite index `['status', 'on_hold', 'awaiting_validation']` (no standalone
     indexes on either flag).
2. **Settings, Audit & Model (`Shipment`):**
   - Add `SettingsService::addressValidationGateEnabled(): bool` reading
     `address_validation_gate_enabled` (default `false`). Slice `04` adds its Settings
     toggle; until then it is always off.
   - Add `AuditAction::ShipmentHeld` and `AuditAction::ShipmentHoldReleased`.
   - Cast `on_hold` and `awaiting_validation` to `'boolean'` on `Shipment`.
   - Add `isOnHold(): bool` (`$this->on_hold`), `waitsForValidation(): bool`
     (`$this->awaiting_validation && addressValidationGateEnabled()`), `scopeHeld()`
     (`where('on_hold', true)`), `scopeNotHeld()`, and `scopeReadyForFloor()`
     (`where('on_hold', false)`, plus `where('awaiting_validation', false)` only while the
     gate is enabled).
   - Preserve `on_hold`, `hold_reason`, and `awaiting_validation` if a Shipment moves to
     `Shipped` or `Cancelled` (so reopening it later restores the prior hold), while
     treating holds as active in UI indicators, actions, and exception counts only on
     `ShipmentStatus::Open` Shipments.
3. **`ShipmentHoldService`:**
   - `hold(Shipment, string $reason, ?User $by = null): bool` — `$reason` must be non-empty
     and is truncated to 255 characters (`Str::limit(..., 255)`). Returns whether anything
     changed.
     - Only an `Open` Shipment can be held: on any other status, no-op. The check lives here,
       not in callers, so no path can hold a closed Shipment.
     - Not held: sets `on_hold = true` and `hold_reason` with one conditional update
       (`whereKey(...)->where('status', Open)->where('on_hold', false)->update(...)`), so a
       hold racing another hold or a release cannot double-apply; records
       `AuditAction::ShipmentHeld` (reason and actor) only if the update changed a row.
     - Already held and `$by === null` (automatic): no-op. An automatic hold never
       overwrites an existing hold or its reason.
     - Already held and `$by !== null` (**Update Hold**): replaces `hold_reason` and records
       `ShipmentHeld` with the previous reason; no-op with no audit entry if unchanged.
   - `release(Shipment, ?User $by = null, ?string $note = null): bool` —
     - Held: clears `on_hold = false` and `hold_reason = null` (leaves
       `awaiting_validation` untouched); records `AuditAction::ShipmentHoldReleased`
       (previous reason, `note`, the Shipment's `deliverability` at release, and actor).
     - Not held but `waitsForValidation()` (manual gate bypass): clears
       `awaiting_validation = false` — which also means a later validation answer places no
       automatic hold (Slice `04`) — and records `ShipmentHoldReleased` with
       `cleared_validation_gate: true`, `note`, `deliverability`, and actor.
     - Otherwise: no-op, no audit entry.
   - There is no release-by-kind and no override stamp: only a person releases a hold.
   - **System actor auditing:** When `$by === null`, record `user_id = null` (**System**) in
     `AuditLog` even if invoked during an authenticated web request (do not fall back to
     `auth()->id()` in `AuditLog::record()` for automated holds).
4. **Shipments UI & Dashboard:**
   - `ListShipments` / `ShipmentResource`:
     - Show an **On Hold** badge (with `hold_reason` tooltip) and an **Awaiting validation**
       badge when `waitsForValidation()`, inline with the `Status` column on `Open`
       Shipments (hidden on `Shipped`/`Cancelled` rows so preserved holds don't appear
       active).
     - Add a **Hold Status** filter (`held`, `not_held`, and `awaiting_validation` — offered
       only while `SettingsService::addressValidationGateEnabled()`, the way the
       `picking_status` and `pack_slip` filters are gated) in the Fulfillment filter section.
       Its `awaiting_validation` option matches what `waitsForValidation()` shows; with the
       gate off, the Deliverability filter's *Not checked* answers "not validated yet".
     - Add a **Held, address confirmed** filter option (held open Shipments whose
       `deliverability` is in `Deliverability::confirmed()`), so holds whose address was
       fixed upstream (Shopify, Amazon, a Database source) and re-imported can be found.
     - Add Manager+ bulk actions:
       - **Put on Hold** — modal with **required** `hold_reason`; skips non-open and
         already-held Shipments and reports skipped counts in a notification.
       - **Release Hold** — plain confirmation modal (no note field); releases holds on
         `Open` Shipments only (skips non-open, unheld, and validation-gate-only
         Shipments); warns in the confirmation modal with a count if any selected held
         Shipments have `deliverability` in `Deliverability::needsReview()`.
     - Extend `ShipmentResource::openShipmentsUrl()` with `?bool $onHold = null` and
       `bool $addressConfirmed = false` (the **Held, address confirmed** option).
   - `ViewShipment`:
     - Only show hold actions and callouts on `ShipmentStatus::Open` Shipments.
     - Add Manager+ header actions:
       - **Put on Hold** (when unheld) / **Update Hold** (when held): modal with **required**
         `hold_reason` (pre-filled when updating).
       - **Release Hold** (labeled **Release Validation Gate** when only
         `waitsForValidation()`; visible when held or gated): modal with optional note
         showing the hold reason or awaiting-validation state, plus an amber deliverability
         warning with `validation_message` when `deliverability` is in
         `Deliverability::needsReview()`.
     - Disable **Print Pack Slip** while `$shipment->isOnHold() || $shipment->waitsForValidation()`
       (with an explanatory tooltip); keep **View Pack Slip** (read-only PDF preview) available.
     - Show a hold callout on `Open` Shipments when `$shipment->isOnHold()`, and a soft info
       callout when not held and `$shipment->waitsForValidation()` (full hold/release
       history lives in `AuditLog`).
   - `ExceptionsWidget`:
     - Add an **On Hold** card (`severity: 'warning'`, included in `PACKER_CHECKS` so Packers,
       Managers, and Admins all see it; bump `CACHE_KEY`) counting open Shipments matching
       `scopeHeld()`, linking to `ShipmentResource::openShipmentsUrl(onHold: true)`.
     - When any of those have `deliverability` in `Deliverability::confirmed()`, the card adds
       a line (*"3 now have a confirmed address"*) linking to
       `openShipmentsUrl(onHold: true, addressConfirmed: true)`. Validation never releases a
       hold (PRD decision 3), so this is how an address fixed at the source gets noticed. One
       query on existing columns; no new state.
     - Held open Shipments remain included in `Past Ship-By`, `Open Shipments`,
       `OpenShipmentsBreakdownWidget`, and nav badge counts (PRD Open Question 3 resolved).

## Acceptance Criteria

- [x] A Shipment is held iff `on_hold`; an automatic hold (`$by === null`) on an already-held Shipment changes nothing, a manual **Update Hold** replaces the reason, and reasons are required and truncated to 255 characters.
- [x] `ShipmentHoldService::hold()` does nothing on a `Shipped` or `Cancelled` Shipment, and places a hold with one conditional update, auditing only when a row changed.
- [x] Releasing a hold leaves `awaiting_validation` untouched; releasing a validation-gate-only Shipment clears `awaiting_validation`. Neither stamps any other column.
- [x] `Shipment::scopeReadyForFloor()` excludes held Shipments always, and `awaiting_validation` Shipments only while `address_validation_gate_enabled` is on; `waitsForValidation()` follows the same rule.
- [x] Closing a held Shipment (`Shipped` or `Cancelled`) preserves its hold fields so reopening restores the hold, while UI badges, callouts, hold actions, and `ExceptionsWidget` treat holds as active only on `Open` Shipments.
- [x] Manual **Put on Hold** / **Update Hold** requires a reason; bulk **Put on Hold** skips non-open and already-held Shipments; bulk **Release Hold** uses a confirmation modal (warning if any selected held Shipments are in `Deliverability::needsReview()`) and releases only holds on open Shipments without bypassing validation-gate-only Shipments.
- [x] On `ViewShipment`, **Release Hold** (or **Release Validation Gate** when gate-only) warns the user when `deliverability` is in `Deliverability::needsReview()`, **Print Pack Slip** is disabled while held or `waitsForValidation()` (while **View Pack Slip** remains available), and both held and gate-only open Shipments render their respective callouts.
- [x] Only Managers and Admins can place, update, or release holds; Packers cannot.
- [x] Hold and release actions (reason, previous reason, gate bypass, release note, deliverability at release) are recorded in `AuditLog`, with `$by === null` recording `user_id = null` (System) even inside an authenticated web request.
- [x] `ExceptionsWidget` shows the **On Hold** warning card to Packers, Managers, and Admins and links to the filtered Shipments list, while held open Shipments remain counted in `Past Ship-By` and `Open Shipments`; when some held open Shipments now have a confirmed address, the card says how many and links to the **Held, address confirmed** filter.
- [x] The **Hold Status** filter offers `awaiting_validation` only while the validation gate is enabled.
- [x] Unit and Feature tests cover `ShipmentHoldService`, permissions, UI actions (single and bulk), `Print Pack Slip` gating, and `ExceptionsWidget`.

## Comments

- 2026-12-17 — Triaged to `ready-for-agent`. Confirmed PRD Open Question 3 (held open Shipments stay in `Past Ship-By` / `Open Shipments` counts; `On Hold` card is `warning` and visible to Packers), `Open`-only hold actions with preserved fields on close, required manual hold reason, **Update Hold** on already-held Shipments, bulk Release Hold confirmation without bypassing `awaiting_validation`, inline status badge, `awaiting_validation` info callout, disabled `Print Pack Slip` while held/gated, and `user_id = null` for automated audit entries.
- 2026-12-17 — Simplified to three columns (PRD decisions 2 and 5): `hold_kind` and `address_hold_overridden_at` dropped, `on_hold` boolean added. One hold with one reason; an automatic hold never overwrites an existing one and only a person releases. `releaseIfKind()` removed. The gate setting accessor moved here so `scopeReadyForFloor()` and `waitsForValidation()` are gate-aware from the start; its Settings toggle stays in `04`. Remains `ready-for-agent`.
- 2026-12-17 — From review of the simplified design: `hold()` refuses non-`Open` Shipments and places the hold with one conditional update; the Hold Status filter's `awaiting_validation` option shows only while the gate is on; a **Held, address confirmed** filter and a line on the **On Hold** card surface holds whose address was fixed at the source, since validation never releases a hold.
- 2026-12-17 — Implementation notes from a readiness check against the code:
  - `AuditLog::record()` treats a `null` `$userId` as `auth()->id()`, so passing `null` is
    not enough to record **System**. `record()` needs an explicit way to say "no user",
    such as a `bool $system = false` parameter.
  - Each `ExceptionsWidget` card is one `<a>`. The *"N now have a confirmed address"* line
    has its own link, so the card markup must change; a link inside the card's link is
    invalid HTML.
  - **Held, address confirmed** is a separate toggle filter (`held_address_confirmed`, like
    `needs_shipping_method`), not a fourth **Hold Status** option, matching the separate
    `bool $addressConfirmed` on `openShipmentsUrl()`.
  - The Shipments table already has bulk actions (**Batch Ship**, **Create Pick Batch**);
    the hold actions go alongside them.
- 2026-12-17 — **Done.** `ShipmentHoldService` (`hold()` / `release()`, one conditional update each, `MAX_REASON_LENGTH` cut with an ellipsis), `AuditLog::record(system: true)` for automatic holds, `ShipmentPolicy::hold()` for Managers and Admins, and `Shipment` scopes `held`, `notHeld`, `readyForFloor`, `openHeld` and `openHeldWithConfirmedAddress`, with `hasActiveHold()` / `hasActiveValidationGate()` for the open-only UI. Bulk **Release Hold** never bypasses the validation gate; that is done one Shipment at a time from `ViewShipment`. `release()` also refuses a closed Shipment, matching `hold()`. Tests: `tests/Feature/ShipmentHoldServiceTest.php`, `tests/Feature/Filament/ShipmentHoldsUiTest.php`, and `tests/Feature/Widgets/ExceptionsWidgetTest.php`.
- 2026-12-17 — From code review: `hold()` and `release()` decide from the stored state, so a caller acting on what a person saw could lose a race and do something else (bulk **Put on Hold** replacing a reason someone had just set, or **Release Hold** also letting a held-and-gated Shipment past the gate after someone else released the hold). The service now also has `placeHold()`, `updateHoldReason()`, `releaseHold()` and `releaseValidationGate()`, each doing only its own change; the bulk actions and `ViewShipment` call these, and `ViewShipment` records in the modal which action was opened. `hold()` / `release()` stay as the spec describes for `03` and `04`. A change clears `ExceptionsWidget::CACHE_KEY`, bulk actions authorize through `ShipmentPolicy::holdAny()`, and the **On Hold** badge is `danger` so it stands apart from the amber **Open**.
