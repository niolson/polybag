<?php

namespace App\Services;

use App\Models\Carrier;
use App\Models\Location;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;

class ShipDateService
{
    /**
     * The pickup days a carrier has at a location nobody has configured one for.
     *
     * Mon–Fri is a deliberate policy rather than a placeholder, and it applies to
     * every carrier: nothing seeds a `carrier_location` row, so this is what USPS,
     * FedEx and OnTrac alike run on until an operator says otherwise. Saturday
     * pickup varies by warehouse, which is the case the per-location config exists
     * to serve, so seeding Mon–Sat globally would assert something about every
     * install that is only true of some. See ADR-0002.
     *
     * The direction matters: this default never dates a label for a pickup that
     * does not happen. Its cost is a Saturday-packed parcel carrying Monday's date,
     * which an operator fixes by adding the carrier here.
     */
    private const DEFAULT_PICKUP_DAYS = [1, 2, 3, 4, 5]; // Mon-Fri

    /**
     * How far to look for a pickup day before giving up. Holidays and
     * closures can take out more than a week; a year of them cannot happen.
     */
    private const PICKUP_SEARCH_DAYS = 366;

    /**
     * How far before the date a search starts from closures are still read.
     * Only `previousPickupDay()` looks back, from the current ship date, and
     * a month without a pickup does not happen.
     */
    private const CLOSURE_LOOKBACK_DAYS = 31;

    /**
     * The date a label goes out on, for the carrier expected to carry it.
     *
     * Takes the carrier row, never a name: the purchase is dated by the carrier
     * resolved when its offer was issued, so a rename between quote and
     * purchase changes nothing (ADR-0006, guideline 12). Null is a carrier with
     * no row — one Amazon names that nobody has seeded — and gets no cutoff,
     * the default pickup days and every built-in holiday.
     *
     * A pickup day is one of the carrier's days of the week that is neither
     * on its holiday list nor a closure for it at the location
     * ({@see PickupCalendar}, `carrier-aware-deadlines/02`).
     */
    public function getShipDate(?Carrier $carrier, ?int $locationId = null): CarbonImmutable
    {
        $location = $this->resolveLocation($locationId);
        $pivot = $this->getPivot($carrier, $location?->id);
        $today = CarbonImmutable::now($location->timezone ?? 'America/New_York')->startOfDay();

        return $this->shipDateFor($carrier, $location, $pivot, $this->pickupDayTest($carrier, $location, $pivot, $today));
    }

    /**
     * @param  Closure(CarbonImmutable): bool  $isPickupDay
     */
    private function shipDateFor(?Carrier $carrier, ?Location $location, ?object $pivot, Closure $isPickupDay): CarbonImmutable
    {
        $tz = $location?->timezone ?? 'America/New_York';
        $lastEndOfDay = $pivot?->last_end_of_day_at ? CarbonImmutable::parse($pivot->last_end_of_day_at) : null;
        $now = CarbonImmutable::now($tz);
        $today = $now->startOfDay();

        // If we already ended the shipping day today (in local time), ship date = next pickup day
        if ($lastEndOfDay && $lastEndOfDay->tz($tz)->isToday()) {
            return $this->nextPickupDay($isPickupDay, $today);
        }

        // The cutoff is a property of the carrier row. A carrier with no row, or
        // one with no cutoff configured, simply has no cutoff.
        $cutoffHour = $carrier?->pickup_cutoff_hour;

        if ($cutoffHour !== null && $now->hour >= $cutoffHour) {
            return $this->nextPickupDay($isPickupDay, $today);
        }

        // Otherwise, today if it's a pickup day, else next pickup day
        if ($isPickupDay($today)) {
            return $today;
        }

        return $this->nextPickupDay($isPickupDay, $today);
    }

