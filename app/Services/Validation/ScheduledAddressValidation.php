<?php

namespace App\Services\Validation;

use App\Contracts\AddressValidationPlan;
use App\Enums\AddressValidationOutcome;
use App\Enums\ShipmentStatus;
use App\Enums\ValidationTrigger;
use App\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Validation nobody asked for by hand: the `shipments:validate` schedule and
 * the validation an import dispatches as soon as it writes (`shipment-holds/04`).
 *
 * Both run through {@see validate()}, which takes a per-Shipment lock and reads
 * the Shipment again before asking a validator, so an address one of them
 * answered is not sent, and paid for, again by the other.
 */
class ScheduledAddressValidation
{
    /**
     * Scheduled attempts allowed per Shipment. An address change or a new
     * shipping method earns another attempt, so a source that keeps changing
     * an address (a duplicated record ID, say) would otherwise re-validate it
     * on every import. Validating by hand ignores this.
     */
    public const MAX_ATTEMPTS = 5;

    /**
     * Longer than one Shipment's validator chain can take, so a worker killed
     * mid-chain frees the Shipment for the next run.
     */
    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly AddressValidationPlan $plan,
    ) {}

    /**
     * Open Shipments no validator has settled. A shipped or cancelled order
     * no longer needs its address checked, and a purged one has no address
     * left to check, so neither is sent to a validator we pay for
     * (`release-polish/35`).
     *
     * @return Builder<Shipment>
     */
    public function unsettled(): Builder
    {
        return Shipment::query()
            ->where('status', ShipmentStatus::Open)
            ->whereNull('pii_purged_at')
            ->where('checked', false)
            ->whereNull('validation_attempted_at');
    }

    /**
     * Whether a Shipment with a new or changed address waits on validation
     * (`awaiting_validation`): only when something will answer for it. A
     * withheld address and one no validator may check are never validated on
     * the schedule, and neither is a Shipment that used its attempts, unless
     * the caller validates it at once (`$validatingNow`, an address edit),
     * which ignores the attempts cap.
     */
    public function shouldAwait(Shipment $shipment, bool $validatingNow = false): bool
    {
        return $shipment->status === ShipmentStatus::Open
            && ($validatingNow || $shipment->validation_attempts < self::MAX_ATTEMPTS)
            && ! $shipment->isAddressWithheld()
            && $this->plan->validatorsFor($shipment) !== [];
    }

    /**
     * Mark the given Shipments, which just got a new or changed address, as
     * waiting on validation where {@see shouldAwait()} says so, whether or not
     * the validation gate is on. Returns the IDs marked.
     *
     * @param  iterable<Shipment>  $shipments
     * @return list<int>
     */
    public function markAwaiting(iterable $shipments, bool $validatingNow = false): array
    {
        $marking = collect($shipments)->filter(fn (Shipment $shipment): bool => $this->shouldAwait($shipment, $validatingNow));

        if ($marking->isEmpty()) {
            return [];
        }

        $ids = $marking->map(fn (Shipment $shipment): int => $shipment->id)->values()->all();

        Shipment::whereKey($ids)->update(['awaiting_validation' => true]);

        $marking->each(fn (Shipment $shipment): Shipment => $shipment
            ->forceFill(['awaiting_validation' => true])
            ->syncOriginalAttribute('awaiting_validation'));

        return $ids;
    }

    /**
     * Stop a Shipment out of attempts waiting on validation, with no hold:
     * after an address edit's validation went unanswered, nothing on the
     * schedule would ever answer for it. It reaches the floor unvalidated, as
     * a capped Shipment always has. Returns whether it was waiting.
     */
    public function stopWaitingIfOutOfAttempts(Shipment $shipment): bool
    {
        if ($shipment->validation_attempts < self::MAX_ATTEMPTS) {
            return false;
        }

        $cleared = Shipment::whereKey($shipment->id)
            ->where('awaiting_validation', true)
            ->update(['awaiting_validation' => false]);

        if ($cleared === 1) {
            $shipment->forceFill(['awaiting_validation' => false])->syncOriginalAttribute('awaiting_validation');
        }

        return $cleared === 1;
    }

    /**
     * Validate one Shipment on the schedule, unless another worker is
     * validating it, it is no longer due, or it was deleted. Returns null when
     * it was skipped. An answer counts toward {@see MAX_ATTEMPTS}. The
     * Shipment is read again under the lock, so the caller's copy is not
     * updated.
     */
    public function validate(Shipment $shipment): ?AddressValidationOutcome
    {
        $lock = Cache::lock("address-validation:shipment:{$shipment->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            // The caller may have read it before another worker answered.
            $current = Shipment::with('shippingMethod.postageSources')->find($shipment->id);

            if ($current === null || ! $this->isDue($current)) {
                return null;
            }

            $outcome = $current->validateAddress(ValidationTrigger::Scheduled);

            if ($outcome->answered()) {
                $this->countAttempt($current);
            }

            return $outcome;
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a Shipment still needs a scheduled validation: what
     * {@see unsettled()} selects, below the attempts cap, and not withheld.
     */
    public function isDue(Shipment $shipment): bool
    {
        return $shipment->status === ShipmentStatus::Open
            && $shipment->pii_purged_at === null
            && ! $shipment->checked
            && $shipment->validation_attempted_at === null
            && $shipment->validation_attempts < self::MAX_ATTEMPTS
            && ! $shipment->isAddressWithheld();
    }

    private function countAttempt(Shipment $shipment): void
    {
        $shipment->increment('validation_attempts');

        if ($shipment->validation_attempts === self::MAX_ATTEMPTS) {
            Log::warning('Shipment reached the scheduled address validation limit; it will only be validated by hand from now on', [
                'shipment_id' => $shipment->id,
                'attempts' => $shipment->validation_attempts,
            ]);
        }
    }
}
