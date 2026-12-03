<?php

use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('creates shipping rule via factory', function (): void {
    $rule = ShippingRule::factory()->tryFirst(CarrierService::factory()->create())->create();

    expect($rule->exists)->toBeTrue()
        ->and($rule->action)->toBe(ShippingRuleAction::TryFirst)
        ->and($rule->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->targetServices)->toHaveCount(1)
        ->and($rule->enabled)->toBeTrue();
});

it('active scope filters disabled rules and orders by priority', function (): void {
    ShippingRule::factory()->neverUse()->create(['name' => 'Low Priority', 'priority' => 10]);
    ShippingRule::factory()->neverUse()->disabled()->create(['name' => 'Disabled', 'priority' => 0]);
    ShippingRule::factory()->neverUse()->create(['name' => 'High Priority', 'priority' => 0]);

    $active = ShippingRule::active()->get();

    expect($active)->toHaveCount(2)
        ->and($active->first()->name)->toBe('High Priority')
        ->and($active->last()->name)->toBe('Low Priority');
});

it('scopes to any number of methods and clients, and to all when it lists none', function (): void {
    [$economy, $standard] = ShippingMethod::factory()->count(2)->create();
    $client = Client::factory()->create();
    $scoped = ShippingRule::factory()->neverUse()->forMethods($economy, $standard)->forClients($client)->create();
    $everywhere = ShippingRule::factory()->neverUse()->create();
    $other = ShippingMethod::factory()->create();

    expect($scoped->shippingMethods->pluck('id')->all())->toEqualCanonicalizing([$economy->id, $standard->id])
        ->and($economy->shippingRules->pluck('id')->all())->toBe([$scoped->id])
        ->and($client->shippingRules->pluck('id')->all())->toBe([$scoped->id])
        ->and(ShippingRule::query()->forMethod($standard->id)->pluck('id')->all())->toEqualCanonicalizing([$scoped->id, $everywhere->id])
        ->and(ShippingRule::query()->forMethod($other->id)->pluck('id')->all())->toBe([$everywhere->id])
        ->and(ShippingRule::query()->forMethod(null)->pluck('id')->all())->toBe([$everywhere->id])
        ->and(ShippingRule::query()->forClient(null)->pluck('id')->all())->toBe([$everywhere->id]);
});

