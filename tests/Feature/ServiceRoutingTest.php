<?php

use App\Contracts\BlindPurchaseSource;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\LimitsAddressFieldLengths;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PostageSources\ObservedServiceIdentity;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\AddressFieldTooLong;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\LabelBatchItemStatus;
use App\Enums\OtdrProtectedOrders;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\PreferFallback;
use App\Enums\RuleTraceEffect;
use App\Enums\ServiceCapability;
use App\Enums\ShipmentStatus;
use App\Enums\ShippingRuleSoldThrough;
use App\Jobs\GenerateLabelJob;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\LabelBatch;
use App\Models\LabelBatchItem;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\SourceServiceMapping;
use App\Models\User;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PackageShipping\UnattendedRateSelector;
use App\Services\RuleEvaluator;
use App\Services\ShippingRateService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

function routingRate(
    CarrierService $service,
    float $price,
    ?string $deliveryDate = null,
    ?ObservedServiceIdentity $observedService = null,
    ?bool $otdrProtected = null,
): RateResponse {
    return new RateResponse(
        carrier: $service->carrier->name,
        serviceCode: $service->service_code,
        serviceName: $service->name,
        price: $price,
        deliveryDate: $deliveryDate,
        metadata: $otdrProtected === null ? [] : ['benefits' => [
            'includedBenefits' => $otdrProtected ? ['OTDR_PROTECTED'] : [],
            'excludedBenefits' => $otdrProtected ? [] : [['benefit' => 'OTDR_PROTECTED', 'reasonCodes' => ['LATE_DELIVERY']]],
        ]],
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
        observedService: $observedService,
    );
}

/**
 * Register a direct adapter that records which service codes were requested
 * and returns only rates for requested service codes (unless `$returnAll` is true).
 *
 * @param  list<RateResponse>  $rates
 * @param  array<int, list<string>>  $quotedServiceCodes  Populated with each call's serviceCodes
 */
function registerRoutingDirectAdapter(
    string $carrierName,
    array $rates,
    array &$quotedServiceCodes = [],
    bool $returnAll = false,
    ?int $maxStreetLength = null,
): void {
    $interfaces = $maxStreetLength === null
        ? [DirectCarrierAdapter::class]
        : [DirectCarrierAdapter::class, LimitsAddressFieldLengths::class];

    $adapter = Mockery::mock(...$interfaces);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $adapter->shouldReceive('getCarrierName')->andReturn($carrierName);
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();

    if ($maxStreetLength !== null) {
        $adapter->shouldReceive('addressFieldTooLong')->andReturnUsing(
            function (AddressData $origin, AddressData $destination) use ($carrierName, $maxStreetLength): ?AddressFieldTooLong {
                if (strlen($destination->streetAddress) > $maxStreetLength) {
                    return new AddressFieldTooLong(
                        carrier: $carrierName,
                        isShipFrom: false,
                        field: 'street line 1',
                        length: strlen($destination->streetAddress),
                        limit: $maxStreetLength,
                    );
                }

                return null;
            }
        );
    }

    $adapter->shouldReceive('getRates')->andReturnUsing(
        function (RateRequest $req, array $serviceCodes) use ($rates, &$quotedServiceCodes, $returnAll) {
            $quotedServiceCodes[] = $serviceCodes;

            if ($returnAll) {
                return collect($rates);
            }

            return collect($rates)->filter(fn (RateResponse $r): bool => in_array($r->serviceCode, $serviceCodes, true))->values();
        }
    );
    $adapter->shouldReceive('createShipment')->andReturnUsing(
        fn (ShipRequest $req): ShipResponse => ShipResponse::success(
            trackingNumber: 'RT-'.uniqid(),
            cost: $req->selectedRate->price ?? 10.00,
            carrier: $req->selectedRate->carrier ?? $carrierName,
            service: $req->selectedRate->serviceName ?? 'Service',
            labelData: base64_encode('label'),
        )
    );

    app(CarrierRegistry::class)->registerInstance($carrierName, $adapter);
}

/**
 * @param  array<string, mixed>  $shipmentAttrs
 * @param  array<string, mixed>  $packageAttrs
 */
