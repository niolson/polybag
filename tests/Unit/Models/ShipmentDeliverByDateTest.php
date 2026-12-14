<?php

use App\Models\Location;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

it('returns explicit deliver_by when set', function (): void {
    $deliverBy = Carbon::parse('2026-03-15');
    $shipment = Shipment::factory()->create(['deliver_by' => $deliverBy]);

    expect($shipment->getDeliverByDate()->toDateString())->toBe('2026-03-15');
});

it('calculates from commitment_days skipping weekends', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-02-23 12:00', 'America/New_York')); // Monday

    $method = ShippingMethod::factory()->create(['commitment_days' => 3]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    $deadline = $shipment->getDeliverByDate();

    // Monday + 3 business days = Thursday
    expect($deadline->toDateString())->toBe('2026-02-26');
});

it('skips weekends when calculating commitment days', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-02-26 12:00', 'America/New_York')); // Thursday

    $method = ShippingMethod::factory()->create(['commitment_days' => 3]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    $deadline = $shipment->getDeliverByDate();

    // Thursday + 3 business days = skips Sat/Sun = Tuesday March 3
    expect($deadline->toDateString())->toBe('2026-03-03');
});

it('counts commitment days from the next ship date when packed on a weekend', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-12 15:00', 'America/Los_Angeles')); // Saturday
    $location = Location::factory()->create(['timezone' => 'America/Los_Angeles']);

    $method = ShippingMethod::factory()->create(['commitment_days' => 5]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    // Ships Monday Dec 14; five business days later is Monday Dec 21, so a
    // Saturday Dec 19 delivery is on time.
    expect($shipment->getDeliverByDate($location->id)->toDateString())->toBe('2026-12-21');
});

it('starts the count from the location date, not the UTC date', function (): void {
    // Thursday evening in Los Angeles is already Friday in UTC.
    Carbon::setTestNow(Carbon::parse('2026-12-10 20:00', 'America/Los_Angeles'));
    $location = Location::factory()->create(['timezone' => 'America/Los_Angeles']);

    $method = ShippingMethod::factory()->create(['commitment_days' => 1]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    expect($shipment->getDeliverByDate($location->id)->toDateString())->toBe('2026-12-11');
});

it('counts commitment days from the soonest ship date it is given', function (): void {
    // Friday, after every carrier's End of Day: nothing leaves before Monday.
    Carbon::setTestNow(Carbon::parse('2026-12-11 18:00', 'America/New_York'));
    $location = Location::factory()->create(['timezone' => 'America/New_York']);

    $method = ShippingMethod::factory()->create(['commitment_days' => 2]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    expect($shipment->getDeliverByDate($location->id, CarbonImmutable::parse('2026-12-14'))->toDateString())->toBe('2026-12-16')
        ->and($shipment->getDeliverByDate($location->id)->toDateString())->toBe('2026-12-15');
});

it('keeps explicit deliver_by whatever ship date it is given', function (): void {
    $method = ShippingMethod::factory()->create(['commitment_days' => 2]);
    $shipment = Shipment::factory()->create([
        'deliver_by' => Carbon::parse('2026-12-15'),
        'shipping_method_id' => $method->id,
    ]);

    expect($shipment->getDeliverByDate(null, CarbonImmutable::parse('2026-12-21'))->toDateString())->toBe('2026-12-15');
});

it('returns null when no deadline is available', function (): void {
    $method = ShippingMethod::factory()->create(['commitment_days' => null]);
    $shipment = Shipment::factory()->create([
        'deliver_by' => null,
        'shipping_method_id' => $method->id,
    ]);

    expect($shipment->getDeliverByDate())->toBeNull();
});

it('returns null when no shipping method exists', function (): void {
    $shipment = Shipment::factory()->withoutShippingMethod()->create([
        'deliver_by' => null,
    ]);

    expect($shipment->getDeliverByDate())->toBeNull();
});

it('prefers explicit deliver_by over commitment_days', function (): void {
    $deliverBy = Carbon::parse('2026-03-01');
    $method = ShippingMethod::factory()->create(['commitment_days' => 5]);
    $shipment = Shipment::factory()->create([
        'deliver_by' => $deliverBy,
        'shipping_method_id' => $method->id,
    ]);

    expect($shipment->getDeliverByDate()->toDateString())->toBe('2026-03-01');
});
