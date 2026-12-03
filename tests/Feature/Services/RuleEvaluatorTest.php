<?php

use App\DataTransferObjects\PostageSources\ObservedServiceIdentity;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Enums\AmazonChannelType;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleSoldThrough;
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

    expect($result->hasPreference())->toBeFalse()
        ->and($result->shouldFilterRates())->toBeFalse()
        ->and($result->exclusions)->toBe([]);
});

it('scopes a Try first rule to the quoted rates of its services, sold through any priced source', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst($service)->forMethods($method)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // A scope, never a rate built before quoting: the rule's choice is judged
    // on a real price and delivery date (`project-review/18`).
    expect($result->hasPreference())->toBeTrue()
        ->and($result->preference->kind)->toBeNull()
        ->and($result->preference->carrierServiceIds)->toBe([$service->id]);
});

it('scopes a Try first rule naming a service sold on a connection to its quoted rates', function (): void {
    $service = amazonShippingGround();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst($service)->forMethods($method)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);
    $direct = new RateResponse(carrier: Carrier::AMAZON_SHIPPING, serviceCode: 'std-us-swa-mfn', serviceName: 'Amazon Shipping Ground', price: 7.9, carrierServiceId: $service->id);

    expect($result->hasPreference())->toBeTrue()
        ->and($result->preference->carrierServiceIds)->toBe([$service->id])
        ->and($result->preference?->matchesRate($direct))->toBeTrue();
});

it('excludes the services a Never use rule names', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'FedEx']);
    $service = CarrierService::factory()->fedexGround()->create(['carrier_id' => $carrier->id]);
    $method = ShippingMethod::factory()->create();
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->neverUse()->forMethods($method)->targetingServices($service)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse()
        ->and($result->shouldFilterRates())->toBeTrue()
        ->and($result->excludes(ruleDirectRate($service)))->toBeTrue();
});

it('evaluates rules in priority order', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'UPS']);
    $groundService = CarrierService::factory()->upsGround()->create(['carrier_id' => $carrier->id]);
    $nextDayService = CarrierService::factory()->upsNextDay()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    // Ranked first
    ShippingRule::factory()->tryFirst($groundService)->create([
        'priority' => 0,
    ]);

    // Ranked second
    ShippingRule::factory()->tryFirst($nextDayService)->create([
        'priority' => 10,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // The highest-ranked Try first rule wins
    expect($result->preference->carrierServiceIds)->toBe([$groundService->id]);
});

it('skips disabled rules', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->tryFirst($service)->disabled()->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse();
});

it('scopes rules to specific shipping method', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $methodA = ShippingMethod::factory()->create();
    $methodB = ShippingMethod::factory()->create();
    $shipment = Shipment::factory()->create(['shipping_method_id' => $methodA->id]);

    // Rule only applies to method B
    ShippingRule::factory()->tryFirst($service)->forMethods($methodB)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse();
});

it('applies a rule listing no methods to every method', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->tryFirst($service)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue()
        ->and($result->preference->carrierServiceIds)->toBe([$service->id]);
});

it('collects a Never use rule ranked above the Try first rule that wins', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'FedEx']);
    $excludeService = CarrierService::factory()->fedexGround()->create(['carrier_id' => $carrier->id]);
    $useService = CarrierService::factory()->fedexExpress()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->neverUse()->targetingServices($excludeService)->create([
        'priority' => 0,
    ]);

    ShippingRule::factory()->tryFirst($useService)->create([
        'priority' => 10,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue()
        ->and($result->excludes(ruleDirectRate($excludeService)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate($useService)))->toBeFalse();
});

// --- Condition evaluation tests ---

it('matches rule with weight condition when package weight satisfies operator', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 20]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreference())->toBeTrue();
});

it('skips rule with weight condition when weight does not match', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 10]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreference())->toBeFalse();
});

it('matches weight between condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 12]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'weight', 'data' => ['operator' => 'between', 'value' => 8, 'max_value' => 16]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreference())->toBeTrue();
});

