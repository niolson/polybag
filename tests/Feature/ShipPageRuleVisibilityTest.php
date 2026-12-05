<?php

use App\Contracts\BlindPurchaseSource;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PostageSources\ObservedServiceIdentity;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RoutingRule;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\Role;
use App\Enums\ServiceCapability;
use App\Enums\SpecialServiceMode;
use App\Filament\Pages\Ship;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\CarrierServiceSpecialService;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\SpecialService;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\ShopifyAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Packer]));
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

function visibilityRate(CarrierService $service, float $price, ?string $deliveryDate = null): RateResponse
{
    return new RateResponse(
        carrier: $service->carrier->name,
        serviceCode: $service->service_code,
        serviceName: $service->name,
        price: $price,
        deliveryDate: $deliveryDate,
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    );
}

/**
 * @param  list<RateResponse>  $rates
 */
function registerVisibilityDirectAdapter(string $carrierName, array $rates): void
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $adapter->shouldReceive('getCarrierName')->andReturn($carrierName);
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturnUsing(
        function (RateRequest $request, ?array $serviceCodes = null) use ($rates): Collection {
            return collect($rates)->filter(
                fn (RateResponse $rate): bool => $serviceCodes === null || in_array($rate->serviceCode, $serviceCodes, true),
            )->values();
        },
    );

    app(CarrierRegistry::class)->registerInstance($carrierName, $adapter);
}

/**
 * @param  list<BlindPurchaseOffer>  $offers
 */
function registerVisibilityShopifyAdapter(array $offers): void
{
    $adapter = Mockery::mock(BlindPurchaseSource::class);
    $adapter->shouldReceive('getCarrierName')->andReturn(ShopifyAdapter::CARRIER_NAME);
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $adapter->shouldReceive('blindPurchaseOffers')->andReturn(collect($offers));

    app(CarrierRegistry::class)->registerInstance(ShopifyAdapter::CARRIER_NAME, $adapter);
}

/**
 * @return array{
 *     package: Package,
 *     method: ShippingMethod,
 *     usps: Carrier,
 *     uspsGround: CarrierService,
 *     uspsPriority: CarrierService,
 *     ups: Carrier,
 *     upsGround: CarrierService,
 *     fedex: Carrier,
 *     fedexGround: CarrierService,
 * }
 */
