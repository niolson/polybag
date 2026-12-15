<?php

use App\DataTransferObjects\Shipping\SimulatedSpecialService;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Enums\SpecialServiceMode;
use App\Filament\Pages\TestShippingRules;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\ViewShippingMethod;
use App\Filament\Resources\ShippingRules\Pages\ListShippingRules;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\SpecialService;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    Location::factory()->create(['country' => 'US', 'is_default' => true]);

    $this->usps = Carrier::factory()->usps()->create(['active' => true]);
    $this->ups = Carrier::factory()->ups()->create(['active' => true]);

    $this->uspsGround = CarrierService::factory()->uspsGroundAdvantage()->create([
        'carrier_id' => $this->usps->id,
        'can_ship_to_po_boxes' => true,
    ]);
    $this->uspsPriority = CarrierService::factory()->uspsPriority()->create([
        'carrier_id' => $this->usps->id,
        'can_ship_to_po_boxes' => true,
    ]);
    $this->upsGround = CarrierService::factory()->upsGround()->create([
        'carrier_id' => $this->ups->id,
        'can_ship_to_po_boxes' => false,
    ]);

    $this->method = ShippingMethod::factory()->create(['name' => 'Ground']);
    $this->method->carrierServices()->attach([$this->uspsGround->id]);

    $this->declaredValue = SpecialService::query()->updateOrCreate(
        ['code' => 'declared_value'],
        [
            'name' => 'Declared Value',
            'description' => 'Declared Value',
            'scope' => 'package',
            'category' => 'delivery',
            'requires_value' => true,
            'active' => true,
        ],
    );
});

it('allows Admin and Manager to access Test rules and forbids Packers with 403', function (): void {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    $packer = User::factory()->create(['role' => Role::Packer]);

    $this->actingAs($admin)
        ->get(TestShippingRules::getUrl())
        ->assertSuccessful()
        ->assertSee("Checks which rules apply without quoting carriers—live carrier prices and delivery dates aren't fetched here.", escape: false);

    $this->actingAs($manager)
        ->get(TestShippingRules::getUrl())
        ->assertSuccessful()
        ->assertSee("Checks which rules apply without quoting carriers—live carrier prices and delivery dates aren't fetched here.", escape: false);

    $this->actingAs($packer)
        ->get(TestShippingRules::getUrl())
        ->assertForbidden();
});

it('shows Test rules entry points on Shipping Rules and Shipping Method pages with method pre-selection', function (): void {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();

    $this->actingAs($admin);

    Livewire::test(ListShippingRules::class)
        ->assertActionVisible('testRules')
        ->assertActionHasUrl('testRules', TestShippingRules::getUrl());

    Livewire::test(EditShippingMethod::class, ['record' => $this->method->getKey()])
        ->assertActionVisible('testRules')
        ->assertActionHasUrl('testRules', TestShippingRules::getUrl(['shipping_method_id' => $this->method->getKey()]));

    $this->actingAs($manager);

    Livewire::test(ListShippingRules::class)
        ->assertActionVisible('testRules')
        ->assertActionHasUrl('testRules', TestShippingRules::getUrl());

    Livewire::test(ViewShippingMethod::class, ['record' => $this->method->getKey()])
        ->assertActionVisible('testRules')
        ->assertActionHasUrl('testRules', TestShippingRules::getUrl(['shipping_method_id' => $this->method->getKey()]));
});

it('pre-selects the Shipping Method and runs simulation immediately when launched from a method page', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    ShippingRule::factory()
        ->priceLimit(35.00)
        ->forMethods($this->method)
        ->create(['name' => 'Ground Cap']);

    Livewire::withQueryParams(['shipping_method_id' => $this->method->id])
        ->test(TestShippingRules::class)
        ->assertFormSet([
            'mode' => TestShippingRules::MODE_HYPOTHETICAL,
            'shipping_method_id' => $this->method->id,
        ])
        ->assertSee('Ready to rate-shop')
        ->assertSee('$35.00 max')
        ->assertSee('Ground Cap')
        ->assertSee('USPS Ground Advantage');
});

it('displays an inactive pre-selected Shipping Method in the select when launched from that method', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $inactiveMethod = ShippingMethod::factory()->create([
        'name' => 'Legacy Freight',
        'active' => false,
    ]);

    Livewire::withQueryParams(['shipping_method_id' => $inactiveMethod->id])
        ->test(TestShippingRules::class)
        ->assertFormSet([
            'mode' => TestShippingRules::MODE_HYPOTHETICAL,
            'shipping_method_id' => $inactiveMethod->id,
        ])
        ->assertSee('Legacy Freight (Inactive)')
        ->assertSee('Ready to rate-shop');
});

