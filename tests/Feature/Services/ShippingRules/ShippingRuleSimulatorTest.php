<?php

use App\DataTransferObjects\Shipping\HypotheticalPackageInput;
use App\DataTransferObjects\Shipping\ShippingRuleSimulationResult;
use App\DataTransferObjects\Shipping\SimulatedSpecialService;
use App\Enums\AmazonOrderProgram;
use App\Enums\CarrierPackaging;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\ShipmentStatus;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\SpecialServiceMode;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\ExchangeRate;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\SourceServiceMapping;
use App\Models\SpecialService;
use App\Services\Carriers\CarrierRegistry;
use App\Services\RuleEvaluator;
use App\Services\ShippingRules\ShippingRuleSimulator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Location::factory()->create(['country' => 'US', 'is_default' => true]);

    $this->usps = Carrier::factory()->usps()->create(['active' => true]);
    $this->ups = Carrier::factory()->ups()->create(['active' => true]);
    $this->fedex = Carrier::factory()->fedex()->create(['active' => true]);

    $this->uspsGround = CarrierService::factory()->uspsGroundAdvantage()->create([
        'carrier_id' => $this->usps->id,
        'can_ship_to_po_boxes' => true,
        'can_ship_to_military_addresses' => true,
    ]);
    $this->uspsPriority = CarrierService::factory()->uspsPriority()->create([
        'carrier_id' => $this->usps->id,
        'can_ship_to_po_boxes' => true,
        'can_ship_to_military_addresses' => true,
    ]);
    $this->upsGround = CarrierService::factory()->upsGround()->create([
        'carrier_id' => $this->ups->id,
        'can_ship_to_po_boxes' => false,
        'can_ship_to_military_addresses' => false,
    ]);
    $this->fedexGround = CarrierService::factory()->fedexGround()->create([
        'carrier_id' => $this->fedex->id,
        'can_ship_to_po_boxes' => false,
        'can_ship_to_military_addresses' => false,
    ]);

    $this->method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $this->method->carrierServices()->attach([$this->uspsGround->id, $this->upsGround->id]);

    $this->signature = SpecialService::query()->updateOrCreate(
        ['code' => 'signature_required'],
        [
            'name' => 'Signature Required',
            'description' => 'Signature Required',
            'scope' => 'package',
            'category' => 'delivery',
            'active' => true,
        ],
    );
    $this->declaredValue = SpecialService::query()->updateOrCreate(
        ['code' => 'declared_value'],
        [
            'name' => 'Declared Value',
            'description' => 'Declared Value',
            'scope' => 'package',
            'category' => 'delivery',
            'requires_value' => true,
            'active' => true,
        ],
    );
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

it('simulates an existing open Shipment matching RuleEvaluator::planFor() with Package Draft weight and computed USD declared value', function (): void {
    $heavyRule = ShippingRule::factory()
        ->require([$this->upsGround])
        ->forMethods($this->method)
        ->priority(1)
        ->withConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]],
        ])
        ->create(['name' => 'Heavy UPS']);

    $insuranceRule = ShippingRule::factory()
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->addSpecialService($this->signature, SpecialServiceMode::Required)
        ->withConditions([
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 250]],
        ])
        ->create(['name' => 'High-Value Protection']);

    $shipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
        'value' => 325.50,
        'currency' => 'USD',
    ]);

    // Product weight is only 2 lbs, so only the Package Draft's 12 lb weight matches Heavy UPS.
    $product = Product::factory()->create(['weight' => 2.0]);
    $shipmentItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'value' => 325.50,
    ]);

    $draft = Package::factory()->for($shipment)->create([
        'weight' => 12.0,
        'status' => PackageStatus::Unshipped,
    ]);
    $draft->packageItems()->create([
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $expectedPlan = app(RuleEvaluator::class)->planFor($shipment, $draft);
    $result = app(ShippingRuleSimulator::class)->simulateShipment($shipment);

    expect($result->isHypothetical)->toBeFalse()
        ->and($result->packageDraft?->id)->toBe($draft->id)
        ->and($result->plan)->toEqual($expectedPlan)
        ->and($result->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_READY)
        ->and($result->routingChain)->toHaveCount(1)
        ->and($result->routingChain[0]['ruleId'])->toBe($heavyRule->id)
        ->and($result->routingChain[0]['required'])->toBeTrue()
        ->and($result->specialServices)->toHaveCount(2);

    $declared = collect($result->specialServices)->firstWhere('code', 'declared_value');
    $signature = collect($result->specialServices)->firstWhere('code', 'signature_required');

    expect($declared)->not->toBeNull()
        ->and($declared->ruleId)->toBe($insuranceRule->id)
        ->and($declared->declaredValueUsd)->toBe(325.50)
        ->and($declared->declaredValueNote)->toBe('$325.50 USD')
        ->and($signature)->not->toBeNull()
        ->and($signature->mode)->toBe(SpecialServiceMode::Required);
});

