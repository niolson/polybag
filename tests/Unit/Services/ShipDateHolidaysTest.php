<?php

use App\Enums\UsFederalHoliday;
use App\Models\Carrier;
use App\Models\Location;
use App\Models\LocationClosure;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Services\PickupCalendar;
use App\Services\ShipDateService;
use App\Services\ShippingRateService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * `carrier-aware-deadlines/02`: ship dates skip each carrier's holidays and
 * the location's closures; commitments skip every federal holiday.
 */
function shipDateHolidaysAt(string $localTime): void
{
    Carbon::setTestNow(Carbon::parse($localTime, 'America/New_York'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($localTime, 'America/New_York'));
}

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

function shipDateHolidaysCarriers(): array
{
    return [
        Carrier::USPS => Carrier::factory()->usps()->create(),
        Carrier::UPS => Carrier::factory()->ups()->create(),
        Carrier::FEDEX => Carrier::factory()->fedex()->create(),
    ];
}

it('computes the 2027 federal holidays', function (): void {
    expect(array_keys(UsFederalHoliday::observedDatesIn(2027)))->toBe([
        '2027-01-01',
        '2027-01-18',
        '2027-02-15',
        '2027-05-31',
        '2027-06-19', // Saturday: stays put
        '2027-07-05', // Monday, for Sunday 07/04
        '2027-09-06',
        '2027-10-11',
        '2027-11-11',
        '2027-11-25',
        '2027-12-25', // Saturday: stays put
    ]);
});

it('moves a Sunday holiday to Monday across a year boundary', function (): void {
    // Christmas 2022 and New Year's Day 2023 were both Sundays.
    expect(UsFederalHoliday::Christmas->observedIn(2022)->toDateString())->toBe('2022-12-26')
        ->and(UsFederalHoliday::NewYearsDay->observedIn(2023)->toDateString())->toBe('2023-01-02')
        ->and(UsFederalHoliday::NewYearsDay->observedIn(2022)->toDateString())->toBe('2022-01-01');
});

it('gives each carrier its own subset of the federal holidays', function (): void {
    $calendar = app(PickupCalendar::class);
    $location = Location::getDefault();

    $usps = $calendar->holidaysWithoutPickup($location, Carrier::USPS, 2027);
    $ups = $calendar->holidaysWithoutPickup($location, Carrier::UPS, 2027);
    $fedex = $calendar->holidaysWithoutPickup($location, Carrier::FEDEX, 2027);

    expect($usps)->toHaveCount(11)
        ->and($ups)->toHaveCount(7)
        ->and($ups)->toHaveKey('2027-01-18')
        ->and($ups)->not->toHaveKey('2027-02-15')
        ->and($fedex)->toHaveCount(6)
        ->and($fedex)->not->toHaveKey('2027-01-18')
        ->and($fedex)->not->toHaveKey('2027-02-15')
        ->and($calendar->holidaysWithoutPickup($location, Carrier::AMAZON_SHIPPING, 2027))->toHaveCount(11)
        ->and($calendar->holidaysWithoutPickup($location, null, 2027))->toHaveCount(11);
});

it('dates a label for each carrier\'s next pickup around a holiday', function (string $now, array $expected): void {
    shipDateHolidaysAt($now);
    $service = app(ShipDateService::class);

    foreach (shipDateHolidaysCarriers() as $name => $carrier) {
        expect($service->getShipDate($carrier)->toDateString())->toBe($expected[$name], $name);
    }
})->with([
    'Presidents Day: USPS waits, UPS and FedEx pick up' => ['2027-02-15 10:00', [
        Carrier::USPS => '2027-02-16', Carrier::UPS => '2027-02-15', Carrier::FEDEX => '2027-02-15',
    ]],
    'MLK Day: USPS and UPS wait, FedEx picks up' => ['2027-01-18 10:00', [
        Carrier::USPS => '2027-01-19', Carrier::UPS => '2027-01-19', Carrier::FEDEX => '2027-01-18',
    ]],
    'Thanksgiving: everyone waits for Friday' => ['2027-11-25 10:00', [
        Carrier::USPS => '2027-11-26', Carrier::UPS => '2027-11-26', Carrier::FEDEX => '2027-11-26',
    ]],
    'Independence Day observed Monday' => ['2027-07-05 10:00', [
        Carrier::USPS => '2027-07-06', Carrier::UPS => '2027-07-06', Carrier::FEDEX => '2027-07-06',
    ]],
    'The Friday before a Saturday Christmas is a normal day' => ['2027-12-24 10:00', [
        Carrier::USPS => '2027-12-24', Carrier::UPS => '2027-12-24', Carrier::FEDEX => '2027-12-24',
    ]],
]);

it('dates a label for Friday after End of Day on the Wednesday before Thanksgiving', function (): void {
    shipDateHolidaysAt('2027-11-24 18:00');
    $service = app(ShipDateService::class);

    foreach (shipDateHolidaysCarriers() as $name => $carrier) {
        $service->endShippingDay($carrier, Location::getDefault()->id);

        expect($service->getShipDate($carrier)->toDateString())->toBe('2027-11-26', $name);
    }
});

it('skips all eleven holidays for a carrier with no list of its own', function (): void {
    shipDateHolidaysAt('2027-02-15 10:00');
    $service = app(ShipDateService::class);
    $amazon = Carrier::factory()->create(['name' => Carrier::AMAZON_SHIPPING]);

    expect($service->getShipDate($amazon)->toDateString())->toBe('2027-02-16')
        ->and($service->getShipDate(null)->toDateString())->toBe('2027-02-16');
});

it('starts the batch after a Monday holiday from Friday\'s pickup', function (): void {
    shipDateHolidaysAt('2027-01-19 10:00');
    $service = app(ShipDateService::class);
    $usps = Carrier::factory()->usps()->create();
    $ups = Carrier::factory()->ups()->create();

    // USPS has a 20:00 cutoff; UPS has none, so its batch opened at midnight.
    expect($service->currentBatchStartedAt($usps)->toDateTimeString())->toBe('2027-01-15 20:00:00')
        ->and($service->currentBatchStartedAt($ups)->toDateTimeString())->toBe('2027-01-16 00:00:00');
});

it('starts the batch from the pickup before a closure', function (): void {
    // Thursday, with Wednesday closed to every carrier: the batch waiting for
    // Thursday's pickup began at Tuesday's cutoff.
    shipDateHolidaysAt('2027-03-11 10:00');
    $usps = Carrier::factory()->usps()->create();
    LocationClosure::factory()->for(Location::getDefault())->create(['date' => '2027-03-10', 'name' => 'Inventory count']);

    expect(app(ShipDateService::class)->currentBatchStartedAt($usps)->toDateTimeString())->toBe('2027-03-09 20:00:00');
});

it('skips a closure for every carrier, and a carrier\'s closure only for that carrier', function (): void {
    shipDateHolidaysAt('2027-03-10 10:00');
    $service = app(ShipDateService::class);
    $usps = Carrier::factory()->usps()->create();
    $ups = Carrier::factory()->ups()->create();
    $location = Location::getDefault();

    LocationClosure::factory()->for($location)->forCarrier($ups)->create(['date' => '2027-03-10', 'name' => 'UPS reduced service']);

    expect($service->getShipDate($ups)->toDateString())->toBe('2027-03-11')
        ->and($service->getShipDate($usps)->toDateString())->toBe('2027-03-10');

    LocationClosure::factory()->for($location)->create(['date' => '2027-03-10', 'name' => 'Inventory count']);

    expect($service->getShipDate($usps)->toDateString())->toBe('2027-03-11')
        ->and($service->getShipDate(null)->toDateString())->toBe('2027-03-11')
        ->and($service->getNextPickupDay($ups, $location->id, CarbonImmutable::parse('2027-03-09'))->toDateString())->toBe('2027-03-11');
});

it('skips no built-in holiday outside the US, but does skip the location\'s closures', function (): void {
    shipDateHolidaysAt('2027-11-25 10:00');
    $service = app(ShipDateService::class);
    $usps = Carrier::factory()->usps()->create();
    $toronto = Location::factory()->create(['country' => 'CA', 'state_or_province' => 'ON', 'timezone' => 'America/New_York']);

    expect($service->getShipDate($usps, $toronto->id)->toDateString())->toBe('2027-11-25');

    LocationClosure::factory()->for($toronto)->create(['date' => '2027-11-25', 'name' => 'Stocktake']);

    expect($service->getShipDate($usps, $toronto->id)->toDateString())->toBe('2027-11-26')
        ->and($service->commitmentDeadline(CarbonImmutable::parse('2027-11-24'), 5, $toronto->id)->toDateString())->toBe('2027-12-01');
});

it('counts a commitment by the holidays of the Package\'s own location', function (): void {
    shipDateHolidaysAt('2027-11-24 10:00');
    $toronto = Location::factory()->create(['country' => 'CA', 'state_or_province' => 'ON', 'timezone' => 'America/New_York']);
    $method = ShippingMethod::factory()->create(['commitment_days' => 5]);
    $package = fn (Location $location): Package => Package::factory()
        ->for(Shipment::factory()->for($method)->create(['location_id' => $location->id]))
        ->create(['location_id' => $location->id]);

    // Nothing rated: the count starts from the location's own next ship date.
    expect(app(ShippingRateService::class)->deadlineFor($package($toronto))?->toDateString())->toBe('2027-12-01')
        ->and(app(ShippingRateService::class)->deadlineFor($package(Location::getDefault()))?->toDateString())->toBe('2027-12-02');
});

it('lists a holiday on the day itself, at a location behind UTC', function (): void {
    shipDateHolidaysAt('2027-11-25 06:00');
    $losAngeles = Location::factory()->create(['timezone' => 'America/Los_Angeles']);
    $today = CarbonImmutable::today('America/Los_Angeles');

    $days = app(PickupCalendar::class)->daysWithoutPickup($losAngeles, collect(), $today, $today->addYear()->subDay());

    expect($days[0]['date']->toDateString())->toBe('2027-11-25')
        ->and($days[0]['name'])->toBe('Thanksgiving Day');
});

it('counts a commitment past every federal holiday', function (string $shipDate, string $due): void {
    expect(app(ShipDateService::class)->commitmentDeadline(CarbonImmutable::parse($shipDate), 5)->toDateString())->toBe($due);
})->with([
    'Thanksgiving is skipped' => ['2027-11-24', '2027-12-02'],
    'Christmas on a Saturday changes nothing' => ['2027-12-20', '2027-12-27'],
    'Presidents Day is skipped, although UPS and FedEx work it' => ['2027-02-12', '2027-02-22'],
    'A holiday ship date rolls forward to Tuesday as day 0' => ['2027-02-15', '2027-02-23'],
]);

it('does not skip a closure when counting a commitment', function (): void {
    LocationClosure::factory()->for(Location::getDefault())->create(['date' => '2027-03-11', 'name' => 'Inventory count']);

    expect(app(ShipDateService::class)->commitmentDeadline(CarbonImmutable::parse('2027-03-10'), 1)->toDateString())->toBe('2027-03-11');
});

it('leaves an explicit deliver_by on a holiday where it is', function (): void {
    $shipment = Shipment::factory()
        ->for(ShippingMethod::factory()->create(['commitment_days' => 5]))
        ->create(['deliver_by' => '2027-11-25']);

    expect($shipment->getDeliverByDate(null, CarbonImmutable::parse('2027-11-22'))?->toDateString())->toBe('2027-11-25');
});
