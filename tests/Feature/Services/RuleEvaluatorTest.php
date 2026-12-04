<?php

use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\Enums\AmazonChannelType;
use App\Enums\PostageSource;
use App\Enums\RuleConditionOutcome;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\ShippingRule;
use App\Services\AmazonBuyShippingService;
use App\Services\RuleEvaluator;
use Illuminate\Support\Facades\DB;

function makeEvalShipment(array $attributes = []): Shipment
{
    return Shipment::factory()->create([
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
        'value' => 100.00,
        ...$attributes,
    ]);
}

function makeEvalPackage(Shipment $shipment, float $weight = 2.0): Package
{
    return Package::factory()->for($shipment)->create(['weight' => $weight]);
}

it('returns an empty plan when no rules exist', function (): void {
    $shipment = makeEvalShipment();
    $plan = app(RuleEvaluator::class)->planFor($shipment);

    expect($plan)->toBeInstanceOf(ShippingRulePlan::class)
        ->and($plan->holds)->toBeEmpty()
        ->and($plan->hardBlocks)->toBeEmpty()
        ->and($plan->automationBlocks)->toBeEmpty()
        ->and($plan->priceLimits)->toBeEmpty()
        ->and($plan->unreadableRules)->toBeEmpty()
        ->and($plan->routingRules)->toBeEmpty()
        ->and($plan->alsoRateShopRules)->toBeEmpty()
        ->and($plan->extraCarrierServiceIds)->toBeEmpty()
        ->and($plan->specialServices)->toBeEmpty()
        ->and($plan->trace->entries)->toBeEmpty();
});

it('scopes rules by shipping method, client, and enabled status', function (): void {
    [$methodA, $methodB] = ShippingMethod::factory()->count(2)->create();
    [$clientA, $clientB] = Client::factory()->count(2)->create();

    ShippingRule::factory()->holdForPerson()->forMethods($methodA)->forClients($clientA)->create(['name' => 'Matched exact']);
    ShippingRule::factory()->holdForPerson()->create(['name' => 'Matched global']);
    ShippingRule::factory()->holdForPerson()->forMethods($methodB)->create(['name' => 'Wrong method']);
    ShippingRule::factory()->holdForPerson()->forClients($clientB)->create(['name' => 'Wrong client']);
    ShippingRule::factory()->holdForPerson()->disabled()->create(['name' => 'Disabled']);

    $shipment = makeEvalShipment(['shipping_method_id' => $methodA->id, 'client_id' => $clientA->id]);
    $plan = app(RuleEvaluator::class)->planFor($shipment);

    expect($plan->holdingRuleNames())->toEqualCanonicalizing(['Matched exact', 'Matched global'])
        ->and(collect($plan->trace->entries)->pluck('ruleName')->all())
        ->toEqualCanonicalizing(['Matched exact', 'Matched global']);
});

