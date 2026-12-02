<?php

use App\Contracts\ShippingRuleCondition;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\ShippingRuleTargetKind;
use App\Filament\Resources\Carriers\Pages\EditCarrier;
use App\Filament\Resources\CarrierServiceResource\Pages\EditCarrierService;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\ViewShippingMethod;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\ApplicableShippingRulesRelationManager;
use App\Filament\Resources\ShippingRules\Pages\CreateShippingRule;
use App\Filament\Resources\ShippingRules\Pages\EditShippingRule;
use App\Filament\Resources\ShippingRules\Pages\ListShippingRules;
use App\Filament\Resources\ShippingRules\Pages\ViewShippingRule;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| shipping-rules/03 — one Shipping Rules page; the method page lists them
|--------------------------------------------------------------------------
*/

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('creates a rule for two methods and one client, with its targets and conditions', function (): void {
    config()->set('features.multi_client_enabled', true);
    [$economy, $standard] = ShippingMethod::factory()->count(2)->create();
    $client = Client::factory()->create();
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $fedexGround = CarrierService::factory()->fedexGround()->create();

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'No OnTrac for Acme',
            'shippingMethods' => [$economy->id, $standard->id],
            'clients' => [$client->id],
            'action' => ShippingRuleAction::DontOffer->value,
            'targetCarriers' => [$onTrac->id],
            'targetServices' => [$fedexGround->id],
            'conditions' => [['type' => 'amazon_program', 'data' => ['program' => 'prime']]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::sole();

    expect($rule->action)->toBe(ShippingRuleAction::DontOffer)
        ->and($rule->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->shippingMethods->pluck('id')->all())->toEqualCanonicalizing([$economy->id, $standard->id])
        ->and($rule->clients->pluck('id')->all())->toBe([$client->id])
        ->and($rule->targetCarriers->pluck('id')->all())->toBe([$onTrac->id])
        ->and($rule->targetServices->pluck('id')->all())->toBe([$fedexGround->id])
        ->and($rule->conditions)->toBe(['match' => 'all', 'conditions' => [['type' => 'amazon_program', 'data' => ['program' => 'prime']]]]);
});

it('creates Don\'t auto-buy everything with no targets, for every method, ranked last', function (): void {
    ShippingRule::factory()->dontOffer()->create(['priority' => 7]);

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'International review',
            'action' => ShippingRuleAction::DontAutoBuy->value,
        ])
        ->assertFormFieldVisible('target_kind')
        ->fillForm(['target_kind' => ShippingRuleTargetKind::Everything->value])
        ->assertFormFieldHidden('targetServices')
        ->assertFormFieldHidden('targetCarriers')
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::where('name', 'International review')->sole();

    expect($rule->withholdsEverything())->toBeTrue()
        ->and($rule->shippingMethods)->toBeEmpty()
        ->and($rule->priority)->toBe(8)
        ->and($rule->conditions)->toBe(['match' => 'all', 'conditions' => []]);
});

it('refuses a rule that names nothing, and Prefer carriers', function (array $data, string $error): void {
    $form = Livewire::test(CreateShippingRule::class)
        ->fillForm(['name' => 'Incoherent', ...$data])
        ->call('create')
        ->assertHasFormErrors(['action']);

    expect(ShippingRule::count())->toBe(0)
        ->and(collect($form->errors()->get('data.action'))->implode(' '))->toContain($error);
})->with([
    'Don\'t offer, nothing' => [['action' => ShippingRuleAction::DontOffer->value], 'Name at least one service or carrier'],
    'Don\'t auto-buy services, nothing' => [['action' => ShippingRuleAction::DontAutoBuy->value, 'target_kind' => ShippingRuleTargetKind::Services->value], 'Name at least one service or carrier'],
    'Prefer, nothing' => [['action' => ShippingRuleAction::Prefer->value], 'Name at least one service'],
]);

it('offers Prefer services only, not carriers', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm(['action' => ShippingRuleAction::Prefer->value])
        ->assertFormFieldVisible('targetServices')
        ->assertFormFieldHidden('targetCarriers')
        ->fillForm(['action' => ShippingRuleAction::DontOffer->value])
        ->assertFormFieldVisible('targetCarriers');
});

