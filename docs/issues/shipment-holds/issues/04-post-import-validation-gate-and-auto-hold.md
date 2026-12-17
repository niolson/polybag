# Post-import validation gate and automatic address holds

Status: needs-triage

> *Implements [PRD](../PRD.md) decision 3. Depends on
> [`01`](01-shipment-holds-core-and-shipments-ui.md) and
> [`02`](02-wave-queues-and-batch-ship-enforcement.md).*

## Goal

Eliminate the window between shipment import and address validation by dispatching queued
validation immediately after import, gating eligible orders until validation finishes when
enabled, and automatically placing or clearing `Address` holds based on the configured
auto-hold policy.

## Plan

1. **Settings (`Settings.php` — Address Validation section):**
   - Add `App\Enums\AddressAutoHoldPolicy` (`Off`, `NotDeliverable`, `NeedsReview`).
   - Add `address_validation_gate_enabled` toggle (*"Wait for address validation before
     releasing imported orders to picking and packing"*).
   - Add `address_validation_auto_hold` select (*"Automatically hold orders when address
     validation returns..."*).
   - *(Confirm PRD Open Question 1 for fresh vs. existing install defaults.)*
2. **Import gating & immediate validation job:**
   - Track newly created and address-changed open Shipment IDs in `ShipmentBatchWriter` /
     `ShipmentImportService`.
   - When `address_validation_gate_enabled` is on, set `awaiting_validation = true` only on
     Shipments where `! $shipment->isAddressWithheld()` and
     `AddressValidationPlan::validatorsFor($shipment) !== []`.
   - At the end of `ShipmentImportService::import()`, dispatch chunked
     `ValidateImportedShipmentsJob` jobs (e.g., 50 IDs per job on the `default` queue) so
     validation runs right away without blocking `import-queue`.
   - `ValidateImportedShipmentsJob` validates each open, unvalidated Shipment via
     `AddressValidationService::validate($shipment, ValidationTrigger::Scheduled)` and
     increments `validation_attempts` on answered outcomes (sharing the cap logic with
     `ValidateShipmentsCommand`).
3. **Validation → Hold evaluation (`AddressValidationService` + `ShipmentHoldService`):**
   - After `AddressValidationService::validate()` finishes:
     - On `Settled` or `Inconclusive`:
       - Set `awaiting_validation = false`.
       - If `deliverability` is in `Deliverability::confirmed()`: call
         `ShipmentHoldService::releaseIfKind($shipment, ShipmentHoldKind::Address, 'Address verified')`.
       - Else if `deliverability` matches `address_validation_auto_hold` and
         `$shipment->address_hold_overridden_at === null`: call
         `ShipmentHoldService::hold($shipment, ShipmentHoldKind::Address, $shipment->validation_message)`
         (`ShipmentHoldService::hold()` enforces the non-overwrite rule for `Manual` holds
         and refreshes `hold_reason` if an `Address` hold is already active).
     - On `Unavailable` or `Incomplete`: leave `awaiting_validation` unchanged so the 5-minute
       `shipments:validate` cron retries once the validator recovers.
4. **`EditShipment` & Cron safety net:**
   - When a Manager saves an address change on `EditShipment`, clear
     `address_hold_overridden_at` and re-validate so a corrected address immediately
     auto-releases its `Address` hold. *(Confirm PRD Open Question 2: synchronous vs. queued.)*
   - In `ValidateShipmentsCommand`, clear `awaiting_validation = false` for any gated
     Shipment whose plan no longer has an applicable validator (e.g., Google validation
     disabled after import).

## Acceptance Criteria

- [ ] With `address_validation_gate_enabled` on, newly imported validatable Shipments get `awaiting_validation = true` and `ValidateImportedShipmentsJob` is dispatched in chunks on import completion.
- [ ] Unvalidatable Shipments (no validator in `AddressValidationPlan`, or Demo withheld addresses) never get `awaiting_validation = true`.
- [ ] Confirmed validation (`Yes` or `Verified`) clears `awaiting_validation` and auto-releases an `Address` hold without touching a `Manual` hold.
- [ ] Validation matching `address_validation_auto_hold` sets an `Address` hold (or refreshes `hold_reason` on an existing `Address` hold) unless `address_hold_overridden_at` is set for the current address or the Shipment has an active `Manual` hold.
- [ ] A validator outage (`Unavailable` or `Incomplete`) leaves `awaiting_validation = true` until the cron retry settles it or a Manager releases it manually.
- [ ] Editing the Shipment's address clears `address_hold_overridden_at` and re-evaluates the hold once re-validated.
- [ ] Feature tests cover gate on/off, unvalidatable passthrough, outage retry, auto-hold policies (`Off`, `NotDeliverable`, `NeedsReview`), auto-release, and sticky manual override.
