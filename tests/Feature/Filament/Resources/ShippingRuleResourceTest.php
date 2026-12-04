<?php

use App\Contracts\ShippingRuleCondition;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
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
            'action' => ShippingRuleAction::NeverUse->value,
            'targetCarriers' => [$onTrac->id],
            'targetServices' => [$fedexGround->id],
            'conditions' => [['type' => 'amazon_program', 'data' => ['program' => 'prime']]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::sole();

    expect($rule->action)->toBe(ShippingRuleAction::NeverUse)
        ->and($rule->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->shippingMethods->pluck('id')->all())->toEqualCanonicalizing([$economy->id, $standard->id])
        ->and($rule->clients->pluck('id')->all())->toBe([$client->id])
        ->and($rule->targetCarriers->pluck('id')->all())->toBe([$onTrac->id])
        ->and($rule->targetServices->pluck('id')->all())->toBe([$fedexGround->id])
        ->and($rule->conditions)->toBe(['match' => 'all', 'conditions' => [['type' => 'amazon_program', 'data' => ['program' => 'prime']]]]);
});

it('offers five actions, each described, and no target kind', function (): void {
    $form = Livewire::test(CreateShippingRule::class);

    $form->assertFormFieldExists('action', function (Select $field): bool {
        return $field->getOptions() === [
            'never_use' => 'Never use',
            'dont_buy_automatically' => "Don't buy automatically",
            'hold_for_person' => 'Hold for a person',
            'try_first' => 'Try first',
            'also_compare' => 'Also compare',
        ];
    })->assertFormFieldDoesNotExist('target_kind');

    foreach (ShippingRuleAction::offered() as $action) {
        $form->fillForm(['action' => $action->value])
            ->assertSee($action->getDescription());
    }
});

it('shows each action only its fields', function (ShippingRuleAction $action, array $visible, array $hidden): void {
    // A Shopify row makes Sold through worth showing.
    ShippingMethodPostageSource::factory()->create(['source_kind' => PostageSourceKind::Shopify]);

    $form = Livewire::test(CreateShippingRule::class)->fillForm(['action' => $action->value]);

    foreach ($visible as $field) {
        $form->assertFormFieldVisible($field);
    }

    foreach ($hidden as $field) {
        $form->assertFormFieldHidden($field);
    }
})->with([
    'Never use' => [ShippingRuleAction::NeverUse, ['targetServices', 'targetCarriers', 'sold_through'], ['price_limit']],
    'Don\'t buy automatically' => [ShippingRuleAction::DontBuyAutomatically, ['targetServices', 'targetCarriers', 'sold_through', 'price_limit'], []],
    'Hold for a person' => [ShippingRuleAction::HoldForPerson, [], ['targetServices', 'targetCarriers', 'sold_through', 'price_limit']],
    'Try first' => [ShippingRuleAction::TryFirst, ['targetServices', 'sold_through'], ['targetCarriers', 'price_limit']],
    'Also compare' => [ShippingRuleAction::AlsoCompare, ['targetServices', 'sold_through'], ['targetCarriers', 'price_limit']],
]);

it('creates Hold for a person with no targets, for every method', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'International review',
            'action' => ShippingRuleAction::HoldForPerson->value,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::where('name', 'International review')->sole();

    expect($rule->withholdsEverything())->toBeTrue()
        ->and($rule->shippingMethods)->toBeEmpty()
        ->and($rule->conditions)->toBe(['match' => 'all', 'conditions' => []]);
});

it('creates a Try first rule at the bottom of the Try first order', function (): void {
    $service = CarrierService::factory()->create();
    ShippingRule::factory()->tryFirst($service)->create(['priority' => 7]);
    // Another action's priority is ignored, however high.
    ShippingRule::factory()->neverUse()->targetingServices($service)->create(['priority' => 30]);

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Hawaii Priority',
            'action' => ShippingRuleAction::TryFirst->value,
            'targetServices' => [$service->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ShippingRule::where('name', 'Hawaii Priority')->sole()->priority)->toBe(8);
});