function makeRoutingPackage(ShippingMethod $method, array $shipmentAttrs = [], array $packageAttrs = []): Package
{
    $location = Location::query()->first() ?? Location::factory()->default()->create();
    $shipment = Shipment::factory()->create([
        'shipping_method_id' => $method->id,
        'location_id' => $location->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
        'address1' => '123 Main St',
        'city' => 'Columbus',
        'value' => 100.00,
        ...$shipmentAttrs,
    ]);
    $product = Product::factory()->create(['weight' => 2.0]);
    $item = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);
    $package = Package::factory()->for($shipment)->create([
        'location_id' => $location->id,
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => 2.0,
        'height' => 6,
        'width' => 8,
        'length' => 10,
        'status' => PackageStatus::Unshipped,
        ...$packageAttrs,
    ]);
    $package->packageItems()->create([
        'shipment_item_id' => $item->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    return $package->fresh(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod.postageSources']);
}

// --- Rule-introduced quoting & gates ----------------------------------------

it('quotes and buys a rule-introduced service when the rule matches, and does not quote it when it does not match', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $groundAdv = CarrierService::factory()->create([
        'carrier_id' => $usps->id,
        'name' => 'Ground Advantage',
        'service_code' => 'USPS_GROUND_ADVANTAGE',
        'active' => true,
    ]);
    $priority = CarrierService::factory()->create([
        'carrier_id' => $usps->id,
        'name' => 'Priority Mail',
        'service_code' => 'PRIORITY_MAIL',
        'active' => true,
    ]);

    // Method default list has ONLY Ground Advantage (no Priority Mail).
    $method = ShippingMethod::factory()->create(['name' => 'Standard Ground']);
    $method->carrierServices()->attach([$groundAdv->id]);

    ShippingRule::factory()
        ->prefer([$priority])
        ->forMethods($method)
        ->withConditions([[
            'type' => 'destination',
            'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']],
        ]])
        ->create(['name' => 'Hawaii Priority']);

    /** @var array<int, list<string>> $quotedCodes */
    $quotedCodes = [];
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 6.00),
        routingRate($priority, 11.00),
    ], $quotedCodes);

    // Matching Hawaii package -> Priority Mail IS quoted and bought.
    $hawaii = makeRoutingPackage($method, ['state_or_province' => 'HI', 'postal_code' => '96813']);
    $hawaiiResult = app(PackageShippingWorkflow::class)->autoShip($hawaii, new PackageAutoShippingRequest);

    expect($hawaiiResult->success)->toBeTrue()
        ->and($hawaiiResult->selectedRate?->serviceCode)->toBe('PRIORITY_MAIL')
        ->and($quotedCodes[0])->toEqualCanonicalizing(['USPS_GROUND_ADVANTAGE', 'PRIORITY_MAIL']);

    // Non-matching Ohio package -> Priority Mail is NOT quoted; Ground Advantage is bought.
    /** @var array<int, list<string>> $quotedCodes */
    $quotedCodes = [];
    $ohio = makeRoutingPackage($method, ['state_or_province' => 'OH', 'postal_code' => '43004']);
    $ohioResult = app(PackageShippingWorkflow::class)->autoShip($ohio, new PackageAutoShippingRequest);

    expect($ohioResult->success)->toBeTrue()
        ->and($ohioResult->selectedRate?->serviceCode)->toBe('USPS_GROUND_ADVANTAGE')
        ->and($quotedCodes[0])->toBe(['USPS_GROUND_ADVANTAGE']);
});

it('enforces PO Box, military, inactive service, inactive carrier, address length, and postage-source consent on rule-introduced services', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $ups = Carrier::factory()->create(['name' => Carrier::UPS, 'active' => true]);
    $fedex = Carrier::factory()->create(['name' => Carrier::FEDEX, 'active' => false]);

    $groundAdv = CarrierService::factory()->create([
        'carrier_id' => $usps->id,
        'name' => 'Ground Advantage',
        'service_code' => 'USPS_GROUND_ADVANTAGE',
        'can_ship_to_po_boxes' => true,
        'can_ship_to_military_addresses' => true,
        'active' => true,
    ]);
    $upsGround = CarrierService::factory()->create([
        'carrier_id' => $ups->id,
        'name' => 'Ground',
        'service_code' => '03',
        'can_ship_to_po_boxes' => false,
        'can_ship_to_military_addresses' => false,
        'active' => true,
    ]);
    $inactiveService = CarrierService::factory()->create([
        'carrier_id' => $ups->id,
        'name' => 'Inactive Air',
        'service_code' => '01',
        'active' => false,
    ]);
    $inactiveCarrierService = CarrierService::factory()->create([
        'carrier_id' => $fedex->id,
        'name' => 'FedEx Ground',
        'service_code' => 'FEDEX_GROUND',
        'active' => true,
    ]);

    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $method->carrierServices()->attach([$groundAdv->id]);

    // Prefer UPS Ground, Inactive Air, and FedEx Ground (inactive carrier).
    ShippingRule::factory()
        ->prefer([$upsGround, $inactiveService, $inactiveCarrierService])
        ->forMethods($method)
        ->create(['name' => 'Prefer extra services']);

    $uspsQuoted = [];
    $upsQuoted = [];
    registerRoutingDirectAdapter(Carrier::USPS, [routingRate($groundAdv, 7.00)], $uspsQuoted);
    registerRoutingDirectAdapter(Carrier::UPS, [
        routingRate($upsGround, 9.00),
        routingRate($inactiveService, 5.00),
    ], $upsQuoted, maxStreetLength: 35);

    // 1. PO Box: UPS Ground (can_ship_to_po_boxes = false) is NOT quoted; falls back to USPS Ground Advantage.
    $poBox = makeRoutingPackage($method, ['address1' => 'PO Box 42']);
    $poRes = app(PackageShippingWorkflow::class)->autoShip($poBox, new PackageAutoShippingRequest);
    expect($poRes->success)->toBeTrue()
        ->and($poRes->selectedRate?->serviceCode)->toBe('USPS_GROUND_ADVANTAGE')
        ->and($upsQuoted)->toBeEmpty();

    // 2. Military (APO/AE): UPS Ground (can_ship_to_military_addresses = false) is NOT quoted.
    $military = makeRoutingPackage($method, ['city' => 'APO', 'state_or_province' => 'AE', 'postal_code' => '09001']);
    $milRes = app(PackageShippingWorkflow::class)->autoShip($military, new PackageAutoShippingRequest);
    expect($milRes->success)->toBeTrue()
        ->and($milRes->selectedRate?->serviceCode)->toBe('USPS_GROUND_ADVANTAGE')
        ->and($upsQuoted)->toBeEmpty();

    // 3. Normal street address: UPS Ground IS quoted and bought; inactive service & inactive carrier are NOT quoted.
    $normal = makeRoutingPackage($method, ['address1' => '100 Normal Ave']);
    $normRes = app(PackageShippingWorkflow::class)->autoShip($normal, new PackageAutoShippingRequest);
    expect($normRes->success)->toBeTrue($normRes->title.': '.$normRes->message)
        ->and($normRes->selectedRate?->serviceCode)->toBe('03')
        ->and($upsQuoted[0])->toBe(['03']);

    // 4. Address-length limit: >35 chars excludes UPS -> falls back to USPS Ground Advantage.
    $upsQuoted = [];
    $longAddr = makeRoutingPackage($method, ['address1' => str_repeat('A', 40)]);
    $longRes = app(PackageShippingWorkflow::class)->autoShip($longAddr, new PackageAutoShippingRequest);
    expect($longRes->success)->toBeTrue()
        ->and($longRes->selectedRate?->serviceCode)->toBe('USPS_GROUND_ADVANTAGE')
        ->and($upsQuoted)->toBeEmpty();

    // 5. Method postage-source consent: removing `direct` row prevents direct quoting even when rule matches.
    $method->postageSources()->delete();
    $upsQuoted = [];
    $uspsQuoted = [];
    $noDirect = makeRoutingPackage($method);
    $plan = app(RuleEvaluator::class)->planFor($noDirect->shipment, $noDirect);
    $rates = app(ShippingRateService::class)->getShippingRates($noDirect->id, $plan);
    expect($rates)->toBeEmpty()
        ->and($upsQuoted)->toBeEmpty()
        ->and($uspsQuoted)->toBeEmpty();
});