    /**
     * The date a delivery commitment of some business days runs to.
     *
     * A ship date on a weekend or holiday rolls forward: the first business
     * day on or after it is day 0, and the commitment counts business days
     * after that, for every carrier. A five-day commitment shipped Monday,
     * Saturday or Sunday is due the Monday after; a Saturday delivery is early
     * rather than a day that counts (`carrier-aware-deadlines/01`). At a US
     * location a business day is a weekday that is none of the eleven
     * federal holidays, whichever carrier works it; closures do not count
     * against it (`carrier-aware-deadlines/02`).
     *
     * @param  int|null  $locationId  Whose country decides the holidays; the default location when null
     */
    public function commitmentDeadline(CarbonInterface $shipDate, int $businessDays, ?int $locationId = null): Carbon
    {
        $location = $this->resolveLocation($locationId);
        $calendar = app(PickupCalendar::class);
        $date = Carbon::parse($shipDate->toDateString());

        while (! $calendar->countsTowardCommitment($location, $date)) {
            $date->addDay();
        }

        for ($added = 0; $added < $businessDays;) {
            $date->addDay();

            if ($calendar->countsTowardCommitment($location, $date)) {
                $added++;
            }
        }

        return $date;
    }

    /**
     * Today's date at the location, in its timezone.
     */
    public function today(?int $locationId = null): CarbonImmutable
    {
        $tz = $this->resolveLocation($locationId)->timezone ?? 'America/New_York';

        return CarbonImmutable::now($tz)->startOfDay();
    }

    /**
     * The carrier's first pickup day at a location strictly after a date:
     * today at the location when no date is given.
     */
    public function getNextPickupDay(?Carrier $carrier, ?int $locationId = null, ?CarbonImmutable $after = null): CarbonImmutable
    {
        $location = $this->resolveLocation($locationId);
        $afterDate = $after ?? CarbonImmutable::today($location?->timezone ?? 'America/New_York');

        return $this->nextPickupDay(
            $this->pickupDayTest($carrier, $location, $this->getPivot($carrier, $location?->id), $afterDate),
            $afterDate,
        );
    }

    /**
     * @param  Closure(CarbonImmutable): bool  $isPickupDay
     */
    private function nextPickupDay(Closure $isPickupDay, CarbonImmutable $after): CarbonImmutable
    {
        $date = $after->addDay();

        for ($i = 0; $i < self::PICKUP_SEARCH_DAYS; $i++) {
            if ($isPickupDay($date)) {
                return $date;
            }
            $date = $date->addDay();
        }

        // Safety: if no pickup day can be found, return tomorrow
        return $after->addDay();
    }

    /**
     * The last pickup day strictly before a date.
     *
     * @param  Closure(CarbonImmutable): bool  $isPickupDay
     */
    private function previousPickupDay(Closure $isPickupDay, CarbonImmutable $before): CarbonImmutable
    {
        $date = $before->subDay();

        for ($i = 0; $i < self::PICKUP_SEARCH_DAYS; $i++) {
            if ($isPickupDay($date)) {
                return $date;
            }
            $date = $date->subDay();
        }

        return $before->subDay();
    }

    /**
     * Whether a carrier picks up at a location on a date: one of its pickup
     * days of the week, and neither a built-in holiday on its list nor a
     * closure for it.
     *
     * @param  CarbonImmutable  $searchFrom  The date the caller's search starts from; closures from a month before it on are read
     * @return Closure(CarbonImmutable): bool
     */
    private function pickupDayTest(?Carrier $carrier, ?Location $location, ?object $pivot, CarbonImmutable $searchFrom): Closure
    {
        $pickupDays = $this->pickupDaysFor($pivot);
        $noPickupOn = app(PickupCalendar::class)->noPickupTest($location, $carrier, $searchFrom->subDays(self::CLOSURE_LOOKBACK_DAYS));

        return fn (CarbonImmutable $date): bool => in_array($date->dayOfWeek, $pickupDays) && ! $noPickupOn($date);
    }

