<?php

use App\Contracts\BlindPurchaseSource;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\PackageStatus;
use App\Enums\ServiceCapability;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Services\Carriers\CarrierRegistry;
use App\Services\PackageShipping\UnattendedRateSelector;
use App\Services\RuleEvaluator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    $this->carrier = Carrier::factory()->create(['name' => 'MockCarrier', 'active' => true]);
    $this->ground = CarrierService::factory()->create([
        'carrier_id' => $this->carrier->id,
        'name' => 'Ground',
        'service_code' => 'GROUND',
        'active' => true,
    ]);
    $this->express = CarrierService::factory()->create([
        'carrier_id' => $this->carrier->id,
        'name' => 'Express',
        'service_code' => 'EXPRESS',
        'active' => true,
    ]);

    $this->method = ShippingMethod::factory()->create(['name' => 'Standard']);
    $this->method->carrierServices()->attach([$this->ground->id, $this->express->id]);

    $this->shipment = Shipment::factory()->create([
        'shipping_method_id' => $this->method->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
        'value' => 200.00,
    ]);
    $product = Product::factory()->create(['weight' => 1.5]);
    $shipmentItem = ShipmentItem::factory()->create([
        'shipment_id' => $this->shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);
    $this->package = Package::factory()->for($this->shipment)->create([
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => 2.0,
        'height' => 6,
        'width' => 8,
        'length' => 10,
        'status' => PackageStatus::Unshipped,
    ]);
    $this->package->packageItems()->create([
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

function guardrailRate(CarrierService $service, float $price): RateResponse
{
    return new RateResponse(
        carrier: $service->carrier->name,
        serviceCode: $service->service_code,
        serviceName: $service->name,
        price: $price,
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    );
}

function registerGuardrailAdapter(array $rates, bool $expectQuote = true): void
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $adapter->shouldReceive('getCarrierName')->andReturn('MockCarrier');
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();

    if ($expectQuote) {
        $adapter->shouldReceive('getRates')->andReturn(collect($rates));
    } else {
        $adapter->shouldReceive('getRates')->never();
    }

    $adapter->shouldReceive('createShipment')->andReturnUsing(
        fn (ShipRequest $req): ShipResponse => ShipResponse::success(
            trackingNumber: 'TRK-'.uniqid(),
            cost: $req->selectedRate->price ?? 8.00,
            carrier: $req->selectedRate->carrier ?? 'MockCarrier',
            service: $req->selectedRate->serviceName ?? 'Ground',
            labelData: base64_encode('label'),
        )
    );

    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);
}

it('hides Block (Everyone) offers on Ship and refuses attended purchase of a previously quoted offer', function (): void {
    registerGuardrailAdapter([
        guardrailRate($this->ground, 8.00),
        guardrailRate($this->express, 18.00),
    ]);

    // Quote before the rule exists to get a valid Offer for Ground.
    $beforeOptions = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $groundRate = RateResponse::fromArray($beforeOptions->rateOptions[0]);

    // Add Block (Everyone) for Ground.
    ShippingRule::factory()->blockForEveryone(services: [$this->ground])->create(['name' => 'No Ground ever']);

    // Ship page hides Ground and shows only Express.
    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions)->toHaveCount(1)
        ->and($options->rateOptions[0]['serviceCode'])->toBe('EXPRESS')
        ->and($options->selectedRateIndex)->toBe(0);

    // Attended purchase of the stale Ground Offer is refused, naming the rule.
    $result = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: $groundRate),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Excluded by Shipping Rule')
        ->and($result->message)->toContain('No Ground ever');
});

it('skips Block (Automation only) in automation while keeping it available for attended purchase on Ship', function (): void {
    registerGuardrailAdapter([
        guardrailRate($this->ground, 8.00),
        guardrailRate($this->express, 18.00),
    ]);

    ShippingRule::factory()->blockForAutomation(services: [$this->ground])->create(['name' => 'Review Ground']);

    // Automation skips Ground ($8) and buys Express ($18).
    $selection = app(UnattendedRateSelector::class)->select($this->package);
    expect($selection->rate?->serviceCode)->toBe('EXPRESS');

    // Ship page STILL lists both Ground and Express, highlighting Express.
    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions)->toHaveCount(2)
        ->and($options->rateOptions[$options->selectedRateIndex]['serviceCode'])->toBe('EXPRESS');

    // A packer can still buy Ground on the Ship page.
    $groundRate = RateResponse::fromArray(collect($options->rateOptions)->firstWhere('serviceCode', 'GROUND'));
    $result = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: $groundRate),
    );

    expect($result->success)->toBeTrue()
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('applies a multi-action Guardrails rule (Price limit + Block) together on one rule', function (): void {
    registerGuardrailAdapter([
        guardrailRate($this->ground, 10.00),
        guardrailRate($this->express, 45.00),
    ]);

    ShippingRule::factory()
        ->priceLimit(40)
        ->blockForAutomation(services: [$this->ground])
        ->create(['name' => 'Strict Guardrail']);

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Not Bought Automatically')
        ->and($result->message)->toContain('Strict Guardrail')
        ->and($result->message)->toContain('kept 1 offer from automatic purchase; kept 1 offer over $40.00 from automatic purchase');
});

