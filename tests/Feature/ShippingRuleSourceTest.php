<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingOptions;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\PostageSources\ObservedServiceIdentity;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleTraceEntry;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\OtdrProtectedOrders;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\PreferFallback;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\UnlistedServices;
use App\Filament\Resources\ShippingRules\Pages\CreateShippingRule;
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
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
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

it('highlights and buys the direct rate for a Try first rule sold through Direct, though Amazon\'s is cheaper', function (): void {
    sourceRuleAdapter([sourceRuleAmazonRate($this->ground, 4.00), sourceRuleDirectRate($this->ground, 9.00)]);

    ShippingRule::factory()->tryFirst($this->ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $selected = $options->rateOptions[$options->selectedRateIndex];

    expect($selected['price'])->toBe(9.00)
        ->and($selected['observedService'])->toBeNull()
        ->and(autoShipUnderRule($this->package)->cost)->toEqual(9.00);
});

it('buys the cheaper of direct and Amazon for a Try first rule sold through Any', function (): void {
    sourceRuleAdapter([
        sourceRuleDirectRate($this->ground, 9.00),
        sourceRuleAmazonRate($this->ground, 4.00),
        sourceRuleDirectRate($this->express, 1.00),
    ]);

    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions[$options->selectedRateIndex]['price'])->toBe(4.00)
        ->and(autoShipUnderRule($this->package)->cost)->toEqual(4.00);
});

it('falls through to rate shopping when no source quotes a Try first target', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->express, 7.00)]);

    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(7.00);
});

it('rate shops when a Try first rule names a service the method does not list', function (): void {
    $unlisted = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'OVERNIGHT']);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 6.00), sourceRuleDirectRate($unlisted, 2.00)]);

    ShippingRule::factory()->tryFirst($unlisted)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(6.00);
});

it('removes a service from every source for Never use sold through Any', function (): void {
    sourceRuleAdapter([
        sourceRuleDirectRate($this->ground, 9.00),
        sourceRuleAmazonRate($this->ground, 4.00),
        sourceRuleDirectRate($this->express, 12.00),
    ]);

    ShippingRule::factory()->neverUse()->forMethods($this->method)->targetingServices($this->ground)->create();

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

    ShippingRule::factory()->neverUse()->targetingCarriers($onTrac)->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect(collect($options->rateOptions)->pluck('serviceCode')->all())->toBe(['GROUND'])
        ->and(autoShipUnderRule($this->package)->cost)->toEqual(9.00);
});

// --- project-review/17 and 18 ------------------------------------------------

it('lets an exclusion beat a Try first rule: Never use', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00), sourceRuleDirectRate($this->express, 12.00)]);

    // Ranked below the Try first rule, and still applied.
    ShippingRule::factory()->neverUse()->forMethods($this->method)->targetingServices($this->ground)->create([
        'priority' => 20,
    ]);
    ShippingRule::factory()->tryFirst($this->ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($this->method)->create([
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

    ShippingRule::factory()->tryFirst($this->ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($this->method)->create();

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(userId: auth()->id(), cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue("{$result->title}: {$result->message}");
});

it('buys a Try first rule\'s direct UPS service through the real UpsAdapter when the shipment has a due-by date', function (): void {
    $ups = Carrier::factory()->ups()->create(['active' => true]);
    $upsGround = CarrierService::factory()->upsGround()->for($ups)->create(['active' => true]);
    createUpsAccount();

    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($upsGround->id);
    $package = sourceRulePackage($method);
    $package->shipment->update(['deliver_by' => now()->addDays(5)]);

    ShippingRule::factory()->tryFirst($upsGround)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($method)->create();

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

// --- shipping-rules/03: Prefer on time, Don't buy automatically ----------------------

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

    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('buys the on-time Prefer target over a cheaper on-time rate', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(3)]);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 9.00, days: 2), sourceRuleDatedRate($this->express, 4.00, days: 1)]);

    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(9.00);
});

it('leaves the late-rate fallback to the method when no Prefer target is on time', function (bool $excludesLateRates): void {
    $this->method->update(['excludes_late_rates' => $excludesLateRates]);
    $this->package->shipment->update(['deliver_by' => now()->addDays(1)]);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 6.00, days: 5), sourceRuleDatedRate($this->express, 4.00, days: 4)]);

    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create();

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

