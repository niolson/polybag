<?php

use App\Enums\ShippingRuleBlockScope;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\ShippingRuleAction;
use App\Models\ShippingRuleActionTarget;
use App\Models\SpecialService;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\BlockAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RequireAction;
use App\Services\ShippingRules\ShippingRuleActions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates a guardrail shipping rule with actions and FK targets via factory', function (): void {
    $service = CarrierService::factory()->create();
    $rule = ShippingRule::factory()->blockForEveryone(services: [$service])->create();

    expect($rule->exists)->toBeTrue()
        ->and($rule->group)->toBe(ShippingRuleGroup::Guardrail)
        ->and($rule->enabled)->toBeTrue()
        ->and($rule->actions)->toHaveCount(1)
        ->and($rule->actions->first()->type)->toBe(BlockAction::KEY)
        ->and($rule->actions->first()->blockScope())->toBe(ShippingRuleBlockScope::Everyone)
        ->and($rule->actions->first()->targetServices->pluck('id')->all())->toBe([$service->id]);
});

it('supports multi-action guardrail rules', function (): void {
    $ups = Carrier::factory()->create(['name' => 'UPS']);
    $rule = ShippingRule::factory()
        ->priceLimit(40)
        ->blockForAutomation(carriers: [$ups])
        ->create(['name' => 'Guardrail combo']);

    expect($rule->actions)->toHaveCount(2)
        ->and($rule->actions[0]->type)->toBe(PriceLimitAction::KEY)
        ->and($rule->actions[0]->priceLimit())->toBe(40.0)
        ->and($rule->actions[1]->type)->toBe(BlockAction::KEY)
        ->and($rule->actions[1]->targetCarriers->pluck('id')->all())->toBe([$ups->id])
        ->and($rule->sentence())->toBe('For every shipment, skip any rate over $40.00 and block UPS for automation.');
});

it('active scope filters disabled rules and orders by priority then id', function (): void {
    ShippingRule::factory()->holdForPerson()->create(['name' => 'Low Priority', 'priority' => 10]);
    ShippingRule::factory()->holdForPerson()->disabled()->create(['name' => 'Disabled', 'priority' => 0]);
    ShippingRule::factory()->holdForPerson()->create(['name' => 'High Priority', 'priority' => 0]);

    $active = ShippingRule::active()->get();

    expect($active)->toHaveCount(2)
        ->and($active->first()->name)->toBe('High Priority')
        ->and($active->last()->name)->toBe('Low Priority');
});

it('scopes to any number of methods and clients, and to all when it lists none', function (): void {
    [$economy, $standard] = ShippingMethod::factory()->count(2)->create();
    $client = Client::factory()->create();
    $scoped = ShippingRule::factory()->holdForPerson()->forMethods($economy, $standard)->forClients($client)->create();
    $everywhere = ShippingRule::factory()->holdForPerson()->create();
    $other = ShippingMethod::factory()->create();

    expect($scoped->shippingMethods->pluck('id')->all())->toEqualCanonicalizing([$economy->id, $standard->id])
        ->and($economy->shippingRules->pluck('id')->all())->toBe([$scoped->id])
        ->and($client->shippingRules->pluck('id')->all())->toBe([$scoped->id])
        ->and(ShippingRule::query()->forMethod($standard->id)->pluck('id')->all())->toEqualCanonicalizing([$scoped->id, $everywhere->id])
        ->and(ShippingRule::query()->forMethod($other->id)->pluck('id')->all())->toBe([$everywhere->id])
        ->and(ShippingRule::query()->forMethod(null)->pluck('id')->all())->toBe([$everywhere->id])
        ->and(ShippingRule::query()->forClient(null)->pluck('id')->all())->toBe([$everywhere->id]);
});

