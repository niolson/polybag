# Post-import validation gate and automatic address holds

Status: needs-triage

> *Implements [PRD](../PRD.md) decision 3. Depends on
> [`01`](01-shipment-holds-core-and-shipments-ui.md) and
> [`02`](02-wave-queues-and-batch-ship-enforcement.md).*

## Goal

Eliminate the window between shipment import and address validation by dispatching queued
validation immediately after import, optionally gating orders until validation answers, and
placing a hold — once per address — when validation finds a problem the auto-hold policy
names. Validation never releases a hold; a person does.

## Plan

1. **Settings (`Settings.php` — Address Validation section):**
   - Add `App\Enums\AddressAutoHoldPolicy` (`Off`, `NotDeliverable`, `NeedsReview`).
   - Add the `address_validation_gate_enabled` toggle (*"Wait for address validation before
     releasing imported orders to picking and packing"*), read by `01`'s
     `SettingsService::addressValidationGateEnabled()`.
   - Add `address_validation_auto_hold` select (*"Hold orders when address validation
     returns..."*) with a `SettingsService` accessor.
   - *(Confirm PRD Open Question 1 for fresh vs. existing install defaults.)*
2. **Mark new addresses & dispatch validation immediately:**
   - Track newly created and address-changed open Shipment IDs in `ShipmentBatchWriter` /
     `ShipmentImportService`.
   - Set `awaiting_validation = true` on those Shipments **whether or not the gate is on**,
     except where `$shipment->isAddressWithheld()`,
     `AddressValidationPlan::validatorsFor($shipment) === []`, or `validation_attempts >=
     ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS`. Attempts deliberately survive address
     changes (`Shipment::UNVALIDATED`), and a capped Shipment is validated only by hand, so
     nothing would ever clear the flag. The gate setting only decides
     whether the flag keeps the Shipment off the floor (`01`'s `waitsForValidation()` /
     `scopeReadyForFloor()`).
   - At the end of `ShipmentImportService::import()`, dispatch chunked
     `ValidateImportedShipmentsJob` jobs (e.g., 50 IDs per job on the `default` queue) so
     validation runs right away without blocking `import-queue`.
   - `ValidateImportedShipmentsJob` validates each open, unvalidated Shipment via
     `AddressValidationService::validate($shipment, ValidationTrigger::Scheduled)` and
     increments `validation_attempts` on answered outcomes (sharing the cap logic with
     `ValidateShipmentsCommand`).
3. **The auto-hold rule (`AddressValidationService` + `ShipmentHoldService`):**
   - After `AddressValidationService::validate()` finishes, whichever path called it (import
     job, `shipments:validate`, a person's Validate button, an address edit):
     - On `Settled` or `Inconclusive`, clear the flag **in the database, conditionally**:
       `Shipment::whereKey($id)->where('awaiting_validation', true)->update(['awaiting_validation' => false])`.
       Do not read the in-memory `$shipment->awaiting_validation`: the validator call takes a
       second or two, and a Manager may bypass the gate meanwhile. Whoever clears the flag
       owns the answer.
     - **Only if that update changed a row**, and the Shipment is still
       `ShipmentStatus::Open` (closing preserves the flag, so a closed Shipment can still
       carry it):
       - If `deliverability` matches `address_validation_auto_hold`: call
         `ShipmentHoldService::hold($shipment, 'Address: ' . ($shipment->validation_message ?: $shipment->deliverability->getLabel()))`
         with no user. `hold()` (`01`) re-checks `Open` and `on_hold = false` in its own
         conditional update, so a hold placed meanwhile is never overwritten.
     - If the update changed no row (a bypassed gate, a shipping-method change, a person
       re-validating an already-answered address, a capped Shipment): record the result
       only; place no hold.
     - On `Unavailable` or `Incomplete`: leave `awaiting_validation` unchanged so the
       5-minute `shipments:validate` cron retries once the validator recovers.
   - No automatic release, no hold kinds, no override timestamp.
4. **`EditShipment` address changes:**
   - Saving an address change sets `awaiting_validation = true` (same exclusions as step 2)
     and re-validates. *(Confirm PRD Open Question 2; this design leans synchronous: with
     the gate off, a release followed by a queued validation leaves a still-bad address
     free for the floor until the job runs.)*
   - When the Shipment is on hold, the form shows **Release hold after saving** (on by
     default), with the hold reason beside it so the Manager can see whether the hold is
     about the address, and help text saying it applies only when the address changes. It
     takes effect **only if an address field (`Shipment::addressChanged()`) changed** in
     this save: editing the method, `ship_by`, customs, or phone of a held Shipment never
     releases it. When it applies, the save calls `ShipmentHoldService::release()` before
     re-validating, so a still-bad address is held again with its new reason and a fixed
     one stays released.
5. **Cron safety net:**
   - In `ValidateShipmentsCommand`, clear `awaiting_validation = false`, placing no hold,
     for any Shipment whose plan no longer has an applicable validator (e.g., Google
     validation disabled after import) and for any Shipment that has reached
     `MAX_SCHEDULED_ATTEMPTS` (for example, by exhausting its attempts during an outage).
     Such a Shipment reaches the floor unvalidated, the same as a capped Shipment does
     today, and can still be validated by hand.

## Acceptance Criteria

- [ ] Newly imported or address-changed validatable Shipments get `awaiting_validation = true` with the gate on or off, and `ValidateImportedShipmentsJob` is dispatched in chunks on import completion; with the gate off they still reach the floor.
- [ ] Unvalidatable Shipments (no validator in `AddressValidationPlan`, or Demo withheld addresses) and Shipments at `MAX_SCHEDULED_ATTEMPTS` never get `awaiting_validation = true`, and the cron clears it on any that reach the cap while flagged.
- [ ] A validation answer for an `awaiting_validation` Shipment clears the flag and, when the deliverability matches `address_validation_auto_hold`, places a hold whose reason names the validation finding — unless the Shipment is already on hold, whose hold and reason are left as they are.
- [ ] A validation answer for a Shipment that is not `awaiting_validation` (gate bypassed by a Manager, shipping method changed, re-validated by hand) places no hold.
- [ ] The flag is cleared by a conditional database update after the validator answers: a Manager bypassing the gate while the validator call is in flight means the answer places no hold, and an answer for a `Shipped` or `Cancelled` Shipment never places one.
- [ ] Validation never releases a hold, including when it confirms the address.
- [ ] A validator outage (`Unavailable` or `Incomplete`) leaves `awaiting_validation = true` until the cron retry answers it or a Manager bypasses the gate.
- [ ] Saving an address change on a held Shipment with **Release hold after saving** ticked releases the hold, and the re-validation holds it again only if the new address matches the auto-hold policy; unticked, the hold stays. Saving a held Shipment without an address change never releases it, ticked or not.
- [ ] Feature tests cover gate on/off, unvalidatable passthrough, outage retry, auto-hold policies (`Off`, `NotDeliverable`, `NeedsReview`), no re-hold after release or bypass (including a bypass during an in-flight validation), no hold on a closed Shipment, the attempts cap, no overwrite of an existing hold, and **Release hold after saving** with and without an address change.
