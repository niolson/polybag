<?php

use App\Enums\Role;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\ApplicableShippingRulesRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\CarrierServicesRelationManager;
use App\Filament\Resources\ShippingRules\Pages\CreateShippingRule;
use App\Filament\Resources\ShippingRules\Pages\EditShippingRule;
use App\Filament\Resources\ShippingRules\Pages\ListShippingRules;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\CheckboxList;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| shipping-rules/08 — set up a rule's services from the rule
|--------------------------------------------------------------------------
|
| Rules never add services. Saving a rule that buys a service a method in its
| scope doesn't list offers to list it there as Only by rules; the method's
| Services tab shows who buys each service and offers to remove one no rule
| buys any more.
|
*/

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $this->priority = CarrierService::factory()->uspsPriority()->create();
    $this->ground = ShippingMethod::factory()->create(['name' => 'Ground']);
    $this->priorityName = "{$this->priority->carrier->label()} {$this->priority->name}";
});

/**
 * A Try first rule's form for Priority, on these methods (every method when
 * none), saved.
 *
 * @param  list<ShippingMethod>  $methods
 * @param  array<string, mixed>  $extra
 */
function saveTryFirstPriority(CarrierService $priority, array $methods, array $extra = []): Testable
{
    return Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Hawaii by Priority',
            'shippingMethods' => array_map(fn (ShippingMethod $method): int => $method->id, $methods),
            'action' => ShippingRuleAction::TryFirst->value,
            'targetServices' => [$priority->id],
            ...$extra,
        ])
        ->call('create');
}

/**
 * The offer's choices and which are ticked, as the confirmation shows them.
 *
 * @return array{options: array<string, string>, ticked: list<string>, descriptions: array<string, string>}
 */
function listingOffer(Testable $form): array
{
    $page = $form->instance();

    if (! $page instanceof CreateShippingRule) {
        throw new LogicException('Expected the create page.');
    }

    $field = collect($page->getSchema($page->getMountedActionSchemaName())->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof CheckboxList);

    if (! $field instanceof CheckboxList) {
        throw new LogicException('Expected the offer\'s checkboxes.');
    }

    return [
        'options' => $field->getOptions(),
        'ticked' => array_values((array) $page->mountedActions[0]['data']['list']),
        'descriptions' => $field->getDescriptions(),
    ];
}

function offerKey(ShippingMethod $method, CarrierService $service): string
{
    return "{$method->id}-{$service->id}";
}

it('offers to list an unlisted service on the method the rule names, ticked, with the line about quoting', function (): void {
    $form = saveTryFirstPriority($this->priority, [$this->ground])
        ->assertHasNoFormErrors()
        ->assertActionMounted('listRuleServices');

    $offer = listingOffer($form);

    expect(ShippingRule::count())->toBe(0)
        ->and($offer['options'])->toBe([offerKey($this->ground, $this->priority) => "Add {$this->priorityName} to Ground as Only by rules"])
        ->and($offer['ticked'])->toBe([offerKey($this->ground, $this->priority)])
        ->and($offer['descriptions'][offerKey($this->ground, $this->priority)])->toBe("Ground will quote {$this->priorityName} on every shipment. Automation buys it only when a rule picks it.");
});

it('lists the ticked service as Only by rules when the save is confirmed', function (): void {
    saveTryFirstPriority($this->priority, [$this->ground])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(ShippingRule::sole()->targetServices->pluck('id')->all())->toBe([$this->priority->id])
        ->and($this->ground->serviceIdsExcludedFromRateShopping())->toBe([$this->priority->id]);
});

it('saves the rule and leaves the method alone when the offer is unticked, and warns', function (): void {
    saveTryFirstPriority($this->priority, [$this->ground])
        ->setActionData(['list' => []])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $rule = ShippingRule::sole();

    expect($this->ground->carrierServices()->count())->toBe(0);

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->assertSee("Does nothing on Ground: {$this->priorityName}, because this method doesn't list it; saving offers to add it.");

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $this->ground, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', "{$this->priorityName} does nothing here: this method doesn't list it.", $rule);
});