it('stores conditions as all or any of a list and rejects unknown match modes', function (): void {
    $conditions = [['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 5]]];
    $all = ShippingRule::factory()->holdForPerson()->withConditions($conditions)->create()->fresh();
    $any = ShippingRule::factory()->holdForPerson()->withAnyConditions($conditions)->create()->fresh();

    expect($all->conditions)->toBe(['match' => 'all', 'conditions' => $conditions])
        ->and($all->conditionMatch())->toBe('all')
        ->and($all->conditionList())->toBe($conditions)
        ->and($any->conditions)->toBe(['match' => 'any', 'conditions' => $conditions])
        ->and($any->conditionMatch())->toBe('any')
        ->and($any->conditionList())->toBe($conditions);

    DB::table('shipping_rules')->where('id', $any->id)->update(['conditions' => '{"match":"xor","conditions":[]}']);

    expect($any->fresh()->parsedConditions())->toBeNull()
        ->and($any->fresh()->conditionList())->toBeNull()
        ->and($any->fresh()->conditionMatch())->toBeNull();
});

it('validates Guardrail action handlers through the registry', function (): void {
    $registry = app(ShippingRuleActions::class);
    $hold = $registry->find(HoldForPersonAction::KEY);
    $price = $registry->find(PriceLimitAction::KEY);
    $block = $registry->find(BlockAction::KEY);

    expect($hold)->not->toBeNull()
        ->and($price)->not->toBeNull()
        ->and($block)->not->toBeNull()
        ->and($hold->validate([], []))->toBeNull()
        ->and($hold->validate([], ['carrier_ids' => [1]]))->toContain('does not take any targets')
        ->and($price->validate(['price_limit' => 40], []))->toBeNull()
        ->and($price->validate(['price_limit' => 0], []))->toContain('above $0')
        ->and($price->validate(['price_limit' => -5], []))->toContain('above $0')
        ->and($price->validate(['price_limit' => '40.005'], []))->toContain('at most two decimal places')
        ->and($price->validate(['price_limit' => 40, 'sold_through' => 'bogus'], []))->toContain('Sold through')
        ->and($block->validate(['applies_to' => 'automation', 'sold_through' => 'any'], []))->toContain('Name at least one service or carrier')
        ->and($block->validate(['applies_to' => 'everyone', 'sold_through' => 'amazon'], []))->toBeNull()
        ->and($block->validate(['applies_to' => 'automation', 'sold_through' => 'any'], ['carrier_ids' => [1]]))->toBeNull()
        ->and($block->validate(['applies_to' => 'bogus', 'sold_through' => 'amazon'], []))->toContain('Automation only or Everyone');
});

it('refuses saving zero actions or actions from the wrong group', function (): void {
    $guardrail = ShippingRule::factory()->withoutActions()->create(['group' => ShippingRuleGroup::Guardrail]);
    $routing = ShippingRule::factory()->routing()->withoutActions()->create();

    expect(fn () => $guardrail->replaceActions([]))
        ->toThrow(DomainException::class, 'at least one action')
        ->and(fn () => $routing->replaceActions([['type' => HoldForPersonAction::KEY]]))
        ->toThrow(DomainException::class, 'belongs to Guardrails & Options, not Service Routing')
        ->and(fn () => ShippingRuleAction::create([
            'shipping_rule_id' => $routing->id,
            'type' => HoldForPersonAction::KEY,
            'config' => [],
        ]))->toThrow(DomainException::class, 'belongs to Guardrails & Options, not Service Routing');
});

it('enforces the single-FK CHECK constraint on shipping_rule_action_targets at the database level', function (): void {
    $carrier = Carrier::factory()->create();
    $service = CarrierService::factory()->create(['carrier_id' => $carrier->id]);
    $special = SpecialService::create([
        'code' => 'signature_required',
        'name' => 'Signature Required',
        'category' => 'delivery',
        'scope' => 'package',
        'active' => true,
    ]);
    $rule = ShippingRule::factory()->blockForEveryone(carriers: [$carrier])->create();
    $action = $rule->actions()->sole();

    // 0 FKs set -> rejected by DB constraint
    expect(fn () => DB::table('shipping_rule_action_targets')->insert([
        'shipping_rule_action_id' => $action->id,
        'carrier_service_id' => null,
        'carrier_id' => null,
        'special_service_id' => null,
    ]))->toThrow(QueryException::class);

    // 2 FKs set -> rejected by DB constraint
    expect(fn () => DB::table('shipping_rule_action_targets')->insert([
        'shipping_rule_action_id' => $action->id,
        'carrier_service_id' => $service->id,
        'carrier_id' => $carrier->id,
        'special_service_id' => null,
    ]))->toThrow(QueryException::class);

    // 3 FKs set -> rejected by DB constraint
    expect(fn () => DB::table('shipping_rule_action_targets')->insert([
        'shipping_rule_action_id' => $action->id,
        'carrier_service_id' => $service->id,
        'carrier_id' => $carrier->id,
        'special_service_id' => $special->id,
    ]))->toThrow(QueryException::class);

    // Model-level guard also refuses 0 or 2 FKs
    expect(fn () => ShippingRuleActionTarget::create([
        'shipping_rule_action_id' => $action->id,
    ]))->toThrow(DomainException::class);
})->group('mysql');

it('refuses to delete a service, carrier, method or client referenced by a rule or its actions', function (): void {
    $service = CarrierService::factory()->create();
    $carrier = Carrier::factory()->create();
    $method = ShippingMethod::factory()->create();
    $client = Client::factory()->create();

    ShippingRule::factory()
        ->blockForEveryone(services: [$service], carriers: [$carrier])
        ->forMethods($method)
        ->forClients($client)
        ->create();

    expect(fn () => $service->delete())->toThrow(QueryException::class)
        ->and(fn () => $carrier->delete())->toThrow(QueryException::class)
        ->and(fn () => $method->delete())->toThrow(QueryException::class)
        ->and(fn () => $client->delete())->toThrow(QueryException::class);
})->group('mysql');

it('cascades deleting actions and targets when a rule is deleted, freeing its referenced entities', function (): void {
    $service = CarrierService::factory()->create();
    $method = ShippingMethod::factory()->create();
    $rule = ShippingRule::factory()->blockForEveryone(services: [$service])->forMethods($method)->create();

    $rule->delete();

    expect(ShippingRuleAction::count())->toBe(0)
        ->and(ShippingRuleActionTarget::count())->toBe(0)
        ->and($service->delete())->toBeTrue()
        ->and($method->delete())->toBeTrue();
});

it('runs the redesign schema migration cleanly down and back up', function (): void {
    $migration = require database_path('migrations/2026_12_04_194500_redesign_shipping_rules_schema.php');

    $migration->down();

    expect(Schema::hasTable('shipping_rule_actions'))->toBeFalse()
        ->and(Schema::hasTable('shipping_rule_action_targets'))->toBeFalse()
        ->and(Schema::hasTable('shipping_rule_targets'))->toBeTrue()
        ->and(Schema::hasColumn('shipping_rules', 'group'))->toBeFalse()
        ->and(Schema::hasColumn('shipping_rules', 'action'))->toBeTrue()
        ->and(Schema::hasColumn('carrier_service_shipping_method', 'excluded_from_rate_shopping'))->toBeTrue();

    $migration->up();

    // MySQL DDL implicitly commits the RefreshDatabase transaction; reopen so
    // tearDown's rollBack() succeeds cleanly in the CI MySQL job.
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
        && DB::transactionLevel() > 0
        && ! DB::getPdo()->inTransaction()) {
        DB::getPdo()->beginTransaction();
    }

    expect(Schema::hasTable('shipping_rule_actions'))->toBeTrue()
        ->and(Schema::hasTable('shipping_rule_action_targets'))->toBeTrue()
        ->and(Schema::hasTable('shipping_rule_targets'))->toBeFalse()
        ->and(Schema::hasColumn('shipping_rules', 'group'))->toBeTrue()
        ->and(Schema::hasColumn('shipping_rules', 'action'))->toBeFalse()
        ->and(Schema::hasColumn('carrier_service_shipping_method', 'excluded_from_rate_shopping'))->toBeFalse();
})->group('mysql');

it('reads each guardrail action and match mode as one plain-English sentence', function (): void {
    $ups = Carrier::factory()->create(['name' => 'UPS']);
    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $client = Client::factory()->create(['name' => 'Acme']);

    expect(ShippingRule::factory()->blockForEveryone(carriers: [$ups])->create()->sentence())
        ->toBe('For every shipment, block UPS for everyone.')
        ->and(ShippingRule::factory()->blockForAutomation(soldThrough: ShippingRuleSoldThrough::Amazon)->create()->sentence())
        ->toBe('For every shipment, block anything sold through Amazon Buy Shipping for automation.')
        ->and(ShippingRule::factory()->priceLimit(30, carriers: [$ups])->create()->sentence())
        ->toBe('For every shipment, skip UPS over $30.00.')
        ->and(ShippingRule::factory()->priceLimit(1234.5)->create()->sentence())
        ->toBe('For every shipment, skip any rate over $1,234.50.')
        ->and(ShippingRule::factory()->holdForPerson()->create()->sentence())
        ->toBe('For every shipment, hold for a person.');

    $anyRule = ShippingRule::factory()->holdForPerson()->forMethods($method)->forClients($client)->withAnyConditions([
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 500]],
        ['type' => 'destination', 'data' => ['operator' => 'not_in', 'preset' => 'domestic']],
    ])->create();

    expect($anyRule->sentence())
        ->toBe('On Ground, for Acme: when the order value is at least $500 or the destination is not domestic, hold for a person.')
        ->and($anyRule->sentence(withScope: false))
        ->toBe('When the order value is at least $500 or the destination is not domestic, hold for a person.');
});

