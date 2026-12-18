<?php

namespace App\DataTransferObjects;

use App\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many Shipments a wave left off because they are kept off the floor: on
 * hold, or waiting on address validation while the gate is on. A Shipment on
 * hold counts there only, whatever its validation.
 */
final readonly class WaveHoldCounts
{
    public function __construct(
        public int $held = 0,
        public int $awaitingValidation = 0,
    ) {}

    /**
     * The counts among the Shipments a wave would otherwise draw on.
     *
     * @param  Builder<Shipment>  $candidates
     */
    public static function among(Builder $candidates): self
    {
        return new self(
            held: (clone $candidates)->held()->count(),
            awaitingValidation: (clone $candidates)->behindValidationGate()->count(),
        );
    }

    public function isEmpty(): bool
    {
        return $this->held === 0 && $this->awaitingValidation === 0;
    }
}
