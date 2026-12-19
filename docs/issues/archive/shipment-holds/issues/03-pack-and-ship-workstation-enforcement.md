# Scan & Pack, Ship, and Pick Batch workstation enforcement

Status: done

> *Implements [PRD](../PRD.md) decision 4 (workstation UX and in-progress pick batches).
> Depends on [`01`](01-shipment-holds-core-and-shipments-ui.md) and
> [`02`](02-wave-queues-and-batch-ship-enforcement.md), both done.*

## Goal

Stop held or validation-gated orders when someone scans them into `Pack` or opens them on
`Ship`, give Managers/Admins inline release and address-edit controls, warn operators
about unheld `Deliverability::needsReview()` addresses before they seal the box, and badge
held or gated rows on in-progress Pick Batches.

"Blocked" below means `Shipment::keptOffFloorReason()` is non-null on an `Open` Shipment:
on hold, or `waitsForValidation()`.

## Already in place (from `02`)

- `EloquentPackageShippingWorkflow::keptOffFloor()` refuses a Label purchase on a blocked
  Shipment, attended and auto-ship, for every role. Today the Ship page shows that only as
  a failed-purchase notification.
- `EloquentPackageDraftWorkflow::createBatchReadyDraft()` refuses Batch Ship's draft.

Not yet refused: the attended Package Draft save on `Pack` (`saveDraft()` and the
`saveReadyPackageDraft()` path that `ship()` uses).

## Plan

1. **Refuse attended draft saves in the workflow, for everyone.** Put the refusal in
   `EloquentPackageDraftWorkflow` (the attended save path, under the same Shipment lock and
   with the same `Open`-only check as `createBatchReadyDraft()`), not on the `Pack` page
   alone. Every role is blocked, Managers and Admins included; the difference is that
   Managers and Admins can release inline (step 4). The page shows the refusal reason.

2. **`Pack` stops the packer on scan.** When a blocked Shipment is opened (by scan, URL,
   or a `%S` code), open it but:
   - Render a prominent danger callout with the `hold_reason` (or *Awaiting address
     validation*), the deliverability badge, and, for Packers, guidance to ask a Manager to
     review and release the order.
   - Disable item scanning, box scanning, **Save Draft**, and **Ship**, so a packer does not
     pack a box they cannot seal.
   - Refuse the `%CSHIP` scan command with the same reason. `%CREPRINT` and `%CVOID` stay
     allowed (see step 6).
   - An existing Package Draft on the Shipment stays visible but cannot be saved.

3. **`Ship` does not quote rates for a blocked Shipment.** Following the cancelled-Shipment
   precedent in `Ship::mount()`, check before rating: show the same callout instead of
   rates, and do not call carriers. After an inline release (step 4) leaves the Shipment
   unblocked, fetch rates on the spot. `refreshRates()` and the purchase path refuse a
   Shipment that became blocked while the page was open; the purchase refusal already
   exists, so `refreshRates()` needs the check.

4. **Manager/Admin inline actions on `Pack` and `Ship`** (authorized by the `hold` policy
   ability, as on `ViewShipment`):
   - **Release Hold** when the Shipment is on hold: calls `ShipmentHoldService::releaseHold()`.
   - **Release Validation Gate** when it is not on hold but `waitsForValidation()`: calls
     `releaseValidationGate()`.
   - **These are two separate actions, as on `ViewShipment`.** A Shipment that is both held
     and awaiting validation shows **Release Hold** first; once released, it is still blocked
     and the callout switches to **Release Validation Gate**. Do not call
     `ShipmentHoldService::release()`, which could release both without the Manager seeing
     the second.
   - Both modals take an optional note and show the `Deliverability::needsReview()` warning
     when the address is flagged. Reuse `ViewShipment::releaseHoldAction()` rather than
     copying it; extract it to a shared action if needed.
   - When the Shipment is no longer blocked, packing/shipping unlocks without a reload
     (`Pack` re-enables scanning; `Ship` fetches rates).
   - **Edit Address** links to `EditShipment` (where Slice `04` adds **Release hold after
     saving**).

