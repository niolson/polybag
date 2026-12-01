<?php

use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\ShippingRuleTargetKind;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use Illuminate\Database\QueryException;

it('creates shipping rule via factory', function (): void {
    $rule = ShippingRule::factory()->prefer(CarrierService::factory()->create())->create();

    expect($rule->exists)->toBeTrue()
        ->and($rule->action)->toBe(ShippingRuleAction::Prefer)
        ->and($rule->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->targetServices)->toHaveCount(1)
        ->and($rule->enabled)->toBeTrue();
});

it('active scope filters disabled rules and orders by priority', function (): void {
    ShippingRule::factory()->dontOffer()->create(['name' => 'Low Priority', 'priority' => 10]);
    ShippingRule::factory()->dontOffer()->disabled()->create(['name' => 'Disabled', 'priority' => 0]);
    ShippingRule::factory()->dontOffer()->create(['name' => 'High Priority', 'priority' => 0]);

    $active = ShippingRule::active()->get();

    expect($active)->toHaveCount(2)
        ->and($active->first()->name)->toBe('High Priority')
        ->and($active->last()->name)->toBe('Low Priority');
});

it('scopes to any number of methods and clients, and to all when it lists none', function (): void {
    [$economy, $standard] = ShippingMethod::factory()->count(2)->create();
    $client = Client::factory()->create();
    $scoped = ShippingRule::factory()->dontOffer()->forMethods($economy, $standard)->forClients($client)->create();
    $everywhere = ShippingRule::factory()->dontOffer()->create();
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
    $rule = ShippingRule::factory()->dontOffer()->withConditions($conditions)->create()->fresh();

    expect($rule->conditions)->toBe(['match' => 'all', 'conditions' => $conditions])
        ->and($rule->conditionList())->toBe($conditions);
});

it('refuses a rule that names nothing', function (ShippingRuleAction $action, ShippingRuleTargetKind $kind, ShippingRuleSoldThrough $soldThrough, bool $service, bool $carrier, ?string $refusal): void {
    $serviceIds = $service ? [CarrierService::factory()->create()->id] : [];
    $carrierIds = $carrier ? [Carrier::factory()->create()->id] : [];

    $problem = ShippingRule::incoherence($action, $kind, $soldThrough, $serviceIds, $carrierIds);

    $refusal === null
        ? expect($problem)->toBeNull()
        : expect($problem)->toContain($refusal);
})->with([
    'Don\'t offer, nothing' => [ShippingRuleAction::DontOffer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Any, false, false, 'Name at least one service or carrier'],
    'Don\'t offer, a carrier' => [ShippingRuleAction::DontOffer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Any, false, true, null],
    'Don\'t offer, sold through Amazon alone' => [ShippingRuleAction::DontOffer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Amazon, false, false, null],
    'Don\'t auto-buy services, nothing' => [ShippingRuleAction::DontAutoBuy, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Any, false, false, 'Name at least one service or carrier'],
    'Don\'t auto-buy everything' => [ShippingRuleAction::DontAutoBuy, ShippingRuleTargetKind::Everything, ShippingRuleSoldThrough::Any, false, false, null],
    'Prefer, nothing' => [ShippingRuleAction::Prefer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Any, false, false, 'Name at least one service'],
    'Prefer, a carrier' => [ShippingRuleAction::Prefer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Any, true, true, 'names services, not carriers'],
    'Prefer, a service' => [ShippingRuleAction::Prefer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Any, true, false, null],
    'Prefer, Shopify\'s own choice' => [ShippingRuleAction::Prefer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Shopify, false, false, null],
    'Prefer, any Amazon offer' => [ShippingRuleAction::Prefer, ShippingRuleTargetKind::Services, ShippingRuleSoldThrough::Amazon, false, false, null],
]);

it('lets a Don\'t offer rule name a carrier and another carrier\'s service', function (): void {
    $rule = ShippingRule::factory()->dontOffer()->create();
    $onTrac = Carrier::factory()->create();
    $upsGround = CarrierService::factory()->create();

    $rule->syncTargets([$upsGround->id], [$onTrac->id]);

    expect($rule->targetServices->pluck('id')->all())->toBe([$upsGround->id])
        ->and($rule->targetCarriers->pluck('id')->all())->toBe([$onTrac->id]);
});

it('refuses more than one service for a Prefer rule sold through Shopify', function (): void {
    $rule = ShippingRule::factory()->prefer()->soldThrough(ShippingRuleSoldThrough::Shopify)->create();
    [$first, $second] = CarrierService::factory()->count(2)->create();

    expect(fn () => $rule->syncTargets([$first->id, $second->id]))->toThrow(DomainException::class, 'one service at most');
});

it('drops the targets an action can no longer name', function (): void {
    $service = CarrierService::factory()->create();
    $carrier = Carrier::factory()->create();
    $rule = ShippingRule::factory()->dontOffer()->targetingServices($service)->targetingCarriers($carrier)->create();

    $rule->update(['action' => ShippingRuleAction::Prefer]);

    expect($rule->fresh()->targetCarriers)->toBeEmpty()
        ->and($rule->fresh()->targetServices->pluck('id')->all())->toBe([$service->id]);

    $rule->update(['action' => ShippingRuleAction::DontAutoBuy, 'target_kind' => ShippingRuleTargetKind::Everything, 'sold_through' => ShippingRuleSoldThrough::Amazon]);

    expect($rule->fresh()->targetServices)->toBeEmpty()
        // Everything is every offer, whoever sells it.
        ->and($rule->fresh()->sold_through)->toBe(ShippingRuleSoldThrough::Any);

    $rule->update(['action' => ShippingRuleAction::DontOffer]);

    expect($rule->fresh()->target_kind)->toBe(ShippingRuleTargetKind::Services);
});