it('moves a rule edited into Try first to the bottom of the Try first order', function (): void {
    $service = CarrierService::factory()->create();
    ShippingRule::factory()->tryFirst($service)->create(['priority' => 1]);
    ShippingRule::factory()->tryFirst($service)->create(['priority' => 4]);
    $rule = ShippingRule::factory()->neverUse()->targetingServices($service)->create(['priority' => 0]);

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->fillForm(['action' => ShippingRuleAction::TryFirst->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->priority)->toBe(5)
        ->and(ShippingRule::query()->where('action', ShippingRuleAction::TryFirst)->orderByDesc('priority')->value('id'))->toBe($rule->id);
});

it('keeps an Also compare rule out of the Try first order, though it buys', function (): void {
    $service = CarrierService::factory()->create();
    ShippingRule::factory()->tryFirst($service)->create(['priority' => 1]);
    $rule = ShippingRule::factory()->tryFirst($service)->create(['priority' => 4]);
    $compare = ShippingRule::factory()->alsoCompare($service)->create(['priority' => 30]);

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->fillForm(['action' => ShippingRuleAction::AlsoCompare->value])
        ->call('save')
        ->assertHasNoFormErrors();

    // Edited from Try first into Also compare, it keeps its priority, which
    // nothing reads, and a high one on Also compare moves no Try first rule.
    expect($rule->fresh()->priority)->toBe(4)
        ->and(ShippingRule::nextTryFirstPriority())->toBe(2);

    Livewire::test(ListShippingRules::class)
        ->set('activeTab', 'try_first')
        ->assertCanNotSeeTableRecords([$rule, $compare]);
});

it('refuses a rule that names nothing, and Try first carriers', function (array $data, string $error): void {
    $form = Livewire::test(CreateShippingRule::class)
        ->fillForm(['name' => 'Incoherent', ...$data])
        ->call('create')
        ->assertHasFormErrors(['action']);

    expect(ShippingRule::count())->toBe(0)
        ->and(collect($form->errors()->get('data.action'))->implode(' '))->toContain($error);
})->with([
    'Never use, nothing' => [['action' => ShippingRuleAction::NeverUse->value], 'Name at least one service or carrier'],
    'Don\'t buy automatically, nothing' => [['action' => ShippingRuleAction::DontBuyAutomatically->value], 'Name at least one service or carrier, a source that sells it, or a price'],
    'Try first, nothing' => [['action' => ShippingRuleAction::TryFirst->value], 'Name at least one service'],
]);

it('offers Try first services only, not carriers', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm(['action' => ShippingRuleAction::TryFirst->value])
        ->assertFormFieldVisible('targetServices')
        ->assertFormFieldHidden('targetCarriers')
        ->fillForm(['action' => ShippingRuleAction::NeverUse->value])
        ->assertFormFieldVisible('targetCarriers');
});

