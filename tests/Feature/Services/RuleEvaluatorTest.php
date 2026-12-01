<?php

use App\DataTransferObjects\PostageSources\ObservedServiceIdentity;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\AmazonChannelType;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSource;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingOffer;
use App\Models\ShippingRule;
use App\Models\SourceServiceMapping;
use App\Services\AmazonBuyShippingService;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\RuleEvaluator;
use Database\Factories\ShipmentFactory;
use Illuminate\Support\Facades\DB;

it('returns empty result when no rules exist', function (): void {
    $shipment = Shipment::factory()->withoutShippingMethod()->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse()
        ->and($result->shouldFilterRates())->toBeFalse()
        ->and($result->exclusions)->toBe([]);
});

it('scopes a UseService rule to the quoted direct rates of its service', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->create([
        'shipping_method_id' => $method->id,
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // A scope, never a rate built before quoting: the rule's choice is judged
    // on a real price and delivery date (`project-review/18`).
    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->preSelectedScope->kinds)->toBe([PostageSourceKind::Direct])
        ->and($result->preSelectedScope->carrierServiceId)->toBe($service->id)
        ->and($result->preSelectedScope->strict)->toBeFalse();
});

it('scopes a Direct rule naming a service sold on a connection to its quoted direct rates', function (): void {
    $service = amazonShippingGround();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->create([
        'shipping_method_id' => $method->id,
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);
    $direct = new RateResponse(carrier: Carrier::AMAZON_SHIPPING, serviceCode: 'std-us-swa-mfn', serviceName: 'Amazon Shipping Ground', price: 7.9, carrierServiceId: $service->id);

    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->preSelectedScope->kinds)->toBe([PostageSourceKind::Direct])
        ->and($result->preSelectedScope->carrierServiceId)->toBe($service->id)
        ->and($result->preSelectedScope->strict)->toBeFalse()
        ->and($result->isPreSelected($direct))->toBeTrue();
});

it('returns excluded service codes for ExcludeService rule', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'FedEx']);
    $service = CarrierService::factory()->fedexGround()->create(['carrier_id' => $carrier->id]);
    $method = ShippingMethod::factory()->create();
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->excludeService()->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse()
        ->and($result->shouldFilterRates())->toBeTrue()
        ->and($result->excludes(ruleDirectRate($service)))->toBeTrue();
});

it('evaluates rules in priority order', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'UPS']);
    $groundService = CarrierService::factory()->upsGround()->create(['carrier_id' => $carrier->id]);
    $nextDayService = CarrierService::factory()->upsNextDay()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    // Lower priority (evaluated first) — UseService
    ShippingRule::factory()->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $groundService->id,
        'priority' => 0,
    ]);

    // Higher priority number (evaluated second) — UseService
    ShippingRule::factory()->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $nextDayService->id,
        'priority' => 10,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // First UseService match wins
    expect($result->preSelectedScope->carrierServiceId)->toBe($groundService->id);
});

it('skips disabled rules', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->disabled()->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('scopes rules to specific shipping method', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $methodA = ShippingMethod::factory()->create();
    $methodB = ShippingMethod::factory()->create();
    $shipment = Shipment::factory()->create(['shipping_method_id' => $methodA->id]);

    // Rule only applies to method B
    ShippingRule::factory()->create([
        'shipping_method_id' => $methodB->id,
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('matches global rules with null shipping_method_id', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->create([
        'shipping_method_id' => null,
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->preSelectedScope->carrierServiceId)->toBe($service->id);
});

it('collects an Exclude rule ranked above the Use rule that wins', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'FedEx']);
    $excludeService = CarrierService::factory()->fedexGround()->create(['carrier_id' => $carrier->id]);
    $useService = CarrierService::factory()->fedexExpress()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    // Exclude first (lower priority)
    ShippingRule::factory()->excludeService()->create([
        'carrier_service_id' => $excludeService->id,
        'priority' => 0,
    ]);

    // UseService second
    ShippingRule::factory()->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $useService->id,
        'priority' => 10,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->excludes(ruleDirectRate($excludeService)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate($useService)))->toBeFalse();
});

