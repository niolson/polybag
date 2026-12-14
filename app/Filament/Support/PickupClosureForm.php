<?php

namespace App\Filament\Support;

use App\Models\Carrier;
use App\Models\Location;
use App\Services\PickupCalendar;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms;
use Filament\Schemas\Components\View;
use Illuminate\Database\Eloquent\Model;

/**
 * The closures a Location is edited with, and the calendar that shows what
 * its pickups skip: on the Location page and, for a single-location install,
 * on Settings (`carrier-aware-deadlines/02`).
 */
class PickupClosureForm
{
    public const DESCRIPTION = 'Days with no pickup at this location beyond the built-in holidays: the warehouse shut, a reduced-service day for one carrier, such as UPS Ground on Christmas Eve, or an unplanned closure. Ship dates skip them; delivery commitments do not.';

    /**
     * The fields of one closure.
     *
     * @return array<int, Forms\Components\Field>
     */
    public static function fields(): array
    {
        return [
            Forms\Components\DatePicker::make('date')
                ->required(),
            Forms\Components\TextInput::make('name')
                ->required()
                ->maxLength(255),
            Forms\Components\Select::make('carrier_id')
                ->label('Carrier')
                // Active carriers, plus a deactivated one this closure already names.
                ->options(fn (mixed $state): array => Carrier::query()
                    ->where(fn ($query) => $query->where('active', true)->when(filled($state), fn ($query) => $query->orWhere('id', $state)))
                    ->orderBy('name')
                    ->get()
                    ->mapWithKeys(fn (Carrier $carrier): array => [$carrier->id => $carrier->label()])
                    ->all())
                ->placeholder('Every carrier')
                ->helperText('Leave empty when no carrier picks up.'),
        ];
    }

    /**
     * The coming twelve months of built-in holidays and saved closures at a
     * location, with the carriers that have no pickup on each.
     *
     * @param  Closure(?Model): ?Location  $location  Given the form's record, if it has one
     */
    public static function calendar(Closure $location): View
    {
        return View::make('filament.components.pickup-calendar')
            ->viewData(function (?Model $record) use ($location): array {
                $record = $location($record);

                if ($record === null) {
                    return ['days' => null, 'usHolidays' => false];
                }

                $from = CarbonImmutable::today($record->timezone ?? 'America/New_York');
                $calendar = app(PickupCalendar::class);

                return [
                    'days' => $calendar->daysWithoutPickup(
                        $record,
                        Carrier::active()->orderBy('name')->get(),
                        $from,
                        $from->addYear()->subDay(),
                    ),
                    'usHolidays' => $calendar->hasBuiltInHolidays($record),
                ];
            });
    }
}
