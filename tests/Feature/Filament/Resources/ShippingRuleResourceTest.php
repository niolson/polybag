<?php

use App\Contracts\ShippingRuleCondition;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleBlockScope;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\SpecialServiceMode;
use App\Filament\Resources\Carriers\Pages\EditCarrier;
use App\Filament\Resources\CarrierServiceResource\Pages\EditCarrierService;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\ViewShippingMethod;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\AutomationPlaybookRelationManager;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodGuardrailRulesTable;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodRoutingRulesTable;
use App\Filament\Resources\ShippingRules\Pages\CreateShippingRule;
use App\Filament\Resources\ShippingRules\Pages\EditShippingRule;
use App\Filament\Resources\ShippingRules\Pages\ListShippingRules;
use App\Filament\Resources\ShippingRules\Pages\ViewShippingRule;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Filament\Resources\ShippingRules\Widgets\AlsoRateShopRulesTable;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\SpecialService;
use App\Models\User;
use App\Services\ShippingRules\Actions\AddSpecialServiceAction;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\BlockAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RequireAction;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('creates a multi-action Guardrails rule via the IF -> THEN form with match: any and custom name', function (): void {
    config()->set('features.multi_client_enabled', true);
    [$economy, $standard] = ShippingMethod::factory()->count(2)->create();
    $client = Client::factory()->create();
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $fedexGround = CarrierService::factory()->fedexGround()->create();

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'shippingMethods' => [$economy->id, $standard->id],
            'clients' => [$client->id],
            'condition_match' => 'any',
            'conditions' => [
                ['type' => 'amazon_program', 'data' => ['program' => 'prime']],
                ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]],
            ],
            'actions' => [
                [
                    'type' => PriceLimitAction::KEY,
                    'price_limit' => '40',
                ],
                [
                    'type' => BlockAction::KEY,
                    'applies_to' => ShippingRuleBlockScope::Everyone->value,
                    'target_carrier_ids' => [$onTrac->id],
                    'target_service_ids' => [$fedexGround->id],
                ],
            ],
            'name' => 'Acme heavy guardrails',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::with(['shippingMethods', 'clients', 'actions.targetCarriers', 'actions.targetServices'])->sole();

    expect($rule->name)->toBe('Acme heavy guardrails')
        ->and($rule->group)->toBe(ShippingRuleGroup::Guardrail)
        ->and($rule->shippingMethods->pluck('id')->all())->toEqualCanonicalizing([$economy->id, $standard->id])
        ->and($rule->clients->pluck('id')->all())->toBe([$client->id])
        ->and($rule->conditions)->toBe([
            'match' => 'any',
            'conditions' => [
                ['type' => 'amazon_program', 'data' => ['program' => 'prime']],
                ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]],
            ],
        ])
        ->and($rule->actions)->toHaveCount(2)
        ->and($rule->actions[0]->type)->toBe(PriceLimitAction::KEY)
        ->and($rule->actions[0]->priceLimit())->toBe(40.0)
        ->and($rule->actions[1]->type)->toBe(BlockAction::KEY)
        ->and($rule->actions[1]->blockScope())->toBe(ShippingRuleBlockScope::Everyone)
        ->and($rule->actions[1]->targetCarriers->pluck('id')->all())->toBe([$onTrac->id])
        ->and($rule->actions[1]->targetServices->pluck('id')->all())->toBe([$fedexGround->id]);
});

it('auto-names a rule from its summary when Name is left blank and renders a live summary', function (): void {
    $economy = ShippingMethod::factory()->create(['name' => 'Economy']);

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'shippingMethods' => [$economy->id],
            'actions' => [
                ['type' => HoldForPersonAction::KEY],
            ],
            'name' => '',
        ])
        ->assertSee('On Economy: for every shipment, hold for a person.')
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::sole();

    expect($rule->name)->toBe('Hold for a person (Economy)');
});

