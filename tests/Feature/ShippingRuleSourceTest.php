<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\PostageSources\ObservedServiceIdentity;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\OtdrProtectedOrders;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\UnlistedServices;
use App\Http\Integrations\Ups\Requests\CreateShipment as UpsCreateShipment;
use App\Http\Integrations\Ups\Requests\Rate as UpsRate;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingOffer;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\PackageShipping\UnattendedRateSelector;
use App\Services\RuleEvaluator;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

/*
|--------------------------------------------------------------------------
| Rules at purchase — `carrier-catalog-reset/07`, `shipping-rules/03`
|--------------------------------------------------------------------------
|
| One service can be bought on a carrier account and resold through Amazon,
| at different prices. These tests quote both from one mock adapter, so the
| only thing telling them apart is the source each rate names.
|
*/

beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
    $this->actingAs(User::factory()->create());

    $carrier = Carrier::factory()->create(['name' => 'MockCarrier', 'active' => true]);
    $this->ground = CarrierService::factory()->create([
        'carrier_id' => $carrier->id,
        'name' => 'Ground',
        'service_code' => 'GROUND',
        'active' => true,
    ]);
    $this->express = CarrierService::factory()->create([
        'carrier_id' => $carrier->id,
        'name' => 'Express',
        'service_code' => 'EXPRESS',
        'active' => true,
    ]);

    $this->method = ShippingMethod::factory()->create();
    $this->method->carrierServices()->attach([$this->ground->id, $this->express->id]);
    ShippingMethodPostageSource::factory()->amazon()->for($this->method)->create();
    $this->package = sourceRulePackage($this->method);
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

function sourceRulePackage(ShippingMethod $method): Package
{
    $product = Product::factory()->create(['weight' => 1.5]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);
    $shipmentItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $package = Package::factory()->for($shipment)->create([
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => 2.0,
        'height' => 10,
        'width' => 8,
        'length' => 6,
        'status' => PackageStatus::Unshipped,
    ]);

    $package->packageItems()->create([
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    return $package;
}

function sourceRuleDirectRate(CarrierService $service, float $price): RateResponse
{
    return new RateResponse(
        carrier: 'MockCarrier',
        serviceCode: $service->service_code,
        serviceName: $service->name,
        price: $price,
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    );
}

/**
 * Amazon's offer of a mapped service: it carries the mapped carrier and code,
 * exactly as the direct rate for the same service does.
 */
function sourceRuleAmazonRate(CarrierService $service, float $price): RateResponse
{
    return new RateResponse(
        carrier: 'MockCarrier',
        serviceCode: $service->service_code,
        serviceName: $service->name,
        price: $price,
        observedService: new ObservedServiceIdentity(
            source: 'amazon',
            externalCarrierId: 'MOCK',
            externalServiceId: $service->service_code,
        ),
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    );
}

/**
 * Quotes the given rates, and buys whichever the workflow hands it at its own
 * price, so the cost recorded says which rate was bought.
 *
 * @param  array<int, RateResponse>  $rates
 */
function sourceRuleAdapter(array $rates): void
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect($rates));
    $adapter->shouldReceive('createShipment')->andReturnUsing(fn (ShipRequest $request): ShipResponse => ShipResponse::success(
        trackingNumber: 'RULE123',
        cost: $request->selectedRate->price,
        carrier: 'MockCarrier',
        service: $request->selectedRate->serviceName,
        labelData: base64_encode('label'),
    ));

    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);
}

function autoShipUnderRule(Package $package): Package
{
    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(userId: auth()->id(), cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue("{$result->title}: {$result->message}");

    return $package->fresh();
}

it('highlights and buys the direct rate for a Prefer rule sold through Direct, though Amazon\'s is cheaper', function (): void {
    sourceRuleAdapter([sourceRuleAmazonRate($this->ground, 4.00), sourceRuleDirectRate($this->ground, 9.00)]);

    ShippingRule::factory()->prefer($this->ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $selected = $options->rateOptions[$options->selectedRateIndex];

    expect($selected['price'])->toBe(9.00)
        ->and($selected['observedService'])->toBeNull()
        ->and(autoShipUnderRule($this->package)->cost)->toEqual(9.00);
});

it('buys the cheaper of direct and Amazon for a Prefer rule sold through Any', function (): void {
    sourceRuleAdapter([
        sourceRuleDirectRate($this->ground, 9.00),
        sourceRuleAmazonRate($this->ground, 4.00),
        sourceRuleDirectRate($this->express, 1.00),
    ]);

    ShippingRule::factory()->prefer($this->ground)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions[$options->selectedRateIndex]['price'])->toBe(4.00)
        ->and(autoShipUnderRule($this->package)->cost)->toEqual(4.00);
});

it('falls through to rate shopping when no source quotes a Prefer target', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->express, 7.00)]);

    ShippingRule::factory()->prefer($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(7.00);
});