// --- Priority fall-through & Require holds ----------------------------------

it('falls through from a broad Prefer rule to a lower-priority narrow Require rule when Prefer has no on-time target', function (): void {
    $carrier = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $groundAdv = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Ground Advantage', 'service_code' => 'USPS_GROUND_ADVANTAGE', 'active' => true]);
    $priority = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Priority Mail', 'service_code' => 'PRIORITY_MAIL', 'active' => true]);
    $express = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Priority Express', 'service_code' => 'PRIORITY_MAIL_EXPRESS', 'active' => true]);

    $method = ShippingMethod::factory()->create(['name' => 'Ground', 'excludes_late_rates' => false]);
    $method->carrierServices()->attach([$groundAdv->id]);

    // Priority 1: broad Prefer Priority Mail (Hawaii)
    ShippingRule::factory()
        ->prefer([$priority])
        ->forMethods($method)
        ->priority(1)
        ->withConditions([[
            'type' => 'destination',
            'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']],
        ]])
        ->create(['name' => 'Hawaii Priority']);

    // Priority 2: narrow Require Priority Express (>= 10 lbs)
    ShippingRule::factory()
        ->require([$express])
        ->forMethods($method)
        ->priority(2)
        ->withConditions([['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]]])
        ->create(['name' => 'Heavy Require Express']);

    $deadline = Carbon::today()->addDays(2);
    $onTimeDate = $deadline->toDateString();
    $lateDate = $deadline->copy()->addDays(3)->toDateString();

    // Case A: Priority is LATE, Express is ON-TIME -> Prefer falls through to Require, which buys Express!
    $quoted = [];
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 5.00, $onTimeDate),
        routingRate($priority, 10.00, $lateDate),
        routingRate($express, 25.00, $onTimeDate),
    ], $quoted);

    $pkgA = makeRoutingPackage($method, ['state_or_province' => 'HI', 'deliver_by' => $deadline], ['weight' => 12.0]);
    $selectionA = app(UnattendedRateSelector::class)->select($pkgA);

    expect($selectionA->rate?->serviceCode)->toBe('PRIORITY_MAIL_EXPRESS');
    $entriesA = collect($selectionA->trace->entries)->keyBy('ruleName');
    expect($entriesA['Hawaii Priority']->effect)->toBe(RuleTraceEffect::Passed)
        ->and($entriesA['Hawaii Priority']->fallback)->toBe(PreferFallback::NoneOnTime)
        ->and($entriesA['Hawaii Priority']->summary())->toBe("passed to the next routing rule: none of its targets meets the method's on-time requirement")
        ->and($entriesA['Heavy Require Express']->effect)->toBe(RuleTraceEffect::Preferred);

    // Case B: Priority is LATE AND Express is also LATE -> Prefer falls through to Require, which HOLDS (never falls through to cheap on-time Ground Advantage!).
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 5.00, $onTimeDate),
        routingRate($priority, 10.00, $lateDate),
        routingRate($express, 25.00, $lateDate),
    ], $quoted);

    $pkgB = makeRoutingPackage($method, ['state_or_province' => 'HI', 'deliver_by' => $deadline], ['weight' => 12.0]);
    $resB = app(PackageShippingWorkflow::class)->autoShip($pkgB, new PackageAutoShippingRequest);

    expect($resB->success)->toBeFalse()
        ->and($resB->title)->toBe('Held for a Person')
        ->and($resB->message)->toContain('Heavy Require Express')
        ->and($resB->message)->toContain('on-time');
});

