<?php

namespace App\Services\Validation;

use App\Enums\ShipmentStatus;
use App\Models\Shipment;
use App\Services\SettingsService;
use App\Services\ShipmentHoldService;

/**
 * The one automatic hold (`shipment-holds/04`): when validation answers for an
 * address that was waiting on it, the Shipment stops waiting and, if the
 * answer is one the auto-hold policy names, goes on hold.
 *
 * Only the caller that clears `awaiting_validation` owns the answer, so the
 * flag is cleared by a conditional update rather than read from memory: a
 * Manager who let the Shipment past the gate while the validator was being
 * asked has accepted the address, and the answer then places no hold. A hold
 * already in place is never replaced, and validation never releases one.
 */
class AddressAutoHold
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ShipmentHoldService $holds,
    ) {}

    /**
     * Call once validation answered (Settled or Inconclusive) for the
     * Shipment, with its result already saved. Returns whether a hold was
     * placed.
     */
    public function answered(Shipment $shipment): bool
    {
        $cleared = Shipment::whereKey($shipment->id)
            ->where('awaiting_validation', true)
            ->update(['awaiting_validation' => false]);

        if ($cleared !== 1) {
            return false;
        }

        $shipment->forceFill(['awaiting_validation' => false])->syncOriginalAttribute('awaiting_validation');

        // Closing keeps the flag, so a closed Shipment can still carry it.
        // `hold()` checks the stored status again.
        if ($shipment->status !== ShipmentStatus::Open
            || ! $this->settings->addressAutoHoldPolicy()->matches($shipment->deliverability)) {
            return false;
        }

        $finding = filled($shipment->validation_message)
            ? trim($shipment->validation_message)
            : (string) $shipment->deliverability->getLabel();

        return $this->holds->hold($shipment, 'Address: '.$finding);
    }
}
