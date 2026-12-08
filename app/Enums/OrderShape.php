<?php

namespace App\Enums;

use App\Models\Shipment;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a Shipment holds, for pulling a wave that fits one kind of cart. A
 * Shipment with no items has no shape. Two lines of the same product are one
 * SKU but two units.
 */
enum OrderShape: string implements HasLabel
{
    case SingleUnit = 'single_unit';
    case SingleSku = 'single_sku';
    case MultiSku = 'multi_sku';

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
            self::SingleUnit => 'Single unit',
            self::SingleSku => 'Single SKU',
            self::MultiSku => 'Multiple SKUs',
        };
    }

    /**
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function apply(Builder $query): Builder
    {
        return match ($this) {
            self::SingleUnit => $query->scopes(['withUnitCount' => [1, 1]]),
            self::SingleSku => $query->scopes(['withSingleProduct' => [true]]),
            self::MultiSku => $query->scopes(['withSingleProduct' => [false]]),
        };
    }
}