it('holds a Try first target to Amazon\'s on-time protection, falling back to a protected offer', function (): void {
    $this->method->postageSourceFor(PostageSourceKind::Amazon)->update(['otdr_protection_orders' => [OtdrProtectedOrders::Other]]);
    $this->package->shipment->update([
        'data_source_id' => DataSource::factory()->amazon()->create()->id,
        'deliver_by' => now()->addDays(3),
    ]);
    sourceRuleAdapter([
        sourceRuleDatedRate($this->ground, 3.00, days: 2),
        sourceRuleDatedRate($this->express, 8.00, days: 2, soldByAmazon: true, otdrProtected: true),
    ]);

    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create();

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

    ShippingRule::factory()->tryFirst($this->ground, $this->express)->forMethods($this->method)->create();

    // Rate shopping alone would buy Economy at 5.00.
    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('rate shops when the highest Try first rule is not allowed here, rather than take the next Try first rule', function (): void {
    $unlisted = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'OVERNIGHT', 'name' => 'Overnight', 'active' => true]);
    sourceRuleAdapter([
        sourceRuleDirectRate($unlisted, 2.00),
        sourceRuleDirectRate($this->ground, 9.00),
        sourceRuleDirectRate($this->express, 4.00),
    ]);

    ShippingRule::factory()->tryFirst($unlisted)->create(['priority' => 0]);
    ShippingRule::factory()->tryFirst($this->ground)->create(['priority' => 10]);

    // Try first rules never merge: Ground (9.00) is not a fallback.
    expect(autoShipUnderRule($this->package)->cost)->toEqual(4.00);
});

it('does not name a Don\'t buy automatically rule that withheld only a deactivated service', function (): void {
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 3.00)]);
    ShippingRule::factory()->dontBuyAutomatically()->targetingServices($this->ground)->create(['name' => 'No Ground']);

    $result = autoShipResultUnderRule($this->package);

    // The Ship page grays the rate out, so no packer can buy it either.
    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Inactive Services Only')
        ->and($result->message)->not->toContain('No Ground');
});

it('lets an exclusion beat a Try first rule: Don\'t buy automatically', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 3.00), sourceRuleDirectRate($this->express, 12.00)]);

    ShippingRule::factory()->tryFirst($this->ground)->create(['priority' => 0]);
    ShippingRule::factory()->dontBuyAutomatically()->targetingServices($this->ground)->create(['priority' => 10]);

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
});

it('names a Hold for a person rule in the decline even when a Don\'t buy automatically rule matches the same rates first', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00)]);
    ShippingRule::factory()->dontBuyAutomatically()->targetingServices($this->ground)->create(['name' => 'No Ground auto', 'priority' => 1]);
    ShippingRule::factory()->holdForPerson()->create(['name' => 'International review', 'priority' => 5]);

    $result = autoShipResultUnderRule($this->package);

    expect($result->title)->toBe('Held for a Person')
        ->and($result->message)->toStartWith('Held for a person by “International review”.');
});

it('declines Hold for a person with the rule as the reason, and a packer can still buy', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00)]);
    ShippingRule::factory()->holdForPerson()->create(['name' => 'International review']);

    $selection = app(UnattendedRateSelector::class)->select($this->package);
    $result = autoShipResultUnderRule($this->package);

    expect($selection->rate)->toBeNull()
        ->and($selection->attendedAlternativeAvailable)->toBeTrue()
        ->and($selection->holdingRuleNames)->toBe(['International review'])
        ->and($selection->withholdingRuleNames)->toBe([])
        ->and($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Held for a Person')
        ->and($result->message)->toStartWith('Held for a person by “International review”.')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);

    // Don't buy automatically binds automation only: the Ship page lists the rate,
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

it('names the Don\'t buy automatically rule beside another reason nothing was bought', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(1)]);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 1), sourceRuleDatedRate($this->express, 12.00, days: 5)]);
    ShippingRule::factory()->dontBuyAutomatically()->targetingServices($this->ground)->create(['name' => 'No Ground']);

    $result = autoShipResultUnderRule($this->package);

    expect($result->title)->toBe('No On-Time Rates')
        ->and($result->message)->toStartWith('Not bought automatically: rule “No Ground”.')
        ->and($result->message)->toContain('arrives by the due-by date');
});

it('still refuses a Never use rule\'s service at purchase', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00)]);
    $rate = quotedDirectly($this->package, sourceRuleDirectRate($this->ground, 9.00));
    ShippingOffer::sole()->update(['carrier_service_id' => $this->ground->id, 'carrier_id' => $this->ground->carrier_id]);
    ShippingRule::factory()->neverUse()->targetingServices($this->ground)->create(['name' => 'No Ground']);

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
| it whichever source sells it, a Try first rule buys it, and a packer can
| still choose it (PRD decision 1).
|
*/

function excludeFromRateShopping(ShippingMethod $method, CarrierService $service): void
{
    $method->carrierServices()->updateExistingPivot($service->id, ['excluded_from_rate_shopping' => true]);
}

