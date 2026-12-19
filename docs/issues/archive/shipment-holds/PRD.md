# Shipment Holds & Validation Gate

Status: reference

> *Designed 2026-12-16, simplified 2026-12-17. Introduces a Shipment-level hold (one binary
> hold with a reason, placed by a person or by address validation) and an optional
> post-import address validation gate so bad or unverified addresses can be stopped before
> picking, pack-slip printing, packing, or batch shipping — while keeping the foundation
> ready for Phase 2 Order Rules and Pre-Order Holds.*

## Goal

Prevent orders with address deliverability issues — or any order customer service needs to
pause — from being picked, printed onto pack slips, packed, or batch-shipped before a person
fixes or releases them.

Shipping rules remain strictly **per Package** (evaluated live at rating/label-purchase time
without mutating the order, per [`shipping-rules-redesign/PRD.md`](../../shipping-rules-redesign/PRD.md)).
Pre-floor readiness and holds live upstream on the **Shipment**.

## Why not a single generic automation engine?

Order preparation and label purchasing operate on different subjects and have different
semantics:

- **Order intake / preparation (Shipment-level):** Runs before picking, without box
  dimensions or actual scale weight. Mutates the Shipment (`on_hold` / `hold_reason`, and in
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
them if the buyer cancels while the order is on hold. Held orders remain editable, stay in
`Open Shipments` and `Past Ship-By` SLA counts (alongside a `warning` **On Hold** card on
`ExceptionsWidget`, visible to Packers as well as Managers/Admins), and preserve their hold
fields if closed so reopening restores the prior hold while UI indicators and hold actions
treat holds as active only on `Open` Shipments.

### 2. One binary hold on `shipments` (3 columns) + `AuditLog` history

A Shipment is either on hold or not. There is one hold, with one reason, whoever placed it;
there are no hold kinds, no `shipment_holds` table, and no rule about which hold may replace
or release which. Hold/release history (who, when, reason, release note) is recorded in
`AuditLog`:

- `on_hold` (`boolean`, default `false`) — the hold.
- `hold_reason` (`string`, nullable) — human-readable reason (required when placing a hold,
  truncated to 255 characters in `ShipmentHoldService`) shown on `ViewShipment`, `Pack`,
  `Ship`, and Batch Ship ineligibility messages. An automatic hold says what validation
  found (for example *"Address: secondary number missing"*); to find address problems, use
  the Deliverability filter rather than a hold kind.
- `awaiting_validation` (`boolean`, default `false`) — `true` from the moment a Shipment
  gets a new or changed validatable address until address validation answers for it (or a
  Manager bypasses it). Kept separate from `on_hold` because it is transient system state,
  not an exception for a person: routine imports must not show up as CS exceptions.
- One composite index on `['status', 'on_hold', 'awaiting_validation']` serves
  `scopeReadyForFloor()`, wave queues, and open-shipment hold counts.

**Only a person releases a hold.** Validation may place a hold but never releases one, so a
customer-service hold can never be cleared by an address check, and a hold a Manager
released is never put back for the same address (see decision 3).

### 3. Address validation places a hold once per address; the gate is a setting

- **Settings (`Address Validation` section):**
  - `address_validation_gate_enabled` (`bool`, default off): keep Shipments that are
    `awaiting_validation` off picking, pack slips, packing, and batch ship.
  - `address_validation_auto_hold` (`AddressAutoHoldPolicy`: `off`, `not_deliverable`,
    `needs_review`; default `not_deliverable`): place a hold when validation answers with
    a matching deliverability outcome. `not_deliverable` matches `No`; `needs_review`
    matches `Deliverability::needsReview()`.
- **`awaiting_validation` is set on every new or changed address, gate on or off.** The
  gate setting only decides whether the flag keeps the Shipment off the floor
  (`Shipment::waitsForValidation()` = `awaiting_validation && gate enabled`). This makes the
  flag mean one thing — *validation has not answered for this address yet* — so auto-hold
  works the same with the gate on or off.
- **The one auto-hold rule:** when address validation answers (`Settled` or `Inconclusive`)
  for a Shipment that is `awaiting_validation`, clear the flag and, if the deliverability
  matches `address_validation_auto_hold` and the Shipment is not already on hold, place a
  hold with the validation message as its reason. Nothing else places an automatic hold.
  This rule alone covers what used to need extra state:
  - A hold a Manager released is not re-placed: the address was already answered, so the
    flag is clear, and only a new or changed address sets it again.
  - A Manager who bypasses the gate (clears `awaiting_validation`) has accepted the
    address: a validation answer that arrives later is recorded but places no hold.
  - Changing the shipping method re-validates (`ValidateShipmentsCommand`) but does not set
    the flag, so it places no hold.
  - An already-held Shipment keeps its hold and reason; validation never overwrites it.
  - **Races and closed Shipments:** the flag is cleared by a conditional database update
    after the validator answers, and only the caller whose update changed a row may place a
    hold — so a gate bypass during an in-flight validator call wins. `hold()` itself refuses
    a Shipment that is not `Open` (closing preserves the flag) or is already on hold.
  - **The attempts cap:** `validation_attempts` deliberately survives address changes, and a
    Shipment at `ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS` is validated only by
    hand. Such a Shipment never gets the flag, and the cron clears it from one that reaches
    the cap while flagged, so nothing waits forever behind the gate.
- **Fixing an address in PolyBag:** saving an address change on a held Shipment offers
  **Release hold after saving** (on by default; it takes effect only when an address field
  changed, so editing the method or `ship_by` of a held order never releases it). The new
  address sets `awaiting_validation` and is validated synchronously on save, so if it is
  still bad, validation holds it again with the new reason at once; if it is good, it stays
  released. This replaces automatic release. Whether a later import writes the source's
  address back over the fix is the connection's existing-imports setting, not this feature.
- **An address is validated once per change.** Only imports and `EditShipment` change a
  real Shipment's address, and `Shipment::addressChanges()` ignores case and whitespace. The
  import job and the `shipments:validate` cron share one locked, re-checked path so neither
  re-sends an address the other answered; the job counts toward `MAX_SCHEDULED_ATTEMPTS`,
  which bounds a source that flip-flops an address. `EditShipment` validates only when an
  address field changed.
- **Fixing an address at the source:** when a merchant corrects the address in Shopify or
  Amazon and it re-imports, validation confirms it but the hold stays. Common for a 3PL, so
  it is surfaced rather than automated: the **On Hold** card on `ExceptionsWidget` says how
  many held open Shipments now have a confirmed address and links to a **Held, address
  confirmed** Shipments filter. One query on existing columns.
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
  the validator recovers; Managers can bypass the gate manually if urgent.

### 4. Floor enforcement & workstation UX

- **Wave queues (`PickBatchService`, `PackSlipQueue`) & Batch Ship (`BatchLabelService`):**
  Exclude held and validation-gated Shipments via `Shipment::scopeReadyForFloor()`, and
  refuse them again when a Batch Ship's draft is created and right before any Label is
  bought, attended or not, so a hold placed after the batch started still stops the
  purchase. Surface a left-off count
  notice on `PrintPackSlips` and `GeneratePickBatch` (matching `leftOffForPickBatches()`)
  linking to all held or validation-gated open orders, and add the grouped
  `Deliverability` filter to `WaveFilters`.
- **Scan & Pack (`Pack`) and Ship (`Ship`):**
  - **Held / waiting for validation:** Hard-blocked for every role: nobody can save a
    Package Draft, auto-ship, or buy a label until the Shipment is released. Packers see the
    hold banner and are told to ask a Manager; Managers and Admins see it plus inline
    **Release Hold** / **Release Validation Gate** (two separate actions) and **Edit
    Address**.
  - **Not held, `Deliverability::needsReview()`:** Non-blocking warning banner showing
    the deliverability badge, `validation_message`, and an edit link so missing suites or
    unconfirmed addresses are caught before sealing the box.
- **In-progress Pick Batches:** Holding an already-batched Shipment does not alter tote
  assignments; the Pick Batch view badges the row as **On Hold**, and `Pack` stops the
  packer on scan.

### 5. Why not hold kinds or a holds table

An earlier draft kept a `shipment_holds` table so several holds could coexist; the next kept
a `hold_kind` column with an `address_hold_overridden_at` stamp. Both existed only so that
validation could *release* an address hold without clobbering a customer-service hold, and
so that a released hold would not come straight back. Placing the automatic hold once per
address and leaving release to a person removes both needs. The cost is losing automatic
release after an address fix, which **Release hold after saving** replaces.

Two coexisting holds on one Shipment are rare, and one reason covering both is enough.
Pre-orders become a `ship_not_before` date that `scopeReadyForFloor()` reads, not a hold
row. If a real third hold source appears that needs its own release semantics, moving
`on_hold` / `hold_reason` into a table is a small migration.

## Phase 2 Blueprint (Not built in this series)

- **Order Rules:** Reuse `ShippingRuleCondition` (tagged by `Shipment` vs `Package` scope)
  to evaluate pre-floor rules at intake and post-validation with actions
  `AssignShippingMethod`, `AssignLocation`, `ApplyHold` (places the hold with the rule's
  reason, once, under the same "never overwrite, never release" rule as address
  validation), and `SetDutiesTerms`, respecting manual overrides.
- **Pre-Order Holds:** [`pre-order-holds/01`](../../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md)
  can add its `ship_not_before` calendar date on `shipments` into `Shipment::scopeReadyForFloor()`
  and inherit all queue, batch-ship, and Pack/Ship enforcement.

## Open Questions (Confirm before moving Slice `04` to `ready-for-agent`)

1. ~~**Setting defaults:**~~ **Resolved 2026-12-19:** `address_validation_gate_enabled`
   defaults to off and `address_validation_auto_hold` to `not_deliverable`. No install is
   live yet, so the accessor defaults apply everywhere; there is no fresh-install check.
2. ~~**Re-validation on `EditShipment`:**~~ **Resolved 2026-12-19:** synchronous on save,
   and only when an address field changed. With the gate off, releasing on save and
   validating later would leave a still-bad address free for the floor until the job ran.
   An import writing the source's address back over a Manager's fix is left to the
   connection's existing-imports setting; showing it is
   [`shipment-edit-history/01`](../../shipment-edit-history/issues/01-show-who-changed-a-shipment-and-when.md).
3. ~~**Dashboard SLA counts:**~~ **Resolved 2026-12-17:** Held open Shipments stay in
   `Past Ship-By` and `Open Shipments` counts (and breakdowns); the new **On Hold** card on
   `ExceptionsWidget` uses `warning` severity and is visible to Packers, Managers, and Admins.

## Slices

1. [`01-shipment-holds-core-and-shipments-ui.md`](issues/01-shipment-holds-core-and-shipments-ui.md) — Schema, `ShipmentHoldService`, audit logging, Shipments list/view UI, and Dashboard `ExceptionsWidget` card.
2. [`02-wave-queues-and-batch-ship-enforcement.md`](issues/02-wave-queues-and-batch-ship-enforcement.md) — `readyForFloor()` in `PickBatchService`, `PackSlipQueue`, and `BatchLabelService`, plus `WaveFilters` deliverability filter and left-off notices.
3. [`03-pack-and-ship-workstation-enforcement.md`](issues/03-pack-and-ship-workstation-enforcement.md) — Hard block for every role, Manager inline release/edit, non-blocking `needsReview()` warning banners on `Pack` and `Ship`, and Pick Batch hold badges.
4. [`04-post-import-validation-gate-and-auto-hold.md`](issues/04-post-import-validation-gate-and-auto-hold.md) — Validation gate & auto-hold settings, `awaiting_validation` on new addresses, `ValidateImportedShipmentsJob`, the once-per-address auto-hold, and **Release hold after saving**.
