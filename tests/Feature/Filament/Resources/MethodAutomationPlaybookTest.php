<?php

use App\Enums\OtdrProtectedOrders;
use App\Enums\Role;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\RelationManagers\ClientShippingRulesRelationManager;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\ViewShippingMethod;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\AutomationPlaybookRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\CarrierServicesRelationManager;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodAlsoRateShopRulesTable;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodGuardrailRulesTable;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodRoutingRulesTable;
use App\Filament\Resources\ShippingRules\Pages\CreateShippingRule;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

// --- 1. Method Services tab: "Also used by rules" summary -------------------

it('shows "Also used by rules" on the Method Services tab for active routing targets not in defaults, and hides when disabled or deleted', function (): void {
    config()->set('features.multi_client_enabled', true);

    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $usps = Carrier::factory()->usps()->create();
    $ups = Carrier::factory()->ups()->create();
    $inactiveCarrier = Carrier::factory()->create(['name' => 'Retired Carrier', 'active' => false]);

    $defaultService = CarrierService::factory()->uspsGroundAdvantage()->for($usps)->create();
    $extraService = CarrierService::factory()->uspsPriority()->for($usps)->create();
    $inactiveService = CarrierService::factory()->upsGround()->for($ups)->create(['active' => false, 'service_code' => 'INACTIVE_GROUND']);
    $inactiveCarrierService = CarrierService::factory()->for($inactiveCarrier)->create(['name' => 'Old Ground', 'active' => true]);

    $method->carrierServices()->attach($defaultService);

    $acme = Client::factory()->create(['name' => 'Acme Co']);

    // Initially no routing rules -> section is hidden.
    Livewire::test(CarrierServicesRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => EditShippingMethod::class,
    ])
        ->assertDontSee('Also used by rules');

    // Add enabled routing rules naming default + extra + inactive services.
    $preferRule = ShippingRule::factory()
        ->prefer([$defaultService, $extraService, $inactiveService, $inactiveCarrierService])
        ->forMethods($method)
        ->forClients($acme)
        ->create(['name' => 'Hawaii Priority', 'enabled' => true]);

    $alsoRule = ShippingRule::factory()
        ->alsoRateShop([$extraService, $upsExtra = CarrierService::factory()->for($ups)->create(['name' => 'UPS Worldwide Saver', 'service_code' => '65'])])
        ->forMethods($method)
        ->create(['name' => 'Heavy Priority', 'enabled' => true]);

    // Guardrail naming a service should not appear in "Also used by rules".
    $blockedService = CarrierService::factory()->upsGround()->for($ups)->create();
    ShippingRule::factory()
        ->blockForAutomation(services: [$blockedService])
        ->forMethods($method)
        ->create(['name' => 'No UPS Ground', 'enabled' => true]);

    $component = Livewire::test(CarrierServicesRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => EditShippingMethod::class,
    ])
        ->assertSee('Also used by rules')
        ->assertSee('USPS Priority Mail')
        ->assertSee('UPS Worldwide Saver')
        ->assertDontSee('UPS UPS Worldwide Saver')
        ->assertSee('Hawaii Priority')
        ->assertSee('(Acme Co)')
        ->assertSee('Heavy Priority')
        ->assertSee(ShippingRuleResource::getUrl('edit', ['record' => $preferRule]), escape: false)
        ->assertDontSee($inactiveService->service_code)
        ->assertDontSee('Old Ground')
        ->assertDontSee('No UPS Ground');

    /** @var CarrierServicesRelationManager $instance */
    $instance = $component->instance();
    $entries = $instance->alsoUsedByRules();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]['service_id'])->toBe($upsExtra->id)
        ->and($entries[0]['display_name'])->toBe('UPS Worldwide Saver')
        ->and($entries[1]['service_id'])->toBe($extraService->id)
        ->and($entries[1]['display_name'])->toBe('USPS Priority Mail')
        ->and(array_column($entries[1]['rules'], 'name'))->toBe(['Hawaii Priority', 'Heavy Priority']);

    // Disable one rule -> only the remaining enabled rule shows.
    $preferRule->update(['enabled' => false]);

    Livewire::test(CarrierServicesRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => EditShippingMethod::class,
    ])
        ->assertSee('Also used by rules')
        ->assertDontSee('Hawaii Priority')
        ->assertSee('Heavy Priority');

    // Delete the remaining rule -> section disappears completely.
    $alsoRule->delete();

    Livewire::test(CarrierServicesRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => EditShippingMethod::class,
    ])
        ->assertDontSee('Also used by rules');
});