it('simulates hypothetical inputs with zero database writes, zero HTTP calls, and safe Declared Value messaging', function (): void {
    Http::fake();

    ShippingRule::factory()
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->withConditions([
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 100]],
        ])
        ->create(['name' => 'Insure Valuable Orders']);

    $writeQueries = [];
    DB::listen(function ($query) use (&$writeQueries): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writeQueries[] = $query->sql;
        }
    });

    $shipmentCountBefore = Shipment::query()->count();
    $packageCountBefore = Package::query()->count();

    $result = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        country: 'US',
        region: 'OH',
        postalCode: '43004',
        addressType: 'residential',
        weight: 3.5,
        orderValue: 450.00,
        itemCount: 2,
    ));

    expect($writeQueries)->toBe([])
        ->and(Shipment::query()->count())->toBe($shipmentCountBefore)
        ->and(Package::query()->count())->toBe($packageCountBefore)
        ->and($result->isHypothetical)->toBeTrue()
        ->and($result->specialServices)->toHaveCount(1)
        ->and($result->specialServices[0]->code)->toBe('declared_value')
        ->and($result->specialServices[0]->declaredValueUsd)->toBeNull()
        ->and($result->specialServices[0]->declaredValueNote)->toBe(SimulatedSpecialService::HYPOTHETICAL_DECLARED_VALUE_NOTE);

    Http::assertNothingSent();
});

