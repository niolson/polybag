<?php

namespace App\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The eleven US federal holidays, computed by rule for any year
 * (`carrier-aware-deadlines/02`).
 *
 * A fixed-date holiday on a Sunday is observed the Monday after. One on a
 * Saturday stays on the Saturday: no carrier closes the Friday before, so on
 * a Mon–Fri pickup calendar it changes nothing.
 */
enum UsFederalHoliday: string
{
    case NewYearsDay = 'new_years_day';
    case MartinLutherKingDay = 'martin_luther_king_day';
    case PresidentsDay = 'presidents_day';
    case MemorialDay = 'memorial_day';
    case Juneteenth = 'juneteenth';
    case IndependenceDay = 'independence_day';
    case LaborDay = 'labor_day';
    case ColumbusDay = 'columbus_day';
    case VeteransDay = 'veterans_day';
    case Thanksgiving = 'thanksgiving';
    case Christmas = 'christmas';

    public function label(): string
    {
        return match ($this) {
            self::NewYearsDay => "New Year's Day",
            self::MartinLutherKingDay => 'Martin Luther King Day',
            self::PresidentsDay => 'Presidents Day',
            self::MemorialDay => 'Memorial Day',
            self::Juneteenth => 'Juneteenth',
            self::IndependenceDay => 'Independence Day',
            self::LaborDay => 'Labor Day',
            self::ColumbusDay => 'Columbus Day',
            self::VeteransDay => 'Veterans Day',
            self::Thanksgiving => 'Thanksgiving Day',
            self::Christmas => 'Christmas Day',
        };
    }

    /**
     * The day the holiday is observed in a year.
     */
    public function observedIn(int $year): CarbonImmutable
    {
        return match ($this) {
            self::NewYearsDay => self::fixed($year, 1, 1),
            self::MartinLutherKingDay => self::nthWeekday($year, 1, 3, CarbonInterface::MONDAY),
            self::PresidentsDay => self::nthWeekday($year, 2, 3, CarbonInterface::MONDAY),
            self::MemorialDay => CarbonImmutable::create($year, 5, 1)->lastOfMonth(CarbonInterface::MONDAY),
            self::Juneteenth => self::fixed($year, 6, 19),
            self::IndependenceDay => self::fixed($year, 7, 4),
            self::LaborDay => self::nthWeekday($year, 9, 1, CarbonInterface::MONDAY),
            self::ColumbusDay => self::nthWeekday($year, 10, 2, CarbonInterface::MONDAY),
            self::VeteransDay => self::fixed($year, 11, 11),
            self::Thanksgiving => self::nthWeekday($year, 11, 4, CarbonInterface::THURSDAY),
            self::Christmas => self::fixed($year, 12, 25),
        };
    }

    /**
     * Every holiday observed in a year, by date.
     *
     * @return array<string, self> Keyed by Y-m-d
     */
    public static function observedDatesIn(int $year): array
    {
        $dates = [];

        foreach (self::cases() as $holiday) {
            $dates[$holiday->observedIn($year)->toDateString()] = $holiday;
        }

        return $dates;
    }

    private static function fixed(int $year, int $month, int $day): CarbonImmutable
    {
        $date = CarbonImmutable::create($year, $month, $day);

        return $date->isSunday() ? $date->addDay() : $date;
    }

    private static function nthWeekday(int $year, int $month, int $nth, int $weekday): CarbonImmutable
    {
        /** @var CarbonImmutable $date */
        $date = CarbonImmutable::create($year, $month, 1)->nthOfMonth($nth, $weekday);

        return $date;
    }
}