// --- 2. Method Automation Playbook: inline Guardrail & Routing CRUD + Reorder

it('lets an Admin create, edit, toggle, delete, and reorder Routing rules directly from the Shipping Method Playbook', function (): void {
    $ground = ShippingMethod::factory()->create(['name' => 'Ground']);
    $express = ShippingMethod::factory()->create(['name' => 'Express']);

    $usps = Carrier::factory()->usps()->create();
    $ups = Carrier::factory()->ups()->create();
    $priority = CarrierService::factory()->uspsPriority()->for($usps)->create();
    $upsGround = CarrierService::factory()->upsGround()->for($ups)->create();

    // Create a Prefer rule via the Playbook's "+ Add routing rule" modal (pre-scoped to Ground).
    Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $ground->id])
        ->mountAction(TestAction::make('add_routing_rule')->table())
        ->assertSchemaStateSet(['shippingMethods' => [$ground->id]])
        ->fillForm([
            'actions' => [[
                'type' => PreferAction::KEY,
                'shopify_auto' => false,
                'sold_through' => ShippingRuleSoldThrough::Any->value,
                'target_service_ids' => [$priority->id],
            ]],
            'name' => 'Prefer Priority',
            'enabled' => true,
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertDispatched('shipping-rules-updated');

    $prefer = ShippingRule::where('name', 'Prefer Priority')->sole();
    expect($prefer->group)->toBe(ShippingRuleGroup::Routing)
        ->and($prefer->shippingMethods->pluck('id')->all())->toBe([$ground->id])
        ->and($prefer->actions()->sole()->type)->toBe(PreferAction::KEY);

    // Unrelated Express rule sits between Ground's rules in the global priority order.
    $expressRule = ShippingRule::factory()->prefer([$priority])->forMethods($express)->priority(2)->create(['name' => 'Express Prefer']);
    $require = ShippingRule::factory()->require([$upsGround])->forMethods($ground)->priority(3)->create(['name' => 'Require UPS']);

    // Edit the Prefer rule inline.
    Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $ground->id])
        ->callAction(TestAction::make('edit')->table($prefer), data: [
            'shippingMethods' => [$ground->id],
            'condition_match' => 'all',
            'conditions' => [],
            'actions' => [[
                'type' => PreferAction::KEY,
                'shopify_auto' => false,
                'sold_through' => ShippingRuleSoldThrough::Any->value,
                'target_service_ids' => [$upsGround->id],
            ]],
            'name' => 'Prefer UPS Ground',
            'enabled' => true,
        ])
        ->assertHasNoFormErrors()
        ->assertDispatched('shipping-rules-updated');

    expect($prefer->fresh()->name)->toBe('Prefer UPS Ground')
        ->and($prefer->fresh()->actions()->sole()->targetServices->pluck('id')->all())->toBe([$upsGround->id]);

    // Toggle enabled inline.
    Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $ground->id])
        ->call('updateTableColumnState', 'enabled', (string) $prefer->getKey(), false)
        ->assertDispatched('shipping-rules-updated');

    expect($prefer->fresh()->enabled)->toBeFalse();

    // Drag Require above Prefer; Express's rule stays in the middle slot unaffected.
    $routingTable = Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $ground->id])
        ->assertCanSeeTableRecords([$prefer, $require], inOrder: true)
        ->call('reorderTable', [$require->id, $prefer->id, $expressRule->id])
        ->assertDispatched('shipping-rules-updated');

    /** @var MethodRoutingRulesTable $routingInstance */
    $routingInstance = $routingTable->instance();
    expect($routingInstance->getTable()->isReorderable())->toBeTrue();

    expect($require->fresh()->priority)->toBeLessThan($expressRule->fresh()->priority)
        ->and($expressRule->fresh()->priority)->toBeLessThan($prefer->fresh()->priority);

    // Create an Also rate-shop rule from "+ Add routing rule" -> appears in the additive subsection.
    Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $ground->id])
        ->callAction(TestAction::make('add_routing_rule')->table(), data: [
            'shippingMethods' => [$ground->id],
            'condition_match' => 'all',
            'conditions' => [],
            'actions' => [[
                'type' => AlsoRateShopAction::KEY,
                'sold_through' => ShippingRuleSoldThrough::Any->value,
                'target_service_ids' => [$priority->id],
            ]],
            'name' => 'Also Priority',
            'enabled' => true,
        ])
        ->assertHasNoFormErrors();

    $also = ShippingRule::where('name', 'Also Priority')->sole();

    Livewire::test(AutomationPlaybookRelationManager::class, [
        'ownerRecord' => $ground,
        'pageClass' => EditShippingMethod::class,
    ])
        ->assertSee('Also rate-shop')
        ->assertSee('Also Priority');

    Livewire::test(MethodAlsoRateShopRulesTable::class, ['shippingMethodId' => $ground->id])
        ->assertCanSeeTableRecords([$also])
        ->callAction(TestAction::make('delete')->table($also))
        ->assertDispatched('shipping-rules-updated');

    expect($also->fresh())->toBeNull();

    // Delete Prefer rule inline from the Playbook.
    Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $ground->id])
        ->callAction(TestAction::make('delete')->table($prefer))
        ->assertDispatched('shipping-rules-updated');

    expect($prefer->fresh())->toBeNull();
});

