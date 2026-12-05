<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\Contracts\RecoversUnresolvedPurchase;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\ServiceCapability;
use App\Enums\SpecialServiceMode;
use App\Enums\SpecialServiceSource;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierService;
use App\Models\ExchangeRate;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\ShippingRule;
use App\Models\SpecialService;
use App\Services\Carriers\CarrierRegistry;
use App\Services\PackageShipping\UnattendedRateSelector;
use App\Services\RuleEvaluator;
use App\Services\ShippingRules\Actions\AddSpecialServiceAction;
use App\Services\SpecialServiceResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

function ruleSpecialService(string $code, string $name, string $category = 'delivery', bool $active = true, bool $requiresValue = false): SpecialService
{
    return SpecialService::updateOrCreate(
        ['code' => $code],
        [
            'name' => $name,
            'description' => $name,
            'scope' => 'package',
            'category' => $category,
            'requires_value' => $requiresValue,
            'active' => $active,
        ],
    );
}

/**
 * Fake carrier adapter that records every RateRequest and ShipRequest it receives
 * and echoes requested special service codes into ShipResponse::$appliedServices.
 *
 * @param  list<RateResponse>  $rates
 * @param  array<string, ServiceCapability>  $capabilities
 */
function registerSpecialServiceSpyAdapter(
    string $carrierName,
    array $rates,
    array &$capturedRateRequests,
    array &$capturedShipRequests,
    array $capabilities = [],
): void {
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $adapter->shouldReceive('getCarrierName')->andReturn($carrierName);
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $adapter->shouldReceive('offerCapability')->andReturnUsing(
        fn (string $code): ServiceCapability => $capabilities[$code] ?? ServiceCapability::Supported,
    );
    $adapter->shouldReceive('getRates')->andReturnUsing(
        function (RateRequest $request, ?array $serviceCodes = null) use ($rates, &$capturedRateRequests): Collection {
            $capturedRateRequests[] = $request;

            return collect($rates)->filter(
                fn (RateResponse $rate): bool => $serviceCodes === null || in_array($rate->serviceCode, $serviceCodes, true),
            )->values();
        },
    );
    $adapter->shouldReceive('createShipment')->andReturnUsing(
        function (ShipRequest $request) use ($carrierName, &$capturedShipRequests): ShipResponse {
            $capturedShipRequests[] = $request;

            return ShipResponse::success(
                trackingNumber: 'TRK-'.strtoupper($carrierName).'-'.uniqid(),
                cost: $request->selectedRate->price ?? 10.00,
                carrier: $carrierName,
                service: $request->selectedRate->serviceName ?? 'Ground',
                labelData: base64_encode('%PDF-1.4 fake'),
                labelFormat: $request->labelFormat,
                appliedServices: $request->specialServiceCodes,
                carrierAccountId: $request->offer?->carrier_account_id,
            );
        },
    );

    app(CarrierRegistry::class)->registerInstance($carrierName, $adapter);
}

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

