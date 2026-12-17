# Shipment Holds & Validation Gate

Status: reference

> *Designed 2026-12-16. Introduces Shipment-level holds (manual and automated address holds)
> and an optional post-import address validation gate so bad or unverified addresses can be
> stopped before picking, pack-slip printing, packing, or batch shipping — while keeping the
> foundation ready for Phase 2 Order Rules and Pre-Order Holds.*

## Goal

Prevent orders with address deliverability issues — or any order customer service needs to
pause — from being picked, printed onto pack slips, packed, or batch-shipped before a person
fixes or releases them.

Shipping rules remain strictly **per Package** (evaluated live at rating/label-purchase time
without mutating the order, per [`shipping-rules-redesign/PRD.md`](../shipping-rules-redesign/PRD.md)).
Pre-floor readiness and holds live upstream on the **Shipment**.

## Why not a single generic automation engine?

Order preparation and label purchasing operate on different subjects and have different
semantics:

- **Order intake / preparation (Shipment-level):** Runs before picking, without box
  dimensions or actual scale weight. Mutates the Shipment (`hold_kind` / `hold_reason`, and in
  Phase 2 `shipping_method_id`, `location_id`, `duties_terms`) and must respect manual human
  overrides on re-import or re-validation.
- **Shipping rules (Package-level):** Runs at rating/label purchase with actual box, scale
  weight, dim weight, and live carrier quotes. Produces a read-only `ShippingRulePlan` with
  zero mutations to the Shipment.

Both domains can share the underlying condition contract (`ShippingRuleCondition`, scoped by
`Shipment` vs `Package` when Phase 2 arrives), while staying distinct in the UI and domain
model. Address validation does not need a separate third rule universe: it feeds the
Shipment hold model directly via simple settings in Phase 1 and Order Rules in Phase 2.

## Decisions

### 1. Holds are orthogonal to `ShipmentStatus`

Held orders remain `ShipmentStatus::Open`. Source reconciliation
(`ShopifyClosedFulfillmentOrderCloser`, `AmazonClosedOrderCloser`,
`DatabaseClosedRecordCloser`) continues to treat them as open and can still close or cancel
them if the buyer cancels while the order is on hold.

### 2. Binary hold state on `shipments` (4 columns) + `AuditLog` history

A Shipment is either on hold or not—no separate `shipment_holds` table. All hold state lives
directly on `shipments`, and hold/release history (who, when, release notes, overrides) is
recorded in `AuditLog`:

- `hold_kind` (`string(32)`, nullable) — `null` when not held; otherwise a
  `ShipmentHoldKind` (`address`, `manual`, extensible later to `order_rule`, etc.). Acts as
  both the binary hold check (`$shipment->isOnHold()`) and the kind discriminator so different
  holds can have different release rules (e.g., validation auto-releases only `address` holds
  and never clobbers a `manual` hold; future holds can apply kind-specific permissions).
- `hold_reason` (`string`, nullable) — human-readable reason (truncated to 255 characters in
  `ShipmentHoldService`) shown on `ViewShipment`, `Pack`, `Ship`, and Batch Ship ineligibility
  messages.
- `awaiting_validation` (`boolean`, default `false`) — `true` while an imported or
  address-edited Shipment is waiting for queued validation under the gate. Kept separate from
  `hold_kind` so routine imports do not show up as CS exceptions.
- `address_hold_overridden_at` (`timestamp`, nullable) — stamped when a Manager releases an
  `Address` hold while the address is still unconfirmed, or manually bypasses the validation
  gate, preventing immediate re-hold until `Shipment::addressChanged()` detects an address
  edit.
- One composite index on `['status', 'hold_kind', 'awaiting_validation']` serves
  `scopeReadyForFloor()`, wave queries, and open-shipment hold counts.

### 3. Transient validation gate with immediate queued validation

- **Settings (`Address Validation` section):**
  - `address_validation_gate_enabled` (`bool`): wait for address validation before releasing
    imported orders to picking, pack slips, packing, and batch ship.
  - `address_validation_auto_hold` (`AddressAutoHoldPolicy`: `off`, `not_deliverable`,
    `needs_review`): automatically create an `Address` hold when validation finishes with a
    matching deliverability outcome.
- **Immediate queue dispatch:** At the end of `ShipmentImportService::import()`, dispatch
  chunked `ValidateImportedShipmentsJob` jobs on the `default` queue for newly created or
  address-changed open Shipments so orders clear the gate in seconds rather than waiting up
  to 5 minutes for the cron command.
- **Unvalidatable destinations pass straight through:** Mirroring
  `ValidateShipmentsCommand`, `awaiting_validation` is never set when
  `$shipment->isAddressWithheld()` (Demo mode) or
  `AddressValidationPlan::validatorsFor($shipment)` is empty (e.g., non-US with Google off).