it('walks Prefer -> Prefer -> rate shopping fall-through chain and keeps Prefer-only services out of fallback rate shopping', function (): void {
    $carrier = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $groundAdv = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Ground Advantage', 'service_code' => 'USPS_GROUND_ADVANTAGE', 'active' => true]);
    $priority = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Priority Mail', 'service_code' => 'PRIORITY_MAIL', 'active' => true]);
    $express = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Priority Express', 'service_code' => 'PRIORITY_MAIL_EXPRESS', 'active' => true]);

    $method = ShippingMethod::factory()->create(['name' => 'Ground', 'excludes_late_rates' => false]);
    $method->carrierServices()->attach([$groundAdv->id]);

    ShippingRule::factory()->prefer([$priority])->forMethods($method)->priority(1)->create(['name' => 'First Prefer']);
    ShippingRule::factory()->prefer([$express])->forMethods($method)->priority(2)->create(['name' => 'Second Prefer']);

    $deadline = Carbon::today()->addDays(2);
    $onTime = $deadline->toDateString();
    $late = $deadline->copy()->addDays(2)->toDateString();

    // First Prefer is unavailable, Second Prefer is on-time -> Second Prefer wins.
    $quoted = [];
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 6.00, $onTime),
        routingRate($express, 20.00, $onTime),
    ], $quoted);

    $pkg1 = makeRoutingPackage($method, ['deliver_by' => $deadline]);
    $sel1 = app(UnattendedRateSelector::class)->select($pkg1);
    expect($sel1->rate?->serviceCode)->toBe('PRIORITY_MAIL_EXPRESS');

    // Both Prefer targets are late (Priority even cheaper than Ground Advantage), method allows late rates ->
    // Both Prefer rules fall through to rate shopping, which buys Ground Advantage (method default), NOT late Prefer-only Priority!
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 8.00, $late),
        routingRate($priority, 5.00, $late),
        routingRate($express, 15.00, $late),
    ], $quoted);

    $pkg2 = makeRoutingPackage($method, ['deliver_by' => $deadline]);
    $sel2 = app(UnattendedRateSelector::class)->select($pkg2);

    expect($sel2->rate?->serviceCode)->toBe('USPS_GROUND_ADVANTAGE');
    $entries2 = collect($sel2->trace->entries)->keyBy('ruleName');
    expect($entries2['First Prefer']->effect)->toBe(RuleTraceEffect::Passed)
        ->and($entries2['Second Prefer']->effect)->toBe(RuleTraceEffect::FellBack);
});

it('holds for a person when a Require target is unavailable, late, blocked, or over price cap while packers can still buy on Ship', function (string $scenario): void {
    $carrier = Carrier::factory()->create(['name' => Carrier::UPS, 'active' => true]);
    $ground = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Ground', 'service_code' => '03', 'active' => true]);
    $air = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => '2nd Day Air', 'service_code' => '02', 'active' => true]);

    $method = ShippingMethod::factory()->create(['name' => 'Ground', 'excludes_late_rates' => false]);
    $method->carrierServices()->attach([$ground->id]);

    ShippingRule::factory()->require([$air])->forMethods($method)->priority(1)->create(['name' => 'Require Air']);

    $deadline = Carbon::today()->addDays(2);
    $onTime = $deadline->toDateString();
    $late = $deadline->copy()->addDays(3)->toDateString();

    $rates = match ($scenario) {
        'unavailable' => [routingRate($ground, 8.00, $onTime)],
        'late' => [routingRate($ground, 8.00, $onTime), routingRate($air, 18.00, $late)],
        'blocked' => [routingRate($ground, 8.00, $onTime), routingRate($air, 18.00, $onTime)],
        'over_price_cap' => [routingRate($ground, 8.00, $onTime), routingRate($air, 50.00, $onTime)],
        default => [],
    };

    if ($scenario === 'blocked') {
        ShippingRule::factory()->blockForAutomation(services: [$air])->forMethods($method)->create(['name' => 'No Auto Air']);
    }

    if ($scenario === 'over_price_cap') {
        ShippingRule::factory()->priceLimit(30)->forMethods($method)->create(['name' => 'Cap $30']);
    }

    $quoted = [];
    registerRoutingDirectAdapter(Carrier::UPS, $rates, $quoted);

    $package = makeRoutingPackage($method, ['deliver_by' => $deadline]);
    $result = app(PackageShippingWorkflow::class)->autoShip($package, new PackageAutoShippingRequest);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Held for a Person')
        ->and($result->message)->toContain('Require Air');

    // Packers on Ship still see rates and highlight nothing, with the Hold banner.
    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($options->rateOptions)->not->toBeEmpty()
        ->and($options->selectedRateIndex)->toBeNull()
        ->and($options->automationDecline['title'] ?? null)->toBe('Held for a Person')
        ->and($options->automationDecline['message'] ?? '')->toContain('Require Air');
})->with(['unavailable', 'late', 'blocked', 'over_price_cap']);

// --- Also rate-shop stacking & fallback expansion ---------------------------