it('lets an Admin manage method-scoped guardrails inline while badging all-method guardrails and linking them out', function (): void {
    $ground = ShippingMethod::factory()->create(['name' => 'Ground']);

    $globalHold = ShippingRule::factory()->holdForPerson()->create(['name' => 'Global Hold', 'enabled' => true]);

    // Add a method-scoped guardrail inline (pre-scoped to Ground).
    Livewire::test(MethodGuardrailRulesTable::class, ['shippingMethodId' => $ground->id])
        ->mountAction(TestAction::make('add_guardrail')->table())
        ->assertSchemaStateSet(['shippingMethods' => [$ground->id]])
        ->fillForm([
            'actions' => [[
                'type' => PriceLimitAction::KEY,
                'price_limit' => '35.00',
                'sold_through' => ShippingRuleSoldThrough::Any->value,
            ]],
            'name' => 'Ground Cap $35',
            'enabled' => true,
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertDispatched('shipping-rules-updated');

    $localCap = ShippingRule::where('name', 'Ground Cap $35')->sole();
    expect($localCap->group)->toBe(ShippingRuleGroup::Guardrail)
        ->and($localCap->shippingMethods->pluck('id')->all())->toBe([$ground->id]);

    // All-method guardrail shows "All methods" badge, links out to Shipping Rules, and has no inline edit/delete/toggle.
    Livewire::test(MethodGuardrailRulesTable::class, ['shippingMethodId' => $ground->id])
        ->assertCanSeeTableRecords([$globalHold, $localCap])
        ->assertTableColumnStateSet('scope', 'All methods', $globalHold)
        ->assertTableColumnStateSet('scope', 'This method', $localCap)
        ->assertTableActionVisible('edit_global', $globalHold)
        ->assertTableActionHasUrl('edit_global', ShippingRuleResource::getUrl('edit', ['record' => $globalHold]), $globalHold)
        ->assertTableActionHidden('edit', $globalHold)
        ->assertTableActionHidden('delete', $globalHold)
        ->assertTableActionVisible('edit', $localCap)
        ->assertTableActionVisible('delete', $localCap)
        ->assertTableActionHidden('edit_global', $localCap)
        ->call('updateTableColumnState', 'enabled', (string) $globalHold->getKey(), false)
        ->call('updateTableColumnState', 'enabled', (string) $localCap->getKey(), false);

    // Global guardrail stayed enabled (disabled toggle); local guardrail switched off.
    expect($globalHold->fresh()->enabled)->toBeTrue()
        ->and($localCap->fresh()->enabled)->toBeFalse();

    // Edit and delete local guardrail inline.
    Livewire::test(MethodGuardrailRulesTable::class, ['shippingMethodId' => $ground->id])
        ->callAction(TestAction::make('edit')->table($localCap), data: [
            'shippingMethods' => [$ground->id],
            'condition_match' => 'all',
            'conditions' => [],
            'actions' => [['type' => HoldForPersonAction::KEY]],
            'name' => 'Ground Manual Review',
            'enabled' => true,
        ])
        ->assertHasNoFormErrors();

    expect($localCap->fresh()->name)->toBe('Ground Manual Review');

    Livewire::test(MethodGuardrailRulesTable::class, ['shippingMethodId' => $ground->id])
        ->callAction(TestAction::make('delete')->table($localCap))
        ->assertDispatched('shipping-rules-updated');

    expect($localCap->fresh())->toBeNull();
});

it('shows source-mismatch warnings in the Playbook for methods lacking Shopify or Amazon postage sources', function (): void {
    $directOnly = ShippingMethod::factory()->create(['name' => 'Direct Only']);
    $usps = Carrier::factory()->usps()->create();
    $priority = CarrierService::factory()->uspsPriority()->for($usps)->create();

    $shopifyRule = ShippingRule::factory()
        ->preferShopifyAuto()
        ->forMethods($directOnly)
        ->priority(1)
        ->create(['name' => 'Shopify Auto Route']);

    $amazonRule = ShippingRule::factory()
        ->require([$priority], ShippingRuleSoldThrough::Amazon)
        ->forMethods($directOnly)
        ->priority(2)
        ->create(['name' => 'Amazon Only Route']);

    $alsoAmazon = ShippingRule::factory()
        ->alsoRateShop([$priority], ShippingRuleSoldThrough::Amazon)
        ->forMethods($directOnly)
        ->create(['name' => 'Also Amazon']);

    Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $directOnly->id])
        ->assertTableColumnStateSet(
            'warning',
            "Shopify's automatic choice is not allowed on Direct Only. This rule will have no eligible offer on that method.",
            $shopifyRule,
        )
        ->assertTableColumnStateSet(
            'warning',
            'Amazon Buy Shipping is not allowed on Direct Only. This rule will have no eligible offer on that method.',
            $amazonRule,
        );

    Livewire::test(MethodAlsoRateShopRulesTable::class, ['shippingMethodId' => $directOnly->id])
        ->assertTableColumnStateSet(
            'warning',
            'Amazon Buy Shipping is not allowed on Direct Only. This rule will have no eligible offer on that method.',
            $alsoAmazon,
        );
});