it('rate shops when a Prefer rule names a service the method does not list', function (): void {
    $unlisted = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'OVERNIGHT']);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 6.00), sourceRuleDirectRate($unlisted, 2.00)]);

    ShippingRule::factory()->prefer($unlisted)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(6.00);
});

it('removes a service from every source for Don\'t offer sold through Any', function (): void {
    sourceRuleAdapter([
        sourceRuleDirectRate($this->ground, 9.00),
        sourceRuleAmazonRate($this->ground, 4.00),
        sourceRuleDirectRate($this->express, 12.00),
    ]);

    ShippingRule::factory()->dontOffer()->forMethods($this->method)->targetingServices($this->ground)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect(collect($options->rateOptions)->pluck('serviceCode')->all())->toBe(['EXPRESS'])
        ->and(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('removes every Amazon offer a carrier carries, mapped or not, even under any service', function (): void {
    // *Any service* would otherwise let automation buy the unmapped one.
    $this->method->postageSourceFor(PostageSourceKind::Amazon)->update(['unlisted_services' => UnlistedServices::Any]);
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $onTracGround = CarrierService::factory()->create(['carrier_id' => $onTrac->id, 'service_code' => 'ONTRAC_GROUND']);
    $unmapped = new RateResponse(
        carrier: 'OnTrac',
        serviceCode: 'ONTRAC_NEXT_DAY',
        serviceName: 'OnTrac Next Day',
        price: 3.00,
        observedService: new ObservedServiceIdentity(
            source: 'amazon',
            externalCarrierId: 'ONTRAC',
            externalServiceId: 'ONTRAC_NEXT_DAY',
        ),
        carrierId: $onTrac->id,
    );

    sourceRuleAdapter([$unmapped, sourceRuleAmazonRate($onTracGround, 3.50), sourceRuleDirectRate($this->ground, 9.00)]);

    ShippingRule::factory()->dontOffer()->targetingCarriers($onTrac)->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect(collect($options->rateOptions)->pluck('serviceCode')->all())->toBe(['GROUND'])
        ->and(autoShipUnderRule($this->package)->cost)->toEqual(9.00);
});

// --- project-review/17 and 18 ------------------------------------------------

it('lets an exclusion beat a Prefer rule: Don\'t offer', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00), sourceRuleDirectRate($this->express, 12.00)]);

    // Ranked below the Prefer rule, and still applied.
    ShippingRule::factory()->dontOffer()->forMethods($this->method)->targetingServices($this->ground)->create([
        'priority' => 20,
    ]);
    ShippingRule::factory()->prefer($this->ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($this->method)->create([
        'priority' => 10,
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    expect(collect($options->rateOptions)->pluck('serviceCode')->all())->not->toContain('GROUND');

    $shipped = autoShipUnderRule($this->package);

    expect($shipped->service)->not->toBe('Ground')
        ->and($shipped->cost)->toEqual(12.00);
});

it('buys a UPS/FedEx-style preferred direct rate for a shipment with a due-by date', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(5)]);
    $quoted = new RateResponse(
        carrier: 'MockCarrier', serviceCode: 'GROUND', serviceName: 'Ground', price: 9.00,
        deliveryDate: now()->addDays(2)->toDateString(),
        carrierServiceId: $this->ground->id, carrierId: $this->ground->carrier_id,
    );
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect([$quoted]));
    $adapter->shouldReceive('createShipment')->andReturn(ShipResponse::success(
        trackingNumber: 'RULE123', cost: 9.00, carrier: 'MockCarrier', service: 'Ground', labelData: base64_encode('label'),
    ));
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);

    ShippingRule::factory()->prefer($this->ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($this->method)->create();

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(userId: auth()->id(), cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue("{$result->title}: {$result->message}");
});