it('matches a destination in one of its regions', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'NY',
        'country' => 'US',
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-CA', 'US-NY', 'US-TX']]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('skips a destination outside the regions the condition names', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'HI',
        'country' => 'US',
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-CA', 'US-NY', 'US-TX']]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse();
});

it('matches Alaska by its region', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'AK',
        'country' => 'US',
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-AK', 'US-HI']]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('matches a destination not in the US', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->international()->create();

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'not_in', 'countries' => ['US']]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('matches a postal code prefix', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'CA',
        'country' => 'US',
        'postal_code' => '90210-1234',
        'validated_postal_code' => null,
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'postal_code', 'data' => ['operator' => 'starts_with', 'codes' => ['90', '10']]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('skips a destination in a region the condition excludes', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'CA',
        'country' => 'US',
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'not_in', 'countries' => ['US'], 'regions' => ['US-CA', 'US-NY']]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse();
});

it('matches order_value condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create(['value' => 150.00]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 100]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('matches item_count condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();
    ShipmentItem::factory()->count(3)->create([
        'shipment_id' => $shipment->id,
        'quantity' => 2,
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'item_count', 'data' => ['operator' => '>=', 'value' => 5]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // 3 items x 2 qty = 6, >= 5
    expect($result->hasPreference())->toBeTrue();
});

it('matches channel condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $channel = Channel::factory()->create();
    $shipment = ruleShipment()->create(['channel_id' => $channel->id]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'channel', 'data' => ['operator' => 'is', 'channel_id' => $channel->id]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('skips channel is_not condition when channel matches', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $channel = Channel::factory()->create();
    $shipment = ruleShipment()->create(['channel_id' => $channel->id]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'channel', 'data' => ['operator' => 'is_not', 'channel_id' => $channel->id]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse();
});

it('matches residential condition', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->residential()->create();

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('uses the conservative residential fallback when classification is unknown', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'residential' => null,
        'validated_residential' => null,
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('skips residential condition when shipment is commercial', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->commercial()->create();

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse();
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

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
        ['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-CA', 'US-NY', 'US-TX']]],
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 100]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreference())->toBeTrue();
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

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
        ['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-CA', 'US-NY', 'US-TX']]], // Fails
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 100]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment, $package);

    expect($result->hasPreference())->toBeFalse();
});

it('matches rule with null conditions', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->tryFirst($service)->create([
        'conditions' => null,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('matches rule with all of no conditions', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->tryFirst($service)->withConditions([])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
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
    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('uses validated address fields when available for destination conditions', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create([
        'state_or_province' => 'XX', // Invalid original
        'country' => 'US',
        'validated_state_or_province' => 'NY', // Corrected by validation
    ]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-CA', 'US-NY', 'US-TX']]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('applies nothing for a rule with a condition it cannot read, and names the rule', function (array $condition): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    $use = ShippingRule::factory()->tryFirst($service)->withConditions([$condition])->create([
        'name' => 'Unreadable use',
    ]);
    $exclude = ShippingRule::factory()->neverUse()->withConditions([$condition])->targetingServices($service)->create([
        'name' => 'Unreadable exclude',
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // Neither a match nor a non-match: an exclusion read as "no match"
    // would silently lapse, and one read as a match would apply unchecked.
    expect($result->hasPreference())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($service)))->toBeFalse()
        ->and($result->hasUnreadableRules())->toBeTrue()
        ->and(array_map(fn ($rule) => $rule->ruleId, $result->unreadableRules))->toEqualCanonicalizing([$use->id, $exclude->id])
        ->and(array_map(fn (UnreadableRule $rule): string => $rule->message(), $result->unreadableRules))->toContain("Rule “Unreadable exclude” has a condition that can't be checked.");
})->with([
    'an unknown type' => [['type' => 'future_condition_type', 'data' => ['foo' => 'bar']]],
    'no type' => [['data' => ['zone' => 'continental_us']]],
    'an empty country list' => [['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => []]]],
    'an unknown destination operator' => [['type' => 'destination', 'data' => ['operator' => 'near', 'countries' => ['US']]]],
    'an unknown preset' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'atlantis']]],
    'an empty postal code list' => [['type' => 'postal_code', 'data' => ['operator' => 'in', 'codes' => []]]],
    'a removed zone condition' => [['type' => 'destination_zone', 'data' => ['zone' => 'continental_us']]],
    'a removed state condition' => [['type' => 'destination_state', 'data' => ['operator' => 'in', 'states' => ['CA']]]],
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

    ShippingRule::factory()->neverUse()->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-NY']]],
        ['type' => 'future_condition_type', 'data' => []],
    ])->targetingServices($service)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    // Whatever the unreadable condition says, the rule would not apply.
    expect($result->hasUnreadableRules())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($service)))->toBeFalse();
});

