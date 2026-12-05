<?php

use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\ShippingRule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('prefixes the carrier label to a service name that lacks it', function (): void {
    $service = CarrierService::factory()->for(Carrier::factory()->usps())->create(['name' => 'Priority Mail']);

    expect($service->displayName())->toBe('USPS Priority Mail');
});

it('does not repeat a carrier label the service name already starts with', function (): void {
    $service = CarrierService::factory()->for(Carrier::factory()->ups())->create(['name' => 'UPS Ground']);

    expect($service->displayName())->toBe('UPS Ground');
});

it('prefixes a relabeled carrier when the service name starts with its key instead', function (): void {
    $carrier = Carrier::factory()->ups()->create(['display_name' => 'Brown']);
    $service = CarrierService::factory()->for($carrier)->create(['name' => 'UPS Ground']);

    expect($service->displayName())->toBe('Brown UPS Ground');
});

it('needs a whole word match, not a prefix of the first word', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'Fed']);
    $service = CarrierService::factory()->for($carrier)->create(['name' => 'FedEx Ground']);

    expect($service->displayName())->toBe('Fed FedEx Ground');
});

it('names rule targets without repeating the carrier', function (): void {
    $ups = Carrier::factory()->ups()->create();
    $usps = Carrier::factory()->usps()->create();

    $rule = ShippingRule::factory()
        ->alsoRateShop([
            CarrierService::factory()->for($ups)->create(['name' => 'UPS Ground']),
            CarrierService::factory()->for($usps)->create(['name' => 'Priority Mail']),
        ])
        ->create();

    $description = $rule->actions()->firstOrFail()->describeTargets();

    expect($description)->toContain('UPS Ground')
        ->and($description)->toContain('USPS Priority Mail')
        ->and(str_contains($description, 'UPS UPS Ground'))->toBeFalse();
});