it('leaves the method unchanged when the offer is cancelled, and saves nothing', function (): void {
    saveTryFirstPriority($this->priority, [$this->ground])
        ->unmountAction();

    expect(ShippingRule::count())->toBe(0)
        ->and($this->ground->carrierServices()->count())->toBe(0);
});

it('saves nothing on Edit when the offer is cancelled, the rule\'s methods and targets included', function (): void {
    $express = ShippingMethod::factory()->create(['name' => 'Express']);
    $rule = ShippingRule::factory()->neverUse()->targetingServices($this->priority)->forMethods($this->ground)->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->fillForm(['action' => ShippingRuleAction::TryFirst->value, 'shippingMethods' => [$express->id]])
        ->call('save')
        ->assertActionMounted('listRuleServices')
        ->unmountAction();

    $rule->refresh();

    expect($rule->action)->toBe(ShippingRuleAction::NeverUse)
        ->and($rule->shippingMethods->pluck('id')->all())->toBe([$this->ground->id])
        ->and($express->carrierServices()->count())->toBe(0);
});

it('creates another after the offer, listing the service and staying on the form', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Hawaii by Priority',
            'shippingMethods' => [$this->ground->id],
            'action' => ShippingRuleAction::TryFirst->value,
            'targetServices' => [$this->priority->id],
        ])
        ->call('create', true)
        ->assertActionMounted('listRuleServices')
        ->callMountedAction()
        ->assertNoRedirect();

    expect(ShippingRule::count())->toBe(1)
        ->and($this->ground->serviceIdsExcludedFromRateShopping())->toBe([$this->priority->id]);
});

it('offers every active method that does not list the service, unticked, for a rule left blank for every method', function (): void {
    $express = ShippingMethod::factory()->create(['name' => 'Express']);
    $inactive = ShippingMethod::factory()->create(['name' => 'Retired', 'active' => false]);
    $listing = ShippingMethod::factory()->create(['name' => 'Priority']);
    $listing->carrierServices()->attach($this->priority);

    $form = saveTryFirstPriority($this->priority, [])->assertActionMounted('listRuleServices');
    $offer = listingOffer($form);

    expect(array_keys($offer['options']))->toBe([offerKey($express, $this->priority), offerKey($this->ground, $this->priority)])
        ->and($offer['ticked'])->toBe([]);

    $form->callMountedAction();

    expect(ShippingRule::sole()->shippingMethods)->toBeEmpty()
        ->and($this->ground->carrierServices()->count())->toBe(0)
        ->and($inactive->carrierServices()->count())->toBe(0)
        // Already listed for rate shopping: left alone.
        ->and($listing->serviceIdsExcludedFromRateShopping())->toBe([]);
});

it('does not offer a method whose sources cannot sell the service through the rule\'s source, and says why', function (): void {
    ShippingMethodPostageSource::factory()->amazon()->for($this->ground)->create();
    $direct = ShippingMethod::factory()->create(['name' => 'Direct only']);

    $form = saveTryFirstPriority($this->priority, [$this->ground, $direct], ['sold_through' => ShippingRuleSoldThrough::Amazon->value])
        ->assertActionMounted('listRuleServices');

    expect(array_keys(listingOffer($form)['options']))->toBe([offerKey($this->ground, $this->priority)]);

    $form->callMountedAction();

    expect($direct->carrierServices()->count())->toBe(0);

    Livewire::test(EditShippingRule::class, ['record' => ShippingRule::sole()->id])
        ->assertSee("Does nothing on Direct only: {$this->priorityName}, because this method doesn't let Amazon Buy Shipping sell.")
        ->assertDontSee('Does nothing on Ground');
});

it('does not offer an inactive service', function (): void {
    $this->priority->update(['active' => false]);

    saveTryFirstPriority($this->priority, [$this->ground])
        ->assertActionNotMounted('listRuleServices')
        ->assertHasNoFormErrors();

    expect(ShippingRule::count())->toBe(1)
        ->and($this->ground->carrierServices()->count())->toBe(0);
});

