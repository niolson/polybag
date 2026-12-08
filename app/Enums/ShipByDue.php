<?php

namespace App\Enums;

use App\Models\Shipment;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Builder;

/**
 * How pressing a Shipment's ship-by date is, as the Ship By filter offers it on
 * the Shipments list, Generate Pick Batch and Print Pack Slips. "Today" is the
 * default location's calendar date (`Shipment::scopeDueToShip()`).
 */
enum ShipByDue: string implements HasLabel
{
    case Today = 'today';
    case Overdue = 'overdue';
    case TodayOrOverdue = 'today_or_overdue';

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
            self::Today => 'Due to ship today',
            self::Overdue => 'Past ship-by date',
            self::TodayOrOverdue => 'Today or past due',
        };
    }

    /**
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function apply(Builder $query): Builder
    {
        return match ($this) {
            self::Today => $query->scopes('shipByToday'),
            self::Overdue => $query->scopes(['dueToShip' => [false]]),
            self::TodayOrOverdue => $query->scopes('dueToShip'),
        };
    }
}