beforeEach(function (): void {
    $this->signature = ruleSpecialService('signature_required', 'Signature Required');
    $this->adultSignature = ruleSpecialService('adult_signature_required', 'Adult Signature Required');
    $this->declaredValue = ruleSpecialService('declared_value', 'Declared Value', requiresValue: true);
    $this->saturday = ruleSpecialService('saturday_delivery', 'Saturday Delivery');
    $this->alcohol = ruleSpecialService('alcohol', 'Alcohol', category: 'compliance', active: true);
    $this->hazmat = ruleSpecialService('lithium_battery_standalone', 'Lithium Battery (standalone)', category: 'compliance', active: true);
    $this->inactiveDelivery = ruleSpecialService('evening_delivery', 'Evening Delivery', category: 'delivery', active: false);

    $this->location = Location::factory()->default()->create();
    $this->box = BoxSize::factory()->create(['length' => 10, 'width' => 8, 'height' => 6]);
    $this->usps = Carrier::factory()->usps()->create();
    $this->uspsAccount = CarrierAccount::factory()->for($this->usps)->create(['active' => true]);
    $this->uspsAccount->scopes()->create(['location_id' => null, 'client_id' => null]);

    $this->ground = CarrierService::factory()->uspsGroundAdvantage()->for($this->usps)->create();
    $this->priority = CarrierService::factory()->uspsPriority()->for($this->usps)->create();

    $this->method = ShippingMethod::factory()->create(['name' => 'Standard Ground']);
    $this->method->carrierServices()->attach([$this->ground->id, $this->priority->id]);

    $this->product = Product::factory()->create(['weight' => 1.5]);
    $this->shipment = Shipment::factory()->for($this->method)->create([
        'location_id' => $this->location->id,
        'value' => 350.00,
        'currency' => 'USD',
        'residential' => true,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
    ]);
    $this->shipmentItem = ShipmentItem::factory()->for($this->shipment)->for($this->product)->create([
        'quantity' => 2,
        'value' => 175.00,
    ]);
    $this->package = Package::factory()->for($this->shipment)->create([
        'location_id' => $this->location->id,
        'box_size_id' => $this->box->id,
        'weight' => 3.0,
        'length' => 10,
        'width' => 8,
        'height' => 6,
        'status' => PackageStatus::Unshipped,
    ]);
    $this->package->packageItems()->create([
        'shipment_item_id' => $this->shipmentItem->id,
        'product_id' => $this->product->id,
        'quantity' => 2,
    ]);
});

