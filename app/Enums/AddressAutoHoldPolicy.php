<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Which address validation answers put a Shipment on hold (`shipment-holds/04`).
 * Applied once per address, when validation first answers for it.
 */
enum AddressAutoHoldPolicy: string implements HasLabel
{
    /** Validation never places a hold. */
    case Off = 'off';

    /** Hold an address validation rejected. */
    case NotDeliverable = 'not_deliverable';

    /** Hold any checked address that needs a look before shipping, rejected ones included. */
    case NeedsReview = 'needs_review';

    public function getLabel(): string
    {
        return match ($this) {
            self::Off => 'Never',
            self::NotDeliverable => 'Not deliverable',
            self::NeedsReview => "Needs review (partly verified, couldn't verify, or not deliverable)",
        };
    }

    /**
     * Whether an answer with this deliverability puts the Shipment on hold.
     */
    public function matches(Deliverability $deliverability): bool
    {
        return match ($this) {
            self::Off => false,
            self::NotDeliverable => $deliverability === Deliverability::No,
            self::NeedsReview => in_array($deliverability, Deliverability::needsReview(), true),
        };
    }
}