it('buys a Prefer rule\'s direct UPS service through the real UpsAdapter when the shipment has a due-by date', function (): void {
    $ups = Carrier::factory()->ups()->create(['active' => true]);
    $upsGround = CarrierService::factory()->upsGround()->for($ups)->create(['active' => true]);
    createUpsAccount();

    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($upsGround->id);
    $package = sourceRulePackage($method);
    $package->shipment->update(['deliver_by' => now()->addDays(5)]);

    ShippingRule::factory()->prefer($upsGround)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($method)->create();

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        UpsRate::class => MockResponse::make(['RateResponse' => ['RatedShipment' => [[
            'Service' => ['Code' => '03'],
            'TotalCharges' => ['MonetaryValue' => '11.00'],
            'TimeInTransit' => ['ServiceSummary' => ['EstimatedArrival' => [
                'BusinessDaysInTransit' => '2',
                'Arrival' => ['Date' => now()->addDays(2)->format('Ymd')],
            ]]],
        ]]]]),
        UpsCreateShipment::class => MockResponse::make(['ShipmentResponse' => ['ShipmentResults' => [
            'ShipmentIdentificationNumber' => '1Z9999999999999999',
            'ShipmentCharges' => ['TotalCharges' => ['MonetaryValue' => '11.00']],
            'PackageResults' => [
                'TrackingNumber' => '1Z9999999999999999',
                'ShippingLabel' => ['GraphicImage' => 'R0lGODlhAQABAAAAACw='],
            ],
        ]]]),
    ]);

    $shipped = autoShipUnderRule($package);

    expect($shipped->tracking_number)->toBe('1Z9999999999999999')
        ->and($shipped->cost)->toEqual(11.00);
});

// --- shipping-rules/03: Prefer on time, Don't auto-buy ----------------------

/**
 * A rate for this service that arrives in `$days` days.
 */
function sourceRuleDatedRate(CarrierService $service, float $price, int $days, bool $soldByAmazon = false, bool $otdrProtected = false): RateResponse
{
    return new RateResponse(
        carrier: 'MockCarrier',
        serviceCode: $service->service_code,
        serviceName: $service->name,
        price: $price,
        deliveryDate: now()->addDays($days)->toDateString(),
        metadata: $otdrProtected ? ['benefits' => ['includedBenefits' => ['OTDR_PROTECTED'], 'excludedBenefits' => []]] : [],
        observedService: $soldByAmazon ? new ObservedServiceIdentity(source: 'amazon', externalCarrierId: 'MOCK', externalServiceId: $service->service_code) : null,
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    );
}

function autoShipResultUnderRule(Package $package): PackageShippingResult
{
    return app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(userId: auth()->id(), cleanupOnFailure: false),
    );
}

it('skips a late Prefer target for rate shopping, which buys the on-time rate', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(3)]);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 12.00, days: 2)]);

    ShippingRule::factory()->prefer($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('buys the on-time Prefer target over a cheaper on-time rate', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(3)]);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 9.00, days: 2), sourceRuleDatedRate($this->express, 4.00, days: 1)]);

    ShippingRule::factory()->prefer($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(9.00);
});

it('leaves the late-rate fallback to the method when no Prefer target is on time', function (bool $excludesLateRates): void {
    $this->method->update(['excludes_late_rates' => $excludesLateRates]);
    $this->package->shipment->update(['deliver_by' => now()->addDays(1)]);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 6.00, days: 5), sourceRuleDatedRate($this->express, 4.00, days: 4)]);

    ShippingRule::factory()->prefer($this->ground)->forMethods($this->method)->create();

    $result = autoShipResultUnderRule($this->package);

    // Never the late target over a cheaper late alternative: rate shopping
    // decides, under the method's own policy.
    $excludesLateRates
        ? expect($result->success)->toBeFalse()->and($result->title)->toBe('No On-Time Rates')
        : expect($result->success)->toBeTrue()->and($this->package->fresh()->cost)->toEqual(4.00);
})->with([
    'leave it for a person' => [true],
    'buy the cheapest late rate' => [false],
]);