it('offers a named method whose Amazon row allows any service unticked, with the Amazon warning', function (): void {
    ShippingMethodPostageSource::factory()->amazon()->any()->for($this->ground)->create();

    $offer = listingOffer(saveTryFirstPriority($this->priority, [$this->ground])->assertActionMounted('listRuleServices'));

    expect($offer['ticked'])->toBe([])
        ->and($offer['descriptions'][offerKey($this->ground, $this->priority)])
        ->toContain("Amazon offers for {$this->priorityName} on Ground currently compete in rate shopping; listing it as Only by rules stops that.");
});

it('does not offer an any-service Amazon row to a rule sold through Amazon Buy Shipping, which already buys there', function (): void {
    ShippingMethodPostageSource::factory()->amazon()->any()->for($this->ground)->create();

    saveTryFirstPriority($this->priority, [$this->ground], ['sold_through' => ShippingRuleSoldThrough::Amazon->value])
        ->assertActionNotMounted('listRuleServices')
        ->assertHasNoFormErrors();

    expect(ShippingRule::count())->toBe(1)
        ->and($this->ground->carrierServices()->count())->toBe(0);
});

it('saves as before when there is nothing to offer', function (): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);

    saveTryFirstPriority($this->priority, [$this->ground])
        ->assertActionNotMounted('listRuleServices')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    expect(ShippingRule::count())->toBe(1);
});

it('offers nothing for a rule that doesn\'t buy, or a form that doesn\'t validate', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Never Priority',
            'shippingMethods' => [$this->ground->id],
            'action' => ShippingRuleAction::NeverUse->value,
            'targetServices' => [$this->priority->id],
        ])
        ->call('create')
        ->assertActionNotMounted('listRuleServices')
        ->assertHasNoFormErrors();

    saveTryFirstPriority($this->priority, [$this->ground], ['name' => ''])
        ->assertHasFormErrors(['name' => 'required'])
        ->assertActionNotMounted('listRuleServices');
});

it('offers to list on edit too, in the same save', function (): void {
    $rule = ShippingRule::factory()->neverUse()->targetingServices($this->priority)->forMethods($this->ground)->create();

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->fillForm(['action' => ShippingRuleAction::TryFirst->value])
        ->call('save')
        ->assertActionMounted('listRuleServices')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($rule->fresh()->action)->toBe(ShippingRuleAction::TryFirst)
        ->and($this->ground->serviceIdsExcludedFromRateShopping())->toBe([$this->priority->id]);
});

it('asks nothing about services when a rule is re-enabled, disabled, edited or deleted', function (): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);
    $rule = ShippingRule::factory()->tryFirst($this->priority)->forMethods($this->ground)->create();
    // Re-enabling one whose service is unlisted elsewhere still asks nothing.
    $elsewhere = ShippingRule::factory()->tryFirst($this->priority)->disabled()->create();

    Livewire::test(ListShippingRules::class)
        ->call('updateTableColumnState', 'enabled', (string) $elsewhere->getKey(), true)
        ->assertActionNotMounted('listRuleServices');

    expect($elsewhere->fresh()->enabled)->toBeTrue();

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->fillForm(['enabled' => false, 'name' => 'Renamed'])
        ->call('save')
        ->assertActionNotMounted('listRuleServices')
        ->assertHasNoFormErrors();

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->callAction(DeleteAction::class);

    expect(ShippingRule::whereKey($rule->id)->exists())->toBeFalse()
        ->and($this->ground->serviceIdsExcludedFromRateShopping())->toBe([$this->priority->id]);
});

// --- The Services tab ---------------------------------------------------------

function servicesTab(ShippingMethod $method): Testable
{
    return Livewire::test(CarrierServicesRelationManager::class, ['ownerRecord' => $method->fresh(), 'pageClass' => EditShippingMethod::class]);
}