it('excludes unsupported carrier services when a rule requires signature_required and sends it on rate and purchase requests', function (): void {
    // Only USPS Priority Mail supports signature_required; Ground Advantage does not.
    $this->signature->carrierServices()->attach($this->priority->id);

    $rule = ShippingRule::factory()
        ->addSpecialService($this->signature, SpecialServiceMode::Required)
        ->withConditions([['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 300]]])
        ->create(['name' => 'High-value signature']);

    $rateRequests = [];
    $shipRequests = [];
    registerSpecialServiceSpyAdapter(
        Carrier::USPS,
        [
            new RateResponse(
                carrier: Carrier::USPS,
                serviceCode: $this->ground->service_code,
                serviceName: $this->ground->name,
                price: 7.50,
                carrierId: $this->usps->id,
                carrierServiceId: $this->ground->id,
                carrierAccountId: $this->uspsAccount->id,
            ),
            new RateResponse(
                carrier: Carrier::USPS,
                serviceCode: $this->priority->service_code,
                serviceName: $this->priority->name,
                price: 12.00,
                carrierId: $this->usps->id,
                carrierServiceId: $this->priority->id,
                carrierAccountId: $this->uspsAccount->id,
            ),
        ],
        $rateRequests,
        $shipRequests,
    );

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $this->package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue()
        ->and($rateRequests)->toHaveCount(1)
        ->and($rateRequests[0]->specialServiceCodes)->toBe(['signature_required'])
        ->and($rateRequests[0]->requiredSpecialServiceCodes)->toBe(['signature_required'])
        ->and($shipRequests)->toHaveCount(1)
        ->and($shipRequests[0]->selectedRate?->serviceCode)->toBe($this->priority->service_code)
        ->and($shipRequests[0]->specialServiceCodes)->toBe(['signature_required']);

    $applied = $this->package->fresh()->specialServices()->sole();
    expect($applied->special_service_id)->toBe($this->signature->id)
        ->and($applied->source)->toBe(SpecialServiceSource::Rule)
        ->and($applied->source_reference)->toBe((string) $rule->id);
});

it('sends per-package USD declared value in default mode for single and multi-package shipments without excluding unsupported services', function (): void {
    // Only Priority Mail supports declared_value; Ground Advantage is cheaper and should NOT be excluded in default mode.
    $this->declaredValue->carrierServices()->attach($this->priority->id);

    ShippingRule::factory()
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->create(['name' => 'Insure when supported']);

    $rateRequests = [];
    $shipRequests = [];
    registerSpecialServiceSpyAdapter(
        Carrier::USPS,
        [
            new RateResponse(
                carrier: Carrier::USPS,
                serviceCode: $this->ground->service_code,
                serviceName: $this->ground->name,
                price: 7.50,
                carrierId: $this->usps->id,
                carrierServiceId: $this->ground->id,
                carrierAccountId: $this->uspsAccount->id,
            ),
            new RateResponse(
                carrier: Carrier::USPS,
                serviceCode: $this->priority->service_code,
                serviceName: $this->priority->name,
                price: 12.00,
                carrierId: $this->usps->id,
                carrierServiceId: $this->priority->id,
                carrierAccountId: $this->uspsAccount->id,
            ),
        ],
        $rateRequests,
        $shipRequests,
    );

    // 1. Single-package shipment: uses shipment-level value ($350.00), keeps both services, strips declared_value on Ground purchase.
    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions)->toHaveCount(2)
        ->and($rateRequests[0]->specialServiceCodes)->toBe(['declared_value'])
        ->and($rateRequests[0]->requiredSpecialServiceCodes)->toBe([])
        ->and($rateRequests[0]->specialServiceConfig('declared_value'))->toBe(['amount' => 350.0, 'currency' => 'USD']);

    $groundRate = collect($options->rateOptions)->firstWhere('serviceCode', $this->ground->service_code);
    $priorityRate = collect($options->rateOptions)->firstWhere('serviceCode', $this->priority->service_code);
    expect($groundRate['specialServices']['stripped'])->toBe(['Declared Value'])
        ->and($priorityRate['specialServices']['applied'])->toBe(['Declared Value']);

    // Buying Priority sends declared_value $350.00; buying Ground (unsupported) succeeds without declared_value.
    $groundResult = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: RateResponse::fromArray($groundRate)),
    );
    expect($groundResult->success)->toBeTrue()
        ->and($shipRequests[0]->specialServiceCodes)->toBe([]);

    // 2. Multi-package shipment in EUR: converts per-package item sum at pinned ECB rate to USD.
    ExchangeRate::create([
        'rate_date' => '2026-12-01',
        'currency' => 'USD',
        'rate' => 1.10,
    ]);

    $multiShipment = Shipment::factory()->for($this->method)->create([
        'location_id' => $this->location->id,
        'value' => 500.00,
        'currency' => 'EUR',
    ]);
    $itemA = ShipmentItem::factory()->for($multiShipment)->for($this->product)->create(['quantity' => 1, 'value' => 100.00]);
    $itemB = ShipmentItem::factory()->for($multiShipment)->for($this->product)->create(['quantity' => 1, 'value' => 200.00]);

    $pkgA = Package::factory()->for($multiShipment)->create([
        'location_id' => $this->location->id,
        'box_size_id' => $this->box->id,
        'weight' => 2.0,
        'length' => 10,
        'width' => 8,
        'height' => 6,
    ]);
    $pkgA->packageItems()->create(['shipment_item_id' => $itemA->id, 'product_id' => $this->product->id, 'quantity' => 1]);

    $pkgB = Package::factory()->for($multiShipment)->create([
        'location_id' => $this->location->id,
        'box_size_id' => $this->box->id,
        'weight' => 2.0,
        'length' => 10,
        'width' => 8,
        'height' => 6,
    ]);
    $pkgB->packageItems()->create(['shipment_item_id' => $itemB->id, 'product_id' => $this->product->id, 'quantity' => 1]);

    $multiRateRequest = RateRequest::fromPackage($pkgA);
    expect($multiRateRequest->specialServiceCodes)->toBe(['declared_value'])
        ->and($multiRateRequest->specialServiceConfig('declared_value'))->toBe(['amount' => 110.0, 'currency' => 'USD']);
});

it('surfaces MissingDeclaredValueException on autoShip when a declared_value rule matches a package with no value', function (): void {
    ShippingRule::factory()
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->create(['name' => 'Insure when supported']);

    $unvaluedShipment = Shipment::factory()->for($this->method)->create([
        'location_id' => $this->location->id,
        'value' => 0,
    ]);
    $unvaluedItem = ShipmentItem::factory()->for($unvaluedShipment)->for($this->product)->create(['quantity' => 1, 'value' => 0]);
    $unvaluedPackage = Package::factory()->for($unvaluedShipment)->create([
        'location_id' => $this->location->id,
        'box_size_id' => $this->box->id,
        'weight' => 2.0,
        'length' => 10,
        'width' => 8,
        'height' => 6,
    ]);
    $unvaluedPackage->packageItems()->create([
        'shipment_item_id' => $unvaluedItem->id,
        'product_id' => $this->product->id,
        'quantity' => 1,
    ]);

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $unvaluedPackage,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Declared Value Required');
});