describe('top-level all and any condition matching', function (): void {
    it('evaluates match: all where all conditions must match', function (): void {
        $shipment = makeEvalShipment(['value' => 250.00]);
        $package = makeEvalPackage($shipment, weight: 5.0);

        ShippingRule::factory()->holdForPerson()->withConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 4]],
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 200]],
        ], 'all')->create(['name' => 'Both match']);

        ShippingRule::factory()->holdForPerson()->withConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 4]],
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 500]],
        ], 'all')->create(['name' => 'Second fails']);

        $plan = app(RuleEvaluator::class)->planFor($shipment, $package);

        expect($plan->holdingRuleNames())->toBe(['Both match'])
            ->and(collect($plan->trace->entries)->keyBy('ruleName')['Second fails']->outcome)->toBe(RuleConditionOutcome::NotMatched)
            ->and(collect($plan->trace->entries)->keyBy('ruleName')['Second fails']->conditionType)->toBe('order_value');
    });

    it('lets NotMatched win over Unreadable in match: all mode, while Matched + Unreadable is Unreadable', function (): void {
        $shipment = makeEvalShipment(['value' => 100.00]);
        $package = makeEvalPackage($shipment, weight: 5.0);

        // Unreadable first, then NotMatched -> NotMatched wins!
        ShippingRule::factory()->holdForPerson()->withConditions([
            ['type' => 'future_unknown', 'data' => []],
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 50]],
        ], 'all')->create(['name' => 'NotMatched beats unreadable']);

        // Matched + Unreadable -> Unreadable!
        ShippingRule::factory()->holdForPerson()->withConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 1]],
            ['type' => 'future_unknown', 'data' => []],
        ], 'all')->create(['name' => 'Matched then unreadable']);

        $plan = app(RuleEvaluator::class)->planFor($shipment, $package);
        $byName = collect($plan->trace->entries)->keyBy('ruleName');

        expect($byName['NotMatched beats unreadable']->outcome)->toBe(RuleConditionOutcome::NotMatched)
            ->and($byName['Matched then unreadable']->outcome)->toBe(RuleConditionOutcome::Unreadable)
            ->and($plan->hasUnreadableRules())->toBeTrue()
            ->and(array_map(fn ($r) => $r->ruleName, $plan->unreadableRules))->toBe(['Matched then unreadable'])
            ->and($plan->isHeld())->toBeFalse();
    });

    it('evaluates match: any where one Matched condition wins, even over Unreadable', function (): void {
        $shipment = makeEvalShipment(['value' => 100.00]);
        $package = makeEvalPackage($shipment, weight: 5.0);

        // Unreadable first, then Matched -> Matched wins!
        ShippingRule::factory()->holdForPerson()->withAnyConditions([
            ['type' => 'future_unknown', 'data' => []],
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 4]],
        ])->create(['name' => 'Matched beats unreadable']);

        // NotMatched + Unreadable -> Unreadable!
        ShippingRule::factory()->holdForPerson()->withAnyConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 50]],
            ['type' => 'future_unknown', 'data' => []],
        ])->create(['name' => 'NotMatched then unreadable']);

        // All NotMatched -> NotMatched!
        ShippingRule::factory()->holdForPerson()->withAnyConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 50]],
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 500]],
        ])->create(['name' => 'None match']);

        $plan = app(RuleEvaluator::class)->planFor($shipment, $package);
        $byName = collect($plan->trace->entries)->keyBy('ruleName');

        expect($byName['Matched beats unreadable']->outcome)->toBe(RuleConditionOutcome::Matched)
            ->and($plan->holdingRuleNames())->toBe(['Matched beats unreadable'])
            ->and($byName['NotMatched then unreadable']->outcome)->toBe(RuleConditionOutcome::Unreadable)
            ->and(array_map(fn ($r) => $r->ruleName, $plan->unreadableRules))->toBe(['NotMatched then unreadable'])
            ->and($byName['None match']->outcome)->toBe(RuleConditionOutcome::NotMatched);
    });

    it('matches empty conditions in both all and any modes, and rejects unknown match modes as unreadable', function (): void {
        $shipment = makeEvalShipment();

        ShippingRule::factory()->holdForPerson()->withConditions([], 'all')->create(['name' => 'Empty all']);
        ShippingRule::factory()->holdForPerson()->withAnyConditions([])->create(['name' => 'Empty any']);
        $broken = ShippingRule::factory()->holdForPerson()->create(['name' => 'Bad mode']);
        DB::table('shipping_rules')->where('id', $broken->id)->update(['conditions' => '{"match":"none","conditions":[]}']);

        $plan = app(RuleEvaluator::class)->planFor($shipment);

        expect($plan->holdingRuleNames())->toEqualCanonicalizing(['Empty all', 'Empty any'])
            ->and(array_map(fn ($r) => $r->ruleName, $plan->unreadableRules))->toBe(['Bad mode']);
    });
});