it('offers the Guardrails actions and renders only fields valid for the chosen action', function (): void {
    ShippingMethodPostageSource::factory()->create(['source_kind' => PostageSourceKind::Shopify]);

    $form = Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'actions' => [['type' => HoldForPersonAction::KEY]],
        ]);

    $form->assertFormFieldExists('actions.0.type', fn (Select $field): bool => $field->getOptions() === [
        HoldForPersonAction::KEY => 'Hold for a person',
        PriceLimitAction::KEY => 'Price limit',
        BlockAction::KEY => 'Block',
        AddSpecialServiceAction::KEY => 'Add special service',
    ]);

    // Hold for a person: no config or target fields.
    $form->assertFormFieldDoesNotExist('actions.0.price_limit')
        ->assertFormFieldDoesNotExist('actions.0.applies_to')
        ->assertFormFieldDoesNotExist('actions.0.target_service_ids')
        ->assertFormFieldDoesNotExist('actions.0.target_carrier_ids');

    // Price limit: price_limit, optional services/carriers, sold_through (no applies_to).
    $form->fillForm(['actions' => [['type' => PriceLimitAction::KEY]]])
        ->assertFormFieldExists('actions.0.price_limit')
        ->assertFormFieldExists('actions.0.target_service_ids')
        ->assertFormFieldExists('actions.0.target_carrier_ids')
        ->assertFormFieldVisible('actions.0.sold_through')
        ->assertFormFieldDoesNotExist('actions.0.applies_to');

    // Block: applies_to, services/carriers, sold_through (no price_limit).
    $form->fillForm(['actions' => [['type' => BlockAction::KEY]]])
        ->assertFormFieldExists('actions.0.applies_to')
        ->assertFormFieldExists('actions.0.target_service_ids')
        ->assertFormFieldExists('actions.0.target_carrier_ids')
        ->assertFormFieldVisible('actions.0.sold_through')
        ->assertFormFieldDoesNotExist('actions.0.price_limit');
});

it('refuses Block with no targets and no specific sold_through, and refuses invalid price limits', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Empty Block',
            'actions' => [[
                'type' => BlockAction::KEY,
                'applies_to' => ShippingRuleBlockScope::Automation->value,
            ]],
        ])
        ->call('create')
        ->assertHasFormErrors(['actions.0.type']);

    expect(ShippingRule::count())->toBe(0);

    foreach (['0', '-5', '100000000', '40.005'] as $badLimit) {
        Livewire::test(CreateShippingRule::class)
            ->fillForm([
                'name' => 'Bad limit',
                'actions' => [[
                    'type' => PriceLimitAction::KEY,
                    'price_limit' => $badLimit,
                ]],
            ])
            ->call('create')
            ->assertHasFormErrors(['actions.0.price_limit']);
    }

    expect(ShippingRule::count())->toBe(0);
});

it('keeps a hidden Sold through on edit so renaming does not silently widen the rule', function (): void {
    $direct = ShippingMethod::factory()->create();
    $amazon = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->amazon()->for($amazon)->create();
    $carrier = Carrier::factory()->create();

    $rule = ShippingRule::factory()
        ->blockForEveryone(soldThrough: ShippingRuleSoldThrough::Amazon, carriers: [$carrier])
        ->forMethods($amazon)
        ->create(['name' => 'Original']);

    $page = Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()]);
    $itemKey = array_key_first($page->get('data.actions'));

    $page
        ->assertFormFieldVisible("actions.{$itemKey}.sold_through")
        ->fillForm(['name' => 'Renamed', 'shippingMethods' => [$direct->id]])
        ->assertFormFieldHidden("actions.{$itemKey}.sold_through")
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $rule->fresh()->load('actions');
    expect($fresh->name)->toBe('Renamed')
        ->and($fresh->actions->sole()->soldThrough())->toBe(ShippingRuleSoldThrough::Amazon);
});

