# Scan & Pack, Ship, and Pick Batch workstation enforcement

Status: needs-triage

> *Implements [PRD](../PRD.md) decision 4 (workstation UX and in-progress pick batches).
> Depends on [`01`](01-shipment-holds-core-and-shipments-ui.md).*

## Goal

Stop held or awaiting-validation orders if someone scans them directly into `Pack` or opens
them on `Ship`, give Managers/Admins inline release and address-edit controls, warn
operators about unheld `Deliverability::needsReview()` addresses before sealing the box, and
badge held rows on in-progress Pick Batches.

## Plan

1. **Held / awaiting-validation gate on `Pack` and `Ship`:**
   - **Packers:** Hard-block saving a Package Draft, auto-shipping, or buying a label
     (enforced both in the UI and server-side in `Pack` / `Ship` actions and
     `EloquentPackageShippingWorkflow` if needed). Render a prominent danger callout showing
     the active `hold_kind`, `hold_reason`, deliverability badge, and guidance to ask a Manager
     to review and release the order.
   - **Managers & Admins:** Render the same callout plus inline actions:
     - **Release Hold** (or **Release Validation Gate** when only `awaiting_validation` is
       set; calls `ShipmentHoldService::release()`, records `address_hold_overridden_at` for
       unconfirmed `Address` holds and manual gate bypasses, surfaces the
       `Deliverability::needsReview()` warning when releasing a non-Address hold on a flagged
       address, and unlocks packing/shipping on the spot).
     - **Edit Address** (links to `EditShipment` or opens an inline address modal).
   - Also reject `%CSHIP` / `%CDRAFT` scan commands on `Pack` while the Shipment is blocked
     for the current user.
2. **Non-blocking address warning banner on `Pack` and `Ship`:**
   - When the Shipment is **not** held and not awaiting validation, but
     `in_array($shipment->deliverability, Deliverability::needsReview(), true)`:
     - Show an amber warning banner with the `Deliverability` badge, `validation_message`
       (e.g. *"Primary address confirmed, secondary number missing"*), and an Edit Address
       link for Managers/Admins.
     - Does not block packing or shipping.
3. **In-progress Pick Batches:**
   - Do not remove a held Shipment from an `InProgress` pick batch or renumber totes.
   - Display an **On Hold** badge on held rows in the Pick Batch view / relation manager so
     pickers and leads see it immediately.

## Acceptance Criteria

- [ ] A Packer cannot save a Package Draft, auto-ship, or buy a label on a held or `awaiting_validation` Shipment via button or scan command.
- [ ] A Manager or Admin sees the hold reason on `Pack` and `Ship` and can release the hold inline to continue immediately.
- [ ] Releasing an unconfirmed `Address` hold or bypassing `awaiting_validation` inline stamps `address_hold_overridden_at` and writes an `AuditLog` entry.
- [ ] Unheld Shipments with `Partial`, `Unverified`, or `No` deliverability show a non-blocking warning banner with `validation_message` on both `Pack` and `Ship`.
- [ ] An already-batched Shipment placed on hold shows an **On Hold** badge on its Pick Batch without altering tote codes.
- [ ] Feature tests cover Packer block, Manager inline release, scan command refusal, warning banner visibility, and Pick Batch display.
