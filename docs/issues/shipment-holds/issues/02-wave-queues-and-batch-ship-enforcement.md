# Wave queues and Batch Ship enforcement + Deliverability wave filter

Status: needs-triage

> *Implements [PRD](../PRD.md) decision 4 (wave queues and Batch Ship). Depends on
> [`01`](01-shipment-holds-core-and-shipments-ui.md).*

## Goal

Ensure held and validation-gated Shipments never enter pick batches, the pack-slip print
queue, or Batch Ship, surface a clear count of held orders left off each wave, and add the
grouped Deliverability filter to `WaveFilters` (`PrintPackSlips` and `GeneratePickBatch`).

## Plan

1. **Exclude from wave selection:**
   - Apply `->readyForFloor()` in `PickBatchService::pendingInWave()` and
     `PackSlipQueue::inStates()`.
   - Also guard `PickBatchService::createFromShipments()` so pre-selected held or
     validation-gated Shipments are skipped safely.
   - Verify `PrintPackSlips::getNavigationBadge()` (`PACK_SLIPS_NOT_PRINTED`) automatically
     excludes held orders via `PackSlipQueue::notPrinted()`.
2. **Left-off held orders notice:**
   - Add a `leftOffForHolds(WaveFilters, ...)` helper on `PackSlipQueue` and on
     `PickBatchService::preview()` returning counts of held (`on_hold`) and validation-gated
     (`awaiting_validation` while the gate is enabled) Shipments matching the current wave.
   - Display a compact notice on `PrintPackSlips` and `GeneratePickBatch` preview when
     either count is non-zero, linking to `ShipmentResource::openShipmentsUrl(onHold: true)`.
3. **Grouped Deliverability filter in `WaveFilters`:**
   - Extend `WaveFilters` with an optional deliverability group (`confirmed`, `needs_review`,
     `not_checked`) applied in `Shipment::scopeInWave()`, matching the grouped tabs on
     `ListShipments` (`Deliverability::confirmed()`, `Deliverability::needsReview()`,
     `Deliverability::NotChecked`).
   - Expose the Deliverability select filter on `PrintPackSlips` and `GeneratePickBatch`.
4. **Batch Ship exclusion (`BatchLabelService`):**
   - In `BatchLabelService::getIneligibilityReason()`, skip Shipments before rating/drafting:
     - `$shipment->isOnHold()` → `'On hold: ' . $shipment->hold_reason` (or `'Shipment is on hold'` if blank)
     - `$shipment->waitsForValidation()` → `'Awaiting address validation'`

## Acceptance Criteria

- [ ] `PickBatchService::autoGenerate()`, `createFromShipments()`, and `preview()` exclude held and validation-gated Shipments.
- [ ] `PackSlipQueue::notPrinted()`, `next()`, and the Print Pack Slips nav badge exclude held and validation-gated Shipments; with the gate off, `awaiting_validation` alone does not exclude a Shipment.
- [ ] `PrintPackSlips` and `GeneratePickBatch` display a notice naming how many matching orders were left off on hold / awaiting validation, with a link to view them.
- [ ] Operators can filter both `PrintPackSlips` and `GeneratePickBatch` by Deliverability group (`Confirmed`, `Needs review`, `Not checked`).
- [ ] `BatchLabelService::validateShipmentsForBatch()` marks held and validation-gated Shipments ineligible with clear reasons and never creates Packages or jobs for them.
- [ ] Feature tests cover Pick Batches, Pack Slips queue, `WaveFilters` deliverability, and Batch Ship.