it('accurately reports holds, blocks, price caps, priority-ordered Prefer/Require chain, stacked Also rate-shop, and non-matching trace', function (): void {
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac', 'active' => true]);
    $channel = Channel::factory()->create(['name' => 'Shopify Store']);

    ShippingRule::factory()
        ->holdForPerson()
        ->withConditions([
            ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'international']],
        ])
        ->create(['name' => 'Hold International']);

    ShippingRule::factory()
        ->blockForEveryone(carriers: [$onTrac])
        ->blockForAutomation(services: [$this->upsGround])
        ->priceLimit(40.00)
        ->create(['name' => 'Global Guardrails']);

    ShippingRule::factory()
        ->prefer([$this->uspsPriority])
        ->forMethods($this->method)
        ->priority(1)
        ->withConditions([
            ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']]],
        ])
        ->create(['name' => 'Hawaii Priority']);

    ShippingRule::factory()
        ->require([$this->fedexGround])
        ->forMethods($this->method)
        ->priority(2)
        ->withConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]],
        ])
        ->create(['name' => 'Heavy FedEx']);

    ShippingRule::factory()
        ->alsoRateShop([$this->fedexGround])
        ->forMethods($this->method)
        ->withConditions([
            ['type' => 'item_count', 'data' => ['operator' => '>=', 'value' => 3]],
        ])
        ->create(['name' => 'Multi-Item Compare']);

    ShippingRule::factory()
        ->holdForPerson()
        ->withConditions([
            ['type' => 'channel', 'data' => ['operator' => 'is', 'channel_id' => $channel->id]],
        ])
        ->create(['name' => 'Shopify Hold']);

    // Domestic HI heavy multi-item order (not Shopify, not international):
    $result = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        country: 'US',
        region: 'HI',
        postalCode: '96813',
        weight: 12.0,
        orderValue: 80.00,
        itemCount: 4,
    ));

    expect($result->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_READY)
        ->and($result->hardBlocks)->toHaveCount(1)
        ->and($result->hardBlocks[0]['ruleName'])->toBe('Global Guardrails')
        ->and($result->hardBlocks[0]['targetSummary'])->toBe('OnTrac')
        ->and($result->automationBlocks)->toHaveCount(1)
        ->and($result->automationBlocks[0]['targetSummary'])->toContain('UPS Ground')
        ->and($result->priceCaps)->toHaveCount(1)
        ->and($result->priceCaps[0]['amount'])->toBe(40.0)
        ->and($result->priceCaps[0]['targetSummary'])->toBe('Any rate')
        ->and($result->routingChain)->toHaveCount(2)
        ->and($result->routingChain[0]['ruleName'])->toBe('Hawaii Priority')
        ->and($result->routingChain[0]['required'])->toBeFalse()
        ->and($result->routingChain[0]['fallbackBehavior'])->toContain('Fall through')
        ->and($result->routingChain[1]['ruleName'])->toBe('Heavy FedEx')
        ->and($result->routingChain[1]['required'])->toBeTrue()
        ->and($result->routingChain[1]['fallbackBehavior'])->toContain('Hold')
        ->and($result->alsoRateShopRules)->toHaveCount(1)
        ->and($result->alsoRateShopRules[0]['ruleName'])->toBe('Multi-Item Compare');

    // Candidate services include defaults + rule-introduced USPS Priority and FedEx Ground.
    $candidatesById = collect($result->candidateServices)->keyBy('carrierServiceId');
    expect($candidatesById->has($this->uspsGround->id))->toBeTrue()
        ->and($candidatesById->get($this->uspsGround->id)->isMethodDefault)->toBeTrue()
        ->and($candidatesById->has($this->uspsPriority->id))->toBeTrue()
        ->and($candidatesById->get($this->uspsPriority->id)->isMethodDefault)->toBeFalse()
        ->and($candidatesById->get($this->uspsPriority->id)->addedByRuleNames)->toBe(['Hawaii Priority'])
        ->and($candidatesById->has($this->fedexGround->id))->toBeTrue()
        ->and($candidatesById->get($this->fedexGround->id)->addedByRuleNames)->toEqualCanonicalizing(['Heavy FedEx', 'Multi-Item Compare']);

    // Trace records deciding condition for non-matching rules.
    $traceByName = collect($result->trace)->keyBy('ruleName');
    expect($traceByName->get('Hold International')['outcome'])->toBe('not_matched')
        ->and($traceByName->get('Hold International')['conditionLabel'])->toBe('Destination')
        ->and($traceByName->get('Shopify Hold')['outcome'])->toBe('not_matched')
        ->and($traceByName->get('Shopify Hold')['conditionLabel'])->toBe('Sales Channel');

    // Switching to international triggers Hold International.
    $intlResult = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        country: 'CA',
        region: 'ON',
        postalCode: 'M5V 3L9',
        weight: 2.0,
        orderValue: 80.00,
        itemCount: 1,
    ));

    expect($intlResult->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_HELD)
        ->and($intlResult->automationStatusLabel)->toBe('Held by Hold International');
});

it('reports unreadable rules as declined', function (): void {
    ShippingRule::factory()
        ->withoutActions()
        ->create(['name' => 'Broken Rule']);

    $result = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
    ));

    expect($result->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_DECLINED_UNREADABLE)
        ->and($result->automationStatusLabel)->toContain('Broken Rule')
        ->and($result->trace)->toHaveCount(1)
        ->and($result->trace[0]['outcome'])->toBe('unreadable');
});