it('drops carriers when a rule becomes a Prefer rule', function (): void {
    $service = CarrierService::factory()->create();
    $rule = ShippingRule::factory()->dontOffer()->targetingServices($service)->targetingCarriers(Carrier::factory()->create())->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->fillForm(['action' => ShippingRuleAction::Prefer->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->targetCarriers)->toBeEmpty()
        ->and($rule->fresh()->targetServices->pluck('id')->all())->toBe([$service->id]);
});

it('keeps a rule\'s Sold through on edit when the form hides it, rather than widen the rule', function (): void {
    $direct = ShippingMethod::factory()->create();
    $amazon = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->amazon()->for($amazon)->create();
    $rule = ShippingRule::factory()->dontOffer()->targetingCarriers(Carrier::factory()->create())
        ->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($amazon)->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertFormFieldVisible('sold_through')
        ->fillForm(['name' => 'Renamed', 'shippingMethods' => [$direct->id]])
        ->assertFormFieldHidden('sold_through')
        ->call('save')
        ->assertHasNoFormErrors();

    // Saved as Any, "Don't offer this carrier, sold through Amazon" would
    // remove the carrier's direct rates too.
    expect($rule->fresh()->sold_through)->toBe(ShippingRuleSoldThrough::Amazon)
        ->and($rule->fresh()->name)->toBe('Renamed');
});

it('keeps a hidden Sold through on edit even when the rule names nothing else', function (): void {
    $direct = ShippingMethod::factory()->create();
    $rule = ShippingRule::factory()->dontOffer()->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($direct)->create();

    // Coherence reads the value that will be saved, so this stays valid.
    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertFormFieldHidden('sold_through')
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->sold_through)->toBe(ShippingRuleSoldThrough::Amazon);
});

it('creates a rule sold through Any when the form hides Sold through', function (): void {
    $direct = ShippingMethod::factory()->create();

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'No FedEx Ground',
            'shippingMethods' => [$direct->id],
            'action' => ShippingRuleAction::DontOffer->value,
            'targetServices' => [CarrierService::factory()->fedexGround()->create()->id],
        ])
        ->assertFormFieldHidden('sold_through')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ShippingRule::sole()->sold_through)->toBe(ShippingRuleSoldThrough::Any);
});

it('loads a rule\'s conditions into the form and saves them back in the stored shape', function (): void {
    $conditions = [
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
        ['type' => 'address_type', 'data' => ['type' => 'commercial']],
    ];
    $rule = ShippingRule::factory()->dontOffer()->targetingServices(CarrierService::factory()->create())->withConditions($conditions)->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertSchemaStateSet(fn (array $state): bool => array_values($state['conditions']) === $conditions)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->conditions)->toBe(['match' => 'all', 'conditions' => $conditions]);
});

/**
 * A rule whose stored conditions are in the format from before
 * `shipping-rules/02`, written past the model's cast.
 */
function oldFormatRule(): ShippingRule
{
    $rule = ShippingRule::factory()->dontOffer()->targetingServices(CarrierService::factory()->upsGround()->create())->create([
        'name' => 'Old heavy exclusion',
        'priority' => 5,
    ]);
    DB::table('shipping_rules')->where('id', $rule->id)
        ->update(['conditions' => '[{"type":"weight","data":{"operator":">=","value":50}}]']);

    return $rule->fresh();
}

it('marks a rule whose conditions can\'t be read instead of showing it as always', function (): void {
    $rule = oldFormatRule();

    Livewire::test(ListShippingRules::class)
        ->assertTableColumnStateSet('conditions_summary', "Can't be checked — delete or rebuild", $rule);
});

it('refuses to save a rule whose conditions can\'t be read with no conditions', function (): void {
    $rule = oldFormatRule();
    $stored = DB::table('shipping_rules')->where('id', $rule->id)->value('conditions');

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertSchemaStateSet(['conditions' => []])
        ->call('save')
        ->assertHasFormErrors(['conditions']);

    // Saved as "all of nothing", the exclusion would match every shipment.
    expect(DB::table('shipping_rules')->where('id', $rule->id)->value('conditions'))->toBe($stored);
});