it('shows who buys each service, linking the rules that buy an Only by rules one, with their clients', function (): void {
    config()->set('features.multi_client_enabled', true);
    $groundAdvantage = CarrierService::factory()->uspsGroundAdvantage()->create();
    $this->ground->carrierServices()->attach($groundAdvantage);
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);
    $rule = ShippingRule::factory()->tryFirst($this->priority)->forMethods($this->ground)
        ->forClients(Client::factory()->create(['name' => 'Acme']))
        ->create(['name' => 'Hawaii by Priority']);

    servicesTab($this->ground)
        ->assertTableColumnExists('excluded_from_rate_shopping', fn ($column): bool => $column->getLabel() === 'Bought by')
        ->assertTableColumnStateSet('excluded_from_rate_shopping', 0, $groundAdvantage)
        ->assertTableColumnStateSet('excluded_from_rate_shopping', 1, $this->priority)
        ->assertTableColumnStateSet('buying_rules', null, $groundAdvantage)
        ->assertSee('Rate shopping')
        ->assertSee('Only by rules')
        ->assertSeeHtml('/shipping-rules/'.$rule->id.'/edit')
        ->assertSee('Hawaii by Priority')
        ->assertSee('(for Acme)')
        ->assertDontSee('Automation never buys this');
});

it('warns on an Only by rules service no enabled rule buys after its rule is deleted, and Remove detaches it', function (): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);
    $rule = ShippingRule::factory()->tryFirst($this->priority)->forMethods($this->ground)->create();

    servicesTab($this->ground)
        ->assertActionHidden(TestAction::make('remove')->table($this->priority));

    $rule->delete();

    servicesTab($this->ground)
        ->assertSee('Automation never buys this on this method: it is bought only by rules, and no enabled rule here buys it.')
        ->assertActionVisible(TestAction::make('remove')->table($this->priority))
        ->assertActionHidden(TestAction::make('detach')->table($this->priority))
        ->callAction(TestAction::make('remove')->table($this->priority));

    expect($this->ground->carrierServices()->count())->toBe(0);
});

it('does not warn while another enabled rule buys it, by name or through a priced source that sells it', function (string $buyer): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);

    if ($buyer === 'named') {
        ShippingRule::factory()->tryFirst($this->priority)->forMethods($this->ground)->create();
    } else {
        ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Direct)->create();
    }

    servicesTab($this->ground)
        ->assertDontSee('Automation never buys this')
        ->assertActionHidden(TestAction::make('remove')->table($this->priority));
})->with(['named', 'priced source']);

it('never offers Remove to a Manager', function (): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);
    $tab = servicesTab($this->ground)->assertActionVisible(TestAction::make('remove')->table($this->priority));

    // A Manager never sees this tab; the action says it too.
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));

    $tab->assertActionHidden(TestAction::make('remove')->table($this->priority));
});

it('never offers to remove a Rate shopping service', function (): void {
    $this->ground->carrierServices()->attach($this->priority);

    servicesTab($this->ground)
        ->assertActionHidden(TestAction::make('remove')->table($this->priority))
        ->assertActionVisible(TestAction::make('detach')->table($this->priority));
});

// --- The editor's live warning ------------------------------------------------

it('lists each method a rule does nothing on, and collapses past three', function (int $methods, bool $collapsed): void {
    // Ground plus the rest: none list Priority, and none lets Amazon sell.
    ShippingMethod::factory()->count($methods - 1)->create();
    ShippingMethod::factory()->create(['active' => false]);
    // One Amazon row elsewhere, so Sold through shows.
    ShippingMethodPostageSource::factory()->amazon()->for(ShippingMethod::factory()->create(['active' => false]))->create();

    $form = Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'action' => ShippingRuleAction::TryFirst->value,
            'targetServices' => [$this->priority->id],
            'sold_through' => ShippingRuleSoldThrough::Amazon->value,
        ]);

    $form->assertSee('Does nothing on Ground:');

    $collapsed
        ? $form->assertSeeHtml('<details>')->assertSee("Does nothing on {$methods} methods")
        : $form->assertDontSeeHtml('<details>')->assertDontSee('methods</summary>', false);
})->with([
    'three methods' => [3, false],
    'four methods' => [4, true],
]);

