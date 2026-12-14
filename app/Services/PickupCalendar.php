<?php

namespace App\Services;

use App\Enums\UsFederalHoliday;
use App\Models\Carrier;
use App\Models\Location;
use App\Models\LocationClosure;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;

/**
 * The days a carrier's regular pickup does not run at a Location, and the
 * days a delivery commitment does not count (`carrier-aware-deadlines/02`).
 *
 * Two sources: built-in holidays, computed by rule and never stored, and the
 * Location's own closures. Built-in holidays apply only at a US location; a
 * location with no row at all is treated as US, as its timezone falls back
 * to America/New_York. Another country's list belongs behind
 * {@see builtInHolidays()}.
 */
class PickupCalendar
{
    /**
     * The federal holidays each carrier has no regular pickup on. A carrier
     * not listed here — Amazon Shipping, OnTrac, none at all — gets all
     * eleven: if that is wrong, its label is dated a day late, the error the
     * default pickup days already choose.
     *
     * UPS has closed on MLK Day since the 2023 Teamsters contract. FedEx
     * Ground stayed open on the Monday after a Sunday holiday in 2021 while
     * Express closed; one list per carrier skips that Monday, a day late for
     * Ground.
     *
     * @var array<string, list<UsFederalHoliday>>
     */
    private const US_HOLIDAYS_WITHOUT_PICKUP = [
        Carrier::UPS => [
            UsFederalHoliday::NewYearsDay,
            UsFederalHoliday::MartinLutherKingDay,
            UsFederalHoliday::MemorialDay,
            UsFederalHoliday::IndependenceDay,
            UsFederalHoliday::LaborDay,
            UsFederalHoliday::Thanksgiving,
            UsFederalHoliday::Christmas,
        ],
        Carrier::FEDEX => [
            UsFederalHoliday::NewYearsDay,
            UsFederalHoliday::MemorialDay,
            UsFederalHoliday::IndependenceDay,
            UsFederalHoliday::LaborDay,
            UsFederalHoliday::Thanksgiving,
            UsFederalHoliday::Christmas,
        ],
    ];

    /**
     * The built-in holidays in a year on which a carrier has no pickup at a
     * location.
     *
     * @return array<string, string> Holiday names, keyed by Y-m-d
     */
    public function holidaysWithoutPickup(?Location $location, ?string $carrierName, int $year): array
    {
        $withoutPickup = self::US_HOLIDAYS_WITHOUT_PICKUP[$carrierName] ?? UsFederalHoliday::cases();

        return collect($this->builtInHolidays($location, $year))
            ->filter(fn (UsFederalHoliday $holiday): bool => in_array($holiday, $withoutPickup, true))
            ->map(fn (UsFederalHoliday $holiday): string => $holiday->label())
            ->all();
    }

    /**
     * A test of whether a carrier has no pickup at a location on a date:
     * a built-in holiday on its list, or a closure for it or for every
     * carrier. Reads the location's closures once, for a caller that walks
     * the calendar a day at a time.
     *
     * Only closures on or after `$closuresFrom` are read, so the query does
     * not grow with years of past closures: a caller passes the earliest
     * date it may ask about.
     *
     * @return Closure(CarbonInterface): bool
     */
    public function noPickupTest(?Location $location, ?Carrier $carrier, CarbonInterface $closuresFrom): Closure
    {
        $closedDays = $location === null ? [] : $location->closures()
            ->where(fn ($query) => $query->whereNull('carrier_id')
                ->when($carrier !== null, fn ($query) => $query->orWhere('carrier_id', $carrier?->id)))
            ->whereDate('date', '>=', $closuresFrom->toDateString())
            ->get(['date'])
            ->mapWithKeys(fn (LocationClosure $closure): array => [$closure->date->toDateString() => true])
            ->all();

        $holidaysByYear = [];

        return function (CarbonInterface $date) use ($closedDays, &$holidaysByYear, $location, $carrier): bool {
            $day = $date->toDateString();

            if (isset($closedDays[$day])) {
                return true;
            }

            $holidaysByYear[$date->year] ??= $this->holidaysWithoutPickup($location, $carrier?->name, $date->year);

            return isset($holidaysByYear[$date->year][$day]);
        };
    }

    /**
     * Whether a delivery commitment counts a date: a weekday that is not a
     * built-in holiday at the location.
     *
     * Every built-in holiday, whatever the carrier: one deadline serves
     * every rate, standing in for a date promised to the customer, and
     * skipping a day UPS or FedEx works only makes their rate early. Closures
     * are not skipped: a shut warehouse does not stop carriers delivering.
     */
    public function countsTowardCommitment(?Location $location, CarbonInterface $date): bool
    {
        return ! $date->isWeekend()
            && ! array_key_exists($date->toDateString(), $this->builtInHolidays($location, $date->year));
    }

    /**
     * The built-in holidays and closures at a location between two dates,
     * with the carriers that have no pickup on each, for an operator to check
     * what the lists hold.
     *
     * @param  Collection<int, Carrier>  $carriers  The carriers to report on
     * @return list<array{date: CarbonImmutable, name: string, closure: bool, carriers: list<string>|null}> In date order; `carriers` null for a closure of every carrier, empty for a holiday every carrier works
     */
    public function daysWithoutPickup(Location $location, Collection $carriers, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $days = [];

        for ($year = $from->year; $year <= $until->year; $year++) {
            foreach ($this->builtInHolidays($location, $year) as $date => $holiday) {
                // Compared as calendar dates: `$from` is in the location's
                // timezone, and a parsed holiday would be midnight UTC.
                if ($date < $from->toDateString() || $date > $until->toDateString()) {
                    continue;
                }

                $days[] = [
                    'date' => CarbonImmutable::parse($date),
                    'name' => $holiday->label(),
                    'closure' => false,
                    'carriers' => $carriers
                        ->filter(fn (Carrier $carrier): bool => in_array(
                            $holiday,
                            self::US_HOLIDAYS_WITHOUT_PICKUP[$carrier->name] ?? UsFederalHoliday::cases(),
                            true,
                        ))
                        ->map(fn (Carrier $carrier): string => $carrier->label())
                        ->values()
                        ->all(),
                ];
            }
        }

        $closures = $location->closures()
            ->with('carrier')
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $until->toDateString())
            ->get();

        foreach ($closures as $closure) {
            $days[] = [
                'date' => $closure->date,
                'name' => $closure->name,
                'closure' => true,
                'carriers' => $closure->carrier !== null ? [$closure->carrier->label()] : null,
            ];
        }

        usort($days, fn (array $a, array $b): int => $a['date'] <=> $b['date'] ?: $a['closure'] <=> $b['closure']);

        return $days;
    }

    /**
     * Whether a location has a built-in holiday list: a US one, or none
     * configured at all.
     */
    public function hasBuiltInHolidays(?Location $location): bool
    {
        return ($location->country ?? 'US') === 'US';
    }

    /**
     * The built-in holidays at a location in a year: the US federal list at
     * a US location, none elsewhere.
     *
     * @return array<string, UsFederalHoliday> Keyed by Y-m-d
     */
    private function builtInHolidays(?Location $location, int $year): array
    {
        return $this->hasBuiltInHolidays($location) ? UsFederalHoliday::observedDatesIn($year) : [];
    }
}
