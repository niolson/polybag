<?php

use App\Enums\TrackingStatus;
use App\Models\Carrier;
use App\Models\Package;
use App\Services\Carriers\FakeCarrierAdapter;
use Carbon\CarbonImmutable;

/**
 * A fake carrier tracks by the clock: label created, picked up four hours
 * after shipping, and delivered once the service's quoted transit days pass.
 */
beforeEach(function (): void {
    // A Wednesday.
    $this->travelTo(CarbonImmutable::parse('2026-12-09 20:00:00', 'UTC'));
});

function fakeTrackedPackage(string $shippedAt, string $service = 'Ground Advantage'): Package
{
    return new Package(['shipped_at' => CarbonImmutable::parse($shippedAt, 'UTC'), 'service' => $service]);
}

it('says a label shipped within four hours has not been picked up', function (): void {
    $response = (new FakeCarrierAdapter(Carrier::USPS))->trackShipment(fakeTrackedPackage('2026-12-09 18:00:00'));

    expect($response->success)->toBeTrue()
        ->and($response->status)->toBe(TrackingStatus::PreTransit)
        ->and($response->estimatedDeliveryAt?->toDateString())->toBe('2026-12-16');
});

it('keeps a parcel in transit until its service\'s transit days have passed', function (): void {
    $response = (new FakeCarrierAdapter(Carrier::USPS))->trackShipment(fakeTrackedPackage('2026-12-07 22:30:00'));

    expect($response->status)->toBe(TrackingStatus::InTransit)
        ->and($response->deliveredAt)->toBeNull()
        ->and($response->events)->toHaveCount(1);
});

it('delivers a parcel after its service\'s transit days', function (): void {
    // FedEx 2Day, shipped on the Friday: two weekdays on is the Tuesday.
    $response = (new FakeCarrierAdapter(Carrier::FEDEX))->trackShipment(fakeTrackedPackage('2026-12-04 22:30:00', 'FedEx 2Day'));

    expect($response->status)->toBe(TrackingStatus::Delivered)
        ->and($response->deliveredAt?->toDateTimeString())->toBe('2026-12-08 22:30:00')
        ->and($response->events[0]->description)->toBe('Delivered');
});