it('refuses to delete a service, carrier, method or client a rule names', function (): void {
    $service = CarrierService::factory()->create();
    $carrier = Carrier::factory()->create();
    $method = ShippingMethod::factory()->create();
    $client = Client::factory()->create();
    ShippingRule::factory()->dontOffer()->targetingServices($service)->targetingCarriers($carrier)->forMethods($method)->forClients($client)->create();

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
    $rule = ShippingRule::factory()->dontOffer()->targetingServices($service)->forMethods($method)->create();

    $rule->delete();

    expect($service->delete())->toBeTrue()
        ->and($method->delete())->toBeTrue();
});

it('describes its targets as a person reads them', function (): void {
    $ups = Carrier::factory()->create(['name' => 'UPS']);
    $priority = CarrierService::factory()->uspsPriority()->create();

    expect(ShippingRule::factory()->dontOffer()->targetingCarriers($ups)->targetingServices($priority)->soldThrough(ShippingRuleSoldThrough::Amazon)->create()->describeTargets())
        ->toBe("UPS · {$priority->carrier->label()} {$priority->name} · sold through Amazon Buy Shipping")
        ->and(ShippingRule::factory()->prefer()->soldThrough(ShippingRuleSoldThrough::Shopify)->create()->describeTargets())->toBe("Shopify's own choice")
        ->and(ShippingRule::factory()->dontAutoBuyEverything()->create()->describeTargets())->toBe('Everything');
});

/*
|--------------------------------------------------------------------------
| Price limits — `shipping-rules/05`
|--------------------------------------------------------------------------
*/

it('requires a price rule to set a positive limit and name nothing else', function (bool $service, bool $carrier, float|string|null $limit, ?string $refusal): void {
    $serviceIds = $service ? [CarrierService::factory()->create()->id] : [];
    $carrierIds = $carrier ? [Carrier::factory()->create()->id] : [];

    $problem = ShippingRule::incoherence(ShippingRuleAction::DontAutoBuy, ShippingRuleTargetKind::Price, ShippingRuleSoldThrough::Any, $serviceIds, $carrierIds, $limit);

    $refusal === null
        ? expect($problem)->toBeNull()
        : expect($problem)->toContain($refusal);
})->with([
    'a limit' => [false, false, 40.0, null],
    'a stored decimal' => [false, false, '40.00', null],
    'no limit' => [false, false, null, 'Set a price limit above $0'],
    'zero' => [false, false, 0.0, 'Set a price limit above $0'],
    'negative' => [false, false, -5.0, 'Set a price limit above $0'],
    'a limit and a service' => [true, false, 40.0, 'A price limit names no services or carriers'],
    'a limit and a carrier' => [false, true, 40.0, 'A price limit names no services or carriers'],
]);

it('refuses targets on a price rule through syncTargets', function (): void {
    $rule = ShippingRule::factory()->dontAutoBuyOver(40)->create();

    expect(fn () => $rule->syncTargets([CarrierService::factory()->create()->id]))
        ->toThrow(DomainException::class, 'A price limit names no services or carriers');
});

it('drops the targets and source of a rule that becomes a price limit, and the limit when it stops being one', function (): void {
    $rule = ShippingRule::factory()->dontAutoBuy()
        ->targetingServices(CarrierService::factory()->create())
        ->targetingCarriers(Carrier::factory()->create())
        ->soldThrough(ShippingRuleSoldThrough::Amazon)
        ->create();

    $rule->update(['target_kind' => ShippingRuleTargetKind::Price, 'price_limit' => 40]);

    // A hidden form field is never synced, so the leftovers would otherwise
    // stay behind a rule the form shows as naming nothing.
    expect($rule->fresh()->targetServices)->toBeEmpty()
        ->and($rule->fresh()->targetCarriers)->toBeEmpty()
        // A price limit stops every blind purchase, whoever sells it.
        ->and($rule->fresh()->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->fresh()->priceLimit())->toBe(40.0);

    $rule->update(['target_kind' => ShippingRuleTargetKind::Everything]);

    expect($rule->fresh()->price_limit)->toBeNull();

    $rule->update(['target_kind' => ShippingRuleTargetKind::Price, 'price_limit' => 25]);
    $rule->update(['action' => ShippingRuleAction::DontOffer]);

    expect($rule->fresh()->price_limit)->toBeNull()
        ->and($rule->fresh()->target_kind)->toBe(ShippingRuleTargetKind::Services);
});

it('describes a price limit as the rates it withholds', function (): void {
    expect(ShippingRule::factory()->dontAutoBuyOver(40)->create()->describeTargets())->toBe('Rates over $40.00')
        ->and(ShippingRule::factory()->dontAutoBuyOver(1234.5)->create()->describeTargets())->toBe('Rates over $1,234.50');
});