it('renders the Method Defaults summary with default services, postage sources, OTDR, and delivery commitment', function (): void {
    $method = ShippingMethod::factory()->create([
        'name' => 'Prime Standard',
        'commitment_days' => 3,
        'excludes_late_rates' => true,
    ]);
    $usps = Carrier::factory()->usps()->create();
    $ups = Carrier::factory()->ups()->create();
    $groundAdv = CarrierService::factory()->uspsGroundAdvantage()->for($usps)->create();
    $upsGround = CarrierService::factory()->upsGround()->for($ups)->create();
    $method->carrierServices()->attach([$groundAdv->id, $upsGround->id]);

    ShippingMethodPostageSource::factory()
        ->amazon()
        ->any()
        ->for($method)
        ->create([
            'otdr_protection_orders' => [OtdrProtectedOrders::Prime, OtdrProtectedOrders::Premium],
        ]);

    Livewire::test(AutomationPlaybookRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => ViewShippingMethod::class,
    ])
        ->assertSuccessful()
        ->assertSee('3. Method Defaults')
        ->assertSee('Default rate-shopped services (2)')
        ->assertSee('USPS Ground Advantage')
        ->assertDontSee('USPS USPS Ground Advantage')
        ->assertSee('UPS Ground')
        ->assertDontSee('UPS UPS Ground')
        ->assertSee('Amazon Buy Shipping')
        ->assertSee('OTDR protection required for:')
        ->assertSee('Delivery Deadline')
        ->assertSee('Default delivery commitment:')
        ->assertSee('3 business days')
        ->assertSee('If no rate arrives on time (automation):')
        ->assertSee('Leave for a person to ship');
});