it('holds a Prefer target to Amazon\'s on-time protection, falling back to a protected offer', function (): void {
    $this->method->postageSourceFor(PostageSourceKind::Amazon)->update(['otdr_protection_orders' => [OtdrProtectedOrders::Other]]);
    $this->package->shipment->update([
        'data_source_id' => DataSource::factory()->amazon()->create()->id,
        'deliver_by' => now()->addDays(3),
    ]);
    sourceRuleAdapter([
        sourceRuleDatedRate($this->ground, 3.00, days: 2),
        sourceRuleDatedRate($this->express, 8.00, days: 2, soldByAmazon: true, otdrProtected: true),
    ]);

    ShippingRule::factory()->prefer($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(8.00);
});

it('skips a deactivated Prefer target for the rule\'s next target, not for rate shopping', function (): void {
    $economy = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'ECONOMY', 'name' => 'Economy', 'active' => true]);
    $this->method->carrierServices()->attach($economy->id);
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([
        sourceRuleDirectRate($this->ground, 3.00),
        sourceRuleDirectRate($this->express, 12.00),
        sourceRuleDirectRate($economy, 5.00),
    ]);

    ShippingRule::factory()->prefer($this->ground, $this->express)->forMethods($this->method)->create();

    // Rate shopping alone would buy Economy at 5.00.
    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('rate shops when the highest Prefer rule is not allowed here, rather than take the next Prefer rule', function (): void {
    $unlisted = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'OVERNIGHT', 'name' => 'Overnight', 'active' => true]);
    sourceRuleAdapter([
        sourceRuleDirectRate($unlisted, 2.00),
        sourceRuleDirectRate($this->ground, 9.00),
        sourceRuleDirectRate($this->express, 4.00),
    ]);

    ShippingRule::factory()->prefer($unlisted)->create(['priority' => 0]);
    ShippingRule::factory()->prefer($this->ground)->create(['priority' => 10]);

    // Prefer rules never merge: Ground (9.00) is not a fallback.
    expect(autoShipUnderRule($this->package)->cost)->toEqual(4.00);
});

it('does not name a Don\'t auto-buy rule that withheld only a deactivated service', function (): void {
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 3.00)]);
    ShippingRule::factory()->dontAutoBuy()->targetingServices($this->ground)->create(['name' => 'No Ground']);

    $result = autoShipResultUnderRule($this->package);

    // The Ship page grays the rate out, so no packer can buy it either.
    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Inactive Services Only')
        ->and($result->message)->not->toContain('No Ground');
});

it('lets an exclusion beat a Prefer rule: Don\'t auto-buy', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 3.00), sourceRuleDirectRate($this->express, 12.00)]);

    ShippingRule::factory()->prefer($this->ground)->create(['priority' => 0]);
    ShippingRule::factory()->dontAutoBuy()->targetingServices($this->ground)->create(['priority' => 10]);

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('declines Don\'t auto-buy everything with the rule as the reason, and a packer can still buy', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00)]);
    ShippingRule::factory()->dontAutoBuyEverything()->create(['name' => 'International review']);

    $selection = app(UnattendedRateSelector::class)->select($this->package);
    $result = autoShipResultUnderRule($this->package);

    expect($selection->rate)->toBeNull()
        ->and($selection->attendedAlternativeAvailable)->toBeTrue()
        ->and($selection->withholdingRuleNames)->toBe(['International review'])
        ->and($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Not Bought Automatically')
        ->and($result->message)->toStartWith('Not bought automatically: rule “International review”.')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);

    // Don't auto-buy binds automation only: the Ship page lists the rate,
    // and a packer's purchase of it goes through.
    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $bought = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: quotedDirectly($this->package, sourceRuleDirectRate($this->ground, 9.00)), userId: auth()->id()),
    );

    expect($options->rateOptions)->toHaveCount(1)
        ->and($bought->success)->toBeTrue("{$bought->title}: {$bought->message}")
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('names the Don\'t auto-buy rule beside another reason nothing was bought', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(1)]);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 1), sourceRuleDatedRate($this->express, 12.00, days: 5)]);
    ShippingRule::factory()->dontAutoBuy()->targetingServices($this->ground)->create(['name' => 'No Ground']);

    $result = autoShipResultUnderRule($this->package);

    expect($result->title)->toBe('No On-Time Rates')
        ->and($result->message)->toStartWith('Not bought automatically: rule “No Ground”.')
        ->and($result->message)->toContain('arrives by the due-by date');
});

it('still refuses a Don\'t offer rule\'s service at purchase', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00)]);
    $rate = quotedDirectly($this->package, sourceRuleDirectRate($this->ground, 9.00));
    ShippingOffer::sole()->update(['carrier_service_id' => $this->ground->id, 'carrier_id' => $this->ground->carrier_id]);
    ShippingRule::factory()->dontOffer()->targetingServices($this->ground)->create(['name' => 'No Ground']);

    $result = app(PackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(selectedRate: $rate, userId: auth()->id()));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Excluded by Shipping Rule')
        ->and($result->message)->toContain('“No Ground”');
});

/*
|--------------------------------------------------------------------------
| Exclude from rate shopping — `shipping-rules/04`
|--------------------------------------------------------------------------
|
| A service the method lists can be reserved for rules: rate shopping skips
| it whichever source sells it, a Prefer rule buys it, and a packer can
| still choose it (PRD decision 1).
|
*/