it('enforces Price limit with and without targets, and on Shopify own choice according to sold_through', function (): void {
    registerGuardrailAdapter([
        guardrailRate($this->ground, 35.00),
        guardrailRate($this->express, 50.00),
    ]);

    // Target-specific price limit: Express over $40 skipped, Ground ($35) bought.
    ShippingRule::factory()->priceLimit(40, services: [$this->express])->create(['name' => 'Cap Express']);
    expect(app(UnattendedRateSelector::class)->select($this->package)->rate?->serviceCode)->toBe('GROUND');

    // Untargeted price limit $30: both skipped, decline names rule.
    ShippingRule::query()->delete();
    ShippingRule::factory()->priceLimit(30)->create(['name' => 'Max $30']);

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Not Bought Automatically')
        ->and($result->message)->toContain('Max $30');

    // Shopify own choice with sole-choice method is stopped by price limit unless sold_through excludes Shopify.
    $shopifyMethod = ShippingMethod::factory()->create(['name' => 'Shopify Only']);
    $shopifyMethod->postageSources()->delete();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($shopifyMethod)->create();
    $source = createShopifyDataSource();
    $source->update(['sells_postage' => true]);
    $this->shipment->update([
        'shipping_method_id' => $shopifyMethod->id,
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    $shopifyAdapter = Mockery::mock(BlindPurchaseSource::class);
    $shopifyAdapter->shouldReceive('getCarrierName')->andReturn('Shopify');
    $shopifyAdapter->shouldReceive('isConfigured')->andReturnTrue();
    $shopifyAdapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Unguaranteed);
    $shopifyAdapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $shopifyAdapter->shouldReceive('blindPurchaseOffers')->andReturn(collect([
        new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice"),
    ]));
    app(CarrierRegistry::class)->registerInstance('Shopify', $shopifyAdapter);

    $stopped = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );
    expect($stopped->success)->toBeFalse()
        ->and($stopped->message)->toContain('Max $30')
        ->and($stopped->message)->toContain('Shopify Shipping skipped');

    // Price limit scoped to Amazon does NOT stop Shopify's own choice.
    ShippingRule::query()->delete();
    ShippingRule::factory()->priceLimit(30, soldThrough: ShippingRuleSoldThrough::Amazon)->create(['name' => 'Amazon $30']);

    $allowedSelection = app(UnattendedRateSelector::class)->select($this->package);
    expect($allowedSelection->blindOffer?->id())->toBe('Shopify:auto');
});