it('saves a rule whose conditions can\'t be read once its conditions are added again', function (): void {
    $rule = oldFormatRule();
    $conditions = [['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 50]]];

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->fillForm(['conditions' => $conditions])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->conditionList())->toBe($conditions);
});

it('offers one condition block per registered condition', function (): void {
    $blocks = array_map(fn (Block $block): string => $block->getName(), ShippingRuleForm::conditionBlocks());

    expect($blocks)->toBe(array_map(
        fn (ShippingRuleCondition $condition): string => $condition->key(),
        app(ShippingRuleConditions::class)->all(),
    ));
});

it('requires a program on an Amazon program condition', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Prime review',
            'action' => ShippingRuleAction::DontAutoBuy->value,
            'target_kind' => ShippingRuleTargetKind::Everything->value,
            'conditions' => [['type' => 'amazon_program', 'data' => ['program' => null]]],
        ])
        ->call('create')
        ->assertHasFormErrors();

    expect(ShippingRule::exists())->toBeFalse();
});

it('lists every rule in priority order, with its scope, action and targets', function (): void {
    $method = ShippingMethod::factory()->create(['name' => 'Economy']);
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $scoped = ShippingRule::factory()->dontOffer()->targetingCarriers($onTrac)->forMethods($method)->withConditions([
        ['type' => 'amazon_program', 'data' => ['program' => 'premium']],
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create(['priority' => 2]);
    $everywhere = ShippingRule::factory()->dontAutoBuyEverything()->create(['priority' => 1]);

    Livewire::test(ListShippingRules::class)
        ->assertCanSeeTableRecords([$everywhere, $scoped], inOrder: true)
        ->assertTableColumnStateSet('shippingMethods.name', ['Economy'], $scoped)
        ->assertTableColumnStateSet('targets', 'OnTrac', $scoped)
        ->assertTableColumnStateSet('targets', 'Everything', $everywhere)
        ->assertTableColumnStateSet('conditions_summary', 'Amazon Premium, Residential', $scoped)
        ->assertTableColumnHidden('clients.name');
});

it('hides the client selector when multi-client is disabled', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->assertFormFieldHidden('clients');
});

// --- The method page's "Rules that apply here" ---------------------------------

it('lists a method\'s own rules and every all-method rule, and not another method\'s', function (string $page): void {
    $method = ShippingMethod::factory()->create();
    $own = ShippingRule::factory()->dontOffer()->forMethods($method)->create(['priority' => 2]);
    $allMethods = ShippingRule::factory()->dontAutoBuyEverything()->create(['priority' => 1]);
    $elsewhere = ShippingRule::factory()->dontOffer()->forMethods(ShippingMethod::factory()->create())->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => $page])
        ->assertCanSeeTableRecords([$allMethods, $own], inOrder: true)
        ->assertCanNotSeeTableRecords([$elsewhere])
        // Marked: the Methods column says "All methods" for a rule listing none.
        ->assertSee('All methods');
})->with([
    'Edit page' => [EditShippingMethod::class],
    'View page' => [ViewShippingMethod::class],
]);

it('warns that a Prefer target the method\'s allowance doesn\'t permit does nothing here', function (): void {
    $listed = CarrierService::factory()->uspsPriority()->create();
    $unlisted = CarrierService::factory()->fedexGround()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($listed);
    $permitted = ShippingRule::factory()->prefer($listed)->create();
    $doesNothing = ShippingRule::factory()->prefer($unlisted)->create();
    $amazon = ShippingRule::factory()->prefer()->soldThrough(ShippingRuleSoldThrough::Amazon)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $permitted)
        ->assertTableColumnStateSet('warning', "{$unlisted->carrier->label()} {$unlisted->name} does nothing here: this method doesn't let automation buy it.", $doesNothing)
        // The method has no Amazon Buy Shipping row.
        ->assertTableColumnStateSet('warning', 'sold through Amazon Buy Shipping does nothing here: this method doesn\'t let automation buy it.', $amazon);

    ShippingMethodPostageSource::factory()->amazon()->for($method)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method->fresh(), 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $amazon);
});