/*
|--------------------------------------------------------------------------
| shipping-rules/09 Part 2 — Also compare is a rule that buys
|--------------------------------------------------------------------------
|
| It lets a service compete only where the method lists it as Only by rules,
| so the save offer, the Services tab and the warnings count it as Try first
| is counted, with its own "does nothing" reasons.
|
*/

/**
 * An Also compare rule's form for Priority, on these methods, saved.
 *
 * @param  list<ShippingMethod>  $methods
 * @param  array<string, mixed>  $extra
 */
function saveAlsoComparePriority(CarrierService $priority, array $methods, array $extra = []): Testable
{
    return saveTryFirstPriority($priority, $methods, ['name' => 'Hawaii compares Priority', 'action' => ShippingRuleAction::AlsoCompare->value, ...$extra]);
}

it('offers to list an unlisted service for an Also compare rule, and warns that it does nothing until then', function (): void {
    $form = saveAlsoComparePriority($this->priority, [$this->ground])
        ->assertHasNoFormErrors()
        ->assertActionMounted('listRuleServices');

    expect(listingOffer($form)['ticked'])->toBe([offerKey($this->ground, $this->priority)]);

    $form->setActionData(['list' => []])->callMountedAction()->assertHasNoActionErrors();
    $rule = ShippingRule::sole();

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->assertSee("Does nothing on Ground: {$this->priorityName}, because this method doesn't list it; saving offers to add it.");

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $this->ground, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', "{$this->priorityName} does nothing here: this method doesn't list it.", $rule);
});

it('lists the service as Only by rules when the Also compare save is confirmed', function (): void {
    saveAlsoComparePriority($this->priority, [$this->ground])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(ShippingRule::sole()->action)->toBe(ShippingRuleAction::AlsoCompare)
        ->and($this->ground->serviceIdsExcludedFromRateShopping())->toBe([$this->priority->id]);
});

it('warns that Also compare does nothing on a Rate shopping service, and offers nothing', function (): void {
    $this->ground->carrierServices()->attach($this->priority);

    saveAlsoComparePriority($this->priority, [$this->ground])
        ->assertActionNotMounted('listRuleServices')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::sole();

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->assertSee("Does nothing on Ground: {$this->priorityName}, because rate shopping already compares it.")
        ->assertDontSee('saving offers to add it');

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $this->ground, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', "{$this->priorityName} does nothing here: rate shopping already compares it.", $rule);
});

it('does not warn on an Also compare rule whose service the method lists as Only by rules', function (): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);
    $rule = ShippingRule::factory()->alsoCompare($this->priority)->forMethods($this->ground)->create();

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $this->ground, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('warning', null, $rule);

    Livewire::test(EditShippingRule::class, ['record' => $rule->id])
        ->assertDontSee('Does nothing on');
});

it('warns that Also compare sold through Amazon does nothing where Amazon offers for it already compete', function (): void {
    ShippingMethodPostageSource::factory()->amazon()->any()->for($this->ground)->create();

    saveAlsoComparePriority($this->priority, [$this->ground], ['sold_through' => ShippingRuleSoldThrough::Amazon->value])
        ->assertActionNotMounted('listRuleServices')
        ->assertHasNoFormErrors();

    Livewire::test(EditShippingRule::class, ['record' => ShippingRule::sole()->id])
        ->assertSee("Does nothing on Ground: {$this->priorityName}, because Amazon Buy Shipping offers for it already compete in rate shopping.");
});

