<?php

use App\Filament\Pages\Settings;
use App\Filament\Resources\LocationResource\Pages\EditLocation;
use App\Models\Carrier;
use App\Models\Location;
use App\Models\LocationClosure;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/**
 * `carrier-aware-deadlines/02`: closures are edited with the Location, and
 * the page shows the coming year of days without pickup.
 */
beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
    Carbon::setTestNow(Carbon::parse('2027-01-04 10:00', 'America/New_York'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-04 10:00', 'America/New_York'));
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('saves closures on the Location page', function (): void {
    $location = Location::factory()->create();
    $ups = Carrier::factory()->ups()->create();

    Livewire::test(EditLocation::class, ['record' => $location->id])
        ->set('data.closures', [
            ['date' => '2027-12-24', 'name' => 'No UPS Ground', 'carrier_id' => $ups->id],
            ['date' => '2027-03-10', 'name' => 'Inventory count', 'carrier_id' => null],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($location->closures()->orderBy('date')->get()->map(fn (LocationClosure $closure): array => [
        $closure->date->toDateString(), $closure->name, $closure->carrier_id,
    ])->all())->toBe([
        ['2027-03-10', 'Inventory count', null],
        ['2027-12-24', 'No UPS Ground', $ups->id],
    ]);
});

it('removes a closure taken off the Location page', function (): void {
    $location = Location::factory()->create();
    LocationClosure::factory()->for($location)->create(['date' => '2027-03-10', 'name' => 'Inventory count']);
    LocationClosure::factory()->for($location)->create(['date' => '2027-04-14', 'name' => 'Kept']);

    $component = Livewire::test(EditLocation::class, ['record' => $location->id]);
    $component->set('data.closures', collect($component->get('data.closures'))
        ->reject(fn (array $closure): bool => $closure['name'] === 'Inventory count')
        ->all())
        ->call('save')
        ->assertHasNoFormErrors();

    expect($location->closures()->pluck('name')->all())->toBe(['Kept']);
});

it('names carriers by their label in the closure picker, and keeps a deactivated one a closure names', function (): void {
    $location = Location::factory()->create();
    $ups = Carrier::factory()->ups()->create(['display_name' => 'United Parcel Service']);
    $retired = Carrier::factory()->inactive()->create(['name' => 'Retired Freight']);
    Carrier::factory()->inactive()->create(['name' => 'Never Named']);
    // Past, so the calendar below the form does not name the carrier too.
    LocationClosure::factory()->for($location)->forCarrier($retired)->create(['date' => '2026-06-01', 'name' => 'Retired day']);

    $html = Livewire::test(EditLocation::class, ['record' => $location->id])
        ->assertDontSeeText('Never Named')
        ->html();

    expect($html)->toMatch('/<option\s+value="'.$ups->id.'"\s*>\s*United Parcel Service\s*<\/option>/')
        ->and($html)->toMatch('/<option\s+value="'.$retired->id.'"\s*>\s*Retired Freight\s*<\/option>/');
});

it('lists the coming year of holidays and closures, and which carriers have no pickup', function (): void {
    $location = Location::factory()->create();
    Carrier::factory()->usps()->create();
    Carrier::factory()->ups()->create();
    Carrier::factory()->fedex()->create();
    LocationClosure::factory()->for($location)->create(['date' => '2027-03-10', 'name' => 'Inventory count']);
    LocationClosure::factory()->for($location)->create(['date' => '2028-02-01', 'name' => 'Beyond the year']);

    Livewire::test(EditLocation::class, ['record' => $location->id])
        ->assertSeeText('Days Without Pickup')
        ->assertSeeText('Mon, Jan 18, 2027')
        ->assertSeeText('Martin Luther King Day')
        ->assertSeeText('UPS, USPS')
        ->assertSeeText('Inventory count')
        ->assertSeeText('Every carrier')
        // New Year's Day 2027 has passed; 2028's is within the year.
        ->assertDontSeeText('Fri, Jan 1, 2027')
        ->assertSeeText('Sat, Jan 1, 2028')
        ->assertDontSeeText('Beyond the year');
});

it('lists only closures at a location outside the US', function (): void {
    $location = Location::factory()->create(['country' => 'CA', 'state_or_province' => 'ON']);

    Livewire::test(EditLocation::class, ['record' => $location->id])
        ->assertDontSeeText('Thanksgiving Day')
        ->assertSeeText('No days without pickup in the next twelve months.');
});

it('saves closures on Settings in single-location mode', function (): void {
    $location = Location::getDefault();
    $location->update(['phone' => null]);
    $fedex = Carrier::factory()->fedex()->create();
    LocationClosure::factory()->for($location)->create(['date' => '2027-02-01', 'name' => 'Removed']);

    Livewire::test(Settings::class)
        ->assertSet('data.location.closures', fn (array $closures): bool => array_values($closures) === [
            ['date' => '2027-02-01', 'name' => 'Removed', 'carrier_id' => null],
        ])
        ->set('data.location.closures', [
            ['date' => '2027-12-31', 'name' => 'FedEx modified pickup', 'carrier_id' => $fedex->id],
        ])
        ->call('save')
        ->assertNotified();

    expect($location->closures()->get()->map(fn (LocationClosure $closure): array => [
        $closure->date->toDateString(), $closure->name, $closure->carrier_id,
    ])->all())->toBe([
        ['2027-12-31', 'FedEx modified pickup', $fedex->id],
    ]);
});