it('never rate shops a service the method excludes from rate shopping, direct or mapped Amazon, unless a matching Also compare rule names it', function (bool $soldByAmazon): void {
    excludeFromRateShopping($this->method, $this->ground);
    sourceRuleAdapter([
        $soldByAmazon ? sourceRuleAmazonRate($this->ground, 3.00) : sourceRuleDirectRate($this->ground, 3.00),
        sourceRuleDirectRate($this->express, 12.00),
    ]);

    // An Also compare rule that doesn't match changes nothing.
    ShippingRule::factory()->alsoCompare($this->ground)->forMethods($this->method)->withConditions([hawaiiCondition()])->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);

    // `shipping-rules/09` decision 6: one that matches lets it compete.
    $compared = sourceRulePackage($this->method);
    ShippingRule::factory()->alsoCompare($this->ground)->forMethods($this->method)->create();

    expect(autoShipUnderRule($compared)->cost)->toEqual(3.00);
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

it('buys a service excluded from rate shopping when a Try first rule picks it', function (bool $soldByAmazon): void {
    excludeFromRateShopping($this->method, $this->express);
    sourceRuleAdapter([
        sourceRuleDirectRate($this->ground, 3.00),
        $soldByAmazon ? sourceRuleAmazonRate($this->express, 12.00) : sourceRuleDirectRate($this->express, 12.00),
    ]);

    ShippingRule::factory()->tryFirst($this->express)->forMethods($this->method)->create();

    expect(autoShipUnderRule($this->package)->cost)->toEqual(12.00);
})->with(['direct' => false, 'mapped Amazon' => true]);

it('buys a service listed from a rule\'s save for the shipments the rule matches, and rate shops past it elsewhere', function (): void {
    // `shipping-rules/08`: the rule names Express, which the method doesn't
    // list; saving it offers to list Express as Only by rules.
    $this->actingAs(User::factory()->admin()->create());
    $this->method->carrierServices()->detach($this->express->id);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 3.00), sourceRuleDirectRate($this->express, 2.00)]);

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Hawaii by Express',
            'shippingMethods' => [$this->method->id],
            'action' => ShippingRuleAction::TryFirst->value,
            'targetServices' => [$this->express->id],
            'conditions' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']]]],
        ])
        ->call('create')
        ->assertActionMounted('listRuleServices')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($this->method->serviceIdsExcludedFromRateShopping())->toBe([$this->express->id]);

    $this->package->shipment->update(['country' => 'US', 'state_or_province' => 'HI', 'postal_code' => '96813']);
    $mainland = sourceRulePackage($this->method);
    $mainland->shipment->update(['country' => 'US', 'state_or_province' => 'CA', 'postal_code' => '90210']);

    expect(autoShipUnderRule($this->package)->cost)->toEqual(2.00)
        ->and(autoShipUnderRule($mainland)->cost)->toEqual(3.00);
});

it('rate shops past a late Prefer target excluded from rate shopping', function (): void {
    $this->package->shipment->update(['deliver_by' => now()->addDays(3)]);
    excludeFromRateShopping($this->method, $this->express);
    sourceRuleAdapter([sourceRuleDatedRate($this->express, 3.00, days: 5), sourceRuleDatedRate($this->ground, 12.00, days: 2)]);

    ShippingRule::factory()->tryFirst($this->express)->forMethods($this->method)->create();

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
        ->and($result->message)->toContain('Automation buys MockCarrier Ground only when a shipping rule picks it (Try first) or lets it compete (Also compare)');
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
| Don't buy automatically with a price withholds a rate whose quoted total is
| over the limit, or unknown, from automation only (PRD decision 4).
|
*/

/*
|--------------------------------------------------------------------------
| Also compare — `shipping-rules/09` Part 2
|--------------------------------------------------------------------------
|
| Express stands in for USPS Priority Mail: Ground's method lists it as Only
| by rules, so rate shopping skips it unless a matching Also compare rule
| lets it compete. Ground stands in for Ground Advantage.
|
*/

/**
 * @return array{type: string, data: array<string, mixed>}
 */
function hawaiiCondition(): array
{
    return ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']]];
}

/**
 * A package for this method shipping to Hawaii, or to California, due in
 * three days. The method buys a late rate when none is on time, so a late
 * Ground rate shows what rate shopping would do without Express.
 */
function alsoComparePackage(ShippingMethod $method, bool $hawaii = true): Package
{
    $method->update(['excludes_late_rates' => false]);
    $package = sourceRulePackage($method);
    $package->shipment->update($hawaii
        ? ['country' => 'US', 'state_or_province' => 'HI', 'postal_code' => '96813', 'deliver_by' => now()->addDays(3)]
        : ['country' => 'US', 'state_or_province' => 'CA', 'postal_code' => '90210', 'deliver_by' => now()->addDays(3)]);

    return $package;
}

function compareExpressForHawaii(ShippingMethod $method, CarrierService $express, ShippingRuleSoldThrough $soldThrough = ShippingRuleSoldThrough::Any): ShippingRule
{
    return ShippingRule::factory()
        ->alsoCompare($express)
        ->soldThrough($soldThrough)
        ->forMethods($method)
        ->withConditions([hawaiiCondition()])
        ->create(['name' => 'Hawaii compares Express']);
}

it('lets an Only by rules service compete for matching shipments, and the cheapest on-time rate wins', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    // Ground is cheaper but late; Express is on time.
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 8.00, days: 2)]);

    expect(autoShipUnderRule(alsoComparePackage($this->method))->cost)->toEqual(8.00);
});

it('buys the cheaper on-time rate over a compared service', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 2), sourceRuleDatedRate($this->express, 8.00, days: 1)]);

    expect(autoShipUnderRule(alsoComparePackage($this->method))->cost)->toEqual(3.00);
});