function excludeFromRateShopping(ShippingMethod $method, CarrierService $service): void
{
    $method->carrierServices()->updateExistingPivot($service->id, ['excluded_from_rate_shopping' => true]);
}

it('never rate shops a service the method excludes from rate shopping, direct or mapped Amazon', function (bool $soldByAmazon): void {
    excludeFromRateShopping($this->method, $this->ground);
    sourceRuleAdapter([
        $soldByAmazon ? sourceRuleAmazonRate($this->ground, 3.00) : sourceRuleDirectRate($this->ground, 3.00),
        sourceRuleDirectRate($this->express, 12.00),
    ]);

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
})->with(['direct' => false, 'mapped Amazon' => true]);

it('leaves an unmapped Amazon service to rate shopping, since it names no catalog service', function (): void {
    excludeFromRateShopping($this->method, $this->ground);
    $this->method->postageSources()->where('source_kind', PostageSourceKind::Amazon)->update(['unlisted_services' => UnlistedServices::Any]);
    sourceRuleAdapter([
        new RateResponse(
            carrier: 'MockCarrier',
            serviceCode: 'MYSTERY',
            serviceName: 'Mystery',
            price: 2.00,
            observedService: new ObservedServiceIdentity(source: 'amazon', externalCarrierId: 'MOCK', externalServiceId: 'MYSTERY'),
        ),
        sourceRuleDirectRate($this->ground, 1.00),
        sourceRuleDirectRate($this->express, 12.00),
    ]);

    expect(autoShipUnderRule($this->package)->cost)->toEqual(2.00);
});

it('buys a service excluded from rate shopping when a Prefer rule picks it', function (bool $soldByAmazon): void {
    excludeFromRateShopping($this->method, $this->express);
    sourceRuleAdapter([
        sourceRuleDirectRate($this->ground, 3.00),
        $soldByAmazon ? sourceRuleAmazonRate($this->express, 12.00) : sourceRuleDirectRate($this->express, 12.00),
    ]);

    ShippingRule::factory()->prefer($this->express)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
})->with(['direct' => false, 'mapped Amazon' => true]);

it('rate shops past a late Prefer target excluded from rate shopping', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(3)]);
    excludeFromRateShopping($this->method, $this->express);
    sourceRuleAdapter([sourceRuleDatedRate($this->express, 3.00, days: 5), sourceRuleDatedRate($this->ground, 12.00, days: 2)]);

    ShippingRule::factory()->prefer($this->express)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('declines honestly when only a service excluded from rate shopping is quoted, and a packer can still buy it', function (): void {
    excludeFromRateShopping($this->method, $this->ground);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00)]);

    $selection = app(UnattendedRateSelector::class)->select($this->package);
    $result = autoShipResultUnderRule($this->package);

    expect($selection->rate)->toBeNull()
        ->and($selection->attendedAlternativeAvailable)->toBeTrue()
        ->and($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Reserved for Shipping Rules')
        ->and($result->message)->toContain('MockCarrier Ground')
        ->and($result->message)->toContain('excludes it from rate shopping')
        ->and($result->message)->not->toContain('No shipping rates available')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);

    // Packers are unaffected: the Ship page lists it, and buying it goes through.
    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $bought = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: quotedDirectly($this->package, sourceRuleDirectRate($this->ground, 9.00)), userId: auth()->id()),
    );

    expect($options->rateOptions)->toHaveCount(1)
        ->and($bought->success)->toBeTrue("{$bought->title}: {$bought->message}")
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('names a service excluded from rate shopping beside another reason nothing was bought', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(1)]);
    $this->method->update(['excludes_late_rates' => true]);
    excludeFromRateShopping($this->method, $this->ground);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 1), sourceRuleDatedRate($this->express, 12.00, days: 5)]);

    $result = autoShipResultUnderRule($this->package);

    expect($result->title)->toBe('No On-Time Rates')
        ->and($result->message)->toContain('Automation buys MockCarrier Ground only when a Prefer shipping rule picks it');
});

it('reports a deactivated service as inactive, never as reserved for rules', function (): void {
    excludeFromRateShopping($this->method, $this->ground);
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 3.00)]);

    $result = autoShipResultUnderRule($this->package);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Inactive Services Only')
        ->and($result->message)->not->toContain('rate shopping');
});