it('runs supersedeByMode across method-level and rule-level signature services in both directions', function (): void {
    $resolver = app(SpecialServiceResolver::class);

    // Direction 1: Method has signature_required (required); Rule adds adult_signature_required (required) -> adult supersedes plain.
    $this->method->specialServices()->sync([$this->signature->id => ['mode' => 'required']]);
    $rule1 = ShippingRule::factory()
        ->addSpecialService($this->adultSignature, SpecialServiceMode::Required)
        ->create();

    $plan1 = app(RuleEvaluator::class)->planFor($this->shipment, $this->package);
    expect($resolver->resolveByModeForPackage($this->package, $plan1))->toBe([
        'required' => ['adult_signature_required'],
        'default' => [],
    ]);

    // Direction 2: Method has signature_required (required); Rule adds adult_signature_required (default) -> plain stays required, adult stays default.
    $rule1->replaceActions([[
        'type' => AddSpecialServiceAction::KEY,
        'config' => ['mode' => SpecialServiceMode::Default->value],
        'special_service_ids' => [$this->adultSignature->id],
    ]]);

    $plan2 = app(RuleEvaluator::class)->planFor($this->shipment, $this->package);
    expect($resolver->resolveByModeForPackage($this->package, $plan2))->toBe([
        'required' => ['signature_required'],
        'default' => ['adult_signature_required'],
    ]);

    // Direction 3: Method has adult_signature_required (required); Rule adds signature_required (required) -> adult supersedes plain.
    $this->method->specialServices()->sync([$this->adultSignature->id => ['mode' => 'required']]);
    $rule1->replaceActions([[
        'type' => AddSpecialServiceAction::KEY,
        'config' => ['mode' => SpecialServiceMode::Required->value],
        'special_service_ids' => [$this->signature->id],
    ]]);

    $plan3 = app(RuleEvaluator::class)->planFor($this->shipment, $this->package);
    expect($resolver->resolveByModeForPackage($this->package, $plan3))->toBe([
        'required' => ['adult_signature_required'],
        'default' => [],
    ]);

    // Direction 4: Method has signature_required (default); Rule upgrades signature_required to required -> required wins.
    $this->method->specialServices()->sync([$this->signature->id => ['mode' => 'default']]);
    $plan4 = app(RuleEvaluator::class)->planFor($this->shipment, $this->package);
    expect($resolver->resolveByModeForPackage($this->package, $plan4))->toBe([
        'required' => ['signature_required'],
        'default' => [],
    ]);
});

it('supports a multi-action Guardrails rule adding both Signature Required and Declared Value on the same conditions', function (): void {
    $rule = ShippingRule::factory()
        ->addSpecialService($this->signature, SpecialServiceMode::Required)
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->withConditions([
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 300]],
            ['type' => 'address_type', 'data' => ['type' => 'residential']],
        ])
        ->create(['name' => 'High-value residential']);

    expect($rule->sentence())->toContain('require Signature Required and add Declared Value when supported');

    $plan = app(RuleEvaluator::class)->planFor($this->shipment, $this->package);
    $byMode = app(SpecialServiceResolver::class)->resolveByModeForPackage($this->package, $plan);

    expect($plan->specialServices)->toHaveCount(2)
        ->and($byMode)->toBe([
            'required' => ['signature_required'],
            'default' => ['declared_value'],
        ]);

    $rateRequest = RateRequest::fromPackage($this->package, plan: $plan);
    expect($rateRequest->specialServiceCodes)->toEqualCanonicalizing(['signature_required', 'declared_value'])
        ->and($rateRequest->requiredSpecialServiceCodes)->toBe(['signature_required'])
        ->and($rateRequest->specialServiceConfig('declared_value'))->toBe(['amount' => 350.0, 'currency' => 'USD']);
});