5. **Non-blocking address warning banner on `Pack` and `Ship`.** When the Shipment is not
   blocked but `in_array($shipment->deliverability, Deliverability::needsReview(), true)`:
   - Show a banner with the `Deliverability` badge, `validation_message` (for example
     *"Primary address confirmed, secondary number missing"*), and an **Edit Address** link
     for Managers/Admins.
   - Amber for `Partial` and `Unverified`; danger color for `No` (undeliverable), still
     non-blocking.
   - It never blocks packing or shipping.

6. **What a block does not stop.** Reprinting or voiding a Package's existing active Label
   stays allowed on a blocked Shipment; a voided Package returns to unshipped and is then
   blocked like any other. Viewing an existing Package Draft stays allowed (step 2).

7. **In-progress Pick Batches.**
   - Do not remove a blocked Shipment from an `InProgress` pick batch or renumber totes.
   - In `PickBatchShipmentsRelationManager`, badge rows **On Hold** (`hasActiveHold()`) or
     **Awaiting validation** (`hasActiveValidationGate()`), on screen only. Printed pick
     lists are not changed.

## Acceptance Criteria

- [x] No user, Manager or Admin included, can save a Package Draft on a blocked Shipment; the refusal is in `EloquentPackageDraftWorkflow`, not only on the page.
- [x] Opening a blocked Shipment on `Pack` shows the callout and disables item/box scanning, Save Draft, Ship, and the `%CSHIP` command.
- [x] `Ship` shows the callout and makes no carrier rate request for a blocked Shipment; `refreshRates()` refuses one that became blocked while the page was open.
- [x] A Manager or Admin can release the hold inline on `Pack` and `Ship`. A Shipment that is also awaiting validation then shows **Release Validation Gate** as a second action, and is unblocked only after both.
- [x] Each inline release writes an `AuditLog` entry with the user and note.
- [x] After the last inline release, `Pack` accepts scans and `Ship` fetches rates without a reload.
- [x] Packers see no release actions.
- [x] Unheld, ungated Shipments with `Partial` or `Unverified` deliverability show an amber banner, and `No` shows a danger-colored banner, with `validation_message`, on both `Pack` and `Ship`; neither blocks.
- [x] Reprint and void of an existing active Label still work on a blocked Shipment.
- [x] A batched Shipment that is held or gated shows **On Hold** / **Awaiting validation** on its Pick Batch without altering tote codes.
- [x] Feature tests cover the workflow draft refusal, Pack scan block and `%CSHIP` refusal, Ship's skipped rating, both inline releases in sequence, Packer visibility, warning banner colors, reprint/void allowed, and the Pick Batch badges. Gate cases set `address_validation_gate_enabled` directly; its settings UI arrives in `04`.

## Out of scope

- Whether a validation answer after an inline gate release or hold release places a hold
  again: that is auto-hold, built and tested in [`04`](04-post-import-validation-gate-and-auto-hold.md).
  `releaseValidationGate()` already records the bypass that `04` relies on.

## Comments

- 2026-12-18 — **Done.** Added `Shipment::activeFloorBlockReason()`, enforced the `Open`-only refusal in `EloquentPackageDraftWorkflow::saveForShipment()` (sharing `refuseKeptOffFloor()` with `createBatchReadyDraft()`), extracted `ReleasesShipmentHold` from `ViewShipment` for `Pack` and `Ship`, and added the shared `shipment-floor-banner` partial (hard-blocking callout with inline two-step release and **Edit Address**, plus non-blocking `needsReview()` warning banners) and `PickBatchShipmentsRelationManager` hold/gate badges. Review follow-ups: synced `Pack`'s Alpine block state on partial releases and mid-session holds, cleared rates/errors and disabled `Buy & Print Label` on `Ship` for mid-session holds (and skipped re-quoting in `checkEarlierPurchase()`), kept an already-open Release modal resolvable through submit so release races report cleanly and resync `Pack`/`Ship`, and hid the banner on `Ship` once shipped. Tests: `tests/Feature/ShipmentHoldsWorkstationTest.php` and `tests/Browser/PackHeldShipmentTest.php`.
