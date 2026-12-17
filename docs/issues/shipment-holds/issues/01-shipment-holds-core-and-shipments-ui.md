# Shipment holds core, service, Shipments UI, and Dashboard card

Status: needs-triage

> *Implements [PRD](../PRD.md) decisions 1 and 2. Depends on nothing; `02`–`04` build on
> this.*

## Goal

Add the four hold/validation-gate columns to `shipments`, introduce `ShipmentHoldService`
with `AuditLog` tracking, and expose manual Manager/Admin hold and release controls on the
Shipments list, Shipment view, and Dashboard `ExceptionsWidget`.

## Plan

1. **Migration & Schema (4 columns on `shipments`):**
   - `hold_kind` (`string(32)`, nullable) — `null` when not held; otherwise a
     `ShipmentHoldKind` value (`address`, `manual`).
   - `hold_reason` (`string`, nullable) — human-readable reason for the active hold (max 255
     characters).
   - `awaiting_validation` (`boolean`, default `false`) — transient post-import validation
     gate used by Slice `04`.
   - `address_hold_overridden_at` (`timestamp`, nullable) — sticky override marker set when a
     Manager releases an unconfirmed `Address` hold or manually bypasses the validation gate.
   - Add one composite index `['status', 'hold_kind', 'awaiting_validation']` (no standalone
     indexes on `hold_kind` or `awaiting_validation`).
2. **Enums & Model (`Shipment`):**
   - Add `App\Enums\ShipmentHoldKind` (`Address = 'address'`, `Manual = 'manual'`) with
     labels, colors, and icons.
   - Add `AuditAction::ShipmentHeld` and `AuditAction::ShipmentHoldReleased`.
   - Cast `hold_kind` to `ShipmentHoldKind::class` on `Shipment`.
   - Add `isOnHold(): bool` (`$this->hold_kind !== null`), `scopeHeld()`
     (`whereNotNull('hold_kind')`), `scopeNotHeld()` (`whereNull('hold_kind')`), and
     `scopeReadyForFloor()` (`whereNull('hold_kind')->where('awaiting_validation', false)`).
   - Clear `address_hold_overridden_at = null` whenever `Shipment::addressChanged()` detects
     an address edit (on `EditShipment` and `ShipmentBatchWriter`).
3. **`ShipmentHoldService`:**
   - `hold(Shipment, ShipmentHoldKind, ?string $reason, ?User $by = null): void` — truncates
     `$reason` to 255 characters (`Str::limit(..., 255)`), sets `hold_kind` and `hold_reason`
     on the Shipment, and records `AuditAction::ShipmentHeld` (capturing `hold_kind`,
     `hold_reason`, and actor). Single place for the automated-hold guard: when
     `$kind === ShipmentHoldKind::Address && $by === null`, do not overwrite an existing
     non-`Address` hold (e.g., `Manual`); if the Shipment already has an `Address` hold,
     refresh `hold_reason` if changed and skip writing a duplicate audit entry if unchanged.
   - `release(Shipment, ?User $by = null, ?string $note = null): void` —
     - When held (`hold_kind !== null`): clears `hold_kind = null` and `hold_reason = null`
       (leaves `awaiting_validation` untouched); if `$by !== null`, previous kind was
       `Address`, and `! in_array($shipment->deliverability, Deliverability::confirmed(), true)`,
       stamps `address_hold_overridden_at = now()`; records `AuditAction::ShipmentHoldReleased`
       (capturing `previous_hold_kind`, `previous_hold_reason`, `note`, `override`, and actor).
     - When not held, only `awaiting_validation === true` (manual validation-gate bypass):
       clears `awaiting_validation = false`; when `$by !== null`, stamps
       `address_hold_overridden_at = now()` so a delayed validation job cannot re-hold the
       order mid-pack; records `AuditAction::ShipmentHoldReleased` (`previous_hold_kind: null`,
       `cleared_validation_gate: true`, `note`, `override`, and actor).
   - `releaseIfKind(Shipment, ShipmentHoldKind, ?string $note = null): void` — clears the hold
     only when `$shipment->hold_kind === $kind` (used by Slice `04` to auto-release an
     `Address` hold when validation confirms the address, leaving any `Manual` hold untouched).
4. **Shipments UI & Dashboard:**
   - `ListShipments` / `ShipmentResource`:
     - Show an **On Hold** badge (and **Awaiting validation** badge when gated) in the table.
     - Add a **Hold Status** filter (`held`, `awaiting_validation`, `not_held`) in the
       Fulfillment filter section.
     - Add Manager+ bulk actions **Put on Hold** (with reason) and **Release Hold**.
     - Extend `ShipmentResource::openShipmentsUrl()` with `?bool $onHold = null`.
   - `ViewShipment`:
     - Add Manager+ header actions **Put on Hold** (modal with reason) and **Release Hold**
       (available when held or `awaiting_validation`; modal with optional note showing the
       active hold kind/reason or awaiting-validation state, plus an amber deliverability
       warning with `validation_message` when `deliverability` is in
       `Deliverability::needsReview()`).
     - Show an active-hold callout when `$shipment->isOnHold()` (full hold/release history
       lives in `AuditLog`).
   - `ExceptionsWidget`:
     - Add an **On Hold** card counting open Shipments matching `scopeHeld()`, linking to
       `ShipmentResource::openShipmentsUrl(onHold: true)`.
     - *(Confirm PRD Open Question 3 for whether held orders stay in `Past Ship-By` /
       `Open Shipments` counts.)*

## Acceptance Criteria

- [ ] A Shipment is held iff `hold_kind !== null`; `ShipmentHoldService::releaseIfKind(..., Address)` never clears a `Manual` hold, and an automated `Address` hold (`$by === null`) never overwrites an active `Manual` hold (while still refreshing `hold_reason` on an existing `Address` hold and truncating reasons to 255 characters).
- [ ] Releasing an unconfirmed `Address` hold or bypassing a gate-only `awaiting_validation` state as a user stamps `address_hold_overridden_at`; releasing a `Manual` hold leaves `awaiting_validation` untouched, and editing the Shipment's address clears `address_hold_overridden_at`.
- [ ] The **Release Hold** modal warns the user when `deliverability` is in `Deliverability::needsReview()`.
- [ ] `Shipment::scopeReadyForFloor()` excludes both held (`hold_kind IS NOT NULL`) and `awaiting_validation` Shipments.
- [ ] Only Managers and Admins can place or release holds; Packers cannot.
- [ ] Hold and release actions (including kind/gate state, reason, release note, and override flag) are recorded in `AuditLog`.
- [ ] `ExceptionsWidget` shows the **On Hold** count and links to the filtered Shipments list.
- [ ] Unit and Feature tests cover `ShipmentHoldService`, permissions, UI actions, and `ExceptionsWidget`.