it('excludes compliance and inactive special services from the rule picker, rejects them in validation, and restricts DB deletion', function (): void {
    $options = AddSpecialServiceAction::specialServiceOptions();

    expect($options)->toHaveKey($this->signature->id)
        ->and($options)->toHaveKey($this->adultSignature->id)
        ->and($options)->toHaveKey($this->declaredValue->id)
        ->and($options)->toHaveKey($this->saturday->id)
        ->and($options)->not->toHaveKey($this->alcohol->id)
        ->and($options)->not->toHaveKey($this->hazmat->id)
        ->and($options)->not->toHaveKey($this->inactiveDelivery->id);

    $handler = app(AddSpecialServiceAction::class);

    expect($handler->validate(['mode' => 'required'], ['special_service_ids' => [$this->alcohol->id]]))
        ->toContain('Compliance special services')
        ->and($handler->validate(['mode' => 'required'], ['special_service_ids' => [$this->hazmat->id]]))
        ->toContain('Compliance special services')
        ->and($handler->validate(['mode' => 'required'], ['special_service_ids' => [$this->inactiveDelivery->id]]))
        ->toContain('active')
        ->and($handler->validate(['mode' => 'available'], ['special_service_ids' => [$this->signature->id]]))
        ->toContain('Required or When supported')
        ->and($handler->validate(['mode' => 'required'], ['special_service_ids' => [$this->signature->id, $this->declaredValue->id]]))
        ->toContain('only one');

    // FK restrictOnDelete prevents deleting a SpecialService referenced by a rule action.
    ShippingRule::factory()
        ->addSpecialService($this->signature, SpecialServiceMode::Required)
        ->create();

    expect(fn () => $this->signature->delete())->toThrow(QueryException::class);
});

it('applies rule-added special services on attended Ship purchase and invalidates the Offer fingerprint when the rule changes', function (): void {
    $rule = ShippingRule::factory()
        ->addSpecialService($this->signature, SpecialServiceMode::Required)
        ->create(['name' => 'Always sign']);

    $rateRequests = [];
    $shipRequests = [];
    registerSpecialServiceSpyAdapter(
        Carrier::USPS,
        [
            new RateResponse(
                carrier: Carrier::USPS,
                serviceCode: $this->ground->service_code,
                serviceName: $this->ground->name,
                price: 8.50,
                carrierId: $this->usps->id,
                carrierServiceId: $this->ground->id,
                carrierAccountId: $this->uspsAccount->id,
            ),
        ],
        $rateRequests,
        $shipRequests,
    );

    // Quote under the active rule.
    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $quotedRate = RateResponse::fromArray($options->rateOptions[0]);
    expect($options->rateOptions[0]['specialServices']['applied'])->toBe(['Signature Required']);

    // Editing/disabling the rule between quote and purchase invalidates the cached Offer.
    $rule->update(['enabled' => false]);

    $staleResult = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: $quotedRate),
    );

    expect($staleResult->success)->toBeFalse()
        ->and($staleResult->requiresRequote)->toBeTrue()
        ->and($shipRequests)->toBeEmpty();

    // Re-enabling the rule and re-quoting lets the attended purchase succeed with signature_required applied.
    $rule->update(['enabled' => true]);
    $freshOptions = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    $freshRate = RateResponse::fromArray($freshOptions->rateOptions[0]);

    $shipResult = app(PackageShippingWorkflow::class)->ship(
        $this->package,
        new PackageShippingRequest(selectedRate: $freshRate),
    );

    expect($shipResult->success)->toBeTrue()
        ->and($shipRequests)->toHaveCount(1)
        ->and($shipRequests[0]->specialServiceCodes)->toBe(['signature_required']);

    $applied = $this->package->fresh()->specialServices()->sole();
    expect($applied->source)->toBe(SpecialServiceSource::Rule)
        ->and($applied->source_reference)->toBe((string) $rule->id);
});