it('drops carriers when a rule becomes a Try first rule', function (): void {
    $service = CarrierService::factory()->create();
    $rule = ShippingRule::factory()->neverUse()->targetingServices($service)->targetingCarriers(Carrier::factory()->create())->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->fillForm(['action' => ShippingRuleAction::TryFirst->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->targetCarriers)->toBeEmpty()
        ->and($rule->fresh()->targetServices->pluck('id')->all())->toBe([$service->id]);
});

it('keeps a rule\'s Sold through on edit when the form hides it, rather than widen the rule', function (): void {
    $direct = ShippingMethod::factory()->create();
    $amazon = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->amazon()->for($amazon)->create();
    $rule = ShippingRule::factory()->neverUse()->targetingCarriers(Carrier::factory()->create())
        ->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($amazon)->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertFormFieldVisible('sold_through')
        ->fillForm(['name' => 'Renamed', 'shippingMethods' => [$direct->id]])
        ->assertFormFieldHidden('sold_through')
        ->call('save')
        ->assertHasNoFormErrors();

    // Saved as Any, "Never use this carrier, sold through Amazon" would
    // remove the carrier's direct rates too.
    expect($rule->fresh()->sold_through)->toBe(ShippingRuleSoldThrough::Amazon)
        ->and($rule->fresh()->name)->toBe('Renamed');
});

it('keeps a hidden Sold through on edit even when the rule names nothing else', function (): void {
    $direct = ShippingMethod::factory()->create();
    $rule = ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($direct)->create();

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
            'action' => ShippingRuleAction::NeverUse->value,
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
    $rule = ShippingRule::factory()->neverUse()->targetingServices(CarrierService::factory()->create())->withConditions($conditions)->create();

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
    $rule = ShippingRule::factory()->neverUse()->targetingServices(CarrierService::factory()->upsGround()->create())->create([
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
        ->assertTableColumnStateSet('sentence', "When an unreadable condition applies, never use {$rule->describeTargets()}.", $rule)
        ->assertTableColumnHasDescription('sentence', "Can't be checked — delete or rebuild", $rule);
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
            'action' => ShippingRuleAction::HoldForPerson->value,
            'conditions' => [['type' => 'amazon_program', 'data' => ['program' => null]]],
        ])
        ->call('create')
        ->assertHasFormErrors();

    expect(ShippingRule::exists())->toBeFalse();
});

it('lists every rule as a sentence, scope first, by action then name', function (): void {
    config()->set('features.multi_client_enabled', true);
    $method = ShippingMethod::factory()->create(['name' => 'Economy']);
    $client = Client::factory()->create(['name' => 'Acme']);
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $scoped = ShippingRule::factory()->neverUse()->targetingCarriers($onTrac)->forMethods($method)->forClients($client)->withConditions([
        ['type' => 'amazon_program', 'data' => ['program' => 'premium']],
        ['type' => 'address_type', 'data' => ['type' => 'residential']],
    ])->create(['priority' => 2]);
    $everywhere = ShippingRule::factory()->holdForPerson()->create(['priority' => 1]);

    Livewire::test(ListShippingRules::class)
        // Never use before Hold for a person, whatever their priority.
        ->assertCanSeeTableRecords([$scoped, $everywhere], inOrder: true)
        ->assertTableColumnStateSet('sentence', 'On Economy, for Acme: when the order is Amazon Premium and the address is residential, never use OnTrac.', $scoped)
        ->assertTableColumnStateSet('sentence', 'For every shipment, hold for a person.', $everywhere);
});

it('reorders only Try first rules, on their own tab', function (): void {
    $service = CarrierService::factory()->create();
    $first = ShippingRule::factory()->tryFirst($service)->create(['priority' => 1]);
    $second = ShippingRule::factory()->tryFirst($service)->create(['priority' => 2]);
    $never = ShippingRule::factory()->neverUse()->targetingServices($service)->create(['priority' => 5]);

    $page = Livewire::test(ListShippingRules::class)
        // Not on the list of every rule.
        ->call('reorderTable', [(string) $second->id, (string) $first->id]);

    expect($first->fresh()->priority)->toBe(1);

    $page->set('activeTab', 'try_first')
        ->assertCanSeeTableRecords([$first, $second], inOrder: true)
        ->assertCanNotSeeTableRecords([$never])
        ->call('reorderTable', [(string) $second->id, (string) $never->id, (string) $first->id]);

    expect($second->fresh()->priority)->toBeLessThan($first->fresh()->priority)
        // Sent along with them, but not a Try first rule: untouched.
        ->and($never->fresh()->priority)->toBe(5);
});

it('hides the client selector when multi-client is disabled', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->assertFormFieldHidden('clients');
});

// --- The method page's "Rules that apply here" ---------------------------------

it('lists a method\'s own rules and every all-method rule, and not another method\'s', function (string $page): void {
    $method = ShippingMethod::factory()->create();
    $own = ShippingRule::factory()->neverUse()->forMethods($method)->create(['priority' => 2]);
    $allMethods = ShippingRule::factory()->holdForPerson()->create(['priority' => 1]);
    $elsewhere = ShippingRule::factory()->neverUse()->forMethods(ShippingMethod::factory()->create())->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => $page])
        // Never use before Hold for a person.
        ->assertCanSeeTableRecords([$own, $allMethods], inOrder: true)
        ->assertCanNotSeeTableRecords([$elsewhere])
        // The method's own name is left out of each sentence.
        ->assertTableColumnStateSet('sentence', 'For every shipment, hold for a person.', $allMethods);
})->with([
    'Edit page' => [EditShippingMethod::class],
    'View page' => [ViewShippingMethod::class],
]);

