<?php

use App\Enums\DestinationZone;
use App\Models\Shipment;

it('has four cases', function (): void {
    expect(DestinationZone::cases())->toHaveCount(4);
});

it('continental US includes 48 states plus DC', function (): void {
    $states = DestinationZone::ContinentalUs->states();

    expect($states)->toHaveCount(49)
        ->and($states)->toContain('NY', 'CA', 'TX', 'FL', 'DC')
        ->and($states)->not->toContain('AK', 'HI');
});

it('non-continental US is exactly AK and HI', function (): void {
    $states = DestinationZone::NonContinentalUs->states();

    expect($states)->toEqualCanonicalizing(['AK', 'HI']);
});

it('US territories includes PR, GU, VI, AS, MP', function (): void {
    $states = DestinationZone::UsTerritories->states();

    expect($states)->toEqualCanonicalizing(['PR', 'GU', 'VI', 'AS', 'MP']);
});

it('international zone has no state codes', function (): void {
    expect(DestinationZone::International->states())->toBe([]);
});

it('returns correct labels', function (DestinationZone $zone, string $label): void {
    expect($zone->getLabel())->toBe($label);
})->with([
    [DestinationZone::ContinentalUs, 'Continental US'],
    [DestinationZone::NonContinentalUs, 'Non-Continental US'],
    [DestinationZone::UsTerritories, 'US Territories'],
    [DestinationZone::International, 'International'],
]);

it('places a territory in the US Territories zone under either encoding', function (array $address): void {
    $shipment = new Shipment($address);

    expect(DestinationZone::matchesShipment(DestinationZone::UsTerritories, $shipment))->toBeTrue()
        ->and(DestinationZone::matchesShipment(DestinationZone::International, $shipment))->toBeFalse();
})->with([
    'filed under US' => [['country' => 'US', 'state_or_province' => 'VI']],
    // Shopify files the territories as countries of their own.
    'filed as its own country' => [['country' => 'VI', 'state_or_province' => null]],
    'own country, validated' => [['country' => 'US', 'state_or_province' => 'PR', 'validated_country' => 'PR', 'validated_state_or_province' => null]],
]);

it('still treats a foreign country as international', function (): void {
    $shipment = new Shipment(['country' => 'CA', 'state_or_province' => 'ON']);

    expect(DestinationZone::matchesShipment(DestinationZone::International, $shipment))->toBeTrue()
        ->and(DestinationZone::matchesShipment(DestinationZone::UsTerritories, $shipment))->toBeFalse();
});

it('does not place a US shipment with no state in a US zone', function (): void {
    $shipment = new Shipment(['country' => 'US', 'state_or_province' => null]);

    expect(DestinationZone::matchesShipment(DestinationZone::ContinentalUs, $shipment))->toBeFalse()
        ->and(DestinationZone::matchesShipment(DestinationZone::International, $shipment))->toBeFalse();
});