it('evaluates RuleEvaluator::planFor exactly once per Package across prepareRates, autoShip, and ship with special-service rules active', function (): void {
    ShippingRule::factory()
        ->addSpecialService($this->signature, SpecialServiceMode::Required)
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->create(['name' => 'Sign & insure']);

    $rateRequests = [];
    $shipRequests = [];
    registerSpecialServiceSpyAdapter(
        Carrier::USPS,
        [
            new RateResponse(
                carrier: Carrier::USPS,
                serviceCode: $this->ground->service_code,
                serviceName: $this->ground->name,
                price: 8.50,
                carrierId: $this->usps->id,
                carrierServiceId: $this->ground->id,
                carrierAccountId: $this->uspsAccount->id,
            ),
        ],
        $rateRequests,
        $shipRequests,
    );

    $realEvaluator = app(RuleEvaluator::class);

    // 1. prepareRates() -> 1 call
    $prepareSpy = Mockery::mock(RuleEvaluator::class);
    $prepareSpy->shouldReceive('planFor')
        ->once()
        ->andReturnUsing(fn (Shipment $s, ?Package $p = null) => $realEvaluator->planFor($s, $p));
    app()->instance(RuleEvaluator::class, $prepareSpy);
    app()->forgetInstance(UnattendedRateSelector::class);
    app()->forgetInstance(PackageShippingWorkflow::class);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);
    expect($options->rateOptions)->toHaveCount(1);

    // 2. autoShip() -> 1 call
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

    // 3. Attended ship() -> 1 call
    $secondPackage = Package::factory()->for($this->shipment)->create([
        'location_id' => $this->location->id,
        'box_size_id' => $this->box->id,
        'weight' => 3.0,
        'length' => 10,
        'width' => 8,
        'height' => 6,
        'status' => PackageStatus::Unshipped,
    ]);
    $secondPackage->packageItems()->create([
        'shipment_item_id' => $this->shipmentItem->id,
        'product_id' => $this->product->id,
        'quantity' => 2,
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
    expect($shipResult->success)->toBeTrue($shipResult->title.': '.$shipResult->message);
});

it('records SpecialServiceSource::Rule and evaluates planFor once when recovering an earlier purchase', function (): void {
    $rule = ShippingRule::factory()
        ->addSpecialService($this->signature, SpecialServiceMode::Required)
        ->create(['name' => 'Always sign']);

    $offer = ShippingOffer::factory()->create([
        'package_id' => $this->package->id,
        'postage_source' => PostageSource::CarrierAccount,
        'carrier_account_id' => $this->uspsAccount->id,
        'carrier' => Carrier::USPS,
        'carrier_id' => $this->usps->id,
        'carrier_service_id' => $this->ground->id,
        'service_code' => $this->ground->service_code,
        'service_name' => $this->ground->name,
        'price' => 8.50,
        'consumed_at' => now()->subMinute(),
        'purchase_reference' => null,
        'purchase_failed_at' => null,
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class, RecoversUnresolvedPurchase::class);
    $adapter->shouldReceive('getCarrierName')->andReturn(Carrier::USPS);
    $adapter->shouldReceive('recoverPurchase')
        ->once()
        ->andReturnUsing(fn (ShipRequest $req): ShipResponse => ShipResponse::success(
            trackingNumber: 'TRK-RECOVERED-001',
            cost: 8.50,
            carrier: Carrier::USPS,
            service: $this->ground->name,
            labelData: base64_encode('%PDF-1.4 recovered'),
            appliedServices: $req->specialServiceCodes,
            carrierAccountId: $this->uspsAccount->id,
        ));
    app(CarrierRegistry::class)->registerInstance(Carrier::USPS, $adapter);

    $realEvaluator = app(RuleEvaluator::class);
    $spy = Mockery::mock(RuleEvaluator::class);
    $spy->shouldReceive('planFor')
        ->once()
        ->andReturnUsing(fn (Shipment $s, ?Package $p = null) => $realEvaluator->planFor($s, $p));
    app()->instance(RuleEvaluator::class, $spy);
    app()->forgetInstance(PackageShippingWorkflow::class);

    $result = app(PackageShippingWorkflow::class)->checkEarlierPurchases($this->package);

    expect($result)->not->toBeNull()
        ->and($result->success)->toBeTrue();

    $applied = $this->package->fresh()->specialServices()->sole();
    expect($applied->special_service_id)->toBe($this->signature->id)
        ->and($applied->source)->toBe(SpecialServiceSource::Rule)
        ->and($applied->source_reference)->toBe((string) $rule->id);
});