it('filters candidate services by active status, PO Box and military capability, and allowed postage sources', function (): void {
    $inactiveService = CarrierService::factory()->inactive()->create([
        'carrier_id' => $this->ups->id,
        'name' => 'Inactive UPS',
    ]);
    $this->method->carrierServices()->attach($inactiveService->id);

    // Rule introduces USPS Priority only via Amazon Buy Shipping, while method only allows Direct initially.
    ShippingRule::factory()
        ->alsoRateShop([$this->uspsPriority], soldThrough: ShippingRuleSoldThrough::Amazon)
        ->forMethods($this->method)
        ->create(['name' => 'Amazon Priority Only']);

    // PO Box destination filters out UPS Ground (can_ship_to_po_boxes = false), inactive service, and Amazon-only Priority.
    $poBoxResult = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        country: 'US',
        region: 'OH',
        isPoBox: true,
    ));

    expect(collect($poBoxResult->candidateServices)->pluck('carrierServiceId')->all())
        ->toBe([$this->uspsGround->id])
        ->and($poBoxResult->destinationCapabilityFilters)->toBe(['PO Box']);

    // Military destination (AE) also filters out non-military services.
    $militaryResult = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        country: 'US',
        region: 'AE',
    ));

    expect(collect($militaryResult->candidateServices)->pluck('carrierServiceId')->all())
        ->toBe([$this->uspsGround->id])
        ->and($militaryResult->destinationCapabilityFilters)->toBe(['Military (APO/FPO/DPO)']);

    // Amazon Buy Shipping discovers its own services at quote time — never pinned to catalog services.
    ShippingMethodPostageSource::factory()->amazon()->for($this->method)->create();
    $withAmazonResult = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        country: 'US',
        region: 'OH',
        isPoBox: true,
    ));

    expect(collect($withAmazonResult->candidateServices)->pluck('carrierServiceId')->all())
        ->toBe([$this->uspsGround->id])
        ->and($withAmazonResult->candidateServices[0]->sourceKinds)->toBe([PostageSourceKind::Direct]);

    $amazonSource = collect($withAmazonResult->allowedPostageSources)->firstWhere('kind', PostageSourceKind::Amazon);
    expect($amazonSource)->not->toBeNull()
        ->and($amazonSource['activeForOrder'])->toBeNull()
        ->and($amazonSource['note'])->toContain('Only for orders from a postage-selling Amazon connection');

    // Shopify-only method in hypothetical mode includes mapped services labeled as Shopify-orders-only.
    $shopifyMethod = ShippingMethod::factory()->create(['name' => 'Shopify Only']);
    $shopifyMethod->postageSources()->delete();
    ShippingMethodPostageSource::factory()->shopify()->for($shopifyMethod)->create();
    $shopifyMethod->carrierServices()->attach([$this->uspsGround->id, $this->upsGround->id]);

    SourceServiceMapping::factory()->create([
        'source_kind' => PostageSourceKind::Shopify,
        'carrier_service_id' => $this->uspsGround->id,
        'external_service_id' => 'USPS_GROUND_ADVANTAGE',
    ]);

    $shopifyResult = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $shopifyMethod->id,
        country: 'US',
        region: 'OH',
    ));

    expect(collect($shopifyResult->candidateServices)->pluck('carrierServiceId')->all())
        ->toBe([$this->uspsGround->id])
        ->and($shopifyResult->candidateServices[0]->sourceKinds)->toBe([PostageSourceKind::Shopify])
        ->and($shopifyResult->candidateServices[0]->sourceLabels())->toBe(['Shopify Shipping (Shopify orders only)']);
});