- **Outage behavior:** When validation ends `Unavailable` or `Incomplete`,
  `awaiting_validation` stays `true` so the 5-minute `shipments:validate` cron retries once
  the validator recovers; Managers can still release the gate manually if urgent (which
  stamps `address_hold_overridden_at` so a delayed retry does not re-hold the order mid-pack).
- **Auto-release & sticky override:** When validation returns `Deliverability::confirmed()`,
  any active `Address` hold is auto-released. When a Manager manually releases an `Address`
  hold while unconfirmed (or bypasses the validation gate), `address_hold_overridden_at` is
  stamped so subsequent imports or scheduled checks do not re-hold it until the address
  changes. When releasing a `Manual` hold on a `Deliverability::needsReview()` address, the
  release dialog warns CS with the deliverability status instead of silently re-holding.

### 4. Floor enforcement & workstation UX

- **Wave queues (`PickBatchService`, `PackSlipQueue`) & Batch Ship (`BatchLabelService`):**
  Exclude held (`hold_kind IS NOT NULL`) and `awaiting_validation` Shipments via
  `Shipment::scopeReadyForFloor()`. Surface a left-off count notice with a link to held orders
  on `PrintPackSlips` and `GeneratePickBatch` (matching `leftOffForPickBatches()`), and add
  the grouped `Deliverability` filter to `WaveFilters`.
- **Scan & Pack (`Pack`) and Ship (`Ship`):**
  - **Held / awaiting validation:** Hard-blocked for Packers (cannot save a Package Draft,
    auto-ship, or buy a label). Managers and Admins see the hold banner plus inline
    **Release Hold** and **Edit Address** actions.
  - **Not held, `Deliverability::needsReview()`:** Non-blocking amber warning banner showing
    the deliverability badge, `validation_message`, and an edit link so missing suites or
    unconfirmed addresses are caught before sealing the box.
- **In-progress Pick Batches:** Holding an already-batched Shipment does not alter tote
  assignments; the Pick Batch view badges the row as **On Hold**, and `Pack` stops the
  packer on scan.

## Phase 2 Blueprint (Not built in this series)

- **Order Rules:** Reuse `ShippingRuleCondition` (tagged by `Shipment` vs `Package` scope)
  to evaluate pre-floor rules at intake and post-validation with actions
  `AssignShippingMethod`, `AssignLocation`, `ApplyHold` (`ShipmentHoldKind::OrderRule`), and
  `SetDutiesTerms`, respecting manual overrides.
- **Pre-Order Holds:** [`pre-order-holds/01`](../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md)
  can add its `ship_not_before` calendar date on `shipments` into `Shipment::scopeReadyForFloor()`
  and inherit all queue, batch-ship, and Pack/Ship enforcement.

## Open Questions (Confirm before moving issues to `ready-for-agent`)

1. **Setting defaults:** Should both `address_validation_gate_enabled` and
   `address_validation_auto_hold` default to `Off` (explicit opt-in), or should fresh
   installs default `address_validation_auto_hold` to `Not deliverable`?
2. **Re-validation on `EditShipment`:** When a Manager edits a Shipment's address and saves,
   should `validateAddress(Manual)` run synchronously on save (instant feedback and
   auto-release) or asynchronously on the queue?
3. **Dashboard SLA counts:** Should held open Shipments still count toward `Past Ship-By`
   and `Open Shipments` breakdowns (so they cannot silently miss SLAs) alongside the new
   **On Hold** card on `ExceptionsWidget`, or be excluded?

## Slices

1. [`01-shipment-holds-core-and-shipments-ui.md`](issues/01-shipment-holds-core-and-shipments-ui.md) — Schema, `ShipmentHoldService`, audit logging, Shipments list/view UI, and Dashboard `ExceptionsWidget` card.
2. [`02-wave-queues-and-batch-ship-enforcement.md`](issues/02-wave-queues-and-batch-ship-enforcement.md) — `readyForFloor()` in `PickBatchService`, `PackSlipQueue`, and `BatchLabelService`, plus `WaveFilters` deliverability filter and left-off notices.
3. [`03-pack-and-ship-workstation-enforcement.md`](issues/03-pack-and-ship-workstation-enforcement.md) — Packer hard block, Manager inline release/edit, non-blocking `needsReview()` warning banners on `Pack` and `Ship`, and Pick Batch hold badges.
4. [`04-post-import-validation-gate-and-auto-hold.md`](issues/04-post-import-validation-gate-and-auto-hold.md) — Validation gate & auto-hold settings, `ValidateImportedShipmentsJob`, `AddressValidationService` hold/auto-release hooks, and cron safety net.