it('warns about a service excluded from rate shopping until an enabled Prefer rule that could buy it targets it', function (): void {
    $priority = CarrierService::factory()->uspsPriority()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($priority, ['excluded_from_rate_shopping' => true]);
    $warning = "Automation never buys {$priority->carrier->label()} {$priority->name} on this method";

    $see = fn (bool $warns) => Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method->fresh(), 'pageClass' => ViewShippingMethod::class])
        ->{$warns ? 'assertSee' : 'assertDontSee'}($warning);

    $see(true);

    // None of these covers it: disabled, for another method, or sold
    // through a source this method doesn't let sell.
    ShippingRule::factory()->prefer($priority)->disabled()->create();
    ShippingRule::factory()->prefer($priority)->forMethods(ShippingMethod::factory()->create())->create();
    ShippingRule::factory()->prefer($priority)->soldThrough(ShippingRuleSoldThrough::Amazon)->create();
    $see(true);

    // A rule for every method does.
    ShippingRule::factory()->prefer($priority)->create();
    $see(false);
});

it('counts a Prefer rule naming only a priced source as buying a service excluded from rate shopping', function (): void {
    $priority = CarrierService::factory()->uspsPriority()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($priority, ['excluded_from_rate_shopping' => true]);
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    $warning = "Automation never buys {$priority->carrier->label()} {$priority->name} on this method";

    $see = fn (bool $warns) => Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method->fresh(), 'pageClass' => EditShippingMethod::class])
        ->{$warns ? 'assertSee' : 'assertDontSee'}($warning);

    // Sold through Shopify with no service is Shopify's own choice, which
    // names no service.
    ShippingRule::factory()->prefer()->soldThrough(ShippingRuleSoldThrough::Shopify)->create();
    $see(true);

    // Sold through Direct with no service prefers any direct rate, Priority's included.
    ShippingRule::factory()->prefer()->soldThrough(ShippingRuleSoldThrough::Direct)->create();
    $see(false);
});

it('does not warn about a service the method lists without excluding it from rate shopping', function (): void {
    $priority = CarrierService::factory()->uspsPriority()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($priority);

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertDontSee('Automation never buys');
});

// --- Deletion guards --------------------------------------------------------