it('stores conditions as all of a list', function (): void {
    $conditions = [['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 5]]];
    $rule = ShippingRule::factory()->neverUse()->withConditions($conditions)->create()->fresh();

    expect($rule->conditions)->toBe(['match' => 'all', 'conditions' => $conditions])
        ->and($rule->conditionList())->toBe($conditions);
});

it('refuses a rule that names nothing', function (ShippingRuleAction $action, ShippingRuleSoldThrough $soldThrough, bool $service, bool $carrier, ?string $refusal): void {
    $serviceIds = $service ? [CarrierService::factory()->create()->id] : [];
    $carrierIds = $carrier ? [Carrier::factory()->create()->id] : [];

    $problem = ShippingRule::incoherence($action, $soldThrough, $serviceIds, $carrierIds);

    $refusal === null
        ? expect($problem)->toBeNull()
        : expect($problem)->toContain($refusal);
})->with([
    'Never use, nothing' => [ShippingRuleAction::NeverUse, ShippingRuleSoldThrough::Any, false, false, 'Name at least one service or carrier'],
    'Never use, a carrier' => [ShippingRuleAction::NeverUse, ShippingRuleSoldThrough::Any, false, true, null],
    'Never use, sold through Amazon alone' => [ShippingRuleAction::NeverUse, ShippingRuleSoldThrough::Amazon, false, false, null],
    'Don\'t buy automatically, nothing' => [ShippingRuleAction::DontBuyAutomatically, ShippingRuleSoldThrough::Any, false, false, 'Name at least one service or carrier, a source that sells it, or a price'],
    'Don\'t buy automatically, a carrier' => [ShippingRuleAction::DontBuyAutomatically, ShippingRuleSoldThrough::Any, false, true, null],
    'Hold for a person' => [ShippingRuleAction::HoldForPerson, ShippingRuleSoldThrough::Any, false, false, null],
    'Try first, nothing' => [ShippingRuleAction::TryFirst, ShippingRuleSoldThrough::Any, false, false, 'Name at least one service'],
    'Try first, a carrier' => [ShippingRuleAction::TryFirst, ShippingRuleSoldThrough::Any, true, true, 'names services, not carriers'],
    'Try first, a service' => [ShippingRuleAction::TryFirst, ShippingRuleSoldThrough::Any, true, false, null],
    'Try first, Shopify\'s own choice' => [ShippingRuleAction::TryFirst, ShippingRuleSoldThrough::Shopify, false, false, null],
    'Try first, any Amazon offer' => [ShippingRuleAction::TryFirst, ShippingRuleSoldThrough::Amazon, false, false, null],
]);

it('lets a Never use rule name a carrier and another carrier\'s service', function (): void {
    $rule = ShippingRule::factory()->neverUse()->create();
    $onTrac = Carrier::factory()->create();
    $upsGround = CarrierService::factory()->create();

    $rule->syncTargets([$upsGround->id], [$onTrac->id]);

    expect($rule->targetServices->pluck('id')->all())->toBe([$upsGround->id])
        ->and($rule->targetCarriers->pluck('id')->all())->toBe([$onTrac->id]);
});

it('refuses more than one service for a Try first rule sold through Shopify', function (): void {
    $rule = ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create();
    [$first, $second] = CarrierService::factory()->count(2)->create();

    expect(fn () => $rule->syncTargets([$first->id, $second->id]))->toThrow(DomainException::class, 'one service at most');
});

it('drops the targets an action can no longer name', function (): void {
    $service = CarrierService::factory()->create();
    $carrier = Carrier::factory()->create();
    $rule = ShippingRule::factory()->neverUse()->targetingServices($service)->targetingCarriers($carrier)->create();

    $rule->update(['action' => ShippingRuleAction::TryFirst]);

    expect($rule->fresh()->targetCarriers)->toBeEmpty()
        ->and($rule->fresh()->targetServices->pluck('id')->all())->toBe([$service->id]);

    $rule->update(['action' => ShippingRuleAction::HoldForPerson, 'sold_through' => ShippingRuleSoldThrough::Amazon]);

    expect($rule->fresh()->targetServices)->toBeEmpty()
        // Hold for a person holds every offer, whoever sells it.
        ->and($rule->fresh()->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->fresh()->withholdsEverything())->toBeTrue();
});

it('refuses to delete a service, carrier, method or client a rule names', function (): void {
    $service = CarrierService::factory()->create();
    $carrier = Carrier::factory()->create();
    $method = ShippingMethod::factory()->create();
    $client = Client::factory()->create();
    ShippingRule::factory()->neverUse()->targetingServices($service)->targetingCarriers($carrier)->forMethods($method)->forClients($client)->create();

    // A cascade would silently drop the rule's target, or widen its scope to
    // every method or client.
    expect(fn () => $service->delete())->toThrow(QueryException::class)
        ->and(fn () => $carrier->delete())->toThrow(QueryException::class)
        ->and(fn () => $method->delete())->toThrow(QueryException::class)
        ->and(fn () => $client->delete())->toThrow(QueryException::class);
});

it('deletes its targets and scope with it', function (): void {
    $service = CarrierService::factory()->create();
    $method = ShippingMethod::factory()->create();
    $rule = ShippingRule::factory()->neverUse()->targetingServices($service)->forMethods($method)->create();

    $rule->delete();

    expect($service->delete())->toBeTrue()
        ->and($method->delete())->toBeTrue();
});

it('describes its targets as a person reads them', function (): void {
    $ups = Carrier::factory()->create(['name' => 'UPS']);
    $priority = CarrierService::factory()->uspsPriority()->create();

    expect(ShippingRule::factory()->neverUse()->targetingCarriers($ups)->targetingServices($priority)->soldThrough(ShippingRuleSoldThrough::Amazon)->create()->describeTargets())
        ->toBe("UPS or {$priority->carrier->label()} {$priority->name} sold through Amazon Buy Shipping")
        ->and(ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create()->describeTargets())->toBe("Shopify's own choice")
        ->and(ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Amazon)->create()->describeTargets())->toBe('anything sold through Amazon Buy Shipping');
});

/*
|--------------------------------------------------------------------------
| Price limits — `shipping-rules/05`
|--------------------------------------------------------------------------
*/

it('requires a price to be positive, alone or with targets', function (bool $service, bool $carrier, float|string|null $limit, ?string $refusal): void {
    $serviceIds = $service ? [CarrierService::factory()->create()->id] : [];
    $carrierIds = $carrier ? [Carrier::factory()->create()->id] : [];

    $problem = ShippingRule::incoherence(ShippingRuleAction::DontBuyAutomatically, ShippingRuleSoldThrough::Any, $serviceIds, $carrierIds, $limit);

    $refusal === null
        ? expect($problem)->toBeNull()
        : expect($problem)->toContain($refusal);
})->with([
    'a limit' => [false, false, 40.0, null],
    'a stored decimal' => [false, false, '40.00', null],
    'no limit and nothing else' => [false, false, null, 'or a price'],
    'zero' => [false, false, 0.0, 'Set a price limit above $0'],
    'negative' => [false, false, -5.0, 'Set a price limit above $0'],
    'a limit and a service' => [true, false, 40.0, null],
    'a limit and a carrier' => [false, true, 40.0, null],
    'zero and a carrier' => [false, true, 0.0, 'Set a price limit above $0'],
]);

it('keeps the targets and source of a rule that gains a price, and drops the price when it stops being Don\'t buy automatically', function (): void {
    $service = CarrierService::factory()->create();
    $rule = ShippingRule::factory()->dontBuyAutomatically()
        ->targetingServices($service)
        ->soldThrough(ShippingRuleSoldThrough::Amazon)
        ->create();

    $rule->update(['price_limit' => 40]);

    expect($rule->fresh()->targetServices->pluck('id')->all())->toBe([$service->id])
        ->and($rule->fresh()->sold_through)->toBe(ShippingRuleSoldThrough::Amazon)
        ->and($rule->fresh()->priceLimit())->toBe(40.0);

    $rule->update(['action' => ShippingRuleAction::NeverUse]);

    expect($rule->fresh()->price_limit)->toBeNull()
        ->and($rule->fresh()->setsPriceLimit())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Sentences — `shipping-rules/09` decision 3
|--------------------------------------------------------------------------
*/

it('reads each action as one sentence', function (): void {
    $ups = Carrier::factory()->create(['name' => 'UPS']);
    $priority = CarrierService::factory()->uspsPriority()->create();
    $priorityName = "{$priority->carrier->label()} {$priority->name}";

    expect(ShippingRule::factory()->neverUse()->targetingCarriers($ups)->create()->sentence())
        ->toBe('For every shipment, never use UPS.')
        ->and(ShippingRule::factory()->dontBuyAutomatically(over: 30)->targetingCarriers($ups)->create()->sentence())
        ->toBe("For every shipment, don't buy UPS over \$30.00 automatically.")
        ->and(ShippingRule::factory()->dontBuyAutomatically(over: 1234.5)->create()->sentence())
        ->toBe("For every shipment, don't buy any rate over \$1,234.50 automatically.")
        ->and(ShippingRule::factory()->holdForPerson()->create()->sentence())
        ->toBe('For every shipment, hold for a person.')
        ->and(ShippingRule::factory()->tryFirst($priority)->create()->sentence())
        ->toBe("For every shipment, try {$priorityName} first.")
        ->and(ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create()->sentence())
        ->toBe("For every shipment, try Shopify's own choice first.");
});

it('reads conditions as clauses, and scope first unless left out', function (): void {
    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $client = Client::factory()->create(['name' => 'Acme']);
    $rule = ShippingRule::factory()->holdForPerson()->forMethods($method)->forClients($client)->withConditions([
        ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 500]],
        ['type' => 'destination', 'data' => ['operator' => 'not_in', 'preset' => 'domestic']],
        ['type' => 'weight', 'data' => ['operator' => 'between', 'value' => 1, 'max_value' => 5]],
    ])->create();

    expect($rule->sentence())
        ->toBe('On Ground, for Acme: when the order value is at least $500, the destination is not domestic and the weight is between 1 lbs and 5 lbs, hold for a person.')
        ->and($rule->sentence(withScope: false))
        ->toBe('When the order value is at least $500, the destination is not domestic and the weight is between 1 lbs and 5 lbs, hold for a person.');
});

it('reads a condition it cannot read as an unreadable condition', function (): void {
    $known = ShippingRule::factory()->holdForPerson()->withConditions([
        ['type' => 'no_such_condition', 'data' => []],
    ])->create();
    $broken = ShippingRule::factory()->holdForPerson()->create();
    DB::table('shipping_rules')->where('id', $broken->id)->update(['conditions' => '{"match":"any","conditions":[]}']);

    expect($known->sentence())->toBe('When an unreadable condition applies, hold for a person.')
        ->and($broken->fresh()->sentence())->toBe('When an unreadable condition applies, hold for a person.');
});

/*
|--------------------------------------------------------------------------
| Try first order — `shipping-rules/09` decision 4
|--------------------------------------------------------------------------
*/

it('moves a rule that becomes Try first to the bottom of the Try first order, and leaves one that leaves alone', function (): void {
    $service = CarrierService::factory()->create();
    ShippingRule::factory()->tryFirst($service)->priority(3)->create();
    $last = ShippingRule::factory()->tryFirst($service)->priority(7)->create();
    $rule = ShippingRule::factory()->neverUse()->targetingServices($service)->priority(1)->create();

    $rule->update(['action' => ShippingRuleAction::TryFirst]);

    expect($rule->fresh()->priority)->toBe(8);

    // Renaming it doesn't move it again.
    $rule->update(['name' => 'Renamed']);
    expect($rule->fresh()->priority)->toBe(8);

    $last->update(['action' => ShippingRuleAction::NeverUse]);
    expect($last->fresh()->priority)->toBe(7);
});

it('lists rules by action, Try first rules by priority, then by name', function (): void {
    $service = CarrierService::factory()->create();
    ShippingRule::factory()->tryFirst($service)->priority(2)->create(['name' => 'A try second']);
    ShippingRule::factory()->tryFirst($service)->priority(1)->create(['name' => 'Z try first']);
    ShippingRule::factory()->holdForPerson()->priority(0)->create(['name' => 'Hold']);
    ShippingRule::factory()->neverUse()->targetingServices($service)->priority(9)->create(['name' => 'B never']);
    ShippingRule::factory()->neverUse()->targetingServices($service)->priority(5)->create(['name' => 'A never']);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    expect(ShippingRule::query()->inListOrder()->pluck('name')->all())
        ->toBe(['A never', 'B never', 'Over $40', 'Hold', 'Z try first', 'A try second']);
});

it('puts a Try first rule made without a priority at the bottom of the Try first order', function (): void {
    $service = CarrierService::factory()->create();
    ShippingRule::factory()->tryFirst($service)->priority(4)->create();

    $rule = ShippingRule::create(['name' => 'Made elsewhere', 'action' => ShippingRuleAction::TryFirst]);

    expect($rule->fresh()->priority)->toBe(5);
});