it('declines Hold for a person without quoting on unattended paths and clears Ship default highlight', function (): void {
    ShippingRule::factory()->holdForPerson()->create(['name' => 'International review']);

    // Unattended path declines WITHOUT calling carrier getRates().
    registerGuardrailAdapter([], expectQuote: false);

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('Held for a Person')
        ->and($result->message)->toContain('Held for a person by “International review”.')
        ->and($result->message)->toContain('held the shipment for a person');

    // Ship page still quotes so a packer can pick a rate, clears highlight, and shows hold banner.
    registerGuardrailAdapter([
        guardrailRate($this->ground, 8.00),
        guardrailRate($this->express, 18.00),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions)->toHaveCount(2)
        ->and($options->selectedRateIndex)->toBeNull()
        ->and($options->automationDecline['title'] ?? null)->toBe('Held for a Person')
        ->and($options->automationDecline['message'] ?? '')->toContain('International review');
});

it('fails safe and names the rule when an action type is unregistered', function (): void {
    $rule = ShippingRule::factory()->withoutActions()->create(['name' => 'Broken action rule']);
    DB::table('shipping_rule_actions')->insert([
        'shipping_rule_id' => $rule->id,
        'type' => 'future_unregistered_action',
        'config' => json_encode([]),
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Declines BEFORE quoting!
    registerGuardrailAdapter([], expectQuote: false);

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe("Shipping Rule Can't Be Checked")
        ->and($result->message)->toContain("Rule “Broken action rule” has an action that can't be checked.");
});

it('evaluates ShippingRulePlan exactly once per Package per operation (prepareRates, autoShip, and ship)', function (): void {
    registerGuardrailAdapter([
        guardrailRate($this->ground, 8.00),
        guardrailRate($this->express, 18.00),
    ]);

    ShippingRule::factory()->priceLimit(40)->create(['name' => 'Max $40']);

    $realEvaluator = app(RuleEvaluator::class);

    // 1. prepareRates() calls planFor() once.
    $prepareSpy = Mockery::mock(RuleEvaluator::class);
    $prepareSpy->shouldReceive('planFor')
        ->once()
        ->andReturnUsing(fn (Shipment $s, ?Package $p = null) => $realEvaluator->planFor($s, $p));
    app()->instance(RuleEvaluator::class, $prepareSpy);
    app()->forgetInstance(UnattendedRateSelector::class);
    app()->forgetInstance(PackageShippingWorkflow::class);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    expect($options->rateOptions)->toHaveCount(2);

    // 2. autoShip() calls planFor() once (even across selection + purchase offer check!).
    $autoSpy = Mockery::mock(RuleEvaluator::class);
    $autoSpy->shouldReceive('planFor')
        ->once()
        ->andReturnUsing(fn (Shipment $s, ?Package $p = null) => $realEvaluator->planFor($s, $p));
    app()->instance(RuleEvaluator::class, $autoSpy);
    app()->forgetInstance(UnattendedRateSelector::class);
    app()->forgetInstance(PackageShippingWorkflow::class);

    $autoResult = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );
    expect($autoResult->success)->toBeTrue();

    // 3. Attended ship() on a fresh package calls planFor() once.
    $secondPackage = Package::factory()->for($this->shipment)->create([
        'box_size_id' => $this->package->box_size_id,
        'weight' => 2.0,
        'height' => 6,
        'width' => 8,
        'length' => 10,
        'status' => PackageStatus::Unshipped,
    ]);
    $item = $this->shipment->shipmentItems()->first();
    $secondPackage->packageItems()->create([
        'shipment_item_id' => $item->id,
        'product_id' => $item->product_id,
        'quantity' => 1,
    ]);

    app()->instance(RuleEvaluator::class, $realEvaluator);
    app()->forgetInstance(UnattendedRateSelector::class);
    app()->forgetInstance(PackageShippingWorkflow::class);
    $secondOptions = app(PackageShippingWorkflow::class)->prepareRates($secondPackage);
    $chosenRate = RateResponse::fromArray($secondOptions->rateOptions[0]);

    $shipSpy = Mockery::mock(RuleEvaluator::class);
    $shipSpy->shouldReceive('planFor')
        ->once()
        ->andReturnUsing(fn (Shipment $s, ?Package $p = null) => $realEvaluator->planFor($s, $p));
    app()->instance(RuleEvaluator::class, $shipSpy);
    app()->forgetInstance(UnattendedRateSelector::class);
    app()->forgetInstance(PackageShippingWorkflow::class);

    $shipResult = app(PackageShippingWorkflow::class)->ship(
        $secondPackage,
        new PackageShippingRequest(selectedRate: $chosenRate),
    );
    expect($shipResult->success)->toBeTrue();
});

it('writes one structured decision log without PII on autoShip and none on prepareRates', function (): void {
    $this->shipment->update([
        'address1' => '742 Evergreen Terrace',
        'postal_code' => '97477',
    ]);
    registerGuardrailAdapter([guardrailRate($this->ground, 8.00)]);
    ShippingRule::factory()->priceLimit(40)->create(['name' => 'Max $40']);

    $log = Log::spy();
    app(PackageShippingWorkflow::class)->prepareRates($this->package);

    $log->shouldNotHaveReceived('info', fn (string $message): bool => $message === 'Shipping automation decided');

    $lines = [];
    app(PackageShippingWorkflow::class)->autoShip($this->package, new PackageAutoShippingRequest(cleanupOnFailure: false));

    $log->shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) use (&$lines): bool {
        if ($message === 'Shipping automation decided') {
            $lines[] = $context;
        }

        return true;
    });

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['outcome'])->toBe('rate')
        ->and(json_encode($lines[0]))->not->toContain('Evergreen')
        ->and(json_encode($lines[0]))->not->toContain('97477');
});