    /**
     * End a carrier's shipping day at a location.
     *
     * Moves the date of everything the carrier dates, whichever source sells
     * it: direct labels, Amazon's offers on this carrier, and Shopify labels
     * dated as this carrier.
     */
    public function endShippingDay(Carrier $carrier, ?int $locationId = null): void
    {
        $locationId = $locationId ?? Location::getDefault()?->id;

        if (! $locationId) {
            return;
        }

        $exists = DB::table('carrier_location')
            ->where('carrier_id', $carrier->id)
            ->where('location_id', $locationId)
            ->exists();

        if ($exists) {
            DB::table('carrier_location')
                ->where('carrier_id', $carrier->id)
                ->where('location_id', $locationId)
                ->update([
                    'last_end_of_day_at' => now(),
                    'updated_at' => now(),
                ]);
        } else {
            DB::table('carrier_location')->insert([
                'carrier_id' => $carrier->id,
                'location_id' => $locationId,
                'last_end_of_day_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * When the batch now waiting for a carrier's pickup at a location began.
     *
     * End of Day counts a label under its carrier if its ship date is the
     * carrier's current one, or it was bought after this moment. The second
     * test catches a label whose date came from another carrier's policy, as
     * a Shopify `auto` label dated by the connection's carrier does, when
     * this carrier's day has already moved on.
     *
     * The carrier's last End of Day, if it ended this batch: on or after the
     * pickup day before the current ship date. Otherwise that pickup day's
     * cutoff, or the midnight after it for a carrier with no cutoff, which is
     * when the previous batch closed without anyone ending it. Either way
     * the batch starts no earlier than the last pickup, so an End of Day from
     * weeks ago cannot count everything bought since. The last pickup skips
     * holidays and closures, so the batch after a Monday holiday starts at
     * Friday's pickup.
     */
    public function currentBatchStartedAt(Carrier $carrier, ?int $locationId = null): CarbonImmutable
    {
        $location = $this->resolveLocation($locationId);
        $pivot = $this->getPivot($carrier, $location?->id);
        $tz = $location !== null ? $location->timezone : 'America/New_York';
        $isPickupDay = $this->pickupDayTest($carrier, $location, $pivot, CarbonImmutable::now($tz)->startOfDay());
        $previousPickupDay = $this->previousPickupDay($isPickupDay, $this->shipDateFor($carrier, $location, $pivot, $isPickupDay));

        if ($pivot?->last_end_of_day_at) {
            $lastEndOfDay = CarbonImmutable::parse($pivot->last_end_of_day_at);

            if ($lastEndOfDay->tz($tz)->startOfDay()->gte($previousPickupDay)) {
                return $lastEndOfDay;
            }
        }

        return $carrier->pickup_cutoff_hour !== null
            ? $previousPickupDay->setTime($carrier->pickup_cutoff_hour, 0)
            : $previousPickupDay->addDay();
    }

    /**
     * @return array<int, int>
     */
    public function getPickupDays(?Carrier $carrier, ?int $locationId = null): array
    {
        return $this->pickupDaysFor($this->getPivot($carrier, $locationId));
    }

    /**
     * @return array<int, int>
     */
    private function pickupDaysFor(?object $pivot): array
    {
        if (! $pivot || ! $pivot->pickup_days) {
            return self::DEFAULT_PICKUP_DAYS;
        }

        // An empty set falls back rather than passing through. A row can hold one
        // — `endShippingDay()` writes the pivot without pickup days, and a saved
        // config with nothing ticked stores `[]` — and passing it through would
        // leave `nextPickupDay()` no day to find, sending it to its tomorrow
        // fallback and dating labels for Sundays.
        //
        // Note that nothing here means "this carrier never collects at this
        // location": an empty set and a deleted row both land on the default,
        // because a package shipped on that carrier still needs a ship date and
        // there is no honest one to give it otherwise. Keeping a carrier out of a
        // location is what carrier account scoping does; these days only say when
        // a carrier that does serve it collects.
        return json_decode($pivot->pickup_days, true) ?: self::DEFAULT_PICKUP_DAYS;
    }

    private function resolveLocation(?int $locationId = null): ?Location
    {
        if ($locationId) {
            return Location::find($locationId);
        }

        return Location::getDefault();
    }

    private function getPivot(?Carrier $carrier, ?int $locationId = null): ?object
    {
        $locationId = $locationId ?? $this->resolveLocation()?->id;

        if (! $carrier || ! $locationId) {
            return null;
        }

        return DB::table('carrier_location')
            ->where('carrier_id', $carrier->id)
            ->where('location_id', $locationId)
            ->first();
    }
}