it('still skips a compared service for shipments the rule doesn\'t match', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    // Ground is late, so Express would win if it competed.
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 8.00, days: 2)]);

    expect(autoShipUnderRule(alsoComparePackage($this->method, hawaii: false))->cost)->toEqual(3.00);
});

it('lets an exclusion beat Also compare', function (Closure $exclude): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    $exclude($this->express);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 8.00, days: 2)]);

    expect(autoShipUnderRule(alsoComparePackage($this->method))->cost)->toEqual(3.00);
})->with([
    'Never use' => [fn (CarrierService $express) => ShippingRule::factory()->neverUse()->targetingServices($express)->create()],
    'Don\'t buy automatically' => [fn (CarrierService $express) => ShippingRule::factory()->dontBuyAutomatically()->targetingServices($express)->create()],
]);

it('still holds for a person beside Also compare', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    ShippingRule::factory()->holdForPerson()->create(['name' => 'Hawaii review']);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 2), sourceRuleDatedRate($this->express, 8.00, days: 2)]);

    $package = alsoComparePackage($this->method);
    $result = autoShipResultUnderRule($package);

    expect($result->title)->toBe('Held for a Person')
        ->and($result->message)->toStartWith('Held for a person by “Hawaii review”.')
        // The hold beat it, so the decline never says it let anything compete.
        ->and($result->message)->not->toContain('Hawaii compares Express')
        ->and(traceByRuleName($package)['Hawaii compares Express']->effect)->toBeNull()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('rate shops with the compared service when a Try first rule falls back', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create(['name' => 'Ground first']);
    // Ground is late, so the Try first rule falls back. Without Also compare,
    // rate shopping would buy late Ground, the method allowing late rates.
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 8.00, days: 2)]);

    $package = alsoComparePackage($this->method);
    $trace = traceByRuleName($package);

    expect(autoShipUnderRule($package)->cost)->toEqual(8.00)
        ->and($trace['Ground first']->effect)->toBe(RuleTraceEffect::FellBack)
        ->and($trace['Hawaii compares Express']->effect)->toBe(RuleTraceEffect::ComparedBought);
});

it('lets a compared service compete only through its Sold through', function (ShippingRuleSoldThrough $soldThrough, float $bought): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express, $soldThrough);
    // Only Amazon quotes Express.
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 8.00, days: 2, soldByAmazon: true)]);

    expect(autoShipUnderRule(alsoComparePackage($this->method))->cost)->toEqual($bought);
})->with([
    'Any' => [ShippingRuleSoldThrough::Any, 8.00],
    'Amazon Buy Shipping' => [ShippingRuleSoldThrough::Amazon, 8.00],
    'Direct' => [ShippingRuleSoldThrough::Direct, 3.00],
]);

it('traces each matching Also compare rule, naming the one that let the bought rate compete', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    ShippingRule::factory()->alsoCompare($this->express)->soldThrough(ShippingRuleSoldThrough::Direct)->create(['name' => 'Express direct']);
    ShippingRule::factory()->alsoCompare($this->ground)->create(['name' => 'Ground too']);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 8.00, days: 2, soldByAmazon: true)]);

    $trace = traceByRuleName(alsoComparePackage($this->method));

    expect($trace['Hawaii compares Express']->effect)->toBe(RuleTraceEffect::ComparedBought)
        ->and($trace['Hawaii compares Express']->summary())->toBe('let the service automation bought compete in rate shopping')
        // Its source quoted nothing, so nothing it names competed.
        ->and($trace['Express direct']->effect)->toBeNull()
        // Rate shopping already compares Ground.
        ->and($trace['Ground too']->effect)->toBe(RuleTraceEffect::DoesNothingOnMethod)
        ->and($trace['Ground too']->summary())->toBe('does nothing on this method');
});

it('traces Also compare as competing when its service lost, and as doing nothing where its source can\'t sell', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    compareExpressForHawaii($this->method, $this->express);
    // A second method lists Express as Only by rules but has no Amazon row.
    $directOnly = ShippingMethod::factory()->create();
    $directOnly->carrierServices()->attach($this->ground->id);
    $directOnly->carrierServices()->attach($this->express->id, ['excluded_from_rate_shopping' => true]);
    ShippingRule::factory()->alsoCompare($this->express)->soldThrough(ShippingRuleSoldThrough::Amazon)->create(['name' => 'Express via Amazon']);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 2), sourceRuleDatedRate($this->express, 8.00, days: 2)]);

    $trace = traceByRuleName(alsoComparePackage($this->method));
    $elsewhere = traceByRuleName(alsoComparePackage($directOnly));

    expect($trace['Hawaii compares Express']->effect)->toBe(RuleTraceEffect::Compared)
        ->and($trace['Hawaii compares Express']->summary())->toBe('let its services compete in rate shopping')
        ->and($elsewhere['Express via Amazon']->effect)->toBe(RuleTraceEffect::DoesNothingOnMethod);
});