it('warns that a Try first target the method\'s allowance doesn\'t permit does nothing here', function (): void {
    $listed = CarrierService::factory()->uspsPriority()->create();
    $unlisted = CarrierService::factory()->fedexGround()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($listed);
    $permitted = ShippingRule::factory()->tryFirst($listed)->create();
    $doesNothing = ShippingRule::factory()->tryFirst($unlisted)->create();
    $amazon = ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Amazon)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $permitted)
        ->assertTableColumnStateSet('warning', "{$unlisted->carrier->label()} {$unlisted->name} does nothing here: this method doesn't list it.", $doesNothing)
        // The method has no Amazon Buy Shipping row.
        ->assertTableColumnStateSet('warning', 'anything sold through Amazon Buy Shipping does nothing here: this method doesn\'t let Amazon Buy Shipping sell.', $amazon);

    ShippingMethodPostageSource::factory()->amazon()->for($method)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method->fresh(), 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $amazon);
});

it('warns about a service excluded from rate shopping until an enabled Try first rule that could buy it targets it', function (): void {
    $priority = CarrierService::factory()->uspsPriority()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($priority, ['excluded_from_rate_shopping' => true]);
    $warning = "Automation never buys {$priority->carrier->label()} {$priority->name} on this method";

    $see = fn (bool $warns) => Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method->fresh(), 'pageClass' => ViewShippingMethod::class])
        ->{$warns ? 'assertSee' : 'assertDontSee'}($warning);

    $see(true);

    // None of these covers it: disabled, for another method, or sold
    // through a source this method doesn't let sell.
    ShippingRule::factory()->tryFirst($priority)->disabled()->create();
    ShippingRule::factory()->tryFirst($priority)->forMethods(ShippingMethod::factory()->create())->create();
    ShippingRule::factory()->tryFirst($priority)->soldThrough(ShippingRuleSoldThrough::Amazon)->create();
    $see(true);

    // A rule for every method does.
    ShippingRule::factory()->tryFirst($priority)->create();
    $see(false);
});

it('counts a Try first rule naming only a priced source as buying a service excluded from rate shopping', function (): void {
    $priority = CarrierService::factory()->uspsPriority()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($priority, ['excluded_from_rate_shopping' => true]);
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    $warning = "Automation never buys {$priority->carrier->label()} {$priority->name} on this method";

    $see = fn (bool $warns) => Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method->fresh(), 'pageClass' => EditShippingMethod::class])
        ->{$warns ? 'assertSee' : 'assertDontSee'}($warning);

    // Sold through Shopify with no service is Shopify's own choice, which
    // names no service.
    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create();
    $see(true);

    // Sold through Direct with no service prefers any direct rate, Priority's included.
    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Direct)->create();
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
    ShippingRule::factory()->tryFirst($service)->forMethods($method)->create(['name' => 'Ground for heavy']);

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
    $factory = ShippingRule::factory()->neverUse();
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
    ShippingRule::factory()->holdForPerson()->forMethods($method)->forClients($client)->create(['name' => 'Hold']);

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
    $rule = ShippingRule::factory()->holdForPerson()->forMethods($economy, $standard)->forClients($acme, $globex)->create();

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

it('creates Don\'t buy automatically for every rate over a price', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Over $40',
            'action' => ShippingRuleAction::DontBuyAutomatically->value,
            'price_limit' => '40',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::sole();

    expect($rule->setsPriceLimit())->toBeTrue()
        ->and($rule->priceLimit())->toBe(40.0)
        ->and($rule->sold_through)->toBe(ShippingRuleSoldThrough::Any)
        ->and($rule->targetServices)->toBeEmpty()
        ->and($rule->sentence())->toBe("For every shipment, don't buy any rate over \$40.00 automatically.");
});

it('saves "Don\'t buy automatically UPS over $30"', function (): void {
    $ups = Carrier::factory()->create(['name' => 'UPS']);

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Expensive UPS',
            'action' => ShippingRuleAction::DontBuyAutomatically->value,
            'targetCarriers' => [$ups->id],
            'price_limit' => '30',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::sole();

    expect($rule->priceLimit())->toBe(30.0)
        ->and($rule->targetCarriers->pluck('id')->all())->toBe([$ups->id])
        ->and($rule->sentence())->toBe("For every shipment, don't buy UPS over \$30.00 automatically.");
});