it('stacks multiple Also rate-shop rules and expands the fallback pool when Prefer falls through', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $ups = Carrier::factory()->create(['name' => Carrier::UPS, 'active' => true]);
    $fedex = Carrier::factory()->create(['name' => Carrier::FEDEX, 'active' => true]);

    $groundAdv = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Ground Advantage', 'service_code' => 'USPS_GROUND_ADVANTAGE', 'active' => true]);
    $priority = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Priority Mail', 'service_code' => 'PRIORITY_MAIL', 'active' => true]);
    $upsGround = CarrierService::factory()->create(['carrier_id' => $ups->id, 'name' => 'UPS Ground', 'service_code' => '03', 'active' => true]);
    $fedexGround = CarrierService::factory()->create(['carrier_id' => $fedex->id, 'name' => 'FedEx Ground', 'service_code' => 'FEDEX_GROUND', 'active' => true]);

    // Default method list has ONLY Ground Advantage.
    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $method->carrierServices()->attach([$groundAdv->id]);

    // Prefer Priority (which will be late -> falls through)
    ShippingRule::factory()->prefer([$priority])->forMethods($method)->priority(1)->create(['name' => 'Prefer Priority']);
    // Two stacked Also rate-shop rules introducing UPS Ground and FedEx Ground
    ShippingRule::factory()->alsoRateShop([$upsGround])->forMethods($method)->create(['name' => 'Also UPS']);
    ShippingRule::factory()->alsoRateShop([$fedexGround])->forMethods($method)->create(['name' => 'Also FedEx']);

    $deadline = Carbon::today()->addDays(3);
    $onTime = $deadline->toDateString();
    $late = $deadline->copy()->addDays(2)->toDateString();

    $uspsQ = [];
    $upsQ = [];
    $fedexQ = [];
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 12.00, $onTime),
        routingRate($priority, 10.00, $late),
    ], $uspsQ);
    registerRoutingDirectAdapter(Carrier::UPS, [
        routingRate($upsGround, 9.50, $onTime),
    ], $upsQ);
    registerRoutingDirectAdapter(Carrier::FEDEX, [
        routingRate($fedexGround, 8.25, $onTime),
    ], $fedexQ);

    $package = makeRoutingPackage($method, ['deliver_by' => $deadline]);
    $selection = app(UnattendedRateSelector::class)->select($package);

    expect($selection->rate?->serviceCode)->toBe('FEDEX_GROUND')
        ->and($selection->rate?->price)->toBe(8.25);

    $entries = collect($selection->trace->entries)->keyBy('ruleName');
    expect($entries['Prefer Priority']->effect)->toBe(RuleTraceEffect::FellBack)
        ->and($entries['Also UPS']->effect)->toBe(RuleTraceEffect::Compared)
        ->and($entries['Also FedEx']->effect)->toBe(RuleTraceEffect::ComparedBought);
});

// --- Shopify automatic choice & source-terms / price-limit interactions -----

it('supports explicit Shopify automatic choice on Prefer and Require, respecting due-by exemption, price limits, and duties-terms holds', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $groundAdv = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Ground Advantage', 'service_code' => 'USPS_GROUND_ADVANTAGE', 'active' => true]);

    $method = ShippingMethod::factory()->create(['name' => 'Economy', 'excludes_late_rates' => true]);
    $method->carrierServices()->attach([$groundAdv->id]);
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();

    $shopifyConn = createShopifyDataSource();
    $shopifyConn->update(['sells_postage' => true]);

    $shopifyOffer = new BlindPurchaseOffer(
        source: ShopifyAdapter::CARRIER_NAME,
        sourceLabel: ShopifyAdapter::SOURCE_LABEL,
        serviceCode: ShopifyAdapter::AUTO_SERVICE_CODE,
        selectionLabel: "Shopify's choice",
        postageDataSourceId: $shopifyConn->id,
    );

    $shopifyAdapter = Mockery::mock(BlindPurchaseSource::class);
    $shopifyAdapter->shouldReceive('isConfigured')->andReturnTrue();
    $shopifyAdapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $shopifyAdapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $shopifyAdapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $shopifyAdapter->shouldReceive('blindPurchaseOffers')->andReturn(collect([$shopifyOffer]));
    $shopifyAdapter->shouldReceive('createShipment')->andReturn(ShipResponse::success(
        trackingNumber: 'SHP-AUTO-1',
        cost: 0.00,
        carrier: Carrier::USPS,
        service: 'Ground Advantage',
        labelData: base64_encode('label'),
    ));
    app(CarrierRegistry::class)->registerInstance(ShopifyAdapter::CARRIER_NAME, $shopifyAdapter);

    $uspsQ = [];
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 9.00, Carbon::today()->addDay()->toDateString()),
    ], $uspsQ);

    // 1. Prefer Shopify's automatic choice buys it even when a due-by date exists (undated) and without quoting USPS.
    $preferRule = ShippingRule::factory()->preferShopifyAuto()->forMethods($method)->priority(1)->create(['name' => 'Prefer Shopify Auto']);

    $pkg = makeRoutingPackage($method, [
        'data_source_id' => $shopifyConn->id,
        'deliver_by' => Carbon::today()->addDays(2),
    ]);
    $res = app(PackageShippingWorkflow::class)->autoShip($pkg, new PackageAutoShippingRequest);

    expect($res->success)->toBeTrue()
        ->and($uspsQ)->toBeEmpty();

    // 2. Price limit withholds Shopify's automatic choice -> Prefer falls through to Direct USPS!
    $capRule = ShippingRule::factory()->priceLimit(25)->forMethods($method)->create(['name' => 'Cap $25']);
    $pkg2 = makeRoutingPackage($method, [
        'data_source_id' => $shopifyConn->id,
        'deliver_by' => Carbon::today()->addDays(2),
    ]);
    $sel2 = app(UnattendedRateSelector::class)->select($pkg2);

    expect($sel2->blindOffer)->toBeNull()
        ->and($sel2->rate?->serviceCode)->toBe('USPS_GROUND_ADVANTAGE');

    // 3. Require Shopify's automatic choice with Price limit -> stops and holds for a person!
    $preferRule->delete();
    ShippingRule::factory()->requireShopifyAuto()->forMethods($method)->priority(1)->create(['name' => 'Require Shopify Auto']);

    $pkg3 = makeRoutingPackage($method, ['data_source_id' => $shopifyConn->id]);
    $res3 = app(PackageShippingWorkflow::class)->autoShip($pkg3, new PackageAutoShippingRequest);

    expect($res3->success)->toBeFalse()
        ->and($res3->title)->toBe('Held for a Person')
        ->and($res3->message)->toContain('Require Shopify Auto');

    // 4. Remove Price limit, ship to GB (unverified source-decided duties terms) -> Require holds for duties terms!
    $capRule->delete();
    $pkgGb = makeRoutingPackage($method, [
        'data_source_id' => $shopifyConn->id,
        'country' => 'GB',
        'state_or_province' => '',
        'postal_code' => 'SW1A 1AA',
    ]);
    $resGb = app(PackageShippingWorkflow::class)->autoShip($pkgGb, new PackageAutoShippingRequest);

    expect($resGb->success)->toBeFalse()
        ->and($resGb->title)->toBe('Held for a Person')
        ->and($resGb->message)->toContain('Require Shopify Auto')
        ->and($resGb->message)->toContain('duties terms');
});