it('renders hypothetical Declared Value note without throwing MissingDeclaredValueException and remembers inputs while tweaking', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    ShippingRule::factory()
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Default)
        ->withConditions([
            ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 200]],
        ])
        ->create(['name' => 'Insure Over 200']);

    ShippingRule::factory()
        ->prefer([$this->uspsPriority])
        ->forMethods($this->method)
        ->priority(1)
        ->withConditions([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]],
        ])
        ->create(['name' => 'Heavy Priority']);

    $component = Livewire::test(TestShippingRules::class)
        ->fillForm([
            'mode' => TestShippingRules::MODE_HYPOTHETICAL,
            'shipping_method_id' => $this->method->id,
            'country' => 'US',
            'region' => 'OH',
            'postal_code' => '43004',
            'address_type' => 'residential',
            'weight' => '5',
            'order_value' => '300',
            'item_count' => '2',
        ])
        ->call('simulate')
        ->assertSee('Insure Over 200')
        ->assertSee(SimulatedSpecialService::HYPOTHETICAL_DECLARED_VALUE_NOTE)
        ->assertSee('Deciding condition:')
        ->assertSee('Package Weight')
        ->assertDontSee('Added by: Heavy Priority');

    // Tweak only weight; other hypothetical inputs stay filled and Heavy Priority now matches.
    $component
        ->fillForm(['weight' => '12'])
        ->call('simulate')
        ->assertFormSet([
            'order_value' => '300',
            'postal_code' => '43004',
            'weight' => '12',
        ])
        ->assertSee('Added by: Heavy Priority')
        ->assertSee('Priority Mail')
        ->assertSee(SimulatedSpecialService::HYPOTHETICAL_DECLARED_VALUE_NOTE);
});

it('renders full Phase 1 plan output for an existing open Shipment with Package Draft declared value', function (): void {
    $this->actingAs(User::factory()->manager()->create());

    $onTrac = Carrier::factory()->create(['name' => 'OnTrac', 'active' => true]);

    ShippingRule::factory()
        ->addSpecialService($this->declaredValue, SpecialServiceMode::Required)
        ->blockForEveryone(carriers: [$onTrac])
        ->blockForAutomation(services: [$this->upsGround])
        ->priceLimit(40.00)
        ->create(['name' => 'Master Guardrail']);

    ShippingRule::factory()
        ->prefer([$this->uspsPriority])
        ->forMethods($this->method)
        ->priority(1)
        ->create(['name' => 'Prefer Priority']);

    ShippingRule::factory()
        ->require([$this->upsGround])
        ->forMethods($this->method)
        ->priority(2)
        ->create(['name' => 'Require UPS']);

    ShippingRule::factory()
        ->alsoRateShop([$this->upsGround])
        ->forMethods($this->method)
        ->create(['name' => 'Compare UPS']);

    $shipment = Shipment::factory()->create([
        'shipment_reference' => 'ORD-SIM-999',
        'status' => ShipmentStatus::Open,
        'shipping_method_id' => $this->method->id,
        'country' => 'US',
        'state_or_province' => 'OH',
        'postal_code' => '43004',
        'value' => 275.00,
    ]);

    Package::factory()->for($shipment)->create([
        'weight' => 4.5,
        'status' => PackageStatus::Unshipped,
    ]);

    Livewire::test(TestShippingRules::class)
        ->fillForm([
            'mode' => TestShippingRules::MODE_SHIPMENT,
            'shipment_id' => $shipment->id,
        ])
        ->call('simulate')
        ->assertSee('ORD-SIM-999')
        ->assertSee('4.5 lbs (from Package Draft)')
        ->assertSee('Ready to rate-shop')
        ->assertSee('Declared amount: $275.00 USD')
        ->assertSee('Everyone')
        ->assertSee('OnTrac')
        ->assertSee('Automation only')
        ->assertSee('$40.00 max')
        ->assertSee('Prefer Priority')
        ->assertSee('Fall through to next routing rule or rate shopping')
        ->assertSee('Require UPS')
        ->assertSee('Hold for a person if none qualifies')
        ->assertSee('Compare UPS')
        ->assertSee('Added by: Prefer Priority');
});

it('simulates hypothetical dimensions for Effective Weight and DIM Weight Excess rules', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    ShippingRule::factory()
        ->holdForPerson()
        ->withConditions([
            ['type' => 'dim_excess', 'data' => ['operator' => '>=', 'value' => 5]],
        ])
        ->create(['name' => 'Hold Oversized Box']);

    ShippingRule::factory()
        ->alsoRateShop([$this->upsGround])
        ->forMethods($this->method)
        ->withConditions([
            ['type' => 'effective_weight', 'data' => ['operator' => '>=', 'value' => 10]],
        ])
        ->create(['name' => 'Bulky UPS Compare']);

    Livewire::test(TestShippingRules::class)
        ->fillForm([
            'mode' => TestShippingRules::MODE_HYPOTHETICAL,
            'shipping_method_id' => $this->method->id,
            'weight' => '1.5',
            'length' => '16',
            'width' => '12',
            'height' => '10',
        ])
        ->call('simulate')
        ->assertSee('Held by Hold Oversized Box')
        ->assertSee('16 × 12 × 10 in (14 lb DIM ÷139)')
        ->assertSee('14 lbs (+12 lb DIM excess)')
        ->assertSee('Bulky UPS Compare')
        ->assertSee('Added by: Bulky UPS Compare');
});