it('names the Also compare rule in the decision log when its service is bought', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    $rule = compareExpressForHawaii($this->method, $this->express);
    sourceRuleAdapter([sourceRuleDatedRate($this->ground, 3.00, days: 5), sourceRuleDatedRate($this->express, 8.00, days: 2)]);
    $log = Log::spy();

    autoShipUnderRule(alsoComparePackage($this->method));

    $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'Shipping automation decided'
        && $context['outcome'] === 'rate'
        && collect($context['rules'])->contains(fn (array $entry): bool => $entry['shipping_rule_id'] === $rule->id && $entry['effect'] === 'compared_bought'));
});

it('never auto-buys a rate over the limit, though packers still see it and can buy it', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 30.00), sourceRuleDirectRate($this->express, 50.00)]);
    ShippingRule::factory()->tryFirst($this->express)->create(['priority' => 0]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40', 'priority' => 10]);

    // An exclusion beats the Try first rule, and the rate under the limit is bought.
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
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $selection = app(UnattendedRateSelector::class)->select($this->package);
    $result = autoShipResultUnderRule($this->package);

    expect($selection->rate)->toBeNull()
        ->and($selection->attendedAlternativeAvailable)->toBeTrue()
        ->and($selection->withholdingRuleNames)->toBe(['Over $40'])
        ->and($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Not Bought Automatically')
        ->and($result->message)->toBe('Not bought automatically: rule “Over $40”. A person can still buy it from the Ship page. '
            .'Rules: “Over $40” kept 2 offers over $40.00 from automatic purchase.')
        ->and($result->message)->not->toContain('No shipping rates available')
        // No blind purchase was there to skip, so none is said to be.
        ->and($result->message)->not->toContain('Shopify')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('withholds only the targets\' rates over the price: "Don\'t buy automatically UPS over $30"', function (): void {
    $ups = Carrier::factory()->create(['name' => 'Some UPS', 'active' => true]);
    $upsGround = CarrierService::factory()->create(['carrier_id' => $ups->id, 'name' => 'UPS Ground', 'service_code' => 'UPS_GROUND', 'active' => true]);
    $this->method->carrierServices()->attach($upsGround);
    ShippingRule::factory()->dontBuyAutomatically(over: 30)->targetingCarriers($ups)->create(['name' => 'Expensive UPS']);

    // UPS over $30 is withheld; the other carrier's dearer rate is not.
    sourceRuleAdapter([sourceRuleDirectRate($upsGround, 35.00), sourceRuleDirectRate($this->ground, 50.00)]);
    expect(app(UnattendedRateSelector::class)->select($this->package->fresh())->rate?->price)->toEqual(50.00);

    // UPS under $30 still competes, and wins.
    sourceRuleAdapter([sourceRuleDirectRate($upsGround, 25.00), sourceRuleDirectRate($this->ground, 50.00)]);
    expect(app(UnattendedRateSelector::class)->select($this->package->fresh())->rate?->price)->toEqual(25.00);
});

it('buys a rate at exactly the limit, which is not over it', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 40.00)]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create();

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
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $result = app(RuleEvaluator::class)->evaluate($this->package->shipment, $this->package);

    // A $0.00 placeholder is not a price: it would otherwise win rate shopping.
    expect($result->withholdingRuleFor($unpriced)?->ruleName)->toBe('Over $40')
        ->and(app(UnattendedRateSelector::class)->select($this->package)->rate?->price)->toEqual(12.00);
});

it('reports a deactivated service over the limit as inactive, never as withheld by the rule', function (): void {
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 50.00)]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $result = autoShipResultUnderRule($this->package);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Inactive Services Only')
        ->and($result->message)->not->toContain('Over $40');
});

it('names the price limit beside a service excluded from rate shopping', function (): void {
    excludeFromRateShopping($this->method, $this->ground);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 10.00), sourceRuleDirectRate($this->express, 50.00)]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $result = autoShipResultUnderRule($this->package);

    // Under the limit, Ground is reserved for a Try first rule; Express is over it.
    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Reserved for Shipping Rules')
        ->and($result->message)->toStartWith('Not bought automatically: rule “Over $40”. This package was offered MockCarrier Ground,')
        ->and($result->message)->toContain('excludes it from rate shopping');
});

it('lets a Try first rule buy a service excluded from rate shopping under the limit', function (): void {
    excludeFromRateShopping($this->method, $this->express);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 10.00), sourceRuleDirectRate($this->express, 30.00)]);
    ShippingRule::factory()->tryFirst($this->express)->create(['priority' => 0]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['priority' => 10]);

    expect(autoShipUnderRule($this->package)->cost)->toEqual(30.00);
});

/*
|--------------------------------------------------------------------------
| The Ship page highlights automation's choice — `shipping-rules/06`
|--------------------------------------------------------------------------
|
| The default is what `UnattendedRateSelector::select()` would buy, decided
| over the rates the page already quoted. The trace says why.
|
*/