it('refuses an Also compare rule with no services', function (): void {
    saveAlsoComparePriority($this->priority, [$this->ground], ['targetServices' => []])
        ->assertHasFormErrors(['action'])
        ->assertActionNotMounted('listRuleServices');

    expect(ShippingRule::count())->toBe(0)
        // A narrower source doesn't stand in for a service, as it does for Try first.
        ->and(ShippingRule::incoherence(ShippingRuleAction::AlsoCompare, ShippingRuleSoldThrough::Direct, [], []))->toBe('Name at least one service to compare.')
        ->and(ShippingRule::incoherence(ShippingRuleAction::TryFirst, ShippingRuleSoldThrough::Direct, [], []))->toBeNull();
});

it('never offers Shopify as Also compare\'s Sold through, and refuses it', function (): void {
    ShippingMethodPostageSource::factory()->shopify()->for($this->ground)->create();

    Livewire::test(CreateShippingRule::class)
        ->fillForm(['shippingMethods' => [$this->ground->id], 'action' => ShippingRuleAction::AlsoCompare->value])
        ->assertFormFieldExists('sold_through', fn ($field): bool => array_keys($field->getOptions()) === ['any', 'direct', 'amazon']);

    Livewire::test(CreateShippingRule::class)
        ->fillForm(['shippingMethods' => [$this->ground->id], 'action' => ShippingRuleAction::TryFirst->value])
        ->assertFormFieldExists('sold_through', fn ($field): bool => array_keys($field->getOptions()) === ['any', 'direct', 'shopify', 'amazon']);

    saveAlsoComparePriority($this->priority, [$this->ground], ['sold_through' => ShippingRuleSoldThrough::Shopify->value])
        ->assertHasFormErrors(['action'])
        ->assertActionNotMounted('listRuleServices');

    expect(ShippingRule::count())->toBe(0)
        ->and(ShippingRule::incoherence(ShippingRuleAction::AlsoCompare, ShippingRuleSoldThrough::Shopify, [$this->priority->id], []))
        ->toContain("can't be sold through Shopify");
});

it('resets Sold through from Shopify when the action becomes Also compare', function (): void {
    ShippingMethodPostageSource::factory()->shopify()->for($this->ground)->create();

    Livewire::test(CreateShippingRule::class)
        ->fillForm(['shippingMethods' => [$this->ground->id], 'action' => ShippingRuleAction::TryFirst->value, 'sold_through' => ShippingRuleSoldThrough::Shopify->value])
        ->fillForm(['action' => ShippingRuleAction::AlsoCompare->value])
        ->assertFormSet(['sold_through' => ShippingRuleSoldThrough::Any->value]);
});

it('links an Also compare rule on the Services tab, with no warning or Remove while it buys the service', function (): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);
    $rule = ShippingRule::factory()->alsoCompare($this->priority)->forMethods($this->ground)->create(['name' => 'Hawaii compares Priority']);

    servicesTab($this->ground)
        ->assertSeeHtml('/shipping-rules/'.$rule->id.'/edit')
        ->assertSee('Hawaii compares Priority')
        ->assertDontSee('Automation never buys this')
        ->assertActionHidden(TestAction::make('remove')->table($this->priority));

    Livewire::test(ApplicableShippingRulesRelationManager::class, ['ownerRecord' => $this->ground, 'pageClass' => EditShippingMethod::class])
        ->assertDontSee('Automation never buys');
});

it('does not count an Also compare rule that compares nothing here as buying the service', function (ShippingRuleSoldThrough $soldThrough, bool $namesService): void {
    $this->ground->carrierServices()->attach($this->priority, ['excluded_from_rate_shopping' => true]);
    // Saved around the form, as only a stale or hand-made rule could be.
    ShippingRule::factory()->alsoCompare(...($namesService ? [$this->priority] : []))->soldThrough($soldThrough)->forMethods($this->ground)->create();

    servicesTab($this->ground)
        ->assertSee('Automation never buys this')
        ->assertActionVisible(TestAction::make('remove')->table($this->priority));
})->with([
    'naming no service' => [ShippingRuleSoldThrough::Direct, false],
    'sold through Shopify' => [ShippingRuleSoldThrough::Shopify, true],
]);