it('loads conditions, match mode, and actions on edit and saves updates cleanly', function (): void {
    $conditions = [
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
        ['type' => 'address_type', 'data' => ['type' => 'commercial']],
    ];
    $rule = ShippingRule::factory()
        ->priceLimit(40)
        ->withAnyConditions($conditions)
        ->create(['name' => 'Heavy or commercial']);

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertSchemaStateSet(fn (array $state): bool => $state['condition_match'] === 'any'
            && array_values($state['conditions']) === $conditions
            && $state['actions'][0]['type'] === PriceLimitAction::KEY
            && $state['actions'][0]['price_limit'] === '40.00')
        ->fillForm([
            'condition_match' => 'all',
            'actions' => [
                ['type' => PriceLimitAction::KEY, 'price_limit' => '55'],
                ['type' => HoldForPersonAction::KEY],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $rule->fresh()->load('actions');

    expect($fresh->conditions)->toBe(['match' => 'all', 'conditions' => $conditions])
        ->and($fresh->actions)->toHaveCount(2)
        ->and($fresh->actions[0]->priceLimit())->toBe(55.0)
        ->and($fresh->actions[1]->type)->toBe(HoldForPersonAction::KEY);
});

function unreadableConditionRule(): ShippingRule
{
    $rule = ShippingRule::factory()->holdForPerson()->create(['name' => 'Old heavy rule']);
    DB::table('shipping_rules')->where('id', $rule->id)
        ->update(['conditions' => '[{"type":"weight","data":{"operator":">=","value":50}}]']);

    return $rule->fresh();
}

it('marks unreadable conditions or actions in the table and refuses saving unreadable conditions as empty', function (): void {
    $badCond = unreadableConditionRule();
    $badAction = ShippingRule::factory()->withoutActions()->create(['name' => 'Unknown action']);
    DB::table('shipping_rule_actions')->insert([
        'shipping_rule_id' => $badAction->id,
        'type' => 'future_action',
        'config' => json_encode([]),
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(ListShippingRules::class)
        ->assertTableColumnHasDescription('sentence', ShippingRulesTable::UNREADABLE_CONDITIONS, $badCond)
        ->assertTableColumnHasDescription('sentence', ShippingRulesTable::UNREADABLE_CONDITIONS, $badAction);

    $stored = DB::table('shipping_rules')->where('id', $badCond->id)->value('conditions');

    Livewire::test(EditShippingRule::class, ['record' => $badCond->getKey()])
        ->assertSchemaStateSet(['conditions' => []])
        ->call('save')
        ->assertHasFormErrors(['conditions']);

    expect(DB::table('shipping_rules')->where('id', $badCond->id)->value('conditions'))->toBe($stored);

    // Re-adding conditions fixes it.
    $conditions = [['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 50]]];
    Livewire::test(EditShippingRule::class, ['record' => $badCond->getKey()])
        ->fillForm(['conditions' => $conditions])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($badCond->fresh()->conditionList())->toBe($conditions);
});

it('refuses saving a rule with an unregistered action instead of silently deleting it', function (): void {
    $rule = ShippingRule::factory()->priceLimit(40)->create(['name' => 'Mixed actions']);
    DB::table('shipping_rule_actions')->insert([
        'shipping_rule_id' => $rule->id,
        'type' => 'future_unregistered_action',
        'config' => json_encode([]),
        'sort_order' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->fillForm(['name' => 'Renamed only'])
        ->call('save')
        ->assertHasFormErrors();

    expect($rule->fresh()->actions()->pluck('type')->all())
        ->toBe([PriceLimitAction::KEY, 'future_unregistered_action']);
});

it('preserves an existing rule\'s group when dehydrating form state without a group field', function (): void {
    $routing = ShippingRule::factory()->routing()->withoutActions()->create(['name' => 'Routing stub']);

    $dehydrated = ShippingRuleForm::dehydrate(
        ['name' => 'Routing stub', 'condition_match' => 'all', 'conditions' => [], 'actions' => []],
        record: $routing,
    );

    expect($dehydrated['group'])->toBe(ShippingRuleGroup::Routing->value);
});

it('shows the Policies tab with no drag-to-reorder and enforces Admin vs Manager permissions', function (): void {
    $rule = ShippingRule::factory()->holdForPerson()->create(['name' => 'Review', 'enabled' => true]);

    // Admin sees the Policies tab and can edit/create.
    $adminList = Livewire::test(ListShippingRules::class)
        ->assertCanSeeTableRecords([$rule])
        ->assertTableActionExists('edit');
    /** @var ListShippingRules $listPage */
    $listPage = $adminList->instance();
    expect($listPage->getTable()->isReorderable())->toBeFalse()
        ->and(array_keys($listPage->getTabs()))->toBe([
            ShippingRulesTable::POLICIES_TAB,
            ShippingRulesTable::ROUTING_TAB,
        ]);

    Livewire::test(CreateShippingRule::class)->assertSuccessful();
    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])->assertSuccessful();

    // Manager is read-only: can view list and view rule, cannot create or edit.
    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ListShippingRules::class)
        ->assertCanSeeTableRecords([$rule])
        ->assertTableActionHidden('edit', $rule)
        ->assertTableActionVisible('view', $rule);
    Livewire::test(ViewShippingRule::class, ['record' => $rule->getKey()])->assertSuccessful();
    Livewire::test(CreateShippingRule::class)->assertForbidden();
    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])->assertForbidden();
});

it('hides the client selector when multi-client is disabled', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->assertFormFieldHidden('clients');
});

it('offers one condition block per registered condition', function (): void {
    $blocks = array_map(fn (Block $block): string => $block->getName(), ShippingRuleForm::conditionBlocks());

    expect($blocks)->toBe(array_map(
        fn (ShippingRuleCondition $condition): string => $condition->key(),
        app(ShippingRuleConditions::class)->all(),
    ));
});

// --- Method page Automation Playbook ----------------------------------------

it('lists a method\'s own guardrails and all-method guardrails, and warns on Shopify price limits', function (string $page): void {
    $method = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    createShopifyDataSource()->update(['sells_postage' => true]);

    $own = ShippingRule::factory()->priceLimit(40)->forMethods($method)->create(['name' => 'Cap $40']);
    $allMethods = ShippingRule::factory()->holdForPerson()->create(['name' => 'Global Hold']);
    $elsewhere = ShippingRule::factory()->holdForPerson()->forMethods(ShippingMethod::factory()->create())->create();

    Livewire::test(AutomationPlaybookRelationManager::class, ['ownerRecord' => $method, 'pageClass' => $page])
        ->assertSuccessful()
        ->assertSee('Cap $40')
        ->assertSee('Global Hold')
        ->assertDontSee($elsewhere->name);

    Livewire::test(MethodGuardrailRulesTable::class, [
        'shippingMethodId' => $method->id,
        'readOnly' => $page === ViewShippingMethod::class,
    ])
        ->assertCanSeeTableRecords([$own, $allMethods])
        ->assertCanNotSeeTableRecords([$elsewhere])
        ->assertTableColumnStateSet('warning', 'Stops automatic Shopify Shipping: a Shopify Shipping label has no price until it is bought, so automation never buys one while this rule matches.', $own)
        ->assertTableColumnStateSet('warning', null, $allMethods);
})->with([
    'Edit page' => [EditShippingMethod::class],
    'View page' => [ViewShippingMethod::class],
]);

// --- Deletion guards --------------------------------------------------------

it('refuses to delete a service, carrier, method, or client referenced by a Guardrail rule', function (): void {
    config()->set('features.multi_client_enabled', true);
    $method = ShippingMethod::factory()->create(['name' => 'Standard']);
    $client = Client::factory()->create(['name' => 'Acme']);
    $onTrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $service = CarrierService::factory()->create(['carrier_id' => $onTrac->id]);

    ShippingRule::factory()
        ->blockForEveryone(services: [$service], carriers: [$onTrac])
        ->forMethods($method)
        ->forClients($client)
        ->create(['name' => 'No OnTrac']);

    Livewire::test(EditCarrierService::class, ['record' => $service->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(
            Notification::make()
                ->title('Cannot delete carrier service')
                ->body('The shipping rule “No OnTrac” on Standard names this service. Change the rule, or deactivate the service instead.')
                ->danger(),
        );

    Livewire::test(EditCarrier::class, ['record' => $onTrac->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(
            Notification::make()
                ->title('Cannot delete carrier')
                ->body('The shipping rule “No OnTrac” on Standard names this carrier or one of its services. Change the rule, or deactivate the carrier instead.')
                ->danger(),
        );

    Livewire::test(EditShippingMethod::class, ['record' => $method->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(
            Notification::make()
                ->title('Cannot delete shipping method')
                ->body('The shipping rule “No OnTrac” applies only to this method. Change the rule first.')
                ->danger(),
        );

    Livewire::test(EditClient::class, ['record' => $client->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(
            Notification::make()
                ->title('Cannot delete client')
                ->body('The shipping rule “No OnTrac” applies only to this client. Change the rule first.')
                ->danger(),
        );

    expect(CarrierService::whereKey($service->id)->exists())->toBeTrue()
        ->and(Carrier::whereKey($onTrac->id)->exists())->toBeTrue()
        ->and(ShippingMethod::whereKey($method->id)->exists())->toBeTrue()
        ->and(Client::whereKey($client->id)->exists())->toBeTrue();
});

it('supports Destination shortcuts inside the IF -> THEN form', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'name' => 'Remote review',
            'conditions' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['CA'], 'regions' => ['CA-ON']]]],
            'actions' => [['type' => HoldForPersonAction::KEY]],
        ])
        ->callAction(TestAction::make('alaskaHawaii')->schemaComponent('conditions.0.data.shortcuts'))
        ->assertSchemaStateSet(fn (array $state): bool => $state['conditions'][0]['data']['countries'] === ['CA', 'US']
            && $state['conditions'][0]['data']['regions'] === ['CA-ON', 'US-AK', 'US-HI'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ShippingRule::sole()->conditionList()[0]['data']['regions'])->toBe(['CA-ON', 'US-AK', 'US-HI']);
});

// --- Service Routing UI & guards --------------------------------------------

it('creates and edits Service Routing rules, appends new rules to bottom priority, and enforces method requirement and single-action cardinality', function (): void {
    $ground = ShippingMethod::factory()->create(['name' => 'Ground']);
    $priority = CarrierService::factory()->uspsPriority()->create();
    $upsGround = CarrierService::factory()->upsGround()->create();

    // Zero methods -> refused for Service Routing.
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [],
            'actions' => [[
                'type' => PreferAction::KEY,
                'target_service_ids' => [$priority->id],
            ]],
        ])
        ->call('create')
        ->assertHasFormErrors(['shippingMethods']);

    expect(ShippingRule::count())->toBe(0);

    // >1 action -> refused for Service Routing.
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$ground->id],
            'actions' => [
                ['type' => PreferAction::KEY, 'target_service_ids' => [$priority->id]],
                ['type' => AlsoRateShopAction::KEY, 'target_service_ids' => [$upsGround->id]],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['actions']);

    expect(ShippingRule::count())->toBe(0);

    // First Prefer rule gets priority 1.
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$ground->id],
            'actions' => [[
                'type' => PreferAction::KEY,
                'target_service_ids' => [$priority->id],
            ]],
            'name' => 'Prefer Priority',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    // Second Require rule appends to bottom (priority 2).
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$ground->id],
            'actions' => [[
                'type' => RequireAction::KEY,
                'target_service_ids' => [$upsGround->id],
            ]],
            'name' => 'Require UPS',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $prefer = ShippingRule::where('name', 'Prefer Priority')->sole();
    $require = ShippingRule::where('name', 'Require UPS')->sole();

    expect($prefer->group)->toBe(ShippingRuleGroup::Routing)
        ->and($prefer->priority)->toBe(1)
        ->and($require->priority)->toBe(2)
        ->and($require->actions()->sole()->type)->toBe(RequireAction::KEY);

    // Switching a Guardrail rule into Prefer appends it to the bottom (priority 3).
    $guardrail = ShippingRule::factory()->holdForPerson()->forMethods($ground)->create(['name' => 'Was Guardrail', 'priority' => 0]);

    Livewire::test(EditShippingRule::class, ['record' => $guardrail->getKey()])
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$ground->id],
            'actions' => [[
                'type' => PreferAction::KEY,
                'target_service_ids' => [$upsGround->id],
            ]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($guardrail->fresh()->group)->toBe(ShippingRuleGroup::Routing)
        ->and($guardrail->fresh()->priority)->toBe(3);

    // Deleting the last shipping method of a Routing rule is blocked.
    Livewire::test(EditShippingMethod::class, ['record' => $ground->id])
        ->callAction(DeleteAction::class)
        ->assertNotified(
            Notification::make()
                ->title('Cannot delete shipping method')
                ->body('The shipping rule “Prefer Priority” applies only to this method. Change the rule first.')
                ->danger(),
        );

    expect(ShippingMethod::whereKey($ground->id)->exists())->toBeTrue();
});

it('shows explicit Shopify automatic choice only when scoped methods allow it and warns on source mismatch for mixed methods', function (): void {
    $directOnly = ShippingMethod::factory()->create(['name' => 'Direct Ground']);
    $shopifyAutoMethod = ShippingMethod::factory()->create(['name' => 'Shopify Economy']);
    ShippingMethodPostageSource::factory()->shopify()->any()->for($shopifyAutoMethod)->create();
    $priority = CarrierService::factory()->uspsPriority()->create();
    $upsGround = CarrierService::factory()->upsGround()->create();

    // Direct-only method: Shopify's automatic choice toggle is hidden.
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$directOnly->id],
            'actions' => [['type' => PreferAction::KEY]],
        ])
        ->assertFormFieldHidden('actions.0.shopify_auto');

    // Mixed methods (one allows Shopify auto, one does not): toggle is visible and shows inline mismatch warning naming Direct Ground.
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$directOnly->id, $shopifyAutoMethod->id],
            'actions' => [[
                'type' => PreferAction::KEY,
                'shopify_auto' => true,
            ]],
            'name' => 'Mixed Shopify auto',
        ])
        ->assertFormFieldVisible('actions.0.shopify_auto')
        ->assertSee("Shopify's automatic choice is not allowed on Direct Ground")
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::where('name', 'Mixed Shopify auto')->sole();
    expect($rule->actions()->sole()->isShopifyAuto())->toBeTrue()
        ->and($rule->actions()->sole()->targetServices)->toBeEmpty();

    // Shopify + >1 service is refused by form validation.
    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$shopifyAutoMethod->id],
            'actions' => [[
                'type' => RequireAction::KEY,
                'shopify_auto' => false,
                'sold_through' => ShippingRuleSoldThrough::Shopify->value,
                'target_service_ids' => [$priority->id, $upsGround->id],
            ]],
        ])
        ->call('create')
        ->assertHasFormErrors(['actions.0.type']);

    // Method page warns on source mismatch for routing rules too.
    Livewire::test(MethodRoutingRulesTable::class, [
        'shippingMethodId' => $directOnly->id,
    ])
        ->assertTableColumnStateSet(
            'warning',
            "Shopify's automatic choice is not allowed on Direct Ground. This rule will have no eligible offer on that method.",
            $rule,
        );

    // Sold through: Any on a Shopify-only method warns that neither Direct nor Amazon is allowed.
    $shopifyOnly = ShippingMethod::factory()->create(['name' => 'Shopify Only']);
    $shopifyOnly->postageSources()->delete();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($shopifyOnly)->create();

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Routing->value,
            'shippingMethods' => [$shopifyOnly->id],
            'actions' => [[
                'type' => PreferAction::KEY,
                'shopify_auto' => false,
                'sold_through' => ShippingRuleSoldThrough::Any->value,
                'target_service_ids' => [$priority->id],
            ]],
        ])
        ->assertSee('Sold through Any ranks priced offers only, and neither Direct accounts nor Amazon Buy Shipping is allowed on Shopify Only.');
});