it('refuses to delete a service a rule names, naming the rule', function (): void {
    $method = ShippingMethod::factory()->create(['name' => 'Standard']);
    $service = CarrierService::factory()->create();
    ShippingRule::factory()->prefer($service)->forMethods($method)->create(['name' => 'Ground for heavy']);

    Livewire::test(EditCarrierService::class, ['record' => $service->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(
            Notification::make()
                ->title('Cannot delete carrier service')
                ->body('The shipping rule “Ground for heavy” on Standard names this service. Change the rule, or deactivate the service instead.')
                ->danger(),
        );

    expect(CarrierService::whereKey($service->id)->exists())->toBeTrue();
});

it('refuses to delete a carrier a rule names, or one of whose services it names', function (bool $byService): void {
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $factory = ShippingRule::factory()->dontOffer();
    ($byService
        ? $factory->targetingServices(CarrierService::factory()->create(['carrier_id' => $onTrac->id]))
        : $factory->targetingCarriers($onTrac))->create(['name' => 'Never OnTrac']);

    Livewire::test(EditCarrier::class, ['record' => $onTrac->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(
            Notification::make()
                ->title('Cannot delete carrier')
                ->body('The shipping rule “Never OnTrac” (every shipping method) names this carrier or one of its services. Change the rule, or deactivate the carrier instead.')
                ->danger(),
        );

    expect(Carrier::whereKey($onTrac->id)->exists())->toBeTrue();
})->with([
    'the carrier' => [false],
    'one of its services' => [true],
]);

it('refuses to delete a method or client that is a rule\'s only one, rather than widen the rule', function (): void {
    config()->set('features.multi_client_enabled', true);
    $method = ShippingMethod::factory()->create();
    $client = Client::factory()->create();
    ShippingRule::factory()->dontAutoBuyEverything()->forMethods($method)->forClients($client)->create(['name' => 'Hold']);

    Livewire::test(EditShippingMethod::class, ['record' => $method->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(Notification::make()->title('Cannot delete shipping method')->body('The shipping rule “Hold” applies only to this method. Change the rule first.')->danger());
    Livewire::test(EditClient::class, ['record' => $client->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(Notification::make()->title('Cannot delete client')->body('The shipping rule “Hold” applies only to this client. Change the rule first.')->danger());

    expect(ShippingMethod::whereKey($method->id)->exists())->toBeTrue()
        ->and(Client::whereKey($client->id)->exists())->toBeTrue();
});

it('deletes a method or client a rule also scopes to others, narrowing the rule', function (): void {
    config()->set('features.multi_client_enabled', true);
    [$economy, $standard] = ShippingMethod::factory()->count(2)->create();
    [$acme, $globex] = Client::factory()->count(2)->create();
    $rule = ShippingRule::factory()->dontAutoBuyEverything()->forMethods($economy, $standard)->forClients($acme, $globex)->create();

    Livewire::test(EditShippingMethod::class, ['record' => $economy->id])->callAction(DeleteAction::class);
    Livewire::test(EditClient::class, ['record' => $acme->id])->callAction(DeleteAction::class);

    expect(ShippingMethod::whereKey($economy->id)->exists())->toBeFalse()
        ->and(Client::whereKey($acme->id)->exists())->toBeFalse()
        ->and($rule->fresh()->shippingMethods->pluck('id')->all())->toBe([$standard->id])
        ->and($rule->fresh()->clients->pluck('id')->all())->toBe([$globex->id]);
});

/*
|--------------------------------------------------------------------------
| shipping-rules/05 — price limits
|--------------------------------------------------------------------------
*/

it('creates Don\'t auto-buy rates over a price with a limit and nothing else', function (): void {
    $amazon = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->amazon()->for($amazon)->create();

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Over $40',
            'shippingMethods' => [$amazon->id],
            'action' => ShippingRuleAction::DontAutoBuy->value,
        ])
        ->assertFormFieldHidden('price_limit')
        ->fillForm(['target_kind' => ShippingRuleTargetKind::Price->value])
        ->assertFormFieldVisible('price_limit')
        ->assertFormFieldHidden('targetServices')
        ->assertFormFieldHidden('targetCarriers')
        // A price limit stops every blind purchase, so it names no source.
        ->assertFormFieldHidden('sold_through')
        ->fillForm(['price_limit' => '40'])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::sole();

    expect($rule->setsPriceLimit())->toBeTrue()
        ->and($rule->priceLimit())->toBe(40.0)
        ->and($rule->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->targetServices)->toBeEmpty();
});

it('refuses a price rule without a positive limit, on the limit', function (?string $limit, string $error): void {
    $form = Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Over nothing',
            'action' => ShippingRuleAction::DontAutoBuy->value,
            'target_kind' => ShippingRuleTargetKind::Price->value,
            'price_limit' => $limit,
        ])
        ->call('create')
        ->assertHasFormErrors(['price_limit'])
        ->assertHasNoFormErrors(['action']);

    expect(ShippingRule::count())->toBe(0)
        ->and(collect($form->errors()->get('data.price_limit'))->implode(' '))->toContain($error);
})->with([
    'none' => [null, 'required'],
    'zero' => ['0', 'Set a price limit above $0'],
    'negative' => ['-5', 'Set a price limit above $0'],
    // decimal(10,2): MySQL would refuse the save, and a third decimal would round.
    'over the column' => ['100000000', 'not be greater than 99999999.99'],
    'fractions of a cent' => ['40.005', 'at most two decimal places'],
]);

it('accepts the largest limit the column holds, and whole dollars', function (string $limit): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Over a lot',
            'action' => ShippingRuleAction::DontAutoBuy->value,
            'target_kind' => ShippingRuleTargetKind::Price->value,
            'price_limit' => $limit,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ShippingRule::sole()->priceLimit())->toBe((float) $limit);
})->with(['99999999.99', '40']);

it('drops a price rule\'s limit when it is edited into another kind', function (): void {
    $service = CarrierService::factory()->create();
    $rule = ShippingRule::factory()->dontAutoBuyOver(40)->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertFormSet(['price_limit' => '40.00'])
        ->fillForm(['target_kind' => ShippingRuleTargetKind::Services->value, 'targetServices' => [$service->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->price_limit)->toBeNull()
        ->and($rule->fresh()->targetServices->pluck('id')->all())->toBe([$service->id]);
});

/**
 * A method with a Shopify postage-source row, or without one, and a Shopify
 * connection that sells postage, or doesn't.
 */
function priceLimitBadgeMethod(bool $shopifyRow, bool $sellsPostage): ShippingMethod
{
    $method = ShippingMethod::factory()->create();

    if ($shopifyRow) {
        ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    }

    createShopifyDataSource()->update(['sells_postage' => $sellsPostage]);

    return $method;
}

it('badges a price-limit rule only where Shopify postage is possible', function (bool $shopifyRow, bool $sellsPostage, bool $badged): void {
    $method = priceLimitBadgeMethod($shopifyRow, $sellsPostage);
    $limit = ShippingRule::factory()->dontAutoBuyOver(40)->create(['name' => 'Over $40']);
    $everything = ShippingRule::factory()->dontAutoBuyEverything()->create();

    $page = Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('targets', 'Rates over $40.00', $limit)
        ->assertTableColumnStateSet('warning', null, $everything);

    $badged
        ? $page->assertTableColumnStateSet('warning', 'Stops automatic Shopify Shipping: a Shopify Shipping label has no price until it is bought, so automation never buys one while this rule matches.', $limit)
        : $page->assertTableColumnStateSet('warning', null, $limit);
})->with([
    'no Shopify row' => [false, true, false],
    'a Shopify row, but no connection sells postage' => [true, false, false],
    'a Shopify row and a connection that sells postage' => [true, true, true],
]);

it('does not count an inactive Shopify connection as one that sells postage', function (): void {
    $method = priceLimitBadgeMethod(shopifyRow: true, sellsPostage: true);
    DataSource::query()->update(['active' => false]);
    $limit = ShippingRule::factory()->dontAutoBuyOver(40)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => ViewShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $limit);
});

/*
|--------------------------------------------------------------------------
| shipping-rules/07 — Destination and Postal code
|--------------------------------------------------------------------------
*/

/**
 * A Don't auto-buy everything rule's form with one Destination condition.
 *
 * @param  array<string, mixed>  $destination
 */
function destinationRuleForm(array $destination): Testable
{
    return Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Remote review',
            'action' => ShippingRuleAction::DontAutoBuy->value,
            'target_kind' => ShippingRuleTargetKind::Everything->value,
            'conditions' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'regions' => [], ...$destination]]],
        ]);
}