it('validates Service Routing action handlers and enforces single-action and method-scope model guards', function (): void {
    $registry = app(ShippingRuleActions::class);
    $prefer = $registry->find(PreferAction::KEY);
    $require = $registry->find(RequireAction::KEY);
    $also = $registry->find(AlsoRateShopAction::KEY);

    expect($prefer)->not->toBeNull()
        ->and($require)->not->toBeNull()
        ->and($also)->not->toBeNull()
        ->and($prefer->validate(['shopify_auto' => false, 'sold_through' => 'any'], ['carrier_service_ids' => [1]]))->toBeNull()
        ->and($prefer->validate(['shopify_auto' => true, 'sold_through' => 'shopify'], []))->toBeNull()
        ->and($prefer->validate(['shopify_auto' => true, 'sold_through' => 'shopify'], ['carrier_service_ids' => [1]]))->toContain('cannot be combined')
        ->and($prefer->validate(['shopify_auto' => true, 'sold_through' => 'direct'], []))->toContain('Shopify Shipping')
        ->and($prefer->validate(['shopify_auto' => false, 'sold_through' => 'shopify'], ['carrier_service_ids' => [1, 2]]))->toContain('at most one service')
        ->and($prefer->validate(['shopify_auto' => false, 'sold_through' => 'any'], ['carrier_ids' => [1]]))->toContain('services only')
        ->and($require->validate(['shopify_auto' => false, 'sold_through' => 'any'], []))->toContain('at least one service')
        ->and($also->validate(['sold_through' => 'shopify'], ['carrier_service_ids' => [1]]))->toContain('priced sources only')
        ->and($also->validate(['sold_through' => 'amazon'], ['carrier_service_ids' => [1]]))->toBeNull()
        ->and($also->validate(['sold_through' => 'any'], ['carrier_ids' => [1]]))->toContain('services only');

    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $usps = Carrier::factory()->create(['name' => Carrier::USPS]);
    $ups = Carrier::factory()->create(['name' => Carrier::UPS]);
    $serviceA = CarrierService::factory()->for($usps)->create(['name' => 'Priority Mail', 'service_code' => 'PRIORITY_MAIL']);
    $serviceB = CarrierService::factory()->for($ups)->create(['name' => 'Ground', 'service_code' => '03']);

    $routing = ShippingRule::factory()->prefer([$serviceA])->forMethods($method)->create();

    expect(fn () => $routing->syncShippingMethods([]))
        ->toThrow(DomainException::class, 'at least one shipping method')
        ->and(fn () => $routing->replaceActions([
            ['type' => PreferAction::KEY, 'config' => ['shopify_auto' => false, 'sold_through' => 'any'], 'carrier_service_ids' => [$serviceA->id]],
            ['type' => AlsoRateShopAction::KEY, 'config' => ['sold_through' => 'any'], 'carrier_service_ids' => [$serviceB->id]],
        ]))->toThrow(DomainException::class, 'allow exactly one action')
        ->and(fn () => ShippingRuleAction::create([
            'shipping_rule_id' => $routing->id,
            'type' => RequireAction::KEY,
            'config' => ['shopify_auto' => true, 'sold_through' => 'shopify'],
        ]))->toThrow(DomainException::class, 'allow exactly one action');

    expect($routing->fresh()->sentence())
        ->toBe('On Ground: for every shipment, prefer USPS Priority Mail.')
        ->and(ShippingRule::factory()->requireShopifyAuto()->forMethods($method)->create()->sentence())
        ->toBe("On Ground: for every shipment, require Shopify's automatic choice.")
        ->and(ShippingRule::factory()->alsoRateShop([$serviceB], ShippingRuleSoldThrough::Amazon)->forMethods($method)->create()->sentence())
        ->toBe('On Ground: for every shipment, also rate-shop UPS Ground sold through Amazon Buy Shipping.');
});