// --- excludes_late_rates both ways, Amazon OTDR protection, unmapped Amazon --

it('interacts cleanly with excludes_late_rates both ways, Amazon OTDR protection, and unmapped Amazon services', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $groundAdv = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Ground Advantage', 'service_code' => 'USPS_GROUND_ADVANTAGE', 'active' => true]);
    $priority = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Priority Mail', 'service_code' => 'PRIORITY_MAIL', 'active' => true]);

    $amazonConn = DataSource::factory()->amazon()->create(['active' => true, 'sells_postage' => true]);

    // Method with excludes_late_rates = true AND Amazon OTDR required for All orders, allowing Amazon any service.
    $method = ShippingMethod::factory()->create(['name' => 'Protected Ground', 'excludes_late_rates' => true]);
    $method->carrierServices()->attach([$groundAdv->id]);
    ShippingMethodPostageSource::factory()->amazon()->any()->for($method)->create([
        'otdr_protection_orders' => [OtdrProtectedOrders::Other->value],
    ]);

    ShippingRule::factory()->prefer([$priority])->forMethods($method)->priority(1)->create(['name' => 'Prefer Priority']);

    $deadline = Carbon::today()->addDays(2);
    $onTime = $deadline->toDateString();

    // Direct USPS Priority is on-time, NOT OTDR-protected.
    $uspsQ = [];
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($priority, 8.00, $onTime),
        routingRate($groundAdv, 6.00, $onTime),
    ], $uspsQ);

    // Amazon Buy Shipping returns:
    // - Mapped Priority (OTDR-protected, $11) -> Prefer buys this over unprotected direct Priority ($8)!
    // - Unmapped Amazon service (OTDR-protected, $4) -> unroutable by Prefer, would compete only in rate shopping!
    $mappedPriorityObs = new ObservedServiceIdentity(PostageSourceKind::Amazon->value, 'USPS', 'USPS_PTP_PRI');
    $unmappedObs = new ObservedServiceIdentity(PostageSourceKind::Amazon->value, 'AMZN_US', 'AMZN_UNMAPPED_SVC');

    $amazonAdapter = Mockery::mock(DirectCarrierAdapter::class);
    $amazonAdapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $amazonAdapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $amazonAdapter->shouldReceive('isConfigured')->andReturnTrue();
    $amazonAdapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $amazonAdapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $amazonAdapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $amazonAdapter->shouldReceive('getRates')->andReturn(collect([
        routingRate($priority, 11.00, $onTime, observedService: $mappedPriorityObs, otdrProtected: true),
        new RateResponse(
            carrier: 'Amazon Shipping',
            serviceCode: 'AMZN_UNMAPPED_SVC',
            serviceName: 'Mystery',
            price: 4.00,
            deliveryDate: $onTime,
            metadata: ['benefits' => ['includedBenefits' => ['OTDR_PROTECTED'], 'excludedBenefits' => []]],
            carrierServiceId: null,
            carrierId: null,
            observedService: $unmappedObs,
        ),
    ]));
    app(CarrierRegistry::class)->registerInstance(AmazonBuyShippingAdapter::SOURCE_NAME, $amazonAdapter);

    $amazonPkg = makeRoutingPackage($method, [
        'data_source_id' => $amazonConn->id,
        'deliver_by' => $deadline,
    ]);
    $selProtected = app(UnattendedRateSelector::class)->select($amazonPkg);

    // Prefer picks the OTDR-protected mapped Amazon Priority ($11), skipping unprotected direct Priority ($8) and not matching unmapped $4!
    expect($selProtected->rate?->carrierServiceId)->toBe($priority->id)
        ->and($selProtected->rate?->price)->toBe(11.00)
        ->and($selProtected->rate?->observedService?->externalServiceId)->toBe('USPS_PTP_PRI');

    // When Prefer's target has no OTDR-protected offer (only unprotected direct $8), Prefer falls through and the unmapped Amazon service ($4, OTDR-protected) competes and wins under Amazon *any service*!
    $amazonAdapterUnmappedOnly = Mockery::mock(DirectCarrierAdapter::class);
    $amazonAdapterUnmappedOnly->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $amazonAdapterUnmappedOnly->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $amazonAdapterUnmappedOnly->shouldReceive('isConfigured')->andReturnTrue();
    $amazonAdapterUnmappedOnly->shouldReceive('prepareRateRequest')->andReturnNull();
    $amazonAdapterUnmappedOnly->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $amazonAdapterUnmappedOnly->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $amazonAdapterUnmappedOnly->shouldReceive('getRates')->andReturn(collect([
        new RateResponse(
            carrier: 'Amazon Shipping',
            serviceCode: 'AMZN_UNMAPPED_SVC',
            serviceName: 'Mystery',
            price: 4.00,
            deliveryDate: $onTime,
            metadata: ['benefits' => ['includedBenefits' => ['OTDR_PROTECTED'], 'excludedBenefits' => []]],
            carrierServiceId: null,
            carrierId: null,
            observedService: $unmappedObs,
        ),
    ]));
    app(CarrierRegistry::class)->registerInstance(AmazonBuyShippingAdapter::SOURCE_NAME, $amazonAdapterUnmappedOnly);

    $amazonPkg2 = makeRoutingPackage($method, ['data_source_id' => $amazonConn->id, 'deliver_by' => $deadline]);
    $selFallbackUnmapped = app(UnattendedRateSelector::class)->select($amazonPkg2);

    expect($selFallbackUnmapped->rate?->serviceCode)->toBe('AMZN_UNMAPPED_SVC')
        ->and($selFallbackUnmapped->rate?->carrierServiceId)->toBeNull()
        ->and(collect($selFallbackUnmapped->trace->entries)->keyBy('ruleName')['Prefer Priority']->fallback)->toBe(PreferFallback::NoneProtected);

    // Switching Prefer to Require when only unprotected direct Priority exists -> holds for a person citing OTDR protection!
    ShippingRule::query()->delete();
    ShippingRule::factory()->require([$priority])->forMethods($method)->priority(1)->create(['name' => 'Require Protected Priority']);
    $amazonPkg3 = makeRoutingPackage($method, ['data_source_id' => $amazonConn->id, 'deliver_by' => $deadline]);
    $resOtdrHold = app(PackageShippingWorkflow::class)->autoShip($amazonPkg3, new PackageAutoShippingRequest);

    expect($resOtdrHold->success)->toBeFalse()
        ->and($resOtdrHold->title)->toBe('Held for a Person')
        ->and($resOtdrHold->message)->toContain('Require Protected Priority')
        ->and($resOtdrHold->message)->toContain('OTDR-protected');

    // Now test excludes_late_rates = true when all rates are late: Prefer falls through AND rate shopping declines with No On-Time Rates.
    $late = $deadline->copy()->addDays(4)->toDateString();
    $directMethod = ShippingMethod::factory()->create(['name' => 'Strict Ground', 'excludes_late_rates' => true]);
    $directMethod->carrierServices()->attach([$groundAdv->id]);
    ShippingRule::factory()->prefer([$priority])->forMethods($directMethod)->priority(1)->create(['name' => 'Prefer Priority Strict']);

    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 6.00, $late),
        routingRate($priority, 9.00, $late),
    ], $uspsQ);

    $strictPkg = makeRoutingPackage($directMethod, ['deliver_by' => $deadline]);
    $strictRes = app(PackageShippingWorkflow::class)->autoShip($strictPkg, new PackageAutoShippingRequest);

    expect($strictRes->success)->toBeFalse()
        ->and($strictRes->title)->toBe('No On-Time Rates')
        ->and($strictRes->message)->toContain('Prefer Priority Strict');
});

