# Shipment holds core, service, Shipments UI, and Dashboard card

Status: needs-triage

> *Implements [PRD](../PRD.md) decisions 1 and 2. Depends on nothing; `02`–`04` build on
> this.*

## Goal

Introduce the `shipment_holds` table, projected hold columns on `shipments`, and
`ShipmentHoldService`, and expose manual Manager/Admin hold and release controls on the
Shipments list, Shipment view, and Dashboard `ExceptionsWidget`.

## Plan

1. **Migration & Schema:**
   - Create `shipment_holds`:
     - `id`, `shipment_id` (FK cascade, indexed), `kind` (`string(32)`), `reason`
       (`string`, nullable), `created_by_user_id` (nullable FK `nullOnDelete()`),
       `released_at` (`timestamp`, nullable, indexed), `released_by_user_id` (nullable FK
       `nullOnDelete()`), `release_note` (`string`, nullable), `release_override`
       (`boolean`, default `false`), timestamps.
   - Add to `shipments`:
     - `on_hold` (`boolean`, default `false`, indexed)
     - `awaiting_validation` (`boolean`, default `false`, indexed)
     - `address_hold_overridden_at` (`timestamp`, nullable)
2. **Enums & Model:**
   - Add `App\Enums\ShipmentHoldKind` (`Address = 'address'`, `Manual = 'manual'`) with
     labels, colors, and icons.
   - Add `AuditAction::ShipmentHeld` and `AuditAction::ShipmentHoldReleased`.
   - Add `App\Models\ShipmentHold` with `scopeActive()` (`whereNull('released_at')`),
     `shipment()`, `createdBy()`, `releasedBy()`.
   - Add `holds()`, `activeHolds()`, `scopeHeld()`, `scopeNotHeld()`, and
     `scopeReadyForFloor()` (`where('on_hold', false)->where('awaiting_validation', false)`)
     on `Shipment`.
   - Clear `address_hold_overridden_at = null` whenever `Shipment::addressChanged()` detects
     an address edit (on `EditShipment` and `ShipmentBatchWriter`).
3. **`ShipmentHoldService`:**
   - `hold(Shipment, ShipmentHoldKind, ?string $reason, ?User $by = null): ShipmentHold` —
     creates or updates an active hold of that kind (avoiding duplicate active rows of the
     same kind), projects `on_hold = true`, and records `AuditAction::ShipmentHeld`.
   - `release(ShipmentHold, ?User $by = null, ?string $note = null, bool $override = false): void` —
     marks the hold released, stamps `address_hold_overridden_at` when a user releases an
     `Address` hold with `$override = true`, recalculates `shipments.on_hold` from remaining
     active holds, and records `AuditAction::ShipmentHoldReleased`.
   - `releaseAll(Shipment, ?User $by = null, ?string $note = null): void` — releases every
     active hold (marking `Address` holds as overridden when released by a user) and clears
     `awaiting_validation = false`.
   - `releaseByKind(Shipment, ShipmentHoldKind, ?User $by = null, ?string $note = null): void` —
     used by Slice `04` for auto-releasing `Address` holds when validation confirms the
     address.
4. **Shipments UI & Dashboard:**
   - `ListShipments` / `ShipmentResource`:
     - Show an **On Hold** badge (and **Awaiting validation** badge when gated) in the table.
     - Add a **Hold Status** filter (`on_hold`, `awaiting_validation`, `not_held`) in the
       Fulfillment filter section.
     - Add Manager+ bulk actions **Put on Hold** (with reason) and **Release Hold**.
     - Extend `ShipmentResource::openShipmentsUrl()` with `?bool $onHold = null`.
   - `ViewShipment`:
     - Add Manager+ header actions **Put on Hold** (modal with reason) and **Release Hold**
       (modal with optional note, showing active hold reasons).
     - Show an active-hold callout and Hold History section when holds exist.
   - `ExceptionsWidget`:
     - Add an **On Hold** card counting open Shipments with `on_hold = true`, linking to
       `ShipmentResource::openShipmentsUrl(onHold: true)`.
     - *(Confirm PRD Open Question 3 for whether held orders stay in `Past Ship-By` /
       `Open Shipments` counts.)*

## Acceptance Criteria

- [ ] A Shipment can carry both a `Manual` hold and an `Address` hold independently; releasing one keeps `on_hold = true` until all active holds are released.
- [ ] Releasing an `Address` hold as a user stamps `address_hold_overridden_at`; editing the Shipment's address clears it.
- [ ] `Shipment::scopeReadyForFloor()` excludes both `on_hold` and `awaiting_validation`.
- [ ] Only Managers and Admins can place or release holds; Packers cannot.
- [ ] Hold and release actions are recorded in `AuditLog`.
- [ ] `ExceptionsWidget` shows the **On Hold** count and links to the filtered Shipments list.
- [ ] Unit and Feature tests cover `ShipmentHoldService`, permissions, UI actions, and `ExceptionsWidget`.
