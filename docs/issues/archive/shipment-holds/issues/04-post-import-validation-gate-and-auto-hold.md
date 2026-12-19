# Post-import validation gate and automatic address holds

Status: done

> *Implements [PRD](../PRD.md) decision 3. Depends on
> [`01`](01-shipment-holds-core-and-shipments-ui.md) and
> [`02`](02-wave-queues-and-batch-ship-enforcement.md).*

## Goal

Eliminate the window between shipment import and address validation by dispatching queued
validation immediately after import, optionally gating orders until validation answers, and
placing a hold — once per address — when validation finds a problem the auto-hold policy
names. Validation never releases a hold; a person does. An address is validated once per
change: the import job, the cron, and an address edit never pay for the same answer twice.

## Plan

1. **Settings (`Settings.php` — Address Validation section):**
   - Add `App\Enums\AddressAutoHoldPolicy` (`Off`, `NotDeliverable`, `NeedsReview`). Its
     matching deliverabilities: `NotDeliverable` matches `[Deliverability::No]`;
     `NeedsReview` matches `Deliverability::needsReview()` (`Partial`, `Unverified`, `No`);
     `Off` matches nothing.
   - Add the `address_validation_gate_enabled` toggle (*"Wait for address validation before
     releasing imported orders to picking and packing"*), read by `01`'s
     `SettingsService::addressValidationGateEnabled()`. **Defaults to off** (the accessor
     already does).
   - Add `address_validation_auto_hold` select (*"Hold orders when address validation
     returns..."*) with a `SettingsService` accessor. **Defaults to `NotDeliverable`.** No
     install is live yet, so the accessor's default is enough: no migration or
     fresh-install detection.
2. **Mark new addresses & dispatch validation immediately:**
   - Track newly created and address-changed open Shipment IDs in `ShipmentBatchWriter` /
     `ShipmentImportService`. (`upsert()` skips the Shipment saving hook; the writer already
     collects `$readdressed` for the same reason.)
   - Set `awaiting_validation = true` on those Shipments **whether or not the gate is on**,
     except where `$shipment->isAddressWithheld()`,
     `AddressValidationPlan::validatorsFor($shipment) === []`, or `validation_attempts >=
     ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS`. Attempts deliberately survive address
     changes (`Shipment::UNVALIDATED`), and a capped Shipment is validated only by hand, so
     nothing would ever clear the flag. The gate setting only decides
     whether the flag keeps the Shipment off the floor (`01`'s `waitsForValidation()` /
     `scopeReadyForFloor()`).
   - At the end of `ShipmentImportService::import()`, dispatch chunked
     `ValidateImportedShipmentsJob` jobs on the `default` queue so validation runs right
     away without blocking `import-queue`. **Size the chunks to the worker's limits:** the
     `queue` worker kills a job at the default 60 s and retries it (`--tries=3`, Redis
     `retry_after` 90), and one Shipment can take a validator chain of up to three calls at
     1–2 s each. Use about 10 IDs per job, or give the job its own `$timeout` that stays
     below `retry_after`.
   - **One scheduled validation path, shared by the job and the cron.** Extract the
     per-Shipment part of `ValidateShipmentsCommand` (today's loop body and its private
     `countScheduledAttempt()`) into one service both call. For each Shipment it:
     1. Takes a non-blocking per-Shipment cache lock, and skips the Shipment if another
        worker holds it.
     2. Re-reads the Shipment and skips it unless it is still due: `Open`, not PII-purged,
        `checked = false`, `validation_attempted_at` null, and below
        `MAX_SCHEDULED_ATTEMPTS`. The cron loads its candidates before validating them, and
        the import job may have answered one meanwhile.
     3. Validates with `ValidationTrigger::Scheduled` and increments `validation_attempts`
        on an answered outcome, logging when the cap is reached as the command does today.

     Without this, a large import leaves the job queue working through Shipments the
     5-minute cron also picks up, and USPS charges per request.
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
   - Only a save in which an address field changed (`Shipment::addressChanged()`) sets
     `awaiting_validation = true` and re-validates. Validation runs **synchronously** on
     save with `ValidationTrigger::Manual`, which ignores the attempts cap, as a person's
     Validate button does. A save that changes the method, `ship_by`, customs, or phone
     never validates.
   - The exclusions are step 2's **except the attempts cap**: the cap exists because
     nothing would answer for a capped Shipment, but this save answers at once. Without
     the flag, a capped Shipment released here could never be held again for a still-bad
     address. If the save's validation goes unanswered (`Unavailable`, `Incomplete`, or an
     exception) and the Shipment is capped, the flag is cleared at once with no hold, as
     the cron's safety net would.
   - When validators were applicable but none answered, the save warns *"Address saved,
     but not validated"*, saying whether the hold was released and whether the schedule
     will retry. A validator outage is reported as an outcome, not an exception.
   - When the Shipment is on hold, the form shows **Release hold after saving** (on by
     default), with the hold reason beside it so the Manager can see whether the hold is
     about the address, and help text saying it applies only when the address changes. It
     takes effect **only if an address field changed** in this save: editing the method,
     `ship_by`, customs, or phone of a held Shipment never releases it. When it applies,
     the save sets the flag, then calls **`ShipmentHoldService::releaseHold()`**, then
     re-validates, so a still-bad address is held again with its new reason and a fixed one
     stays released.
   - Call `releaseHold()`, **not `release()`**. If someone else released the hold a moment
     earlier, `release()` falls through to `releaseValidationGate()` and clears the flag
     this save just set, so the re-validation could never hold a still-bad address.
   - An import may later write the source's address back over the Manager's fix; whether
     it does is the connection's existing-imports setting. That is by design and out of
     scope here; the edit-history follow-up is
     [`shipment-edit-history/01`](../../../shipment-edit-history/issues/01-show-who-changed-a-shipment-and-when.md).
5. **Cron safety net:**
   - In `ValidateShipmentsCommand`, clear `awaiting_validation = false`, placing no hold,
     for any Shipment whose plan no longer has an applicable validator (e.g., Google
     validation disabled after import) and for any Shipment that has reached
     `MAX_SCHEDULED_ATTEMPTS` (for example, by exhausting its attempts during an outage).
     Such a Shipment reaches the floor unvalidated, the same as a capped Shipment does
     today, and can still be validated by hand.

## Acceptance Criteria

- [x] Newly imported or address-changed validatable Shipments get `awaiting_validation = true` with the gate on or off, and `ValidateImportedShipmentsJob` is dispatched in chunks on import completion; with the gate off they still reach the floor.
- [x] Unvalidatable Shipments (no validator in `AddressValidationPlan`, or Demo withheld addresses) and Shipments at `MAX_SCHEDULED_ATTEMPTS` never get `awaiting_validation = true`, and the cron clears it on any that reach the cap while flagged.
- [x] With no setting saved, the gate is off and the auto-hold policy is `NotDeliverable`.
- [x] A validation answer for an `awaiting_validation` Shipment clears the flag and, when the deliverability matches `address_validation_auto_hold`, places a hold whose reason names the validation finding — unless the Shipment is already on hold, whose hold and reason are left as they are.
- [x] A validation answer for a Shipment that is not `awaiting_validation` (gate bypassed by a Manager, shipping method changed, re-validated by hand) places no hold.
- [x] The flag is cleared by a conditional database update after the validator answers: a Manager bypassing the gate while the validator call is in flight means the answer places no hold, and an answer for a `Shipped` or `Cancelled` Shipment never places one.
- [x] Validation never releases a hold, including when it confirms the address.
- [x] A validator outage (`Unavailable` or `Incomplete`) leaves `awaiting_validation = true` until the cron retry answers it or a Manager bypasses the gate.
- [x] The import job and `shipments:validate` share one scheduled path: a Shipment the job already answered, or one locked by the other, is not sent to a validator again, and the job counts its attempts toward `MAX_SCHEDULED_ATTEMPTS` and skips capped Shipments.
- [x] Saving an address change on a held Shipment with **Release hold after saving** ticked releases the hold, and the synchronous re-validation holds it again only if the new address matches the auto-hold policy; unticked, the hold stays. Saving a held Shipment without an address change never releases it, ticked or not, and never validates.
- [x] If the hold was released by someone else before the save, the save still leaves the flag set, so a still-bad new address is held.
- [x] Feature tests cover gate on/off, unvalidatable passthrough, outage retry, auto-hold policies (`Off`, `NotDeliverable`, `NeedsReview`) and the default, no re-hold after release or bypass (including a bypass during an in-flight validation), no hold on a closed Shipment, the attempts cap in both the job and the cron, no double validation between the job and the cron, no overwrite of an existing hold, and **Release hold after saving** with and without an address change.

## Comments

- **2026-12-19, triaged to `ready-for-agent`.** PRD Open Questions 1 and 2 resolved: gate
  off by default, auto-hold `NotDeliverable` by default, and `EditShipment` validates
  synchronously, only when the address changed. Review against the code added three plan
  fixes: `releaseHold()` instead of `release()` in step 4, one locked scheduled path shared
  by the job and the cron so an import isn't validated twice, and job chunks sized to the
  `queue` worker's 60 s timeout. Only imports and `EditShipment` change a real Shipment's
  address; `addressChanges()` already ignores case and whitespace, so the remaining repeat
  cases are a source that flip-flops an address (bounded by the cap) and an import writing
  the source's address back over a Manager's fix (decided by the connection's
  existing-imports setting).
- 2026-12-19 — **Done.** Added `AddressAutoHoldPolicy` and the Settings toggle and select
  (gate off, auto-hold `NotDeliverable` by default); `ScheduledAddressValidation`, the
  per-Shipment locked, re-read path that `shipments:validate` and the new
  `ValidateImportedShipmentsJob` (10 per job, 80 s timeout, `afterCommit`) share, which
  also owns the attempts cap and `markAwaiting()`; `AddressAutoHold`, called from
  `AddressValidationService::validate()` on every answered outcome; the writer marking new
  and readdressed Shipments; the cron's safety net for waiting Shipments nothing will
  answer for (capped, purged, withheld, no validator); and **Release hold after saving**
  with synchronous validation in `EditShipment`. Review follow-ups: an address edit flags a
  capped Shipment too, since it answers at once, and clears the flag if that goes
  unanswered (step 4 corrected); the edit warns when validators were applicable but none
  answered; the scheduled path re-reads with `shippingMethod.postageSources` and skips a
  deleted Shipment; a blank validation message falls back to the deliverability label.
  `ShipmentRowPreparer` now casts `source_record_id` to a string, which also fixed two
  older strict-comparison misses for a Database source's integer keys (an update audited as
  an import, and `skip` re-importing a skipped Shipment's items). Known and unchanged: an
  import that changes an address while a validator answers for the old one has that answer
  saved against the new address. Tests: `tests/Feature/ShipmentHoldsValidationGateTest.php`.