it('respects the Shipment originating connection for channel postage sources in real-Shipment mode', function (): void {
    ShippingMethodPostageSource::factory()->amazon()->for($this->method)->create();
    ShippingMethodPostageSource::factory()->shopify()->for($this->method)->create();

    SourceServiceMapping::factory()->create([
        'source_kind' => PostageSourceKind::Shopify,
        'carrier_service_id' => $this->uspsGround->id,
        'external_service_id' => 'USPS_GROUND_ADVANTAGE',
    ]);

    // 1. Database-imported order: neither Amazon Buy Shipping nor Shopify will be asked.
    $dbSource = DataSource::factory()->create();
    $dbShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'data_source_id' => $dbSource->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
    ]);

    $dbResult = app(ShippingRuleSimulator::class)->simulateShipment($dbShipment);
    $dbSourcesByKind = collect($dbResult->allowedPostageSources)->keyBy(fn (array $s): string => $s['kind']->value);

    expect($dbSourcesByKind->get(PostageSourceKind::Direct->value)['activeForOrder'])->toBeTrue()
        ->and($dbSourcesByKind->get(PostageSourceKind::Amazon->value)['activeForOrder'])->toBeFalse()
        ->and($dbSourcesByKind->get(PostageSourceKind::Shopify->value)['activeForOrder'])->toBeFalse();

    foreach ($dbResult->candidateServices as $candidate) {
        expect($candidate->sourceKinds)->toBe([PostageSourceKind::Direct]);
    }

    // 2. Shopify order from a postage-selling Shopify connection: Shopify-mapped services include Shopify badge.
    $shopifySource = DataSource::factory()->shopify()->sellingPostage()->create();
    $shopifyShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'data_source_id' => $shopifySource->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
    ]);

    $shopifyResult = app(ShippingRuleSimulator::class)->simulateShipment($shopifyShipment);
    $shopifySourcesByKind = collect($shopifyResult->allowedPostageSources)->keyBy(fn (array $s): string => $s['kind']->value);
    $uspsGroundCandidate = collect($shopifyResult->candidateServices)->firstWhere('carrierServiceId', $this->uspsGround->id);

    expect($shopifySourcesByKind->get(PostageSourceKind::Shopify->value)['activeForOrder'])->toBeTrue()
        ->and($shopifySourcesByKind->get(PostageSourceKind::Amazon->value)['activeForOrder'])->toBeFalse()
        ->and($uspsGroundCandidate->sourceKinds)->toBe([PostageSourceKind::Direct, PostageSourceKind::Shopify])
        ->and($uspsGroundCandidate->sourceLabels())->toBe(['Direct', 'Shopify Shipping']);

    // 3. Amazon order from a postage-selling Amazon connection: Amazon is active with dynamic discovery note,
    //    never pinned to individual catalog services, and off-Amazon Amazon Shipping is excluded from direct services.
    $amazonCarrier = Carrier::factory()->create(['name' => Carrier::AMAZON_SHIPPING, 'active' => true]);
    $amazonGround = CarrierService::factory()->create([
        'carrier_id' => $amazonCarrier->id,
        'name' => 'Amazon Shipping Ground',
        'service_code' => 'AMZN_GROUND',
        'active' => true,
    ]);
    $this->method->carrierServices()->attach($amazonGround->id);

    $amazonSource = DataSource::factory()->amazon()->sellingPostage()->create();
    $amazonShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'data_source_id' => $amazonSource->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
    ]);

    $amazonResult = app(ShippingRuleSimulator::class)->simulateShipment($amazonShipment);
    $amazonSourcesByKind = collect($amazonResult->allowedPostageSources)->keyBy(fn (array $s): string => $s['kind']->value);

    expect($amazonSourcesByKind->get(PostageSourceKind::Amazon->value)['activeForOrder'])->toBeTrue()
        ->and($amazonSourcesByKind->get(PostageSourceKind::Amazon->value)['note'])->toContain('discovers available services at quote time')
        ->and($amazonSourcesByKind->get(PostageSourceKind::Shopify->value)['activeForOrder'])->toBeFalse()
        ->and(collect($amazonResult->candidateServices)->pluck('carrierServiceId')->all())->not->toContain($amazonGround->id);

    foreach ($amazonResult->candidateServices as $candidate) {
        expect($candidate->sourceKinds)->not->toContain(PostageSourceKind::Amazon);
    }

    // 4. Amazon connection that does NOT sell postage: Amazon Buy Shipping is not asked.
    $noPostageAmazon = DataSource::factory()->amazon()->sellingPostage(false)->create();
    $noPostageShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'data_source_id' => $noPostageAmazon->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
    ]);

    $noPostageResult = app(ShippingRuleSimulator::class)->simulateShipment($noPostageShipment);
    $noPostageSources = collect($noPostageResult->allowedPostageSources)->keyBy(fn (array $s): string => $s['kind']->value);

    expect($noPostageSources->get(PostageSourceKind::Amazon->value)['activeForOrder'])->toBeFalse();
});