/**
 * The Ship page's default, beside what automation decides for the same
 * package: the source and catalog service, or null for a decline.
 *
 * @return array{page: array{0: ?string, 1: ?int}|null, automation: array{0: ?string, 1: ?int}|null, options: PackageShippingOptions}
 */
function pageDefaultBesideAutomation(Package $package): array
{
    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    $selection = app(UnattendedRateSelector::class)->select($package->fresh());

    $highlighted = $options->selectedRateIndex === null ? null : RateResponse::fromArray($options->rateOptions[$options->selectedRateIndex]);

    return [
        'page' => $highlighted === null ? null : [$highlighted->sourceKind()->value, $highlighted->carrierServiceId],
        'automation' => $selection->rate === null ? null : [$selection->rate->sourceKind()->value, $selection->rate->carrierServiceId],
        'options' => $options,
    ];
}

it('highlights what automation would buy, and nothing when it would decline', function (Closure $arrange, ?string $expected): void {
    $arrange($this);

    ['page' => $page, 'automation' => $automation, 'options' => $options] = pageDefaultBesideAutomation($this->package);

    expect($page)->toBe($automation);

    $expected === null
        ? expect($page)->toBeNull()->and($options->automationDecline)->not->toBeNull()
        : expect($options->rateOptions[$options->selectedRateIndex]['serviceName'])->toBe($expected)
            ->and($options->automationDecline)->toBeNull();
})->with([
    // Rate shopping would take Express at 4.00; the rule buys Ground.
    'a rule pick' => [function ($test): void {
        sourceRuleAdapter([sourceRuleDirectRate($test->express, 4.00), sourceRuleDirectRate($test->ground, 9.00)]);
        ShippingRule::factory()->tryFirst($test->ground)->forMethods($test->method)->create();
    }, 'Ground'],
    // The first rate in the list (Ground at 3.00) is outside the allowance.
    'a rate-shopping pick' => [function ($test): void {
        $unlisted = CarrierService::factory()->create(['carrier_id' => $test->ground->carrier_id, 'service_code' => 'OVERNIGHT', 'name' => 'Overnight', 'active' => true]);
        sourceRuleAdapter([sourceRuleDirectRate($unlisted, 2.00), sourceRuleDirectRate($test->express, 6.00), sourceRuleDirectRate($test->ground, 5.00)]);
    }, 'Ground'],
    'a decline' => [function ($test): void {
        sourceRuleAdapter([sourceRuleDirectRate($test->ground, 5.00), sourceRuleDirectRate($test->express, 6.00)]);
        ShippingRule::factory()->holdForPerson()->create(['name' => 'Hold for review']);
    }, null],
]);

it('lists every rate on a decline, highlights none, and gives automation\'s reason above them', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 5.00), sourceRuleDirectRate($this->express, 6.00)]);
    ShippingRule::factory()->holdForPerson()->create(['name' => 'Hold for review']);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions)->toHaveCount(2)
        ->and($options->selectedRateIndex)->toBeNull()
        ->and($options->automationDecline)->toBe([
            'title' => 'Held for a Person',
            'message' => 'Held for a person by “Hold for review”. A person can still buy it from the Ship page. '
                .'Rules: “Hold for review” held the shipment for a person.',
        ]);
});

it('quotes once per Ship page render, though it decides as automation does', function (): void {
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->once()->andReturn(collect([sourceRuleDirectRate($this->ground, 5.00), sourceRuleDirectRate($this->express, 6.00)]));
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);

    // A Try first rule that falls back runs every step of the decision.
    $unlisted = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'OVERNIGHT', 'active' => true]);
    ShippingRule::factory()->tryFirst($unlisted)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions[$options->selectedRateIndex]['serviceName'])->toBe('Ground')
        ->and(ShippingOffer::query()->where('package_id', $this->package->id)->count())->toBe(2);
});

it('highlights the rate by the Offer it names, the one automation would redeem', function (): void {
    sourceRuleAdapter([sourceRuleAmazonRate($this->ground, 4.00), sourceRuleDirectRate($this->ground, 9.00)]);
    ShippingRule::factory()->tryFirst($this->ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $highlighted = $options->rateOptions[$options->selectedRateIndex];

    expect($highlighted['offerId'])->not->toBeNull()
        ->and(ShippingOffer::query()->where('public_id', $highlighted['offerId'])->value('price'))->toEqual(9.00);
});

it('never highlights a deactivated rate', function (): void {
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 2.00), sourceRuleDirectRate($this->express, 6.00)]);
    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions[$options->selectedRateIndex]['serviceName'])->toBe('Express')
        ->and($options->rateOptions[$options->selectedRateIndex])->not->toHaveKey('inactive');
});

it('highlights nothing when every rate is deactivated', function (): void {
    $this->ground->update(['active' => false]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 2.00)]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions)->toHaveCount(1)
        ->and($options->selectedRateIndex)->toBeNull()
        ->and($options->automationDecline['title'])->toBe('Inactive Services Only');
});

/**
 * @return array<string, RuleTraceEntry>
 */
function traceByRuleName(Package $package): array
{
    $selection = app(UnattendedRateSelector::class)->select($package->fresh());

    return collect($selection->trace->entries)->keyBy('ruleName')->all();
}