// --- Batch Ship (GenerateLabelJob) & Manual Ship auto-ship ------------------

it('applies Service Routing in Batch Ship (GenerateLabelJob) and Manual Ship auto-ship', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $groundAdv = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Ground Advantage', 'service_code' => 'USPS_GROUND_ADVANTAGE', 'active' => true]);
    $priority = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Priority Mail', 'service_code' => 'PRIORITY_MAIL', 'active' => true]);
    $express = CarrierService::factory()->create(['carrier_id' => $usps->id, 'name' => 'Priority Express', 'service_code' => 'PRIORITY_MAIL_EXPRESS', 'active' => true]);

    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $method->carrierServices()->attach([$groundAdv->id]);

    ShippingRule::factory()
        ->prefer([$priority])
        ->forMethods($method)
        ->priority(1)
        ->withConditions([['type' => 'weight', 'data' => ['operator' => '<=', 'value' => 9]]])
        ->create(['name' => 'Light Prefer Priority']);

    ShippingRule::factory()
        ->require([$express])
        ->forMethods($method)
        ->priority(2)
        ->withConditions([['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]]])
        ->create(['name' => 'Heavy Require Express']);

    $quoted = [];
    registerRoutingDirectAdapter(Carrier::USPS, [
        routingRate($groundAdv, 6.00),
        routingRate($priority, 11.00),
        // Express intentionally omitted so Require holds!
    ], $quoted);

    $user = User::factory()->admin()->create();
    $box = BoxSize::factory()->create();
    $batch = LabelBatch::create([
        'user_id' => $user->id,
        'box_size_id' => $box->id,
        'label_format' => 'pdf',
        'total_shipments' => 2,
    ]);

    // Batch item 1 (light): Prefer introduces and buys Priority Mail.
    $lightPkg = makeRoutingPackage($method, [], ['weight' => 3.0]);
    $item1 = LabelBatchItem::create([
        'label_batch_id' => $batch->id,
        'shipment_id' => $lightPkg->shipment_id,
        'package_id' => $lightPkg->id,
        'status' => LabelBatchItemStatus::Pending,
    ]);
    (new GenerateLabelJob($item1->id, 'pdf', null))->handle();

    expect($item1->fresh()->status)->toBe(LabelBatchItemStatus::Success, (string) $item1->fresh()->error_message)
        ->and($item1->fresh()->service)->toBe('Priority Mail');

    // Batch item 2 (heavy): Require Express unavailable -> fails batch item with Held for a Person naming the rule.
    $heavyPkg = makeRoutingPackage($method, [], ['weight' => 12.0]);
    $item2 = LabelBatchItem::create([
        'label_batch_id' => $batch->id,
        'shipment_id' => $heavyPkg->shipment_id,
        'package_id' => $heavyPkg->id,
        'status' => LabelBatchItemStatus::Pending,
    ]);
    (new GenerateLabelJob($item2->id, 'pdf', null))->handle();

    expect($item2->fresh()->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($item2->fresh()->error_message)->toContain('Held for a person')
        ->and($item2->fresh()->error_message)->toContain('Heavy Require Express');

    // Manual Ship (draft shipment) auto-ship buys the rule-introduced Priority Mail service too.
    $draftPkg = makeRoutingPackage($method, ['status' => ShipmentStatus::Draft], ['weight' => 4.0]);
    $manualResult = app(PackageShippingWorkflow::class)->autoShip(
        $draftPkg,
        new PackageAutoShippingRequest(labelFormat: 'pdf', userId: $user->id, cleanupOnFailure: true),
    );

    expect($manualResult->success)->toBeTrue()
        ->and($manualResult->selectedRate?->serviceCode)->toBe('PRIORITY_MAIL')
        ->and($draftPkg->shipment->fresh()->status)->toBe(ShipmentStatus::Shipped);
});

it('allows a rule-introduced Shopify mapped service on Prefer and re-derives it cleanly at purchase', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $priority = CarrierService::factory()->create([
        'carrier_id' => $usps->id,
        'name' => 'Priority Mail',
        'service_code' => 'PRIORITY_MAIL',
        'active' => true,
    ]);
    SourceServiceMapping::create([
        'source_kind' => PostageSourceKind::Shopify,
        'carrier_service_id' => $priority->id,
        'external_carrier_id' => 'usps',
        'external_service_id' => 'Priority',
    ]);

    // Method allows Shopify (without auto) and has NO default services.
    $method = ShippingMethod::factory()->create(['name' => 'Shopify Only']);
    $method->postageSources()->delete();
    ShippingMethodPostageSource::factory()->shopify()->for($method)->create();

    $shopifyConn = createShopifyDataSource();
    $shopifyConn->update(['sells_postage' => true]);

    ShippingRule::factory()
        ->prefer([$priority], ShippingRuleSoldThrough::Shopify)
        ->forMethods($method)
        ->create(['name' => 'Shopify Priority']);

    $shopifyAdapter = Mockery::mock(BlindPurchaseSource::class);
    $shopifyAdapter->shouldReceive('isConfigured')->andReturnTrue();
    $shopifyAdapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $shopifyAdapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $shopifyAdapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $shopifyAdapter->shouldReceive('blindPurchaseOffers')->andReturnUsing(
        function (RateRequest $req, array $serviceCodes) use ($shopifyConn, $priority, $usps): Collection {
            if (! in_array('usps:Priority', $serviceCodes, true)) {
                return collect();
            }

            return collect([new BlindPurchaseOffer(
                source: ShopifyAdapter::CARRIER_NAME,
                sourceLabel: ShopifyAdapter::SOURCE_LABEL,
                serviceCode: 'usps:Priority',
                selectionLabel: 'USPS Priority Mail',
                postageDataSourceId: $shopifyConn->id,
                carrierServiceId: $priority->id,
                carrierId: $usps->id,
            )]);
        }
    );
    $shopifyAdapter->shouldReceive('createShipment')->andReturn(ShipResponse::success(
        trackingNumber: 'SHP-PRI-1',
        cost: 0.00,
        carrier: Carrier::USPS,
        service: 'Priority Mail',
        labelData: base64_encode('label'),
    ));
    app(CarrierRegistry::class)->registerInstance(ShopifyAdapter::CARRIER_NAME, $shopifyAdapter);

    $pkg = makeRoutingPackage($method, ['data_source_id' => $shopifyConn->id]);
    $res = app(PackageShippingWorkflow::class)->autoShip($pkg, new PackageAutoShippingRequest);

    expect($res->success)->toBeTrue()
        ->and($res->response?->trackingNumber)->toBe('SHP-PRI-1');
});