it('applies a Never use rule ranked below the Try first rule that wins', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'FedEx']);
    $useService = CarrierService::factory()->fedexExpress()->create(['carrier_id' => $carrier->id]);
    $excludeService = CarrierService::factory()->fedexGround()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->tryFirst($useService)->create([
        'priority' => 0,
    ]);
    ShippingRule::factory()->neverUse()->targetingServices($excludeService)->create([
        'priority' => 10,
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue()
        ->and($result->preference->carrierServiceIds)->toBe([$useService->id])
        ->and($result->excludes(ruleDirectRate($excludeService)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate($useService)))->toBeFalse();
});

it('does not apply a client-specific rule to a shipment belonging to a different client', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);

    $clientA = Client::factory()->create();
    $clientB = Client::factory()->create();

    $shipment = ruleShipment()->create(['client_id' => $clientB->id]);

    ShippingRule::factory()->tryFirst($service)->forClients($clientA)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse();
});

it('applies a rule listing no clients to shipments from any client', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);

    $client = Client::factory()->create();
    $shipment = ruleShipment()->create(['client_id' => $client->id]);

    ShippingRule::factory()->tryFirst($service)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('applies a client-specific rule only to shipments for that client', function (): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);

    $client = Client::factory()->create();
    $shipment = ruleShipment()->create(['client_id' => $client->id]);

    ShippingRule::factory()->tryFirst($service)->forClients($client)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeTrue();
});