function visibilityFixture(array $shipmentAttributes = []): array
{
    $location = Location::factory()->create();
    $usps = Carrier::factory()->usps()->create();
    $ups = Carrier::factory()->ups()->create();
    $fedex = Carrier::factory()->fedex()->create();

    $uspsGround = CarrierService::factory()->uspsGroundAdvantage()->create(['carrier_id' => $usps->id]);
    $uspsPriority = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $usps->id]);
    $upsGround = CarrierService::factory()->upsGround()->create(['carrier_id' => $ups->id]);
    $fedexGround = CarrierService::factory()->fedexGround()->create(['carrier_id' => $fedex->id]);

    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach([$uspsGround->id, $fedexGround->id]);

    $shipment = Shipment::factory()->create([
        'location_id' => $location->id,
        'shipping_method_id' => $method->id,
        'state_or_province' => 'OH',
        'country' => 'US',
        'value' => 100.00,
        ...$shipmentAttributes,
    ]);
    $product = Product::factory()->create(['weight' => 1.0]);
    $item = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'transparency' => false,
    ]);

    $package = Package::create([
        'shipment_id' => $shipment->id,
        'location_id' => $location->id,
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => 2.0,
        'height' => 10,
        'width' => 8,
        'length' => 6,
        'status' => PackageStatus::Unshipped,
    ]);
    $package->packageItems()->create([
        'shipment_item_id' => $item->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    return [
        'package' => $package,
        'method' => $method,
        'usps' => $usps,
        'uspsGround' => $uspsGround,
        'uspsPriority' => $uspsPriority,
        'ups' => $ups,
        'upsGround' => $upsGround,
        'fedex' => $fedex,
        'fedexGround' => $fedexGround,
    ];
}

it('shows Selected by [Rule Name] when highlighted by Prefer or Require, Cheapest without a deadline, and Cheapest on-time with a deadline', function (): void {
    $fx = visibilityFixture();

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10, now()->addDays(2)->toDateString()),
        visibilityRate($fx['uspsPriority'], 9.40, now()->addDay()->toDateString()),
    ]);
    registerVisibilityDirectAdapter('FedEx', [
        visibilityRate($fx['fedexGround'], 8.20, now()->addDays(2)->toDateString()),
    ]);

    // Rate shopping without a deliver-by date -> Cheapest.
    $noDeadline = app(PackageShippingWorkflow::class)->prepareRates($fx['package']);
    expect($noDeadline->selectedRateIndex)->toBe(0)
        ->and($noDeadline->rateOptions[0]['ruleAnnotations']['selected'])->toBe([
            'ruleId' => null,
            'ruleName' => null,
            'label' => 'Cheapest',
        ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="rate-selected-badge"')
        ->assertSee('Cheapest')
        ->assertDontSee('Cheapest on-time')
        ->assertDontSee('Selected by:');

    // Rate shopping with a deliver-by date where the winning rate arrives on time -> Cheapest on-time.
    $fx['package']->shipment->update(['deliver_by' => now()->addDays(3)]);
    Cache::flush();

    $baseline = app(PackageShippingWorkflow::class)->prepareRates($fx['package']->fresh());
    expect($baseline->selectedRateIndex)->toBe(0)
        ->and($baseline->rateOptions[0]['ruleAnnotations']['selected'])->toBe([
            'ruleId' => null,
            'ruleName' => null,
            'label' => 'Cheapest on-time',
        ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="rate-selected-badge"')
        ->assertSee('Cheapest on-time')
        ->assertDontSee('Selected by:');

    // Add a matching Prefer rule targeting FedEx Ground -> Selected by: Prefer FedEx.
    $preferRule = ShippingRule::factory()
        ->prefer([$fx['fedexGround']])
        ->forMethods($fx['method'])
        ->create(['name' => 'Prefer FedEx']);

    Cache::flush();

    $preferred = app(PackageShippingWorkflow::class)->prepareRates($fx['package']->fresh());
    $fedexIndex = collect($preferred->rateOptions)->search(fn (array $r): bool => $r['serviceCode'] === $fx['fedexGround']->service_code);
    expect($preferred->selectedRateIndex)->toBe($fedexIndex)
        ->and($preferred->rateOptions[$fedexIndex]['ruleAnnotations']['selected'])->toBe([
            'ruleId' => $preferRule->id,
            'ruleName' => 'Prefer FedEx',
            'label' => 'Selected by: Prefer FedEx',
        ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSee('Selected by: Prefer FedEx')
        ->assertDontSee('Cheapest on-time');

    // Switch to Require rule -> Selected by: Require Priority.
    $preferRule->delete();
    $requireRule = ShippingRule::factory()
        ->require([$fx['uspsPriority']])
        ->forMethods($fx['method'])
        ->create(['name' => 'Require Priority']);

    Cache::flush();

    $required = app(PackageShippingWorkflow::class)->prepareRates($fx['package']->fresh());
    $priorityIndex = collect($required->rateOptions)->search(fn (array $r): bool => $r['serviceCode'] === $fx['uspsPriority']->service_code);
    expect($required->selectedRateIndex)->toBe($priorityIndex)
        ->and($required->rateOptions[$priorityIndex]['ruleAnnotations']['selected'])->toBe([
            'ruleId' => $requireRule->id,
            'ruleName' => 'Require Priority',
            'label' => 'Selected by: Require Priority',
        ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSee('Selected by: Require Priority');
});

it('shows Added by [Rule Name] only on rule-introduced services and never on default method services', function (): void {
    $fx = visibilityFixture();

    // Method defaults: USPS Ground, FedEx Ground.
    // Rule-introduced: USPS Priority (Prefer) and UPS Ground (Also rate-shop).
    $preferRule = ShippingRule::factory()
        ->prefer([$fx['uspsPriority']])
        ->forMethods($fx['method'])
        ->create(['name' => 'Hawaii Priority']);

    $alsoRule = ShippingRule::factory()
        ->alsoRateShop([$fx['upsGround']])
        ->forMethods($fx['method'])
        ->create(['name' => 'Compare UPS']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10),
        visibilityRate($fx['uspsPriority'], 9.40),
    ]);
    registerVisibilityDirectAdapter('UPS', [
        visibilityRate($fx['upsGround'], 7.25),
    ]);
    registerVisibilityDirectAdapter('FedEx', [
        visibilityRate($fx['fedexGround'], 8.20),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($fx['package']);
    $byCode = collect($options->rateOptions)->keyBy('serviceCode');

    expect($byCode[$fx['uspsGround']->service_code]['ruleAnnotations']['addedBy'] ?? null)->toBeNull()
        ->and($byCode[$fx['fedexGround']->service_code]['ruleAnnotations']['addedBy'] ?? null)->toBeNull()
        ->and($byCode[$fx['uspsPriority']->service_code]['ruleAnnotations']['addedBy'])->toBe([
            ['ruleId' => $preferRule->id, 'ruleName' => 'Hawaii Priority'],
        ])
        ->and($byCode[$fx['upsGround']->service_code]['ruleAnnotations']['addedBy'])->toBe([
            ['ruleId' => $alsoRule->id, 'ruleName' => 'Compare UPS'],
        ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="rate-added-badge"')
        ->assertSee('Added by: Hawaii Priority')
        ->assertSee('Added by: Compare UPS');
});

it('shows Skipped by automation [Rule Name] on rates withheld by Block (Automation only) or Price limit while keeping them selectable', function (): void {
    $fx = visibilityFixture();

    $blockRule = ShippingRule::factory()
        ->blockForAutomation(services: [$fx['fedexGround']])
        ->forMethods($fx['method'])
        ->create(['name' => 'No Auto FedEx']);

    $priceCapRule = ShippingRule::factory()
        ->priceLimit(10.00)
        ->forMethods($fx['method'])
        ->create(['name' => 'Cap at $10']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 12.50),
    ]);
    registerVisibilityDirectAdapter('FedEx', [
        visibilityRate($fx['fedexGround'], 8.00),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($fx['package']);
    $byCode = collect($options->rateOptions)->keyBy('serviceCode');

    expect($options->selectedRateIndex)->toBeNull()
        ->and($byCode[$fx['fedexGround']->service_code]['ruleAnnotations']['skippedByAutomation'])->toBe([
            ['ruleId' => $blockRule->id, 'ruleName' => 'No Auto FedEx', 'reason' => 'block'],
        ])
        ->and($byCode[$fx['uspsGround']->service_code]['ruleAnnotations']['skippedByAutomation'])->toBe([
            ['ruleId' => $priceCapRule->id, 'ruleName' => 'Cap at $10', 'reason' => 'price_limit'],
        ]);

    $fedexIndex = collect($options->rateOptions)->search(fn (array $r): bool => $r['serviceCode'] === $fx['fedexGround']->service_code);

    // Packer can still select and keep a rate skipped by automation.
    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="rate-skipped-badge"')
        ->assertSee('Skipped by automation: No Auto FedEx')
        ->assertSee('Skipped by automation: Cap at $10')
        ->set('selectedRateIndex', $fedexIndex)
        ->assertSet('selectedRateIndex', $fedexIndex);
});

it('does not tag every rate card as Skipped by automation when only Hold for a person matched', function (): void {
    $fx = visibilityFixture();

    ShippingRule::factory()
        ->holdForPerson()
        ->forMethods($fx['method'])
        ->create(['name' => 'Manual Review']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($fx['package']);

    expect($options->selectedRateIndex)->toBeNull()
        ->and($options->automationDecline['title'] ?? null)->toBe('Held for a Person')
        ->and($options->rateOptions[0]['ruleAnnotations'] ?? [])->toBe([]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="automation-decline"')
        ->assertDontSeeHtml('data-testid="rate-skipped-badge"');
});

it('hides rates matching Block (Everyone) and renders the compact hidden-rates notice naming the rule', function (): void {
    $fx = visibilityFixture();
    $fedexTwoDay = CarrierService::factory()->create([
        'carrier_id' => $fx['fedex']->id,
        'service_code' => 'FEDEX_2_DAY',
        'name' => 'FedEx 2Day',
    ]);
    $fx['method']->carrierServices()->attach($fedexTwoDay->id);

    ShippingRule::factory()
        ->blockForEveryone(carriers: [$fx['fedex']])
        ->forMethods($fx['method'])
        ->create(['name' => 'Never FedEx']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10),
    ]);
    registerVisibilityDirectAdapter('FedEx', [
        visibilityRate($fx['fedexGround'], 8.20),
        visibilityRate($fedexTwoDay, 18.50),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($fx['package']);

    expect($options->rateOptions)->toHaveCount(1)
        ->and($options->rateOptions[0]['carrier'])->toBe('USPS')
        ->and($options->hiddenOffers)->toBe([
            'count' => 2,
            'quotedCount' => 2,
            'blindCount' => 0,
            'ruleNames' => ['Never FedEx'],
        ]);

    $page = Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSee('USPS Ground Advantage')
        ->assertDontSee('FedEx Ground')
        ->assertDontSee('FedEx 2Day')
        ->assertSeeHtml('data-testid="hidden-rates-notice"')
        ->assertSee('2 rates hidden by rule:')
        ->assertSee('Never FedEx')
        ->assertSee('View shipping rules');

    expect(substr_count($page->html(), 'data-testid="hidden-rates-notice"'))->toBe(1);
});

it('does not credit Added by to a rule that cannot act on the method or when the source already allows unlisted services', function (): void {
    $fx = visibilityFixture();

    $amazonAnyMethod = ShippingMethod::factory()->create();
    $amazonAnyMethod->carrierServices()->attach([$fx['uspsGround']->id]);
    ShippingMethodPostageSource::factory()->amazon()->any()->for($amazonAnyMethod)->create();

    $amazonOffer = new RateResponse(
        carrier: $fx['ups']->name,
        serviceCode: $fx['upsGround']->service_code,
        serviceName: $fx['upsGround']->name,
        price: 7.50,
        observedService: new ObservedServiceIdentity(PostageSourceKind::Amazon->value, 'UPS', 'UPS_GROUND'),
        carrierServiceId: $fx['upsGround']->id,
        carrierId: $fx['ups']->id,
    );

    $directOnlyPlan = new ShippingRulePlan(
        routingRules: [
            new RoutingRule(
                ruleId: 10,
                ruleName: 'Amazon Only Rule',
                required: false,
                kind: PostageSourceKind::Amazon,
                carrierServiceIds: [$fx['upsGround']->id],
            ),
        ],
    );

    // Direct-only method does not allow Amazon -> rule does nothing on this method and is not credited.
    expect($directOnlyPlan->introducingRulesFor($amazonOffer, [$fx['uspsGround']->id], $fx['method']))->toBe([]);

    // Amazon method with "any service" already returns unlisted Amazon offers without the rule introducing them.
    expect($directOnlyPlan->introducingRulesFor($amazonOffer, [$fx['uspsGround']->id], $amazonAnyMethod))->toBe([]);

    // Amazon method restricted to listed services only -> the rule genuinely introduced this service.
    $amazonListedMethod = ShippingMethod::factory()->create();
    $amazonListedMethod->carrierServices()->attach([$fx['uspsGround']->id]);
    ShippingMethodPostageSource::factory()->amazon()->for($amazonListedMethod)->create();

    expect($directOnlyPlan->introducingRulesFor($amazonOffer, [$fx['uspsGround']->id], $amazonListedMethod))->toBe([
        ['ruleId' => 10, 'ruleName' => 'Amazon Only Rule'],
    ]);
});

it('annotates blind purchase offers when selected or skipped by shipping rules', function (): void {
    $fx = visibilityFixture();
    $shopifySource = DataSource::factory()->shopify()->create([
        'client_id' => $fx['package']->shipment->client_id,
        'active' => true,
        'sells_postage' => true,
    ]);
    $fx['package']->shipment->update([
        'data_source_id' => $shopifySource->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/1'],
    ]);

    ShippingMethodPostageSource::factory()->shopify()->any()->for($fx['method'])->create();

    $preferShopify = ShippingRule::factory()
        ->preferShopifyAuto()
        ->forMethods($fx['method'])
        ->create(['name' => 'Use Shopify Auto']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10),
    ]);
    registerVisibilityShopifyAdapter([
        new BlindPurchaseOffer(
            source: ShopifyAdapter::CARRIER_NAME,
            sourceLabel: ShopifyAdapter::SOURCE_LABEL,
            serviceCode: ShopifyAdapter::AUTO_SERVICE_CODE,
            selectionLabel: "Shopify's automatic choice",
            postageDataSourceId: $shopifySource->id,
        ),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($fx['package']->fresh());

    expect($options->selectedBlindOfferId)->toBe(ShopifyAdapter::CARRIER_NAME.':'.ShopifyAdapter::AUTO_SERVICE_CODE)
        ->and($options->blindPurchaseOffers[0]['ruleAnnotations']['selected'])->toBe([
            'ruleId' => $preferShopify->id,
            'ruleName' => 'Use Shopify Auto',
            'label' => 'Selected by: Use Shopify Auto',
        ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="blind-selected-badge"')
        ->assertSee('Selected by: Use Shopify Auto');

    // Add a Price limit -> Shopify blind offer shows Skipped by automation: Cap at $20.
    $preferShopify->delete();
    ShippingRule::factory()
        ->priceLimit(20.00)
        ->forMethods($fx['method'])
        ->create(['name' => 'Cap at $20']);

    Cache::flush();

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="blind-skipped-badge"')
        ->assertSee('Skipped by automation: Cap at $20');
});

it('displays rule attribution on rule-added special services and leaves method special services unattributed', function (): void {
    $fx = visibilityFixture(['value' => 450.00]);

    $signature = SpecialService::updateOrCreate(
        ['code' => 'signature_required'],
        ['name' => 'Signature Required', 'description' => 'Signature Required', 'scope' => 'package', 'category' => 'delivery', 'requires_value' => false, 'active' => true],
    );
    $declaredValue = SpecialService::updateOrCreate(
        ['code' => 'declared_value'],
        ['name' => 'Declared Value', 'description' => 'Declared Value', 'scope' => 'package', 'category' => 'delivery', 'requires_value' => true, 'active' => true],
    );
    $saturday = SpecialService::updateOrCreate(
        ['code' => 'saturday_delivery'],
        ['name' => 'Saturday Delivery', 'description' => 'Saturday Delivery', 'scope' => 'package', 'category' => 'delivery', 'requires_value' => false, 'active' => true],
    );

    // Method-level special service (no rule attribution).
    $fx['method']->specialServices()->attach($saturday->id, ['mode' => 'default']);

    // Scope Declared Value on USPS so Priority supports it and Ground strips it.
    CarrierServiceSpecialService::query()->create([
        'carrier_service_id' => $fx['uspsPriority']->id,
        'special_service_id' => $declaredValue->id,
    ]);
    $fx['method']->carrierServices()->attach($fx['uspsPriority']->id);

    // Rule adds Signature Required (required) and Declared Value (default).
    $rule = ShippingRule::factory()
        ->addSpecialService($signature, SpecialServiceMode::Required)
        ->addSpecialService($declaredValue, SpecialServiceMode::Default)
        ->forMethods($fx['method'])
        ->create(['name' => 'High-Value Orders']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10),
        visibilityRate($fx['uspsPriority'], 9.40),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($fx['package']);

    expect($options->specialServices)->toContain([
        'code' => 'signature_required',
        'name' => 'Signature Required',
        'mode' => 'required',
        'ruleId' => $rule->id,
        'ruleName' => 'High-Value Orders',
    ])->toContain([
        'code' => 'declared_value',
        'name' => 'Declared Value',
        'mode' => 'default',
        'ruleId' => $rule->id,
        'ruleName' => 'High-Value Orders',
    ])->toContain([
        'code' => 'saturday_delivery',
        'name' => 'Saturday Delivery',
        'mode' => 'default',
        'ruleId' => null,
        'ruleName' => null,
    ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="package-special-services"')
        ->assertSee('Signature Required — via High-Value Orders')
        ->assertSee('Declared Value — via High-Value Orders')
        ->assertSee('Saturday Delivery')
        ->assertDontSee('Saturday Delivery — via')
        ->assertSee('Rule-added special services apply automatically and cannot be removed here.')
        ->assertSee('Added Signature Required, Declared Value.');
});

it('lists matched and unreadable rules by default and keeps non-matching rules behind the toggle', function (): void {
    $fx = visibilityFixture(['state_or_province' => 'OH']);

    ShippingRule::factory()
        ->prefer([$fx['uspsPriority']])
        ->forMethods($fx['method'])
        ->withConditions([
            ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI', 'US-AK']]],
        ])
        ->create(['name' => 'Hawaii Priority']);

    ShippingRule::factory()
        ->priceLimit(50.00)
        ->forMethods($fx['method'])
        ->create(['name' => 'Cap at $50']);

    ShippingRule::factory()
        ->guardrail()
        ->withoutActions()
        ->forMethods($fx['method'])
        ->create(['name' => 'Broken Guardrail']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10),
    ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="shipping-rules-panel"')
        ->assertSeeHtml('aria-expanded="true"')
        ->assertSeeHtml('data-testid="matched-rules-list"')
        ->assertSee('Cap at $50')
        ->assertSee('Broken Guardrail')
        ->assertSee("Can't check")
        ->assertSee('Show 1 non-matching rule')
        ->assertDontSee('Hawaii Priority')
        ->call('toggleNonMatchingRules')
        ->assertSee('Hide 1 non-matching rule')
        ->assertSeeHtml('data-testid="non-matching-rules-list"')
        ->assertSee('Hawaii Priority')
        ->assertSee("Didn't match (Destination).");
});

it('starts the Shipping rules panel collapsed with a concise summary when zero rules matched', function (): void {
    $fx = visibilityFixture(['state_or_province' => 'OH', 'value' => 50.00]);

    ShippingRule::factory()
        ->prefer([$fx['uspsPriority']])
        ->forMethods($fx['method'])
        ->withConditions([
            ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']]],
        ])
        ->create(['name' => 'Hawaii Priority']);

    ShippingRule::factory()
        ->holdForPerson()
        ->forMethods($fx['method'])
        ->withConditions([
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 500]],
        ])
        ->create(['name' => 'Hold High Value']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10),
    ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSeeHtml('data-testid="shipping-rules-panel"')
        ->assertSeeHtml('aria-expanded="false"')
        ->assertSee('No shipping rules matched this package — 2 rules checked')
        ->assertDontSeeHtml('data-testid="matched-rules-list"')
        ->assertDontSeeHtml('data-testid="toggle-non-matching-rules"');
});

it('shows Cheapest available when rate shopping falls back to a late rate and summarizes multiple hard-block rules', function (): void {
    $fx = visibilityFixture(['deliver_by' => now()->addDay()]);
    $fx['method']->update(['excludes_late_rates' => false]);
    $fx['method']->carrierServices()->attach($fx['upsGround']->id);

    ShippingRule::factory()
        ->blockForEveryone(carriers: [$fx['fedex']])
        ->forMethods($fx['method'])
        ->create(['name' => 'Never FedEx']);

    ShippingRule::factory()
        ->blockForEveryone(carriers: [$fx['ups']])
        ->forMethods($fx['method'])
        ->create(['name' => 'Never UPS']);

    registerVisibilityDirectAdapter('USPS', [
        visibilityRate($fx['uspsGround'], 6.10, now()->addDays(5)->toDateString()),
    ]);
    registerVisibilityDirectAdapter('FedEx', [
        visibilityRate($fx['fedexGround'], 8.20, now()->addDays(5)->toDateString()),
    ]);
    registerVisibilityDirectAdapter('UPS', [
        visibilityRate($fx['upsGround'], 7.25, now()->addDays(5)->toDateString()),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($fx['package']->fresh());

    expect($options->selectedRateIndex)->toBe(0)
        ->and($options->rateOptions[0]['ruleAnnotations']['selected']['label'])->toBe('Cheapest available')
        ->and($options->hiddenOffers)->toBe([
            'count' => 2,
            'quotedCount' => 2,
            'blindCount' => 0,
            'ruleNames' => ['Never FedEx', 'Never UPS'],
        ]);

    Livewire::test(Ship::class, ['package_id' => $fx['package']->id])
        ->assertSee('Cheapest available')
        ->assertDontSee('Cheapest on-time')
        ->assertSee('2 rates hidden by rules:')
        ->assertSee('Never FedEx, Never UPS');
});