it('shows Prefer and Require in a drag-to-reorder priority list on the Service Routing tab and Also rate-shop separated below', function (): void {
    $ground = ShippingMethod::factory()->create(['name' => 'Ground']);
    $priority = CarrierService::factory()->uspsPriority()->create();
    $upsGround = CarrierService::factory()->upsGround()->create();

    $guardrail = ShippingRule::factory()->holdForPerson()->create(['name' => 'Guardrail Hold', 'priority' => 0]);
    $prefer = ShippingRule::factory()->prefer([$priority])->forMethods($ground)->priority(1)->create(['name' => 'Prefer Priority']);
    $require = ShippingRule::factory()->require([$upsGround])->forMethods($ground)->priority(2)->create(['name' => 'Require UPS']);
    $also = ShippingRule::factory()->alsoRateShop([$upsGround])->forMethods($ground)->priority(99)->create(['name' => 'Also UPS']);

    // Service Routing tab shows Prefer and Require (reorderable), not Guardrails or Also rate-shop.
    $routingTab = Livewire::test(ListShippingRules::class, ['activeTab' => ShippingRulesTable::ROUTING_TAB])
        ->assertCanSeeTableRecords([$prefer, $require], inOrder: true)
        ->assertCanNotSeeTableRecords([$guardrail, $also]);

    /** @var ListShippingRules $page */
    $page = $routingTab->instance();
    expect($page->getTable()->isReorderable())->toBeTrue();

    // Drag Require above Prefer; attempting to include Guardrail or Also rate-shop leaves their priorities untouched.
    $routingTab->call('reorderTable', [$require->id, $prefer->id, $also->id, $guardrail->id]);

    expect($require->fresh()->priority)->toBeLessThan($prefer->fresh()->priority)
        ->and($also->fresh()->priority)->toBe(99)
        ->and($guardrail->fresh()->priority)->toBe(0);

    // Also rate-shop renders in its own non-reorderable widget table.
    $alsoWidget = Livewire::test(AlsoRateShopRulesTable::class)
        ->assertCanSeeTableRecords([$also])
        ->assertCanNotSeeTableRecords([$prefer, $require, $guardrail]);

    /** @var AlsoRateShopRulesTable $alsoComponent */
    $alsoComponent = $alsoWidget->instance();
    expect($alsoComponent->getTable()->isReorderable())->toBeFalse();
});