it('matches an Amazon program condition only on an order enrolled in that program', function (string $program, ?array $metadata, bool $matches): void {
    $carrier = Carrier::factory()->create(['name' => 'USPS']);
    $service = CarrierService::factory()->uspsPriority()->create(['carrier_id' => $carrier->id]);
    $shipment = ruleShipment()->create(['metadata' => $metadata]);

    ShippingRule::factory()->tryFirst($service)->withConditions([
        ['type' => 'amazon_program', 'data' => ['program' => $program]],
    ])->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBe($matches);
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

// --- Scope, targets and actions (`shipping-rules/03`) ---

/**
 * A shipment whose method lists every catalog service that exists when it is
 * created, so a Try first rule for every method naming one of them may pick it. A shipment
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

it('prefers only the direct rate for a Try first rule sold through Direct, never Amazon\'s', function (): void {
    $ground = ruleUpsGround();
    $method = ruleMethodAskingAmazon([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst($ground)->soldThrough(ShippingRuleSoldThrough::Direct)->forMethods($method)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preference->kind)->toBe(PostageSourceKind::Direct)
        ->and($result->preference?->matchesRate(ruleDirectRate($ground)))->toBeTrue()
        ->and($result->preference?->matchesRate(ruleAmazonOffer($ground)))->toBeFalse();
});

it('ranks one service across direct and Amazon for a Try first rule sold through Any', function (): void {
    $ground = ruleUpsGround();
    $method = ruleMethodAskingAmazon([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst($ground)->forMethods($method)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preference->kind)->toBeNull()
        ->and($result->preference->isBlind())->toBeFalse()
        ->and($result->preference?->matchesRate(ruleDirectRate($ground)))->toBeTrue()
        ->and($result->preference?->matchesRate(ruleAmazonOffer($ground)))->toBeTrue()
        ->and($result->preference?->matchesRate(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('prefers any Amazon offer for a Try first rule sold through Amazon with no services', function (): void {
    $method = ruleMethodAskingAmazon([]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($method)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preference?->matchesRate(ruleAmazonOffer(null)))->toBeTrue()
        ->and($result->preference?->matchesRate(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('names the Shopify blind purchase a Try first rule sold through Shopify names, by the service\'s mapped code', function (): void {
    $row = ruleShopifyRow();
    $method = ruleAllowShopify(ruleMethodListing([$row]));
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst($row)->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($method)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preference->isBlind())->toBeTrue()
        ->and($result->preference->blindPurchaseId())->toBe(BlindPurchaseOffer::identifier(ShopifyAdapter::CARRIER_NAME, 'usps:GroundAdvantage'))
        // A blind purchase is never a rate to highlight.
        ->and($result->preference?->matchesRate(ruleDirectRate($row)))->toBeFalse();
});

it('names Shopify\'s own choice for a Try first rule sold through Shopify with no services', function (): void {
    $method = ruleAllowShopify(ruleMethodListing([ruleUpsGround()]), auto: true);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($method)->create();

    expect(app(RuleEvaluator::class)->evaluate($shipment)->preference->blindPurchaseId())->toBe('Shopify:auto');
});

it('names no blind purchase for a service Shopify has no mapping for', function (): void {
    $ground = ruleUpsGround();
    $method = ruleAllowShopify(ruleMethodListing([$ground]));
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->tryFirst($ground)->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($method)->create();

    expect(app(RuleEvaluator::class)->evaluate($shipment)->preference->blindPurchaseId())->toBeNull();
});

it('never merges Try first rules: only the highest-ranked one counts, permitted here or not', function (): void {
    $ground = ruleUpsGround();
    $unlisted = CarrierService::factory()->upsNextDay()->create(['carrier_id' => $ground->carrier_id]);
    $method = ruleMethodListing([$ground]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);

    // The method doesn't list it, so automation rate shops rather than fall
    // to the next Try first rule (shipping-rules PRD decision 2).
    ShippingRule::factory()->tryFirst($unlisted)->create(['priority' => 0]);
    ShippingRule::factory()->tryFirst($ground)->create(['priority' => 10]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preference->carrierServiceIds)->toBe([$unlisted->id])
        ->and($result->preference?->matchesRate(ruleDirectRate($ground)))->toBeFalse();
});

it('applies every exclusion whatever its rank, and keeps Don\'t buy automatically apart from Never use', function (): void {
    $ground = ruleUpsGround();
    $fedex = CarrierService::factory()->fedexGround()->create();
    $usps = CarrierService::factory()->uspsPriority()->create();
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->tryFirst($ground)->create(['priority' => 0]);
    ShippingRule::factory()->neverUse()->targetingServices($fedex)->create(['priority' => 10]);
    ShippingRule::factory()->dontBuyAutomatically()->targetingServices($usps)->create(['name' => 'Review USPS', 'priority' => 20]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->preference->carrierServiceIds)->toBe([$ground->id])
        ->and($result->excludes(ruleDirectRate($fedex)))->toBeTrue()
        // Don't buy automatically binds automation only: packers still see it.
        ->and($result->excludes(ruleDirectRate($usps)))->toBeFalse()
        ->and($result->withholdingRuleFor(ruleDirectRate($usps))?->ruleName)->toBe('Review USPS')
        ->and($result->withholdingRuleFor(ruleDirectRate($ground)))->toBeNull();
});

it('withholds every offer for Hold for a person', function (): void {
    $shipment = ruleShipment()->create();
    ShippingRule::factory()->holdForPerson()->create(['name' => 'International review']);

    $result = app(RuleEvaluator::class)->evaluate($shipment);
    $auto = new BlindPurchaseOffer(ShopifyAdapter::CARRIER_NAME, ShopifyAdapter::SOURCE_LABEL, ShopifyAdapter::AUTO_SERVICE_CODE, ShopifyAdapter::AUTO_SELECTION_LABEL);

    expect($result->shouldFilterRates())->toBeFalse()
        ->and($result->withholdingRuleFor(ruleDirectRate(ruleUpsGround()))?->ruleName)->toBe('International review')
        ->and($result->withholdingRuleFor(ruleAmazonOffer(null))?->ruleName)->toBe('International review')
        ->and($result->excludesBlindOffer($auto))->toBeFalse()
        ->and($result->excludesBlindOfferFromAutomation($auto))->toBeTrue();
});

it('applies a rule only on its methods and for its clients', function (bool $onListedMethod, bool $forListedClient, bool $applies): void {
    $economy = ShippingMethod::factory()->create();
    $standard = ShippingMethod::factory()->create();
    $other = ShippingMethod::factory()->create();
    $client = Client::factory()->create();
    $fedex = CarrierService::factory()->fedexGround()->create();

    ShippingRule::factory()->neverUse()->targetingServices($fedex)->forMethods($economy, $standard)->forClients($client)->create();

    foreach ([$economy, $standard] as $method) {
        $shipment = Shipment::factory()->create([
            'shipping_method_id' => $onListedMethod ? $method->id : $other->id,
            'client_id' => $forListedClient ? $client->id : Client::factory()->create()->id,
        ]);

        expect(app(RuleEvaluator::class)->evaluate($shipment)->excludes(ruleDirectRate($fedex)))->toBe($applies);
    }
})->with([
    'a listed method, the listed client' => [true, true, true],
    'another method, the listed client' => [false, true, false],
    'a listed method, another client' => [true, false, false],
]);

it('picks nothing for a shipment with no method, and keeps its exclusions', function (): void {
    $excluded = CarrierService::factory()->fedexGround()->create();
    $shipment = Shipment::factory()->withoutShippingMethod()->create();

    ShippingRule::factory()->neverUse()->targetingServices($excluded)->create(['priority' => 0]);
    ShippingRule::factory()->tryFirst(ruleUpsGround())->create(['priority' => 1]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasPreference())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($excluded)))->toBeTrue();
});

it('excludes a service from every source for Never use sold through Any', function (): void {
    $ground = ruleUpsGround();
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->neverUse()->targetingServices($ground)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->excludes(ruleDirectRate($ground)))->toBeTrue()
        ->and($result->excludes(ruleAmazonOffer($ground)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('narrows a carrier target by Sold through: UPS sold through Amazon leaves direct UPS', function (): void {
    $ground = ruleUpsGround();
    $ups = $ground->carrier;
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->neverUse()->targetingCarriers($ups)->soldThrough(ShippingRuleSoldThrough::Amazon)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->excludes(ruleAmazonOffer($ground)))->toBeTrue()
        // A carrier matches every offer it carries, unmapped ones included.
        ->and($result->excludes(ruleAmazonOffer(null, carrierId: $ups->id, externalServiceId: 'UPS_SURE_POST')))->toBeTrue()
        ->and($result->excludes(ruleDirectRate($ground)))->toBeFalse()
        ->and($result->excludes(ruleAmazonOffer(CarrierService::factory()->fedexGround()->create())))->toBeFalse();
});

it('matches an offer whose service is listed or whose carrier is listed, across carriers', function (): void {
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $onTracGround = CarrierService::factory()->create(['carrier_id' => $onTrac->id, 'service_code' => 'ONTRAC_GROUND']);
    $fedexGround = CarrierService::factory()->fedexGround()->create();
    $shipment = ruleShipment()->create();

    // A carrier plus another carrier's service is a valid exclusion.
    ShippingRule::factory()->neverUse()->targetingCarriers($onTrac)->targetingServices($fedexGround)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->excludes(ruleDirectRate($onTracGround)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate($fedexGround)))->toBeTrue()
        ->and($result->excludes(ruleDirectRate(ruleUpsGround())))->toBeFalse();
});

it('matches every offer a source sells for a rule with no targets', function (): void {
    $shipment = ruleShipment()->create();

    ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Amazon)->create();

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->excludes(ruleAmazonOffer(null)))->toBeTrue()
        ->and($result->excludes(ruleAmazonOffer(ruleUpsGround())))->toBeTrue()
        ->and($result->excludes(ruleDirectRate(ruleUpsGround())))->toBeFalse();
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

    ShippingRule::factory()->neverUse()->targetingServices($row)->create();
    $byService = app(RuleEvaluator::class)->evaluate($shipment);

    ShippingRule::query()->delete();
    ShippingRule::factory()->neverUse()->targetingCarriers($other->carrier)->create();
    $byCarrier = app(RuleEvaluator::class)->evaluate($shipment);

    ShippingRule::query()->delete();
    ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Shopify)->create();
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
    $rule = ShippingRule::factory()->neverUse()->targetingServices($service)->create();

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
    $rule = ShippingRule::factory()->neverUse()->targetingServices($service)->create();

    DB::table('shipping_rules')->where('id', $rule->id)->update(['conditions' => $stored]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect($result->hasUnreadableRules())->toBeFalse()
        ->and($result->excludes(ruleDirectRate($service)))->toBeTrue();
})->with([
    'all of nothing' => ['{"match":"all","conditions":[]}'],
    'null' => [null],
]);

it('names an unreadable rule, whatever its scope', function (): void {
    $method = ShippingMethod::factory()->create(['name' => 'Economy']);
    $shipment = ruleShipment()->create(['shipping_method_id' => $method->id]);

    ShippingRule::factory()->holdForPerson()->forMethods($method)->withConditions([['type' => 'future_condition_type', 'data' => []]])->create([
        'name' => 'Hold oversize',
    ]);

    $result = app(RuleEvaluator::class)->evaluate($shipment);

    expect(array_map(fn (UnreadableRule $rule): string => $rule->message(), $result->unreadableRules))->toBe(["Rule “Hold oversize” has a condition that can't be checked."]);
});

it('ignores an unreadable rule outside the shipment\'s scope', function (string $scope): void {
    $method = ShippingMethod::factory()->create();
    $client = Client::factory()->create();
    $shipment = ruleShipment()->create(['shipping_method_id' => $method->id, 'client_id' => $client->id]);

    $factory = ShippingRule::factory()->holdForPerson()->withConditions([['type' => 'future_condition_type', 'data' => []]]);

    ($scope === 'method'
        ? $factory->forMethods(ShippingMethod::factory()->create())
        : $factory->forClients(Client::factory()->create()))->create();

    expect(app(RuleEvaluator::class)->evaluate($shipment)->hasUnreadableRules())->toBeFalse();
})->with([
    'another shipping method' => ['method'],
    'another client' => ['client'],
]);

it('matches an Offer at redemption by the kind of source that sold it', function (string $offerKind, ShippingRuleSoldThrough $soldThrough, bool $excluded): void {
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

    ShippingRule::factory()->neverUse()->targetingServices($service)->soldThrough($soldThrough)->create();

    expect(app(RuleEvaluator::class)->evaluate($shipment)->excludesOffer($offer->fresh()))->toBe($excluded);
})->with([
    'direct, by a direct rule' => ['direct', ShippingRuleSoldThrough::Direct, true],
    'direct, by an Amazon rule' => ['direct', ShippingRuleSoldThrough::Amazon, false],
    'Buy Shipping, by an Amazon rule' => ['buy shipping', ShippingRuleSoldThrough::Amazon, true],
    'Buy Shipping, by a direct rule' => ['buy shipping', ShippingRuleSoldThrough::Direct, false],
    'Amazon Shipping on a connection, by a direct rule' => ['amazon shipping', ShippingRuleSoldThrough::Direct, true],
    'Amazon Shipping on a connection, by an Amazon rule' => ['amazon shipping', ShippingRuleSoldThrough::Amazon, false],
    'any source' => ['buy shipping', ShippingRuleSoldThrough::Any, true],
]);