it('shows the Playbook read-only to a Manager with all mutation actions hidden and disabled', function (): void {
    $this->actingAs(User::factory()->manager()->create());

    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $usps = Carrier::factory()->usps()->create();
    $priority = CarrierService::factory()->uspsPriority()->for($usps)->create();

    $guardrail = ShippingRule::factory()->holdForPerson()->forMethods($method)->create(['name' => 'Local Hold', 'enabled' => true]);
    $routing1 = ShippingRule::factory()->prefer([$priority])->forMethods($method)->priority(1)->create(['name' => 'Prefer 1', 'enabled' => true]);
    $routing2 = ShippingRule::factory()->require([$priority])->forMethods($method)->priority(2)->create(['name' => 'Require 2', 'enabled' => true]);
    $also = ShippingRule::factory()->alsoRateShop([$priority])->forMethods($method)->create(['name' => 'Also Priority', 'enabled' => true]);

    expect(AutomationPlaybookRelationManager::canViewForRecord($method, ViewShippingMethod::class))->toBeTrue();

    Livewire::test(AutomationPlaybookRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => ViewShippingMethod::class,
    ])
        ->assertSuccessful()
        ->assertSee('Local Hold')
        ->assertSee('Prefer 1')
        ->assertSee('Also Priority')
        ->assertSee('3. Method Defaults');

    Livewire::test(MethodGuardrailRulesTable::class, ['shippingMethodId' => $method->id, 'readOnly' => true])
        ->assertCanSeeTableRecords([$guardrail])
        ->assertTableActionHidden('add_guardrail')
        ->assertTableActionHidden('edit', $guardrail)
        ->assertTableActionHidden('delete', $guardrail)
        ->assertTableActionVisible('view', $guardrail)
        ->call('updateTableColumnState', 'enabled', (string) $guardrail->getKey(), false);

    $routingWidget = Livewire::test(MethodRoutingRulesTable::class, ['shippingMethodId' => $method->id, 'readOnly' => true])
        ->assertCanSeeTableRecords([$routing1, $routing2])
        ->assertTableActionHidden('add_routing_rule')
        ->assertTableActionHidden('edit', $routing1)
        ->assertTableActionHidden('delete', $routing1)
        ->assertTableActionVisible('view', $routing1)
        ->call('reorderTable', [$routing2->id, $routing1->id]);

    /** @var MethodRoutingRulesTable $routingInstance */
    $routingInstance = $routingWidget->instance();
    expect($routingInstance->getTable()->isReorderable())->toBeFalse();

    Livewire::test(MethodAlsoRateShopRulesTable::class, ['shippingMethodId' => $method->id, 'readOnly' => true])
        ->assertCanSeeTableRecords([$also])
        ->assertTableActionHidden('edit', $also)
        ->assertTableActionHidden('delete', $also)
        ->assertTableActionVisible('view', $also);

    expect($guardrail->fresh()->enabled)->toBeTrue()
        ->and($routing1->fresh()->priority)->toBe(1)
        ->and($routing2->fresh()->priority)->toBe(2);
});

// --- 3. Client page: read-only Shipping Rules tab ---------------------------