// --- Condition evaluation tests ---

it('matches rule with weight condition when package weight satisfies operator', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 20]);

    ShippingRule::factory()->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('skips rule with weight condition when weight does not match', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 10]);

    ShippingRule::factory()->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('matches weight between condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 12]);

    ShippingRule::factory()->withConditions([
        ['type' => 'weight', 'data' => ['operator' => 'between', 'value' => 8, 'max_value' => 16]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('matches destination_zone condition for continental US', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'NY',
        'country' => 'US',
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'destination_zone', 'data' => ['zone' => 'continental_us']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('skips destination_zone condition for non-continental shipment when rule requires continental', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'HI',
        'country' => 'US',
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'destination_zone', 'data' => ['zone' => 'continental_us']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('matches destination_zone condition for non-continental US (AK)', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'AK',
        'country' => 'US',
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'destination_zone', 'data' => ['zone' => 'non_continental_us']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('matches destination_zone condition for international', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->international()->create();

    ShippingRule::factory()->withConditions([
        ['type' => 'destination_zone', 'data' => ['zone' => 'international']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('matches destination_state in condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'CA',
        'country' => 'US',
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'destination_state', 'data' => ['operator' => 'in', 'states' => ['CA', 'NY', 'TX']]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('skips destination_state not_in condition when state is excluded', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'CA',
        'country' => 'US',
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'destination_state', 'data' => ['operator' => 'not_in', 'states' => ['CA', 'NY']]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('matches order_value condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create(['value' => 150.00]);

    ShippingRule::factory()->withConditions([
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 100]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('matches item_count condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    ShipmentItem::factory()->count(3)->create([
        'shipment_id' => $shipment->id,
        'quantity' => 2,
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'item_count', 'data' => ['operator' => '>=', 'value' => 5]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // 3 items x 2 qty = 6, >= 5
    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('matches channel condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $channel = Channel::factory()->create();
    $shipment = ruleShipment()->create(['channel_id' => $channel->id]);

    ShippingRule::factory()->withConditions([
        ['type' => 'channel', 'data' => ['operator' => 'is', 'channel_id' => $channel->id]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('skips channel is_not condition when channel matches', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $channel = Channel::factory()->create();
    $shipment = ruleShipment()->create(['channel_id' => $channel->id]);

    ShippingRule::factory()->withConditions([
        ['type' => 'channel', 'data' => ['operator' => 'is_not', 'channel_id' => $channel->id]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('matches residential condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->residential()->create();

    ShippingRule::factory()->withConditions([
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('uses the conservative residential fallback when classification is unknown', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'residential' => null,
        'validated_residential' => null,
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('skips residential condition when shipment is commercial', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->commercial()->create();

    ShippingRule::factory()->withConditions([
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('requires all conditions to match (AND logic)', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'NY',
        'country' => 'US',
        'value' => 200.00,
    ]);
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 20]);

    ShippingRule::factory()->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
        ['type' => 'destination_zone', 'data' => ['zone' => 'continental_us']],
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 100]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('skips rule when one of multiple conditions fails', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'HI', // Non-continental
        'country' => 'US',
        'value' => 200.00,
    ]);
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 20]);

    ShippingRule::factory()->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
        ['type' => 'destination_zone', 'data' => ['zone' => 'continental_us']], // Fails
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 100]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('matches rule with null conditions', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
        'conditions' => null,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('matches rule with all of no conditions', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->withConditions([])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('uses calculated weight from items when no package provided', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    $product = Product::factory()->create(['weight' => 5.0]);
    ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 4,
    ]);

    // Total calculated weight = 4 * 5 = 20 lbs
    ShippingRule::factory()->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('uses validated address fields when available for destination conditions', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'XX', // Invalid original
        'country' => 'US',
        'validated_state_or_province' => 'NY', // Corrected by validation
    ]);

    ShippingRule::factory()->withConditions([
        ['type' => 'destination_zone', 'data' => ['zone' => 'continental_us']],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('applies nothing for a rule with a condition it cannot read, and names the rule', function (array $condition): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    $use = ShippingRule::factory()->withConditions([$condition])->create([
        'name' => 'Unreadable use',
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);
    $exclude = ShippingRule::factory()->excludeService()->withConditions([$condition])->create([
        'name' => 'Unreadable exclude',
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // Neither a match nor a non-match: an Exclude rule read as "no match"
    // would silently lapse, and one read as a match would apply unchecked.
    expect($result->hasPreSelectedScope())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($service)))->toBeFalse()
        ->and($result->hasUnreadableRules())->toBeTrue()
        ->and(array_map(fn ($rule) => $rule->ruleId, $result->unreadableRules))->toEqualCanonicalizing([$use->id, $exclude->id])
        ->and($result->unreadableRuleMessages())->toContain("Rule “Unreadable exclude” for every shipping method has a condition that can't be checked.");
})->with([
    'an unknown type' => [['type' => 'future_condition_type', 'data' => ['foo' => 'bar']]],
    'no type' => [['data' => ['zone' => 'continental_us']]],
    'an empty state list' => [['type' => 'destination_state', 'data' => ['operator' => 'in', 'states' => []]]],
    'an unknown state operator' => [['type' => 'destination_state', 'data' => ['operator' => 'near', 'states' => ['CA']]]],
    'an unknown zone' => [['type' => 'destination_zone', 'data' => ['zone' => 'atlantis']]],
    'an unknown Amazon program' => [['type' => 'amazon_program', 'data' => ['program' => 'not_a_program']]],
    'a missing channel' => [['type' => 'channel', 'data' => ['operator' => 'is']]],
    'a deleted channel' => [['type' => 'channel', 'data' => ['operator' => 'is_not', 'channel_id' => 999999]]],
    'no address type' => [['type' => 'address_type', 'data' => []]],
    'no weight to compare' => [['type' => 'weight', 'data' => ['operator' => '>=']]],
    'an unknown numeric operator' => [['type' => 'order_value', 'data' => ['operator' => '!=', 'value' => 10]]],
]);

it('treats a rule as not matching when another condition definitely does not match', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create(['state_or_province' => 'CA', 'validated_state_or_province' => 'CA']);

    ShippingRule::factory()->excludeService()->withConditions([
        ['type' => 'destination_state', 'data' => ['operator' => 'in', 'states' => ['NY']]],
        ['type' => 'future_condition_type', 'data' => []],
    ])->create([
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // Whatever the unreadable condition says, the rule would not apply.
    expect($result->hasUnreadableRules())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($service)))->toBeFalse();
});

it('applies an Exclude rule ranked below the Use rule that wins', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'FedEx']);
    $useService = CarrierService::factory()->fedexExpress()->create(['carrier_id' => $carrier->id]);
    $excludeService = CarrierService::factory()->fedexGround()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $useService->id,
        'priority' => 0,
    ]);
    ShippingRule::factory()->excludeService()->create([
        'carrier_service_id' => $excludeService->id,
        'priority' => 10,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->preSelectedScope->carrierServiceId)->toBe($useService->id)
        ->and($result->excludes(ruleDirectRate($excludeService)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate($useService)))->toBeFalse();
});

it('does not apply a client-specific rule to a shipment belonging to a different client', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);

    $clientA = Client::factory()->create();
    $clientB = Client::factory()->create();

    $shipment = ruleShipment()->create(['client_id' => $clientB->id]);

    ShippingRule::factory()->create([
        'client_id' => $clientA->id,
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse();
});

it('applies a global rule (null client_id) to shipments from any client', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);

    $client = Client::factory()->create();
    $shipment = ruleShipment()->create(['client_id' => $client->id]);

    ShippingRule::factory()->create([
        'client_id' => null,
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('applies a client-specific rule only to shipments for that client', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);

    $client = Client::factory()->create();
    $shipment = ruleShipment()->create(['client_id' => $client->id]);

    ShippingRule::factory()->create([
        'client_id' => $client->id,
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue();
});

it('matches an Amazon program condition only on an order enrolled in that program', function (string $program, ?array $metadata, bool $matches): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create(['metadata' => $metadata]);

    ShippingRule::factory()->withConditions([
        ['type' => 'amazon_program', 'data' => ['program' => $program]],
    ])->create([
        'action' => ShippingRuleAction::UseService,
        'carrier_service_id' => $service->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBe($matches);
})->with([
    'prime rule, prime order' => ['prime', ['amazon_order_id' => '111', 'amazon_programs' => ['PRIME']], true],
    'prime rule, premium order' => ['prime', ['amazon_order_id' => '111', 'amazon_programs' => ['PREMIUM']], false],
    'premium rule, premium order' => ['premium', ['amazon_order_id' => '111', 'amazon_programs' => ['AMAZON_BUSINESS', 'PREMIUM']], true],
    'premium rule, prime order' => ['premium', ['amazon_order_id' => '111', 'amazon_programs' => ['PRIME']], false],
    'prime rule, ordinary Amazon order' => ['prime', ['amazon_order_id' => '111', 'amazon_programs' => []], false],
    'prime rule, Ship Plus order' => ['prime', ['amazon_order_id' => '111', 'amazon_programs' => ['FBM_SHIP_PLUS']], false],
    'prime rule, imported before programs' => ['prime', ['amazon_order_id' => '111'], false],
    'prime rule, Shopify order' => ['prime', ['shopify_order_id' => 'gid://shopify/Order/1'], false],
    'premium rule, order with no metadata' => ['premium', null, false],
]);

// --- A rule names a source and a service (`carrier-catalog-reset/07`) ---

/**
 * A shipment whose method lists every catalog service that exists when it is
 * created, so a global *Use* rule naming one of them may pick it. A shipment
 * with no method allows nothing (`carrier-catalog-reset/16`).
 */
function ruleShipment(): ShipmentFactory
{
    return Shipment::factory()->state(fn (): array => [
        'shipping_method_id' => ruleMethodListing(CarrierService::all()->all())->id,
    ]);
}

/**
 * A rate quoted on a carrier account for a catalog service.
 */
function ruleDirectRate(CarrierService $service, float $price = 5.0): RateResponse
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

/**
 * An Amazon Buy Shipping offer, mapped to a catalog service or not.
 */
function ruleAmazonOffer(?CarrierService $service, float $price = 4.0, ?int $carrierId = null, string $externalServiceId = 'SOME_SERVICE'): RateResponse
{
    return new RateResponse(
        carrier: $service?->carrier->name ?? 'Amazon',
        serviceCode: $service->service_code ?? $externalServiceId,
        serviceName: $service->name ?? $externalServiceId,
        price: $price,
        observedService: new ObservedServiceIdentity(
            source: 'amazon',
            externalCarrierId: 'EXTERNAL',
            externalServiceId: $externalServiceId,
        ),
        carrierServiceId: $service?->id,
        carrierId: $carrierId ?? $service?->carrier_id,
    );
}

/**
 * A catalog service Shopify sells, under the Shopify mapping `$shopifyCode`.
 */
function ruleShopifyRow(string $shopifyCode = 'usps:GroundAdvantage'): CarrierService
{
    [$externalCarrierId, $externalServiceId] = explode(':', $shopifyCode, 2);
    $service = CarrierService::factory()->create([
        'carrier_id' => Carrier::firstOrCreate(['name' => $externalCarrierId === 'usps' ? Carrier::USPS : Carrier::UPS])->id,
        'service_code' => strtoupper($externalServiceId),
        'name' => $externalServiceId,
    ]);

    SourceServiceMapping::map(PostageSourceKind::Shopify, $externalCarrierId, $externalServiceId, $service->id);

    return $service;
}

/**
 * Let Shopify sell for the method, and choose for itself when `$auto`.
 */
function ruleAllowShopify(ShippingMethod $method, bool $auto = false): ShippingMethod
{
    $row = ShippingMethodPostageSource::factory()->shopify()->for($method);

    ($auto ? $row->any() : $row)->create();

    return $method->fresh();
}

function ruleUpsGround(): CarrierService
{
    $ups = Carrier::firstOrCreate(['name' => 'UPS']);

    return CarrierService::factory()->upsGround()->create(['carrier_id' => $ups->id]);
}

/**
 * @param  array<int, CarrierService>  $services
 */
function ruleMethodListing(array $services): ShippingMethod
{
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach(collect($services)->pluck('id'));

    return $method;
}

/**
 * A method listing these services that also asks Amazon Buy Shipping, through
 * its `amazon` policy row (`carrier-catalog-reset/12`).
 *
 * @param  array<int, CarrierService>  $services
 */
function ruleMethodAskingAmazon(array $services): ShippingMethod
{
    $method = ruleMethodListing($services);
    ShippingMethodPostageSource::factory()->amazon()->for($method)->create();

    return $method;
}

it('pre-selects the direct rate for Direct, UPS Ground, never Amazon\'s', function (): void {
    $ground = ruleUpsGround();
    $method = ruleMethodAskingAmazon([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source(ShippingRuleSource::Direct)->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => $ground->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->preSelectedScope->carrierServiceId)->toBe($ground->id)
        ->and($result->isPreSelected(ruleDirectRate($ground)))->toBeTrue()
        ->and($result->isPreSelected(ruleAmazonOffer($ground)))->toBeFalse();
});

it('rate-shops one service across direct and Amazon for Any priced source', function (): void {
    $ground = ruleUpsGround();
    $method = ruleMethodAskingAmazon([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source(ShippingRuleSource::AnyPriced)->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => $ground->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->preSelectedScope->strict)->toBeFalse()
        ->and($result->preSelectedScope->kinds)->toBe([PostageSourceKind::Direct, PostageSourceKind::Amazon])
        ->and($result->isPreSelected(ruleDirectRate($ground)))->toBeTrue()
        ->and($result->isPreSelected(ruleAmazonOffer($ground)))->toBeTrue()
        ->and($result->isPreSelected(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('leaves Amazon out of Any priced source when the method does not allow it', function (): void {
    $ground = ruleUpsGround();
    $method = ruleMethodListing([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source(ShippingRuleSource::AnyPriced)->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => $ground->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preSelectedScope->kinds)->toBe([PostageSourceKind::Direct])
        ->and($result->isPreSelected(ruleAmazonOffer($ground)))->toBeFalse();
});

it('selects strictly among Amazon offers for Amazon Buy Shipping, any', function (): void {
    $method = ruleMethodAskingAmazon([]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source(ShippingRuleSource::Amazon)->anyService()->create([
        'shipping_method_id' => $method->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeTrue()
        ->and($result->preSelectedScope->strict)->toBeTrue()
        ->and($result->isPreSelected(ruleAmazonOffer(null)))->toBeTrue()
        ->and($result->isPreSelected(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('pre-selects the Shopify blind purchase a Shopify rule names, by the service\'s mapped code', function (): void {
    $row = ruleShopifyRow();
    $method = ruleAllowShopify(ruleMethodListing([$row]));
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source(ShippingRuleSource::Shopify)->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => $row->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preSelectedBlindPurchaseId)->toBe(BlindPurchaseOffer::identifier(ShopifyAdapter::CARRIER_NAME, 'usps:GroundAdvantage'));
});

it('pre-selects Shopify\'s own choice when a Shopify rule leaves the service open and the method allows auto', function (bool $auto): void {
    $method = ruleAllowShopify(ruleMethodListing([ruleUpsGround()]), auto: $auto);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source(ShippingRuleSource::Shopify)->anyService()->create([
        'shipping_method_id' => $method->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preSelectedBlindPurchaseId)->toBe($auto ? 'Shopify:auto' : null);
})->with([
    'auto allowed' => [true],
    'auto not allowed' => [false],
]);

it('skips a Shopify rule naming a service Shopify has no mapping for', function (): void {
    $ground = ruleUpsGround();
    $method = ruleAllowShopify(ruleMethodListing([$ground]));
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source(ShippingRuleSource::Shopify)->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => $ground->id,
    ]);

    expect(app(RuleEvaluator::class)->evaluate($shipment)->hasPreSelectedBlindPurchase())->toBeFalse();
});

it('skips a Use rule naming a source the method does not allow', function (ShippingRuleSource $source, bool $anyService): void {
    $ground = ruleUpsGround();
    $row = ruleShopifyRow();
    $method = ruleMethodListing([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->source($source)->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => $anyService ? null : ($source === ShippingRuleSource::Shopify ? $row->id : $ground->id),
        'any_service' => $anyService,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse()
        ->and($result->hasPreSelectedBlindPurchase())->toBeFalse();
})->with([
    'Amazon, any' => [ShippingRuleSource::Amazon, true],
    'Amazon, a service' => [ShippingRuleSource::Amazon, false],
    'Shopify, a service' => [ShippingRuleSource::Shopify, false],
    'Shopify, auto' => [ShippingRuleSource::Shopify, true],
]);

it('skips a global Use rule naming a service the shipment\'s method does not list, and applies the next', function (): void {
    $ground = ruleUpsGround();
    $unlisted = CarrierService::factory()->upsNextDay()->create(['carrier_id' => $ground->carrier_id]);
    $method = ruleMethodListing([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->create(['carrier_service_id' => $unlisted->id, 'priority' => 0]);
    ShippingRule::factory()->create(['carrier_service_id' => $ground->id, 'priority' => 10]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preSelectedScope->carrierServiceId)->toBe($ground->id);
});

it('picks nothing for a shipment with no method, and keeps its exclusions', function (): void {
    $ground = ruleUpsGround();
    $excluded = CarrierService::factory()->fedexGround()->create();
    $shipment = Shipment::factory()->withoutShippingMethod()->create();

    ShippingRule::factory()->excludeService()->create(['carrier_service_id' => $excluded->id, 'priority' => 0]);
    ShippingRule::factory()->source(ShippingRuleSource::Amazon)->anyService()->create(['priority' => 1]);
    ShippingRule::factory()->source(ShippingRuleSource::Shopify)->create(['carrier_service_id' => ruleShopifyRow()->id, 'priority' => 2]);
    ShippingRule::factory()->create(['carrier_service_id' => $ground->id, 'priority' => 3]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreSelectedScope())->toBeFalse()
        ->and($result->hasPreSelectedBlindPurchase())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($excluded)))->toBeTrue();
});

it('never lets a direct Use rule reach a service a method only asks Amazon for', function (): void {
    $method = ruleMethodAskingAmazon([]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->create([
        'shipping_method_id' => $method->id,
        'carrier_service_id' => ruleUpsGround()->id,
    ]);

    expect(app(RuleEvaluator::class)->evaluate($shipment)->hasPreSelectedScope())->toBeFalse();
});

it('excludes a service from every source for Exclude, any source', function (): void {
    $ground = ruleUpsGround();
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->excludeService()->create(['carrier_service_id' => $ground->id]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->excludes(ruleDirectRate($ground)))->toBeTrue()
        ->and($result->excludes(ruleAmazonOffer($ground)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('excludes only the named source\'s offers of a service', function (): void {
    $ground = ruleUpsGround();
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->excludeService()->source(ShippingRuleSource::Amazon)->create(['carrier_service_id' => $ground->id]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->excludes(ruleAmazonOffer($ground)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate($ground)))->toBeFalse();
});

it('excludes every offer a carrier carries, mapped or not, for Exclude, Amazon Buy Shipping, OnTrac', function (): void {
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $onTracGround = CarrierService::factory()->create(['carrier_id' => $onTrac->id, 'service_code' => 'ONTRAC_GROUND']);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->excludeCarrier($onTrac, ShippingRuleSource::Amazon)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->excludes(ruleAmazonOffer(null, carrierId: $onTrac->id, externalServiceId: 'ONTRAC_NEXT_DAY')))->toBeTrue()
        ->and($result->excludes(ruleAmazonOffer($onTracGround)))->toBeTrue()
        ->and($result->excludes(ruleAmazonOffer(ruleUpsGround())))->toBeFalse()
        ->and($result->excludes(ruleDirectRate($onTracGround)))->toBeFalse();
});

it('excludes Shopify blind purchases by source, by carrier or by the service a rule names', function (): void {
    $row = ruleShopifyRow();
    $other = ruleShopifyRow('ups_shipping:03');
    $shipment = ruleShipment()->create();
    $offer = fn (CarrierService $service): BlindPurchaseOffer => new BlindPurchaseOffer(
        source: ShopifyAdapter::CARRIER_NAME,
        sourceLabel: ShopifyAdapter::SOURCE_LABEL,
        serviceCode: (string) ShopifyAdapter::serviceCodeFor($service->id),
        selectionLabel: $service->name,
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    );
    $auto = new BlindPurchaseOffer(
        source: ShopifyAdapter::CARRIER_NAME,
        sourceLabel: ShopifyAdapter::SOURCE_LABEL,
        serviceCode: ShopifyAdapter::AUTO_SERVICE_CODE,
        selectionLabel: ShopifyAdapter::AUTO_SELECTION_LABEL,
    );

    ShippingRule::factory()->excludeService()->create(['carrier_service_id' => $row->id]);
    $byService = app(RuleEvaluator::class)->evaluate($shipment);

    ShippingRule::query()->delete();
    ShippingRule::factory()->excludeService()->anyService()->create(['carrier_id' => $other->carrier_id]);
    $byCarrier = app(RuleEvaluator::class)->evaluate($shipment);

    ShippingRule::query()->delete();
    ShippingRule::factory()->excludeService()->source(ShippingRuleSource::Shopify)->anyService()->create();
    $bySource = app(RuleEvaluator::class)->evaluate($shipment);

    expect($byService->excludesBlindOffer($offer($row)))->toBeTrue()
        ->and($byService->excludesBlindOffer($offer($other)))->toBeFalse()
        // Shopify's own choice has no carrier or service before it is bought.
        ->and($byService->excludesBlindOffer($auto))->toBeFalse()
        ->and($byCarrier->excludesBlindOffer($offer($other)))->toBeTrue()
        ->and($byCarrier->excludesBlindOffer($offer($row)))->toBeFalse()
        ->and($byCarrier->excludesBlindOffer($auto))->toBeFalse()
        ->and($bySource->excludesBlindOffer($offer($other)))->toBeTrue()
        ->and($bySource->excludesBlindOffer($auto))->toBeTrue()
        ->and($bySource->excludes(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('reads conditions stored in any shape but match-all as unreadable, not as no conditions', function (string $stored): void {
    $service = ruleUpsGround();
    $shipment = ruleShipment()->create();
    $rule = ShippingRule::factory()->excludeService()->create(['carrier_service_id' => $service->id]);

    // Written past the model's cast, as a hand-edited or future row would be.
    DB::table('shipping_rules')->where('id', $rule->id)->update(['conditions' => $stored]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasUnreadableRules())->toBeTrue()
        ->and($result->excludes(ruleDirectRate($service)))->toBeFalse();
})->with([
    'an empty object' => ['{}'],
    'the old empty list' => ['[]'],
    'the old list of conditions' => ['[{"type":"weight","data":{"operator":">=","value":1}}]'],
    'match any' => ['{"match":"any","conditions":[]}'],
    'no match' => ['{"conditions":[]}'],
    'no conditions key' => ['{"match":"all"}'],
    'conditions as an object' => ['{"match":"all","conditions":{"a":{"type":"weight","data":{}}}}'],
    'conditions as an empty object' => ['{"match":"all","conditions":{}}'],
    'conditions as null' => ['{"match":"all","conditions":null}'],
    'invalid JSON' => ['{"match":'],
    'a scalar' => ['"weight"'],
]);

it('reads all of no conditions, or null, as no conditions', function (?string $stored): void {
    $service = ruleUpsGround();
    $shipment = ruleShipment()->create();
    $rule = ShippingRule::factory()->excludeService()->create(['carrier_service_id' => $service->id]);

    DB::table('shipping_rules')->where('id', $rule->id)->update(['conditions' => $stored]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasUnreadableRules())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($service)))->toBeTrue();
})->with([
    'all of nothing' => ['{"match":"all","conditions":[]}'],
    'null' => [null],
]);

it('names the shipping method an unreadable rule is on', function (): void {
    $method = ShippingMethod::factory()->create(['name' => 'Economy']);
    $shipment = ruleShipment()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->excludeService()->withConditions([['type' => 'future_condition_type', 'data' => []]])->create([
        'name' => 'Hold oversize',
        'shipping_method_id' => $method->id,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->unreadableRuleMessages())->toBe(["Rule “Hold oversize” on the shipping method “Economy” has a condition that can't be checked."]);
});

it('ignores an unreadable rule outside the shipment\'s scope', function (array $scope): void {
    $method = ShippingMethod::factory()->create();
    $client = Client::factory()->create();
    $shipment = ruleShipment()->create(['shipping_method_id' => $method->id, 'client_id' => $client->id]);

    ShippingRule::factory()->excludeService()->withConditions([['type' => 'future_condition_type', 'data' => []]])->create([
        ...$scope,
    ]);

    expect(app(RuleEvaluator::class)->evaluate($shipment)->hasUnreadableRules())->toBeFalse();
})->with([
    'another shipping method' => [fn (): array => ['shipping_method_id' => ShippingMethod::factory()->create()->id]],
    'another client' => [fn (): array => ['client_id' => Client::factory()->create()->id]],
]);

it('matches an Offer at redemption by the kind of source that sold it', function (string $offerKind, ShippingRuleSource $ruleSource, bool $excluded): void {
    $service = ruleUpsGround();
    $shipment = ruleShipment()->create();

    $offer = match ($offerKind) {
        'direct' => ShippingOffer::factory()->direct()->create(),
        'buy shipping' => ShippingOffer::factory()->create([
            'postage_data_source_id' => DataSource::factory()->amazon()->create()->id,
            'purchase_context' => [AmazonBuyShippingService::CHANNEL_TYPE_KEY => AmazonChannelType::Amazon->value],
        ]),
        'amazon shipping' => ShippingOffer::factory()->create([
            'postage_data_source_id' => DataSource::factory()->amazon()->create()->id,
            'purchase_context' => [AmazonBuyShippingService::CHANNEL_TYPE_KEY => AmazonChannelType::External->value],
        ]),
        default => throw new InvalidArgumentException("Unknown offer kind {$offerKind}"),
    };
    $offer->update(['carrier_service_id' => $service->id, 'carrier_id' => $service->carrier_id]);

    ShippingRule::factory()->excludeService()->source($ruleSource)->create(['carrier_service_id' => $service->id]);

    expect(app(RuleEvaluator::class)->evaluate($shipment)->excludesOffer($offer->fresh()))->toBe($excluded);
})->with([
    'direct, by a direct rule' => ['direct', ShippingRuleSource::Direct, true],
    'direct, by an Amazon rule' => ['direct', ShippingRuleSource::Amazon, false],
    'Buy Shipping, by an Amazon rule' => ['buy shipping', ShippingRuleSource::Amazon, true],
    'Buy Shipping, by a direct rule' => ['buy shipping', ShippingRuleSource::Direct, false],
    'Amazon Shipping on a connection, by a direct rule' => ['amazon shipping', ShippingRuleSource::Direct, true],
    'Amazon Shipping on a connection, by an Amazon rule' => ['amazon shipping', ShippingRuleSource::Amazon, false],
    'any source' => ['buy shipping', ShippingRuleSource::Any, true],
]);