it('gives the Ship page\'s panel each rule as a sentence, without the method', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00)]);
    ShippingRule::factory()->holdForPerson()->forMethods($this->method)->create(['name' => 'Hold for review']);

    $trace = app(PackageShippingWorkflow::class)->prepareRates($this->package)->ruleTrace;

    expect($trace)->toHaveCount(1)
        ->and($trace[0]['action'])->toBe('Hold for a person')
        ->and($trace[0]['sentence'])->toBe('For every shipment, hold for a person.');
});

it('traces a Never use rule by the offers it removed', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 5.00), sourceRuleAmazonRate($this->express, 4.00), sourceRuleDirectRate($this->express, 6.00)]);
    ShippingRule::factory()->neverUse()->targetingServices($this->express)->create(['name' => 'No Express']);

    $entry = traceByRuleName($this->package)['No Express'];

    expect($entry->outcome)->toBe(RuleConditionOutcome::Matched)
        ->and($entry->effect)->toBe(RuleTraceEffect::RemovedOffers)
        ->and($entry->offerCount)->toBe(2)
        ->and($entry->summary())->toBe('hid 2 offers from packers and automation');
});

it('traces the Try first rule that picked, and outranks the next', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 9.00), sourceRuleDirectRate($this->express, 4.00)]);
    ShippingRule::factory()->tryFirst($this->ground)->create(['name' => 'Ground first', 'priority' => 0]);
    ShippingRule::factory()->tryFirst($this->express)->create(['name' => 'Express next', 'priority' => 10]);

    $trace = traceByRuleName($this->package);

    expect($trace['Ground first']->effect)->toBe(RuleTraceEffect::Preferred)
        ->and($trace['Ground first']->summary())->toBe('picked its target')
        ->and($trace['Express next']->effect)->toBe(RuleTraceEffect::Outranked);
});

it('traces why a Try first rule fell back to rate shopping', function (Closure $arrange, PreferFallback $fallback): void {
    $arrange($this);
    ShippingRule::factory()->tryFirst($this->ground)->forMethods($this->method)->create(['name' => 'Prefer Ground']);

    $entry = traceByRuleName($this->package)['Prefer Ground'];

    expect($entry->effect)->toBe(RuleTraceEffect::FellBack)
        ->and($entry->fallback)->toBe($fallback)
        ->and($entry->summary())->toBe('fell back to rate shopping: '.$fallback->reason());
})->with([
    'not offered' => [function ($test): void {
        sourceRuleAdapter([sourceRuleDirectRate($test->express, 7.00)]);
    }, PreferFallback::NotOffered],
    'none on time' => [function ($test): void {
        $test->package->shipment->update(['deliver_by' => now()->addDays(3)]);
        sourceRuleAdapter([sourceRuleDatedRate($test->ground, 3.00, days: 5), sourceRuleDatedRate($test->express, 12.00, days: 2)]);
    }, PreferFallback::NoneOnTime],
    'withheld by another rule' => [function ($test): void {
        sourceRuleAdapter([sourceRuleDirectRate($test->ground, 3.00), sourceRuleDirectRate($test->express, 12.00)]);
        ShippingRule::factory()->dontBuyAutomatically()->targetingServices($test->ground)->create();
    }, PreferFallback::ExcludedByRules],
]);

it('traces a Try first rule the method\'s allowance gives nothing to do', function (): void {
    $unlisted = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'OVERNIGHT', 'active' => true]);
    sourceRuleAdapter([sourceRuleDirectRate($unlisted, 2.00), sourceRuleDirectRate($this->ground, 5.00)]);
    ShippingRule::factory()->tryFirst($unlisted)->create(['name' => 'Overnight']);

    $entry = traceByRuleName($this->package)['Overnight'];

    expect($entry->effect)->toBe(RuleTraceEffect::DoesNothingOnMethod)
        ->and($entry->summary())->toBe('does nothing on this method');
});