it('shows the Client Shipping Rules tab in multi-client mode, hides it when off, and pre-fills the create shortcut for Admins', function (): void {
    $acme = Client::factory()->create(['name' => 'Acme Co']);
    $otherClient = Client::factory()->create(['name' => 'Beta LLC']);
    $ground = ShippingMethod::factory()->create(['name' => 'Ground']);
    $usps = Carrier::factory()->usps()->create();
    $priority = CarrierService::factory()->uspsPriority()->for($usps)->create();

    $acmeGuardrail = ShippingRule::factory()->holdForPerson()->forClients($acme)->create(['name' => 'Acme Hold', 'enabled' => true]);
    $acmeRouting = ShippingRule::factory()->prefer([$priority])->forMethods($ground)->forClients($acme)->create(['name' => 'Acme Priority', 'enabled' => false]);
    $globalRule = ShippingRule::factory()->holdForPerson()->create(['name' => 'Global Rule']);
    $otherClientRule = ShippingRule::factory()->holdForPerson()->forClients($otherClient)->create(['name' => 'Beta Rule']);

    // Multi-client off -> tab is hidden.
    config()->set('features.multi_client_enabled', false);
    expect(ClientShippingRulesRelationManager::canViewForRecord($acme, EditClient::class))->toBeFalse();

    // Multi-client on -> visible for Admin and Manager, hidden for Packer.
    config()->set('features.multi_client_enabled', true);
    expect(ClientShippingRulesRelationManager::canViewForRecord($acme, EditClient::class))->toBeTrue();

    $this->actingAs(User::factory()->create(['role' => Role::Packer]));
    expect(ClientShippingRulesRelationManager::canViewForRecord($acme, EditClient::class))->toBeFalse();

    // Manager sees rules read-only without the "+ Add rule for Acme Co" shortcut.
    $this->actingAs(User::factory()->manager()->create());
    expect(ClientShippingRulesRelationManager::canViewForRecord($acme, EditClient::class))->toBeTrue();

    Livewire::test(ClientShippingRulesRelationManager::class, [
        'ownerRecord' => $acme,
        'pageClass' => EditClient::class,
    ])
        ->assertCanSeeTableRecords([$acmeGuardrail, $acmeRouting])
        ->assertCanNotSeeTableRecords([$globalRule, $otherClientRule])
        ->assertTableActionHidden('add_rule_for_client')
        ->assertTableActionHidden('edit', $acmeGuardrail)
        ->assertTableActionVisible('view', $acmeGuardrail);

    // Admin sees scoped rules, columns, and "+ Add rule for Acme Co" shortcut pointing to create?client=<id>.
    $this->actingAs(User::factory()->admin()->create());
    $expectedCreateUrl = ShippingRuleResource::getUrl('create', ['client' => $acme->getKey()]);

    Livewire::test(ClientShippingRulesRelationManager::class, [
        'ownerRecord' => $acme,
        'pageClass' => EditClient::class,
    ])
        ->assertCanSeeTableRecords([$acmeGuardrail, $acmeRouting])
        ->assertCanNotSeeTableRecords([$globalRule, $otherClientRule])
        ->assertTableColumnStateSet('methods', 'All methods', $acmeGuardrail)
        ->assertTableColumnStateSet('methods', 'Ground', $acmeRouting)
        ->assertTableActionVisible('add_rule_for_client')
        ->assertTableActionHasUrl('add_rule_for_client', $expectedCreateUrl)
        ->assertTableActionVisible('edit', $acmeGuardrail)
        ->assertTableActionHasUrl('edit', ShippingRuleResource::getUrl('edit', ['record' => $acmeGuardrail]), $acmeGuardrail);

    // Visiting CreateShippingRule with ?client=<id> pre-fills the clients field.
    Livewire::withQueryParams(['client' => (string) $acme->getKey()])
        ->test(CreateShippingRule::class)
        ->assertFormSet(['clients' => [$acme->getKey()]]);
});