it('lists an Amazon Shipping service only when an Amazon connection is scoped to sell it to the order', function (): void {
    $amazonCarrier = Carrier::factory()->create(['name' => Carrier::AMAZON_SHIPPING, 'active' => true]);
    $amazonGround = CarrierService::factory()->create([
        'carrier_id' => $amazonCarrier->id,
        'name' => 'Amazon Shipping Ground',
        'service_code' => 'AMZN_GROUND',
        'active' => true,
    ]);
    $this->method->carrierServices()->attach($amazonGround->id);

    $shipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'data_source_id' => DataSource::factory()->create()->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
    ]);
    $hypothetical = new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        country: 'US',
        region: 'OH',
    );
    $simulator = app(ShippingRuleSimulator::class);
    $candidateIds = fn (ShippingRuleSimulationResult $result): array => collect($result->candidateServices)
        ->pluck('carrierServiceId')
        ->all();

    // No Amazon connection is scoped to sell Amazon Shipping: live quoting would not ask for it.
    expect($candidateIds($simulator->simulateShipment($shipment)))->not->toContain($amazonGround->id)
        ->and($candidateIds($simulator->simulateHypothetical($hypothetical)))->not->toContain($amazonGround->id);

    $connection = DataSource::factory()->offeringOffAmazonShipping()->unassigned()->create();
    expect($connection->ensureDefaultOffAmazonShippingScope())->toBeTrue();

    $realCandidate = collect($simulator->simulateShipment($shipment->fresh())->candidateServices)
        ->firstWhere('carrierServiceId', $amazonGround->id);
    $hypotheticalCandidate = collect($simulator->simulateHypothetical($hypothetical)->candidateServices)
        ->firstWhere('carrierServiceId', $amazonGround->id);

    expect($realCandidate)->not->toBeNull()
        ->and($realCandidate->sourceLabels())->toBe(['Direct'])
        ->and($hypotheticalCandidate)->not->toBeNull()
        ->and($hypotheticalCandidate->sourceLabels())->toBe(['Direct (non-Amazon orders only)']);
});

it('never writes customs_rate_date to the database when previewing non-USD declared value on a real Shipment', function (): void {
    ExchangeRate::query()->create([
        'rate_date' => now()->subDay()->toDateString(),
        'currency' => 'USD',
        'rate' => 1.10,
    ]);

    ShippingRule::factory()
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->create(['name' => 'Always Insure']);

    $shipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
        'value' => 100.00,
        'currency' => 'EUR',
        'customs_rate_date' => null,
    ]);

    Package::factory()->for($shipment)->create([
        'weight' => 2.0,
        'status' => PackageStatus::Unshipped,
    ]);

    $writeQueries = [];
    DB::listen(function ($query) use (&$writeQueries): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writeQueries[] = $query->sql;
        }
    });

    $result = app(ShippingRuleSimulator::class)->simulateShipment($shipment);

    expect($writeQueries)->toBe([])
        ->and($shipment->fresh()->customs_rate_date)->toBeNull()
        ->and($result->specialServices)->toHaveCount(1)
        ->and($result->specialServices[0]->declaredValueUsd)->toBe(110.0)
        ->and($result->specialServices[0]->declaredValueNote)->toBe('$110.00 USD');
});

it('evaluates multi-client scope and Amazon program conditions on hypothetical inputs', function (): void {
    config()->set('features.multi_client_enabled', true);
    $client = Client::factory()->create(['name' => 'Acme Co']);

    ShippingRule::factory()
        ->holdForPerson()
        ->forClients($client)
        ->withConditions([
            ['type' => 'amazon_program', 'data' => ['program' => AmazonOrderProgram::Prime->value]],
        ])
        ->create(['name' => 'Acme Prime Hold']);

    $matched = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        clientId: $client->id,
        amazonPrograms: [AmazonOrderProgram::Prime],
    ));

    expect($matched->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_HELD)
        ->and($matched->automationStatusLabel)->toBe('Held by Acme Prime Hold');

    $unmatchedClient = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        clientId: null,
        amazonPrograms: [AmazonOrderProgram::Prime],
    ));

    expect($unmatchedClient->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_READY)
        ->and($unmatchedClient->trace)->toBe([]);
});