function destinationShortcut(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('conditions.0.data.shortcuts');
}

it('adds each shortcut to the country and region lists, keeping what is picked', function (): void {
    destinationRuleForm(['countries' => ['CA'], 'regions' => ['CA-ON']])
        ->callAction(destinationShortcut('alaskaHawaii'))
        ->callAction(destinationShortcut('usTerritories'))
        ->callAction(destinationShortcut('alaskaHawaii'))
        ->assertSchemaStateSet(fn (array $state): bool => $state['conditions'][0]['data']['countries'] === ['CA', 'US', 'PR', 'GU', 'VI', 'AS', 'MP']
            && $state['conditions'][0]['data']['regions'] === ['CA-ON', 'US-AK', 'US-HI'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ShippingRule::sole()->conditionList()[0]['data'])->toMatchArray([
        'countries' => ['CA', 'US', 'PR', 'GU', 'VI', 'AS', 'MP'],
        'regions' => ['CA-ON', 'US-AK', 'US-HI'],
    ]);
});

it('fills the contiguous US as the 48 states and DC', function (): void {
    destinationRuleForm(['countries' => []])
        ->callAction(destinationShortcut('contiguousUs'))
        ->assertSchemaStateSet(fn (array $state): bool => $state['conditions'][0]['data']['countries'] === ['US']
            && count($state['conditions'][0]['data']['regions']) === 49
            && in_array('US-DC', $state['conditions'][0]['data']['regions'], true)
            && array_intersect(['US-AK', 'US-HI'], $state['conditions'][0]['data']['regions']) === []);
});

it('leaves a whole chosen country whole, rather than narrow it to a shortcut\'s regions', function (): void {
    destinationRuleForm(['countries' => ['US']])
        ->callAction(destinationShortcut('alaskaHawaii'))
        ->callAction(destinationShortcut('contiguousUs'))
        ->assertSchemaStateSet(fn (array $state): bool => $state['conditions'][0]['data']['countries'] === ['US']
            && $state['conditions'][0]['data']['regions'] === []);
});

it('groups the regions of every chosen country by country, labeled the way it names them', function (): void {
    destinationRuleForm(['countries' => ['US', 'CA']])
        ->assertFormFieldExists('conditions.0.data.regions', fn (Select $field): bool => array_keys($field->getOptions()) === ['United States (State)', 'Canada (Province)']
            && ($field->getOptions()['Canada (Province)']['CA-QC'] ?? null) === 'Quebec');
});

it('drops the regions of a country taken off the list', function (): void {
    destinationRuleForm(['countries' => ['US', 'CA'], 'regions' => ['US-HI', 'CA-ON']])
        ->fillForm(['conditions' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US', 'CA'], 'regions' => ['US-HI', 'CA-ON']]]]])
        ->set('data.conditions.0.data.countries', ['US'])
        ->assertSchemaStateSet(fn (array $state): bool => $state['conditions'][0]['data']['regions'] === ['US-HI']);
});

it('saves a preset with no countries, and requires countries without one', function (): void {
    destinationRuleForm(['preset' => 'countries', 'countries' => []])
        ->call('create')
        ->assertHasFormErrors(['conditions.0.data.countries']);

    destinationRuleForm(['preset' => 'international', 'countries' => []])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ShippingRule::sole()->conditionList()[0]['data'])->toMatchArray(['operator' => 'in', 'preset' => 'international']);
});

it('saves a postal code condition, and requires its codes', function (): void {
    $form = fn (array $codes): Testable => Livewire::test(CreateShippingRule::class)->fillForm([
        'name' => 'Anchorage review',
        'action' => ShippingRuleAction::DontAutoBuy->value,
        'target_kind' => ShippingRuleTargetKind::Everything->value,
        'conditions' => [['type' => 'postal_code', 'data' => ['operator' => 'starts_with', 'codes' => $codes]]],
    ]);

    $form([])->call('create')->assertHasFormErrors(['conditions.0.data.codes']);
    $form(['995', '996'])->call('create')->assertHasNoFormErrors();

    Livewire::test(ListShippingRules::class)
        ->assertTableColumnStateSet('conditions_summary', 'Postal code starts with 995, 996', ShippingRule::sole());
});

it('opens and saves a destination stored without its operator or preset', function (): void {
    $rule = ShippingRule::factory()->dontAutoBuyEverything()->withConditions([
        ['type' => 'destination', 'data' => ['countries' => ['US'], 'regions' => ['US-HI']]],
    ])->create();

    $page = Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()]);
    $key = array_key_first($page->get('data.conditions'));

    $page->assertSchemaStateSet(fn (array $state): bool => $state['conditions'][$key]['data']['operator'] === 'in'
        && $state['conditions'][$key]['data']['preset'] === 'countries')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->conditionList()[0]['data'])->toMatchArray(['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']]);
});

