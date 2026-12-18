# Scan & Pack, Ship, and Pick Batch workstation enforcement

Status: needs-triage

> *Implements [PRD](../PRD.md) decision 4 (workstation UX and in-progress pick batches).
> Depends on [`01`](01-shipment-holds-core-and-shipments-ui.md).*

## Goal

Stop held or validation-gated orders if someone scans them directly into `Pack` or opens
them on `Ship`, give Managers/Admins inline release and address-edit controls, warn
operators about unheld `Deliverability::needsReview()` addresses before sealing the box, and
badge held rows on in-progress Pick Batches.

## Plan

1. **Held / validation-gated block on `Pack` and `Ship`:**
   - **Packers:** Hard-block saving a Package Draft, auto-shipping, or buying a label
     (enforced both in the UI and server-side in `Pack` / `Ship` actions). Slice
     [`02`](02-wave-queues-and-batch-ship-enforcement.md) already refuses the purchase
     itself, attended and unattended, in `EloquentPackageShippingWorkflow::buyPostage()`;
     today the Ship page shows that refusal only as a failed-purchase notification, so
     this slice adds the UI around it and the Package Draft save block. Render a
     prominent danger callout showing
     the `hold_reason` (or *Awaiting address validation*), deliverability badge, and guidance to ask a Manager
     to review and release the order.
   - **Managers & Admins:** Render the same callout plus inline actions:
     - **Release Hold** (or **Release Validation Gate** when only `waitsForValidation()`;
       calls `ShipmentHoldService::release()`, surfaces the `Deliverability::needsReview()`
       warning when the address is flagged, and unlocks packing/shipping on the spot).
       Nothing re-holds it afterwards for the same address (PRD decision 3).
     - **Edit Address** (links to `EditShipment`, where Slice `04` adds **Release hold
       after saving**).
   - Also reject `%CSHIP` / `%CDRAFT` scan commands on `Pack` while the Shipment is blocked
     for the current user.
2. **Non-blocking address warning banner on `Pack` and `Ship`:**
   - When the Shipment is **not** held and not `waitsForValidation()`, but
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

- [ ] A Packer cannot save a Package Draft, auto-ship, or buy a label on a held or validation-gated Shipment via button or scan command.
- [ ] A Manager or Admin sees the hold reason on `Pack` and `Ship` and can release the hold inline to continue immediately.
- [ ] Releasing a hold or bypassing the validation gate inline writes an `AuditLog` entry, and a validation answer arriving afterwards for the same address does not put the hold back.
- [ ] Unheld Shipments with `Partial`, `Unverified`, or `No` deliverability show a non-blocking warning banner with `validation_message` on both `Pack` and `Ship`.
- [ ] An already-batched Shipment placed on hold shows an **On Hold** badge on its Pick Batch without altering tote codes.
- [ ] Feature tests cover Packer block, Manager inline release, scan command refusal, warning banner visibility, and Pick Batch display.