it('simulates effective weight and DIM excess on hypothetical dimensions with zero database writes', function (): void {
    ShippingRule::factory()
        ->holdForPerson()
        ->withConditions([
            ['type' => 'dim_excess', 'data' => ['operator' => '>=', 'value' => 5]],
        ])
        ->create(['name' => 'Hold Oversized Box']);

    ShippingRule::factory()
        ->alsoRateShop([$this->fedexGround])
        ->forMethods($this->method)
        ->withConditions([
            ['type' => 'effective_weight', 'data' => ['operator' => '>=', 'value' => 10]],
        ])
        ->create(['name' => 'Bulky Compare FedEx']);

    $writeQueries = [];
    DB::listen(function ($query) use (&$writeQueries): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writeQueries[] = $query->sql;
        }
    });

    // 1.5 lb actual in 16 × 12 × 10 box → 14 lb DIM, 14 lb effective, +12 lb excess
    $oversized = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        weight: 1.5,
        length: 16,
        width: 12,
        height: 10,
    ));

    expect($writeQueries)->toBe([])
        ->and($oversized->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_HELD)
        ->and($oversized->automationStatusLabel)->toBe('Held by Hold Oversized Box')
        ->and($oversized->alsoRateShopRules)->toHaveCount(1)
        ->and($oversized->alsoRateShopRules[0]['ruleName'])->toBe('Bulky Compare FedEx')
        ->and($oversized->contextSummary['Dimensions'])->toBe('16 × 12 × 10 in (14 lb DIM ÷139)')
        ->and($oversized->contextSummary['Effective weight'])->toBe('14 lbs (+12 lb DIM excess)');

    // Without dimensions, DIM excess does not match (and does not decline as unreadable)
    $noDims = app(ShippingRuleSimulator::class)->simulateHypothetical(new HypotheticalPackageInput(
        shippingMethodId: $this->method->id,
        weight: 1.5,
    ));

    expect($noDims->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_READY)
        ->and($noDims->alsoRateShopRules)->toBe([])
        ->and($noDims->contextSummary)->not->toHaveKey('Dimensions');
});

it('simulates open Shipments with flat-rate Package Drafts and without Package Drafts cleanly under DIM rules', function (): void {
    ShippingRule::factory()
        ->holdForPerson()
        ->withConditions([
            ['type' => 'dim_excess', 'data' => ['operator' => '>=', 'value' => 5]],
        ])
        ->create(['name' => 'Hold Oversized Box']);

    $unpackedShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
    ]);

    $unpackedResult = app(ShippingRuleSimulator::class)->simulateShipment($unpackedShipment);

    expect($unpackedResult->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_READY)
        ->and($unpackedResult->plan->hasUnreadableRules())->toBeFalse();

    $flatRateBox = BoxSize::factory()->create([
        'length' => 14,
        'width' => 12,
        'height' => 6,
        'carrier_packaging' => CarrierPackaging::UspsMediumFlatRateBox,
    ]);

    Package::factory()->for($unpackedShipment)->create([
        'box_size_id' => $flatRateBox->id,
        'weight' => 1.5,
        'length' => 14,
        'width' => 12,
        'height' => 6,
        'status' => PackageStatus::Unshipped,
    ]);

    $flatRateResult = app(ShippingRuleSimulator::class)->simulateShipment($unpackedShipment->fresh());

    expect($flatRateResult->automationStatus)->toBe(ShippingRuleSimulationResult::STATUS_READY)
        ->and($flatRateResult->contextSummary['Dimensions'])->toBe('14 × 12 × 6 in (flat rate)');
});