it('summarizes a destination on the rules list', function (): void {
    $rule = ShippingRule::factory()->dontAutoBuyEverything()->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-AK', 'US-HI']]],
    ])->create();

    Livewire::test(ListShippingRules::class)
        ->assertTableColumnStateSet('conditions_summary', 'In US (AK, HI)', $rule);
});

it('shows a Manager the destination read-only, shortcuts included', function (): void {
    $this->actingAs(User::factory()->manager()->create());
    $rule = ShippingRule::factory()->dontAutoBuyEverything()->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-HI']]],
        ['type' => 'postal_code', 'data' => ['operator' => 'in', 'codes' => ['96813']]],
    ])->create();

    $page = Livewire::test(ViewShippingRule::class, ['record' => $rule->getKey()])->assertSuccessful();
    [$destination, $postalCode] = array_keys($page->get('data.conditions'));
    $shortcut = fn (string $name): TestAction => TestAction::make($name)->schemaComponent("conditions.{$destination}.data.shortcuts");

    $page->assertFormFieldDisabled("conditions.{$destination}.data.operator")
        ->assertFormFieldDisabled("conditions.{$destination}.data.countries")
        ->assertFormFieldDisabled("conditions.{$destination}.data.regions")
        ->assertFormFieldDisabled("conditions.{$destination}.data.preset")
        ->assertFormFieldDisabled("conditions.{$postalCode}.data.operator")
        ->assertFormFieldDisabled("conditions.{$postalCode}.data.codes")
        ->assertActionDisabled($shortcut('contiguousUs'))
        ->assertActionDisabled($shortcut('alaskaHawaii'))
        ->assertActionDisabled($shortcut('usTerritories'));
});
