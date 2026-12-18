<?php

namespace App\Enums;

use App\Models\Shipment;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Builder;

/**
 * Address validation results grouped by what they ask of a person, as the
 * Deliverability tabs on the Shipments list and the Deliverability filter on
 * Generate Pick Batch and Print Pack Slips offer them.
 */
enum DeliverabilityGroup: string implements HasLabel
{
    case Confirmed = 'confirmed';
    case NeedsReview = 'needs_review';
    case NotChecked = 'not_checked';

    /**
     * The choice a filter's state holds: its value as stored, or the enum once
     * Filament has cast it. Anything else is no choice.
     */
    public static function fromState(mixed $state): ?self
    {
        return match (true) {
            $state instanceof self => $state,
            is_string($state) => self::tryFrom($state),
            default => null,
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Confirmed => 'Confirmed',
            self::NeedsReview => 'Needs review',
            self::NotChecked => 'Not checked',
        };
    }

    /**
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function apply(Builder $query): Builder
    {
        $column = $query->qualifyColumn('deliverability');

        return match ($this) {
            self::Confirmed => $query->whereIn($column, Deliverability::confirmed()),
            self::NeedsReview => $query->whereIn($column, Deliverability::needsReview()),
            self::NotChecked => $query->where($column, Deliverability::NotChecked),
        };
    }
}
