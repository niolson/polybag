# Wave queues and Batch Ship enforcement + Deliverability wave filter

Status: done

> *Implements [PRD](../PRD.md) decision 4 (wave queues and Batch Ship). Depends on
> [`01`](01-shipment-holds-core-and-shipments-ui.md).*

## Goal

Ensure held and validation-gated Shipments never enter pick batches, the pack-slip print
queue, or Batch Ship, including when the hold lands after a Batch Ship has started. Surface
a clear count of held orders left off each wave, and add the grouped Deliverability filter
to `WaveFilters` (`PrintPackSlips` and `GeneratePickBatch`).

## Plan

1. **Exclude from wave selection:**
   - Apply `->readyForFloor()` in `PickBatchService::pendingInWave()` and
     `PackSlipQueue::inStates()`. This covers `autoGenerate()`, `preview()`,
     `pendingCounts()`, `notPrinted()`, `next()`, `notPrintedCounts()`, and the Print Pack
     Slips nav badge.
   - Because `inStates()` backs both tabs, held orders also leave the **Printed** tab and
     the `leftOffForPickBatches()` count. This is intended: `ViewShipment` already refuses
     to print a held order's slip, and the queue must agree with it.
   - Guard `PickBatchService::createFromShipments()` with `->readyForFloor()` in its locked
     eligibility query, so pre-selected held or validation-gated Shipments are skipped.
2. **Create Pick Batch bulk action (`ShipmentResource`):** Report how many selected
   Shipments were left out because they are on hold or awaiting address validation, rather
   than dropping them silently. The pending-picking-status skip may stay silent, as it is
   today.
3. **Left-off held orders notice:**
   - Add a `leftOffForHolds(WaveFilters, PackSlipQueueTab)` helper on `PackSlipQueue`
     returning counts of held (open, `on_hold`) and validation-gated (`awaiting_validation`
     while the gate is enabled) Shipments that would otherwise be on the tab. Add the same
     two counts as fields on `PickBatchPreview`, filled by `PickBatchService::preview()`.
   - Show a compact notice on `PrintPackSlips` and the `GeneratePickBatch` preview when
     either count is non-zero, worded as a count *in this wave* (for example *"3 orders in
     this wave are on hold"*).
   - Link each count to **all** open orders in that state, not to the wave: the Shipments
     list cannot express multi-select channels or methods, or order shape. Widen
     `ShipmentResource::openShipmentsUrl()`'s `?bool $onHold` to take a hold-status value
     (`HOLD_STATUS_HELD`, `HOLD_STATUS_NOT_HELD`, `HOLD_STATUS_AWAITING_VALIDATION`) so the
     validation-gated count can link to the existing `awaiting_validation` filter value.
     Update existing callers.
4. **Grouped Deliverability filter in `WaveFilters`:**
   - Add an optional deliverability group to `WaveFilters` (`confirmed`, `needs_review`,
     `not_checked`), applied in `Shipment::scopeInWave()` with
     `Deliverability::confirmed()`, `Deliverability::needsReview()`, and
     `Deliverability::NotChecked`, matching the grouped tabs on `ListShipments`.
     *Built as* a `DeliverabilityGroup` enum with `fromState()` / `apply()`, like
     `OrderShape` and `ShipByDue`; the `ListShipments` tabs now use it too. Like those
     enums, an unknown value is no choice: no link carries this filter, so the
     "broken ID matches nothing" rule for IDs has nothing to guard.
   - Expose it as a single-select Deliverability filter on `PrintPackSlips` and
     `GeneratePickBatch`.
5. **Batch Ship exclusion (`BatchLabelService::getIneligibilityReason()`):** After the
   shipped/cancelled checks, before anything that rates or drafts:
   - `$shipment->isOnHold()` → `'On hold: '.$shipment->hold_reason`.
   - `$shipment->waitsForValidation()` → `'Awaiting address validation'`.
   - *Built as* `Shipment::keptOffFloorReason()`, shared by this check, the draft workflow
     and `autoShip()`. It keeps `ViewShipment`'s `'no reason given'` fallback for a blank
     reason.
6. **Re-check after Batch Ship starts:** Validation runs once, then `GenerateLabelJob` buys
   minutes later. A hold placed in between (by a Manager, or automatically by Slice `04`)
   must still stop the purchase:
   - `PackageDraftWorkflow::createBatchReadyDraft()` refuses a held or validation-gated
     Shipment under its existing lock with `PackageDraftInvalidException`, so
     `createBatch()` reports it in `skipped` with the same reasons as step 5.
   - `EloquentPackageShippingWorkflow::autoShip()` refuses a Package whose Shipment is held
     or validation-gated before quoting or buying, read from the database as the existing
     `shipmentShippedSinceBatch()` check is. Return a new `PackageShippingResult` named
     constructor whose message names the hold reason, so the batch item fails with it.
     Put the check in one place that Slice `03` reuses for attended purchases and Pack
     auto-ship.
   - *Built as* `keptOffFloor()` in the workflow, called twice: early in `autoShip()`, so a
     held order costs no rating, and again in `buyPostage()` under `PurchaseLock`, so a
     hold placed while rates were fetched still stops the buy. Holding does not take that
     lock, so a hold placed during the carrier's purchase call itself is not caught.
     `buyPostage()` is shared, so **attended Ship-page purchases are refused here too**,
     ahead of Slice `03`'s banner and inline release. A Package that already has its
     Label is reported as *Already Shipped*, not as nothing bought.
   - The draft check reads the hold only while the Shipment is open: a closed order keeps
     its hold fields and is refused later for being closed.

## Acceptance Criteria

- [x] `PickBatchService::autoGenerate()`, `createFromShipments()`, and `preview()` exclude held and validation-gated Shipments; with the gate off, `awaiting_validation` alone does not exclude a Shipment.
- [x] `PackSlipQueue::notPrinted()`, `printed()`, `next()`, and the Print Pack Slips nav badge exclude held and validation-gated Shipments; with the gate off, `awaiting_validation` alone does not exclude a Shipment.
- [x] The Create Pick Batch bulk action tells the user how many selected Shipments were left out for holds or address validation.
- [x] `PrintPackSlips` and `GeneratePickBatch` show a notice with how many orders in the current wave were left off on hold / awaiting validation, each linking to the Shipments list filtered to all open orders in that state.
- [x] Operators can filter both `PrintPackSlips` and `GeneratePickBatch` by Deliverability group (`Confirmed`, `Needs review`, `Not checked`).
- [x] `BatchLabelService::validateShipmentsForBatch()` marks held and validation-gated Shipments ineligible with clear reasons and never creates Packages or jobs for them.
- [x] A Shipment held after Batch Ship validated it but before its draft was created is skipped; one held after its job was queued fails that batch item with the hold reason and buys no Label.
- [x] A held or validation-gated Shipment's Label cannot be bought on the Ship page either; the refusal names the hold reason.
- [x] Feature tests cover Pick Batches (including the bulk action), the Pack Slips queue on both tabs, the left-off notices and their links, `WaveFilters` deliverability, Batch Ship validation, and both post-start hold paths.