/*
|--------------------------------------------------------------------------
| Price limits — `shipping-rules/05`
|--------------------------------------------------------------------------
|
| Don't auto-buy *rates over a price* withholds a rate whose quoted total is
| over the limit, or unknown, from automation only (PRD decision 4).
|
*/

it('never auto-buys a rate over the limit, though packers still see it and can buy it', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 30.00), sourceRuleDirectRate($this->express, 50.00)]);
    ShippingRule::factory()->prefer($this->express)->create(['priority' => 0]);
    ShippingRule::factory()->dontAutoBuyOver(40)->create(['name' => 'Over $40', 'priority' => 10]);

    // An exclusion beats the Prefer rule, and the rate under the limit is bought.
    expect(app(UnattendedRateSelector::class)->select($this->package)->rate?->price)->toEqual(30.00);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $bought = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: quotedDirectly($this->package, sourceRuleDirectRate($this->express, 50.00)), userId: auth()->id()),
    );

    expect($options->rateOptions)->toHaveCount(2)
        ->and($bought->success)->toBeTrue("{$bought->title}: {$bought->message}")
        ->and($this->package->fresh()->cost)->toEqual(50.00);
});

it('declines naming the rule when every rate is over the limit, and a packer can still buy', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 45.00), sourceRuleAmazonRate($this->express, 60.00)]);
    ShippingRule::factory()->dontAutoBuyOver(40)->create(['name' => 'Over $40']);

    $selection = app(UnattendedRateSelector::class)->select($this->package);
    $result = autoShipResultUnderRule($this->package);

    expect($selection->rate)->toBeNull()
        ->and($selection->attendedAlternativeAvailable)->toBeTrue()
        ->and($selection->withholdingRuleNames)->toBe(['Over $40'])
        ->and($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Not Bought Automatically')
        ->and($result->message)->toBe('Not bought automatically: rule “Over $40”. A person can still buy it from the Ship page.')
        ->and($result->message)->not->toContain('No shipping rates available')
        // No blind purchase was there to skip, so none is said to be.
        ->and($result->message)->not->toContain('Shopify')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('buys a rate at exactly the limit, which is not over it', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 40.00)]);
    ShippingRule::factory()->dontAutoBuyOver(40)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(40.00);
});

it('counts a rate with no price as over the limit', function (): void {
    $unpriced = new RateResponse(
        carrier: 'MockCarrier',
        serviceCode: $this->ground->service_code,
        serviceName: $this->ground->name,
        price: 0.0,
        priceUnknown: true,
        carrierServiceId: $this->ground->id,
        carrierId: $this->ground->carrier_id,
    );
    sourceRuleAdapter([$unpriced, sourceRuleDirectRate($this->express, 12.00)]);
    ShippingRule::factory()->dontAutoBuyOver(40)->create(['name' => 'Over $40']);

    $result = app(RuleEvaluator::class)->evaluate($this->package->shipment, $this->package);

    // A $0.00 placeholder is not a price: it would otherwise win rate shopping.
    expect($result->withholdingRuleFor($unpriced)?->ruleName)->toBe('Over $40')
        ->and(app(UnattendedRateSelector::class)->select($this->package)->rate?->price)->toEqual(12.00);
});

it('reports a deactivated service over the limit as inactive, never as withheld by the rule', function (): void {
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 50.00)]);
    ShippingRule::factory()->dontAutoBuyOver(40)->create(['name' => 'Over $40']);

    $result = autoShipResultUnderRule($this->package);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Inactive Services Only')
        ->and($result->message)->not->toContain('Over $40');
});

it('names the price limit beside a service excluded from rate shopping', function (): void {
    excludeFromRateShopping($this->method, $this->ground);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 10.00), sourceRuleDirectRate($this->express, 50.00)]);
    ShippingRule::factory()->dontAutoBuyOver(40)->create(['name' => 'Over $40']);

    $result = autoShipResultUnderRule($this->package);

    // Under the limit, Ground is reserved for a Prefer rule; Express is over it.
    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Reserved for Shipping Rules')
        ->and($result->message)->toStartWith('Not bought automatically: rule “Over $40”. This package was offered MockCarrier Ground,')
        ->and($result->message)->toContain('excludes it from rate shopping');
});

it('lets a Prefer rule buy a service excluded from rate shopping under the limit', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 10.00), sourceRuleDirectRate($this->express, 30.00)]);
    ShippingRule::factory()->prefer($this->express)->create(['priority' => 0]);
    ShippingRule::factory()->dontAutoBuyOver(40)->create(['priority' => 10]);

    expect(autoShipUnderRule($this->package)->cost)->toEqual(30.00);
});