it('traces an unreadable rule and the condition that could not be checked, and a rule that did not match', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 5.00)]);
    ShippingRule::factory()->neverUse()->targetingServices($this->ground)
        ->withConditions([['type' => 'future_condition_type', 'data' => []]])
        ->create(['name' => 'Hold oversize']);
    ShippingRule::factory()->holdForPerson()
        ->withConditions([['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]]])
        ->create(['name' => 'Heavy']);

    $trace = traceByRuleName($this->package);

    expect($trace['Hold oversize']->outcome)->toBe(RuleConditionOutcome::Unreadable)
        ->and($trace['Hold oversize']->conditionType)->toBe('future_condition_type')
        ->and($trace['Hold oversize']->summary())->toBe("has a condition that can't be checked")
        ->and($trace['Heavy']->outcome)->toBe(RuleConditionOutcome::NotMatched)
        ->and($trace['Heavy']->conditionType)->toBe('weight')
        ->and($trace['Heavy']->summary())->toBe("didn't match (Package Weight)");
});

it('names the Destination and Postal Code conditions in the trace', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 5.00)]);
    $this->package->shipment->update(['country' => 'US', 'state_or_province' => 'OH', 'postal_code' => '43004', 'validated_state_or_province' => null, 'validated_country' => null, 'validated_postal_code' => null]);
    ShippingRule::factory()->holdForPerson()
        ->withConditions([['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-AK', 'US-HI']]]])
        ->create(['name' => 'Hawaii review']);
    ShippingRule::factory()->holdForPerson()
        ->withConditions([['type' => 'postal_code', 'data' => ['operator' => 'starts_with', 'codes' => ['995']]]])
        ->create(['name' => 'Anchorage review']);
    ShippingRule::factory()->holdForPerson()
        ->withConditions([['type' => 'destination', 'data' => ['operator' => 'not_in', 'countries' => []]]])
        ->create(['name' => 'Nowhere']);

    $trace = traceByRuleName($this->package);

    expect($trace['Hawaii review']->summary())->toBe("didn't match (Destination)")
        ->and($trace['Anchorage review']->summary())->toBe("didn't match (Postal Code)")
        ->and($trace['Nowhere']->outcome)->toBe(RuleConditionOutcome::Unreadable)
        ->and($trace['Nowhere']->conditionType)->toBe('destination');
});

it('traces a price limit by the offers it withheld once rates are known', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 45.00), sourceRuleDirectRate($this->express, 20.00)]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $entry = traceByRuleName($this->package)['Over $40'];

    expect($entry->effect)->toBe(RuleTraceEffect::WithheldOffers)
        ->and($entry->offerCount)->toBe(1)
        ->and($entry->priceLimit)->toBe(40.0)
        ->and($entry->summary())->toBe('kept 1 offer over $40.00 from automatic purchase');
});

it('gives the Ship page the same trace', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 45.00), sourceRuleDirectRate($this->express, 20.00)]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);
    ShippingRule::factory()->holdForPerson()
        ->withConditions([['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]]])
        ->create(['name' => 'Heavy']);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect(collect($options->ruleTrace)->pluck('summary', 'ruleName')->all())->toBe([
        'Over $40' => 'kept 1 offer over $40.00 from automatic purchase',
        'Heavy' => "didn't match (Package Weight)",
    ]);
});

it('writes one structured line per automation decision, with no destination or value', function (bool $declines): void {
    $this->package->shipment->update([
        'address1' => '742 Evergreen Terrace',
        'city' => 'Springfield',
        'postal_code' => '97477',
        'country' => 'US',
    ]);
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 5.00)]);
    $declines
        ? ShippingRule::factory()->holdForPerson()->create(['name' => 'Hold for review'])
        : ShippingRule::factory()->tryFirst($this->ground)->create(['name' => 'Prefer Ground']);

    $log = Log::spy();

    autoShipResultUnderRule($this->package);

    $lines = [];
    $log->shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) use (&$lines): bool {
        if ($message === 'Shipping automation decided') {
            $lines[] = $context;
        }

        return true;
    });

    expect($lines)->toHaveCount(1);
    $line = $lines[0];

    $keys = [];
    array_walk_recursive($line, function ($value, $key) use (&$keys): void {
        $keys[] = $key;
    });
    $flatKeys = collect($line)->keys()->merge($keys)->merge(collect($line['rules'])->flatMap(fn (array $rule): array => array_keys($rule)));

    expect($line['package_id'])->toBe($this->package->id)
        ->and($line['outcome'])->toBe($declines ? 'declined' : 'rate')
        ->and($line['rules'][0]['name'])->toBe($declines ? 'Hold for review' : 'Prefer Ground')
        ->and($flatKeys->intersect(['address1', 'address2', 'city', 'state_or_province', 'postal_code', 'country', 'destination', 'price', 'cost', 'value', 'order_value', 'declared_value', 'items', 'price_limit'])->all())->toBe([]);

    $json = json_encode($line);
    expect($json)->not->toContain('Evergreen')
        ->and($json)->not->toContain('Springfield')
        ->and($json)->not->toContain('97477');
})->with([
    'bought' => [false],
    'declined' => [true],
]);

it('writes no decision log on a Ship page render', function (): void {
    sourceRuleAdapter([sourceRuleDirectRate($this->ground, 5.00)]);
    $unlisted = CarrierService::factory()->create(['carrier_id' => $this->ground->carrier_id, 'service_code' => 'OVERNIGHT', 'active' => true]);
    ShippingRule::factory()->tryFirst($unlisted)->create();
    ShippingRule::factory()->holdForPerson()->create();

    $log = Log::spy();

    app(PackageShippingWorkflow::class)->prepareRates($this->package);

    $log->shouldNotHaveReceived('info', fn (string $message): bool => in_array($message, [
        'Shipping automation decided',
        'A Try first rule had no on-time, quoted and allowed target for this package; rate shopping instead',
        'Declined an automated purchase a shipping rule withheld or held for a person',
    ], true));
    $log->shouldNotHaveReceived('warning');
});