it('refuses a price that is not a positive amount, on the price', function (string $limit, string $error): void {
    $form = Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Over nothing',
            'action' => ShippingRuleAction::DontBuyAutomatically->value,
            'price_limit' => $limit,
        ])
        ->call('create')
        ->assertHasFormErrors(['price_limit'])
        ->assertHasNoFormErrors(['action']);

    expect(ShippingRule::count())->toBe(0)
        ->and(collect($form->errors()->get('data.price_limit'))->implode(' '))->toContain($error);
})->with([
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
            'action' => ShippingRuleAction::DontBuyAutomatically->value,
            'price_limit' => $limit,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ShippingRule::sole()->priceLimit())->toBe((float) $limit);
})->with(['99999999.99', '40']);

it('drops a rule\'s price when it is cleared, or the rule becomes another action', function (): void {
    $service = CarrierService::factory()->create();
    $rule = ShippingRule::factory()->dontBuyAutomatically(over: 40)->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertFormSet(['price_limit' => '40.00'])
        ->fillForm(['price_limit' => '', 'targetServices' => [$service->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->price_limit)->toBeNull()
        ->and($rule->fresh()->targetServices->pluck('id')->all())->toBe([$service->id]);

    $rule->update(['price_limit' => 25]);

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->fillForm(['action' => ShippingRuleAction::NeverUse->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->price_limit)->toBeNull();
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
    $limit = ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);
    $everything = ShippingRule::factory()->holdForPerson()->create();

    $page = Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('sentence', "For every shipment, don't buy any rate over \$40.00 automatically.", $limit)
        ->assertTableColumnStateSet('warning', null, $everything);

    $badged
        ? $page->assertTableColumnStateSet('warning', 'Stops automatic Shopify Shipping: a Shopify Shipping label has no price until it is bought, so automation never buys one while this rule matches.', $limit)
        : $page->assertTableColumnStateSet('warning', null, $limit);
})->with([
    'no Shopify row' => [false, true, false],
    'a Shopify row, but no connection sells postage' => [true, false, false],
    'a Shopify row and a connection that sells postage' => [true, true, true],
]);

it('does not badge a price rule sold through another source', function (): void {
    $method = priceLimitBadgeMethod(shopifyRow: true, sellsPostage: true);
    $amazon = ShippingRule::factory()->dontBuyAutomatically(over: 40)->soldThrough(ShippingRuleSoldThrough::Amazon)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $amazon);
});

it('does not count an inactive Shopify connection as one that sells postage', function (): void {
    $method = priceLimitBadgeMethod(shopifyRow: true, sellsPostage: true);
    DataSource::query()->update(['active' => false]);
    $limit = ShippingRule::factory()->dontBuyAutomatically(over: 40)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => ViewShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $limit);
});

/*
|--------------------------------------------------------------------------
| shipping-rules/07 — Destination and Postal code
|--------------------------------------------------------------------------
*/

/**
 * A Hold for a person rule's form with one Destination condition.
 *
 * @param  array<string, mixed>  $destination
 */
function destinationRuleForm(array $destination): Testable
{
    return Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Remote review',
            'action' => ShippingRuleAction::HoldForPerson->value,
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
        'action' => ShippingRuleAction::HoldForPerson->value,
        'conditions' => [['type' => 'postal_code', 'data' => ['operator' => 'starts_with', 'codes' => $codes]]],
    ]);

    $form([])->call('create')->assertHasFormErrors(['conditions.0.data.codes']);
    $form(['995', '996'])->call('create')->assertHasNoFormErrors();

    Livewire::test(ListShippingRules::class)
        ->assertTableColumnStateSet('sentence', 'When the postal code starts with 995, 996, hold for a person.', ShippingRule::sole());
});

it('opens and saves a destination stored without its operator or preset', function (): void {
    $rule = ShippingRule::factory()->holdForPerson()->withConditions([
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

it('reads a destination as a clause on the rules list', function (): void {
    $rule = ShippingRule::factory()->holdForPerson()->withConditions([
        ['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-AK', 'US-HI']]],
    ])->create();

    Livewire::test(ListShippingRules::class)
        ->assertTableColumnStateSet('sentence', 'When the destination is in US (AK, HI), hold for a person.', $rule);
});

it('shows a Manager the destination read-only, shortcuts included', function (): void {
    $this->actingAs(User::factory()->manager()->create());
    $rule = ShippingRule::factory()->holdForPerson()->withConditions([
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