describe('unreadable actions fail safe', function (): void {
    it('treats an unregistered action type as an unreadable rule', function (): void {
        $shipment = makeEvalShipment();
        $rule = ShippingRule::factory()->withoutActions()->create(['name' => 'Future action']);
        DB::table('shipping_rule_actions')->insert([
            'shipping_rule_id' => $rule->id,
            'type' => 'teleporter_delivery',
            'config' => json_encode([]),
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = app(RuleEvaluator::class)->planFor($shipment);

        expect($plan->hasUnreadableRules())->toBeTrue()
            ->and($plan->unreadableRules)->toHaveCount(1)
            ->and($plan->unreadableRules[0]->ruleName)->toBe('Future action')
            ->and($plan->unreadableRules[0]->unreadableAction)->toBeTrue()
            ->and($plan->unreadableRules[0]->actionType)->toBe('teleporter_delivery')
            ->and($plan->unreadableRules[0]->message())->toBe("Rule “Future action” has an action that can't be checked.");
    });

    it('treats malformed action config, zero actions, or wrong-group actions as unreadable', function (): void {
        $shipment = makeEvalShipment();

        // 0 actions
        ShippingRule::factory()->withoutActions()->create(['name' => 'No actions']);

        // Malformed price limit config (negative)
        $badPrice = ShippingRule::factory()->withoutActions()->create(['name' => 'Bad price']);
        DB::table('shipping_rule_actions')->insert([
            'shipping_rule_id' => $badPrice->id,
            'type' => 'price_limit',
            'config' => json_encode(['price_limit' => -10]),
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Guardrail action attached to Routing rule
        $wrongGroup = ShippingRule::factory()->routing()->withoutActions()->create(['name' => 'Wrong group']);
        DB::table('shipping_rule_actions')->insert([
            'shipping_rule_id' => $wrongGroup->id,
            'type' => 'hold_for_person',
            'config' => json_encode([]),
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = app(RuleEvaluator::class)->planFor($shipment);

        expect($plan->hasUnreadableRules())->toBeTrue()
            ->and(array_map(fn ($r) => $r->ruleName, $plan->unreadableRules))
            ->toEqualCanonicalizing(['No actions', 'Bad price', 'Wrong group']);
    });

    it('does not flag an unregistered action when the rule conditions do not match', function (): void {
        $shipment = makeEvalShipment();
        $package = makeEvalPackage($shipment, weight: 2.0);
        $rule = ShippingRule::factory()->withoutActions()
            ->withConditions([['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 50]]])
            ->create(['name' => 'Non-matching future']);
        DB::table('shipping_rule_actions')->insert([
            'shipping_rule_id' => $rule->id,
            'type' => 'teleporter_delivery',
            'config' => json_encode([]),
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = app(RuleEvaluator::class)->planFor($shipment, $package);

        expect($plan->hasUnreadableRules())->toBeFalse()
            ->and($plan->trace->entries[0]->outcome)->toBe(RuleConditionOutcome::NotMatched);
    });
});

describe('guardrail actions and multi-action rules', function (): void {
    it('collects all actions from a multi-action guardrail rule into the plan', function (): void {
        $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
        $uspsPriority = CarrierService::factory()->uspsPriority()->create();
        $shipment = makeEvalShipment(['value' => 400.00]);

        ShippingRule::factory()
            ->priceLimit(35)
            ->blockForEveryone(carriers: [$onTrac])
            ->blockForAutomation(services: [$uspsPriority])
            ->withConditions([['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 300]]])
            ->create(['name' => 'High-value guardrails']);

        $plan = app(RuleEvaluator::class)->planFor($shipment);

        $onTracRate = new RateResponse('OnTrac', 'C', 'Ground', 10.00, carrierId: $onTrac->id);
        $priorityRate = new RateResponse('USPS', 'PRIORITY_MAIL', 'Priority Mail', 12.00, carrierServiceId: $uspsPriority->id, carrierId: $uspsPriority->carrier_id);
        $expensiveUps = new RateResponse('UPS', '03', 'Ground', 45.00, carrierServiceId: 999, carrierId: 999);
        $cheapUps = new RateResponse('UPS', '03', 'Ground', 15.00, carrierServiceId: 999, carrierId: 999);

        expect($plan->hardBlocks)->toHaveCount(1)
            ->and($plan->automationBlocks)->toHaveCount(1)
            ->and($plan->priceLimits)->toHaveCount(1)
            ->and($plan->excludes($onTracRate))->toBeTrue()
            ->and($plan->excludes($priorityRate))->toBeFalse()
            ->and($plan->withholdingRuleFor($priorityRate)?->ruleName)->toBe('High-value guardrails')
            ->and($plan->withholdingRuleFor($expensiveUps)?->ruleName)->toBe('High-value guardrails')
            ->and($plan->withholdingRuleFor($cheapUps))->toBeNull();
    });

    it('matches Offers at redemption by source kind for Block (Everyone) rules', function (string $offerKind, ShippingRuleSoldThrough $soldThrough, bool $excluded): void {
        $ups = Carrier::factory()->create(['name' => Carrier::UPS]);
        $service = CarrierService::factory()->upsGround()->for($ups)->create();
        $shipment = makeEvalShipment();
        $package = makeEvalPackage($shipment);

        $source = DataSource::factory()->amazon()->create();
        $account = CarrierAccount::factory()->for($ups)->create();

        $offer = ShippingOffer::factory()->for($package)->create([
            'carrier' => $service->carrier->name,
            'carrier_id' => $service->carrier_id,
            'carrier_service_id' => $service->id,
            'service_code' => $service->service_code,
            'service_name' => $service->name,
            'postage_source' => $offerKind === 'direct' ? PostageSource::CarrierAccount : PostageSource::PostageDataSource,
            'carrier_account_id' => $offerKind === 'direct' ? $account->id : null,
            'postage_data_source_id' => $offerKind === 'direct' ? null : $source->id,
            'purchase_context' => match ($offerKind) {
                'buy shipping' => [AmazonBuyShippingService::CHANNEL_TYPE_KEY => AmazonChannelType::Amazon->value],
                'amazon shipping' => [AmazonBuyShippingService::CHANNEL_TYPE_KEY => AmazonChannelType::External->value],
                default => [],
            },
        ]);

        ShippingRule::factory()
            ->blockForEveryone(soldThrough: $soldThrough, services: [$service])
            ->create();

        expect(app(RuleEvaluator::class)->planFor($shipment, $package)->excludesOffer($offer->fresh()))->toBe($excluded);
    })->with([
        'direct, by a direct rule' => ['direct', ShippingRuleSoldThrough::Direct, true],
        'direct, by an Amazon rule' => ['direct', ShippingRuleSoldThrough::Amazon, false],
        'Buy Shipping, by an Amazon rule' => ['buy shipping', ShippingRuleSoldThrough::Amazon, true],
        'Buy Shipping, by a direct rule' => ['buy shipping', ShippingRuleSoldThrough::Direct, false],
        'Amazon Shipping on a connection, by a direct rule' => ['amazon shipping', ShippingRuleSoldThrough::Direct, true],
        'Amazon Shipping on a connection, by an Amazon rule' => ['amazon shipping', ShippingRuleSoldThrough::Amazon, false],
        'any source' => ['buy shipping', ShippingRuleSoldThrough::Any, true],
    ]);

    it('matches Shopify own choice on Price limit unless sold_through rules out Shopify', function (): void {
        $ups = Carrier::factory()->create(['name' => 'UPS']);
        $shipment = makeEvalShipment();
        $shopifyAuto = new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice");

        ShippingRule::factory()->priceLimit(30, carriers: [$ups])->create(['name' => 'UPS over $30']);
        expect(app(RuleEvaluator::class)->planFor($shipment)->withholdingRuleForBlindOffer($shopifyAuto)?->ruleName)->toBe('UPS over $30');

        ShippingRule::query()->delete();
        ShippingRule::factory()->priceLimit(30, soldThrough: ShippingRuleSoldThrough::Amazon)->create(['name' => 'Amazon over $30']);
        expect(app(RuleEvaluator::class)->planFor($shipment)->withholdingRuleForBlindOffer($shopifyAuto))->toBeNull();
    });
});