it('creates and edits a multi-action Add special service rule and excludes compliance and inactive services from the picker', function (): void {
    $signature = SpecialService::create([
        'code' => 'signature_required',
        'name' => 'Signature Required',
        'scope' => 'package',
        'category' => 'delivery',
        'requires_value' => false,
        'active' => true,
    ]);
    $declaredValue = SpecialService::create([
        'code' => 'declared_value',
        'name' => 'Declared Value',
        'scope' => 'package',
        'category' => 'delivery',
        'requires_value' => true,
        'active' => true,
    ]);
    $alcohol = SpecialService::create([
        'code' => 'alcohol',
        'name' => 'Alcohol',
        'scope' => 'package',
        'category' => 'compliance',
        'requires_value' => false,
        'active' => true,
    ]);
    $inactive = SpecialService::create([
        'code' => 'evening_delivery',
        'name' => 'Evening Delivery',
        'scope' => 'package',
        'category' => 'delivery',
        'requires_value' => false,
        'active' => false,
    ]);

    Livewire::test(CreateShippingRule::class)
        ->fillForm([
            'group' => ShippingRuleGroup::Guardrail->value,
            'actions' => [
                [
                    'type' => AddSpecialServiceAction::KEY,
                    'target_special_service_id' => $signature->id,
                    'mode' => SpecialServiceMode::Required->value,
                ],
                [
                    'type' => AddSpecialServiceAction::KEY,
                    'target_special_service_id' => $declaredValue->id,
                    'mode' => SpecialServiceMode::Default->value,
                ],
            ],
            'name' => 'High-value options',
        ])
        ->assertFormFieldExists('actions.0.target_special_service_id', function (Select $field) use ($signature, $declaredValue, $alcohol, $inactive): bool {
            $options = $field->getOptions();

            return array_key_exists($signature->id, $options)
                && array_key_exists($declaredValue->id, $options)
                && ! array_key_exists($alcohol->id, $options)
                && ! array_key_exists($inactive->id, $options);
        })
        ->assertSee('require Signature Required and add Declared Value when supported')
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = ShippingRule::where('name', 'High-value options')->with('actions.targetSpecialServices')->sole();
    expect($rule->actions)->toHaveCount(2)
        ->and($rule->actions[0]->specialServiceMode())->toBe(SpecialServiceMode::Required)
        ->and($rule->actions[0]->targetSpecialServices->pluck('code')->all())->toBe(['signature_required'])
        ->and($rule->actions[1]->specialServiceMode())->toBe(SpecialServiceMode::Default)
        ->and($rule->actions[1]->targetSpecialServices->pluck('code')->all())->toBe(['declared_value']);

    // Edit the rule: flip Signature Required to When supported and remove Declared Value.
    Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])
        ->assertSchemaStateSet(function (array $state) use ($signature): bool {
            $actions = array_values($state['actions']);

            return count($actions) === 2
                && (int) $actions[0]['target_special_service_id'] === $signature->id
                && $actions[0]['mode'] === SpecialServiceMode::Required->value;
        })
        ->fillForm([
            'actions' => [[
                'type' => AddSpecialServiceAction::KEY,
                'target_special_service_id' => $signature->id,
                'mode' => SpecialServiceMode::Default->value,
            ]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $updated = $rule->fresh(['actions.targetSpecialServices']);
    expect($updated->actions)->toHaveCount(1)
        ->and($updated->actions[0]->specialServiceMode())->toBe(SpecialServiceMode::Default)
        ->and($updated->actions[0]->phrase())->toBe('add Signature Required when supported');
});

it('initializes dynamic action fields in Livewire state when an action type is selected and updates the live summary', function (): void {
    $ground = ShippingMethod::factory()->create(['name' => 'Standard Ground']);
    $usps = Carrier::factory()->usps()->create();
    $priority = CarrierService::factory()->uspsPriority()->for($usps)->create();

    $component = Livewire::test(CreateShippingRule::class)
        ->set('data.group', ShippingRuleGroup::Routing->value)
        ->set('data.shippingMethods', [$ground->id]);

    $key = array_key_first($component->get('data.actions'));

    $component
        ->set("data.actions.{$key}.type", PreferAction::KEY)
        ->assertSee('On Standard Ground: for every shipment, prefer (choose a service).');

    $actionState = $component->get("data.actions.{$key}");
    expect($actionState)
        ->toHaveKeys(['target_service_ids', 'sold_through', 'shopify_auto'])
        ->and($actionState['target_service_ids'])->toBe([])
        ->and($actionState['sold_through'])->toBe(ShippingRuleSoldThrough::Any->value)
        ->and($actionState['shopify_auto'])->toBeFalse();

    $component
        ->set("data.actions.{$key}.target_service_ids", [(string) $priority->id])
        ->assertSee('On Standard Ground: for every shipment, prefer USPS Priority Mail.')
        ->assertSee('Prefer USPS Priority Mail (Standard Ground)');
});

it('labels a single rule as a Policy and explains each rule type in a tooltip', function (): void {
    Livewire::test(CreateShippingRule::class)
        ->assertFormFieldExists('group', fn (ToggleButtons $field): bool => $field->getOptions() === [
            ShippingRuleGroup::Guardrail->value => 'Policy',
            ShippingRuleGroup::Routing->value => 'Service Routing',
        ]
            && $field->getTooltip(ShippingRuleGroup::Guardrail->value) === 'Every matching policy applies. Order does not matter.'
            && $field->getTooltip(ShippingRuleGroup::Routing->value) === 'Prefer, require, or widen rate shopping for matching packages.');
});
