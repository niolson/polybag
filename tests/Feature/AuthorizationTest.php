<?php

use App\Contracts\DirectCarrierAdapter;
use App\DataTransferObjects\Shipping\CancelResponse;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Filament\Pages\EndOfDay;
use App\Filament\Pages\ManualShip;
use App\Filament\Pages\Settings;
use App\Filament\Pages\TestShippingRules;
use App\Filament\Pages\UnmappedObservedServices;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\BoxSizeResource\Pages\ListBoxSizes;
use App\Filament\Resources\CarrierAccounts\Pages\CreateCarrierAccount;
use App\Filament\Resources\CarrierAccounts\Pages\EditCarrierAccount;
use App\Filament\Resources\CarrierAccounts\Pages\ListCarrierAccounts;
use App\Filament\Resources\Carriers\Pages\ListCarriers;
use App\Filament\Resources\CarrierServiceResource\Pages\ListCarrierServices;
use App\Filament\Resources\ChannelResource\Pages\ListChannels;
use App\Filament\Resources\DataSources\Pages\EditDataSource;
use App\Filament\Resources\LocationResource\Pages\EditLocation;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Filament\Resources\PackageResource\Pages\ViewPackage;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ShipmentResource\Pages\CreateShipment;
use App\Filament\Resources\ShipmentResource\Pages\EditShipment;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Resources\ShipmentResource\RelationManagers\PackagesRelationManager;
use App\Filament\Resources\ShippingMethodResource\Pages\CreateShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\ListShippingMethods;
use App\Filament\Resources\ShippingMethodResource\Pages\ViewShippingMethod;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\AliasesRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\AutomationPlaybookRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\CarrierServicesRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\PostageSourcesRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\SpecialServicesRelationManager;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodGuardrailRulesTable;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodRoutingRulesTable;
use App\Filament\Resources\ShippingRules\Pages\CreateShippingRule;
use App\Filament\Resources\ShippingRules\Pages\EditShippingRule;
use App\Filament\Resources\ShippingRules\Pages\ListShippingRules;
use App\Filament\Resources\ShippingRules\Pages\ViewShippingRule;
use App\Filament\Resources\SpecialServices\Pages\ListSpecialServices;
use App\Filament\Resources\SpecialServices\SpecialServiceResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Widgets\CarrierBreakdownChart;
use App\Filament\Widgets\CostPerPackageTrend;
use App\Filament\Widgets\ExceptionsWidget;
use App\Filament\Widgets\OpenShipmentsByChannelWidget;
use App\Filament\Widgets\OpenShipmentsByShippingMethodWidget;
use App\Filament\Widgets\ShippedShipmentsChart;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierAccountScope;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodAlias;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\SettingsService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\ExpectationFailedException;

// Carrier accounts are covered by 'carrier accounts are Admin-only' below.
it('restricts special services to admins', function (Role $role): void {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $isAdmin = $role === Role::Admin;

    expect(SpecialServiceResource::canViewAny())->toBe($isAdmin);

    Livewire::test(ListSpecialServices::class)->assertStatus($isAdmin ? 200 : 403);
})->with([Role::Packer, Role::Manager, Role::Admin]);

it('shows reporting widgets to managers and admins but not shippers', function (Role $role): void {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $isManager = $role->isAtLeast(Role::Manager);

    foreach ([CarrierBreakdownChart::class, CostPerPackageTrend::class, ShippedShipmentsChart::class] as $widget) {
        expect($widget::canView())->toBe($isManager);
    }
})->with([Role::Packer, Role::Manager, Role::Admin]);

it('shows the open-work widgets to every role', function (Role $role): void {
    $this->actingAs(User::factory()->create(['role' => $role]));

    foreach ([ExceptionsWidget::class, OpenShipmentsByChannelWidget::class, OpenShipmentsByShippingMethodWidget::class] as $widget) {
        expect($widget::canView())->toBeTrue();
    }
})->with([Role::Packer, Role::Manager, Role::Admin]);

describe('user role access', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Packer]));
    });

    // Resources accessible to all roles
    it('can list shipments', function (): void {
        Livewire::test(ListShipments::class)->assertSuccessful();
    });

    it('can list packages', function (): void {
        Livewire::test(ListPackages::class)->assertSuccessful();
    });

    // Resources NOT accessible to user role
    it('cannot create shipments', function (): void {
        Livewire::test(CreateShipment::class)->assertForbidden();
    });

    it('cannot edit shipments', function (): void {
        $shipment = Shipment::factory()->create();
        Livewire::test(EditShipment::class, ['record' => $shipment->getRouteKey()])->assertForbidden();
    });

    it('cannot list box sizes', function (): void {
        Livewire::test(ListBoxSizes::class)->assertForbidden();
    });

    it('cannot list products', function (): void {
        Livewire::test(ListProducts::class)->assertForbidden();
    });

    it('cannot list shipping methods', function (): void {
        Livewire::test(ListShippingMethods::class)->assertForbidden();
    });

    it('cannot list users', function (): void {
        Livewire::test(ListUsers::class)->assertForbidden();
    });

    it('cannot list carriers', function (): void {
        Livewire::test(ListCarriers::class)->assertForbidden();
    });

    it('cannot list carrier services', function (): void {
        Livewire::test(ListCarrierServices::class)->assertForbidden();
    });

    it('cannot list channels', function (): void {
        Livewire::test(ListChannels::class)->assertForbidden();
    });

    it('cannot access app settings page', function (): void {
        Livewire::test(Settings::class)->assertForbidden();
    });

    it('cannot access unmapped references page', function (): void {
        Livewire::test(UnmappedShippingReferences::class)->assertForbidden();
    });

    it('cannot access observed services mapping page', function (): void {
        Livewire::test(UnmappedObservedServices::class)->assertForbidden();
    });

    it('cannot access end of day page', function (): void {
        Livewire::test(EndOfDay::class)->assertForbidden();
    });

    it('cannot access manual ship page', function (): void {
        Livewire::test(ManualShip::class)->assertForbidden();
    });
});

describe('manager role access', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->manager()->create());
    });

    // Resources accessible to manager
    it('can list shipments', function (): void {
        Livewire::test(ListShipments::class)->assertSuccessful();
    });

    it('can edit shipments', function (): void {
        $shipment = Shipment::factory()->create();
        Livewire::test(EditShipment::class, ['record' => $shipment->getRouteKey()])->assertSuccessful();
    });

    it('can list packages', function (): void {
        Livewire::test(ListPackages::class)->assertSuccessful();
    });

    it('can list box sizes', function (): void {
        Livewire::test(ListBoxSizes::class)->assertSuccessful();
    });

    it('can list products', function (): void {
        Livewire::test(ListProducts::class)->assertSuccessful();
    });

    it('can list shipping methods', function (): void {
        Livewire::test(ListShippingMethods::class)->assertSuccessful();
    });

    it('can access unmapped references page', function (): void {
        Livewire::test(UnmappedShippingReferences::class)->assertSuccessful();
    });

    it('cannot access observed services mapping page, which is Admin-only', function (): void {
        Livewire::test(UnmappedObservedServices::class)->assertForbidden();
    });

    it('can access end of day page', function (): void {
        Livewire::test(EndOfDay::class)->assertSuccessful();
    });

    it('can access manual ship page', function (): void {
        Livewire::test(ManualShip::class)->assertSuccessful();
    });

    // Resources NOT accessible to manager
    it('cannot create shipments', function (): void {
        Livewire::test(CreateShipment::class)->assertForbidden();
    });

    it('cannot list users', function (): void {
        Livewire::test(ListUsers::class)->assertForbidden();
    });

    it('cannot list carriers', function (): void {
        Livewire::test(ListCarriers::class)->assertForbidden();
    });

    it('cannot list carrier services', function (): void {
        Livewire::test(ListCarrierServices::class)->assertForbidden();
    });

    it('cannot list channels', function (): void {
        Livewire::test(ListChannels::class)->assertForbidden();
    });

    it('cannot access app settings page', function (): void {
        Livewire::test(Settings::class)->assertForbidden();
    });
});

describe('admin role access', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->admin()->create());
    });

    // Admin can access everything
    it('can list shipments', function (): void {
        Livewire::test(ListShipments::class)->assertSuccessful();
    });

    it('can create shipments', function (): void {
        Livewire::test(CreateShipment::class)->assertSuccessful();
    });

    it('can list packages', function (): void {
        Livewire::test(ListPackages::class)->assertSuccessful();
    });

    it('can list box sizes', function (): void {
        Livewire::test(ListBoxSizes::class)->assertSuccessful();
    });

    it('can list products', function (): void {
        Livewire::test(ListProducts::class)->assertSuccessful();
    });

    it('can list shipping methods', function (): void {
        Livewire::test(ListShippingMethods::class)->assertSuccessful();
    });

    it('can list users', function (): void {
        Livewire::test(ListUsers::class)->assertSuccessful();
    });

    it('can list carriers', function (): void {
        Livewire::test(ListCarriers::class)->assertSuccessful();
    });

    it('can list carrier services', function (): void {
        Livewire::test(ListCarrierServices::class)->assertSuccessful();
    });

    it('can list channels', function (): void {
        Livewire::test(ListChannels::class)->assertSuccessful();
    });

    it('can access app settings page', function (): void {
        Livewire::test(Settings::class)->assertSuccessful();
    });

    it('can access unmapped references page', function (): void {
        Livewire::test(UnmappedShippingReferences::class)->assertSuccessful();
    });

    it('can access observed services mapping page', function (): void {
        app(SettingsService::class)->set('amazon_features_enabled', true, 'boolean');

        Livewire::test(UnmappedObservedServices::class)->assertSuccessful();
    });

    it('can access end of day page', function (): void {
        Livewire::test(EndOfDay::class)->assertSuccessful();
    });
});

describe('carrier accounts are Admin-only', function (): void {
    beforeEach(function (): void {
        $this->account = createUpsAccount();
    });

    it('keeps a :dataset out of carrier accounts', function (Role $role): void {
        $this->actingAs(User::factory()->create(['role' => $role]));

        Livewire::test(ListCarrierAccounts::class)->assertForbidden();
        Livewire::test(CreateCarrierAccount::class)->assertForbidden();
        Livewire::test(EditCarrierAccount::class, ['record' => $this->account->id])->assertForbidden();
    })->with(['Packer' => Role::Packer, 'Manager' => Role::Manager]);

    it('does not let a :dataset change the billing account', function (Role $role): void {
        $this->actingAs(User::factory()->create(['role' => $role]));

        $component = Livewire::test(EditCarrierAccount::class, ['record' => $this->account->id]);
        $component->assertForbidden();

        try {
            $component->fillForm(['ups_account_number' => 'Z9Y8X7'])->call('save');
        } catch (Error) {
            // A forbidden page mounts no form to fill or save.
        }

        expect($this->account->fresh()->credentials['account_number'])->toBe('A1B2C3');
    })->with(['Packer' => Role::Packer, 'Manager' => Role::Manager]);

    it('lets an Admin manage carrier accounts', function (): void {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ListCarrierAccounts::class)
            ->assertActionDoesNotExist(TestAction::make(DeleteBulkAction::class)->table()->bulk())
            ->assertSuccessful();
        Livewire::test(CreateCarrierAccount::class)->assertSuccessful();
        Livewire::test(EditCarrierAccount::class, ['record' => $this->account->id])
            ->fillForm(['ups_account_number' => 'Z9Y8X7'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->account->fresh()->credentials['account_number'])->toBe('Z9Y8X7');
    });
});

describe('assigning carrier accounts to a location', function (): void {
    beforeEach(function (): void {
        config()->set('features.multi_location_enabled', true);
        app(SettingsService::class)->clearCache();

        $this->account = createUpsAccount();
        $this->location = Location::factory()->create();
    });

    it('hides the carrier accounts section from a Manager', function (): void {
        $this->actingAs(User::factory()->manager()->create());

        Livewire::test(EditLocation::class, ['record' => $this->location->id])
            ->assertFormFieldHidden('carrierAccountScopes');
    });

    it('does not let a Manager route a location to a carrier account', function (): void {
        $this->actingAs(User::factory()->manager()->create());

        Livewire::test(EditLocation::class, ['record' => $this->location->id])
            ->set('data.carrierAccountScopes', ['new' => ['carrier_account_id' => $this->account->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(CarrierAccountScope::where('location_id', $this->location->id)->exists())->toBeFalse();
    });

    it('keeps a location\'s carrier accounts when a Manager saves it', function (): void {
        CarrierAccountScope::create(['carrier_account_id' => $this->account->id, 'location_id' => $this->location->id]);
        $this->actingAs(User::factory()->manager()->create());

        Livewire::test(EditLocation::class, ['record' => $this->location->id])
            ->fillForm(['name' => 'Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->location->fresh()->name)->toBe('Renamed')
            ->and(CarrierAccountScope::where('location_id', $this->location->id)->count())->toBe(1);
    });

    it('lets an Admin route a location to a carrier account', function (): void {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(EditLocation::class, ['record' => $this->location->id])
            ->assertFormFieldVisible('carrierAccountScopes')
            ->set('data.carrierAccountScopes', ['new' => ['carrier_account_id' => $this->account->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(CarrierAccountScope::where('location_id', $this->location->id)->value('carrier_account_id'))->toBe($this->account->id);
    });
});

describe('voiding a label', function (): void {
    beforeEach(function (): void {
        $adapter = Mockery::mock(DirectCarrierAdapter::class);
        $adapter->shouldReceive('cancelShipment')->andReturn(CancelResponse::success('voided'));
        app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

        $this->shipper = User::factory()->create(['role' => Role::Packer]);
        $this->package = Package::factory()->shipped()->for(Shipment::factory())->create([
            'carrier' => 'USPS',
            'shipped_by_user_id' => $this->shipper->id,
        ]);
    });

    afterEach(function (): void {
        app(CarrierRegistry::class)->reset();
    });

    it('does not let a user void a label someone else shipped from the packages table', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Packer]));

        $component = Livewire::test(ListPackages::class)->assertActionExists(TestAction::make('void')->table($this->package));

        try {
            $component->callAction(TestAction::make('void')->table($this->package));
        } catch (ExpectationFailedException) {
            // Filament will not call an action it hides from this user.
        }

        expect($this->package->fresh()->status)->toBe(PackageStatus::Shipped);
    });

    it('hides the void action from a user who did not ship the package', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Packer]));

        Livewire::test(ListPackages::class)->assertActionHidden(TestAction::make('void')->table($this->package));
        Livewire::test(ViewPackage::class, ['record' => $this->package->id])->assertActionHidden('void');
    });

    it('does not let a user void a label someone else shipped from View Package', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Packer]));

        $component = Livewire::test(ViewPackage::class, ['record' => $this->package->id])->assertActionExists('void');

        try {
            $component->callAction('void');
        } catch (ExpectationFailedException) {
            // Filament will not call an action it hides from this user.
        }

        expect($this->package->fresh()->status)->toBe(PackageStatus::Shipped);
    });

    it('does not let the shipper who bought the label void it from the packages pages', function (): void {
        $this->actingAs($this->shipper);

        Livewire::test(ViewPackage::class, ['record' => $this->package->id])->assertActionHidden('void');
        $component = Livewire::test(ListPackages::class)->assertActionHidden(TestAction::make('void')->table($this->package));

        try {
            $component->callAction(TestAction::make('void')->table($this->package));
        } catch (ExpectationFailedException) {
            // Filament will not call an action it hides from this user; the
            // "void last label" command on the Pack page is the shipper's path.
        }

        expect($this->package->fresh()->status)->toBe(PackageStatus::Shipped);
    });

    it('lets a :dataset void a label someone else shipped', function (Role $role): void {
        $this->actingAs(User::factory()->create(['role' => $role]));

        Livewire::test(ViewPackage::class, ['record' => $this->package->id])->callAction('void');

        expect($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);
    })->with(['Manager' => Role::Manager, 'Admin' => Role::Admin]);
});

it('allows a bulk delete only to the roles that may delete one record', function (string $modelClass): void {
    // Filament allows an action whose policy method is missing, so it must exist.
    expect(method_exists(Gate::getPolicyFor($modelClass), 'deleteAny'))->toBeTrue();

    foreach (Role::cases() as $role) {
        $user = User::factory()->make(['role' => $role]);

        expect($user->can('deleteAny', $modelClass))
            ->toBe($user->can('delete', new $modelClass), "{$modelClass} deleteAny for {$role->name}");
    }
})->with(function (): array {
    $models = [];

    foreach (glob(__DIR__.'/../../app/Policies/*Policy.php') as $file) {
        $model = 'App\\Models\\'.basename($file, 'Policy.php');

        if (class_exists($model) && method_exists('App\\Policies\\'.basename($file, '.php'), 'delete')) {
            $models[class_basename($model)] = [$model];
        }
    }

    return $models;
});

it('refuses a Manager bulk-deleting packages from Edit Shipment', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->create();
    $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);

    $component = Livewire::test(PackagesRelationManager::class, ['ownerRecord' => $shipment, 'pageClass' => EditShipment::class])
        ->assertActionHidden(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    try {
        $component->selectTableRecords([$package])->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());
    } catch (ExpectationFailedException) {
        // Filament will not call an action it hides from this user.
    }

    expect(Package::find($package->id))->not->toBeNull();
});

it('lets an Admin bulk-delete unshipped packages from Edit Shipment', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
    $shipment = Shipment::factory()->create();
    $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);

    Livewire::test(PackagesRelationManager::class, ['ownerRecord' => $shipment, 'pageClass' => EditShipment::class])
        ->selectTableRecords([$package])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    expect(Package::find($package->id))->toBeNull();
});

it('authorizes each action on the credential pages by policy, not only by page access', function (string $page, Closure $record): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
    $instance = Livewire::test($page, ['record' => $record()->getKey()])->instance();

    if (! $instance instanceof EditRecord) {
        throw new LogicException("{$page} is not an edit page.");
    }

    $actions = collect($instance->getCachedHeaderActions())
        ->flatMap(fn ($action): array => $action instanceof ActionGroup ? $action->getFlatActions() : [$action]);

    expect($actions)->not->toBeEmpty()
        ->and($actions->every(fn (Action $action): bool => $action->isAuthorized()))->toBeTrue();

    $this->actingAs(User::factory()->create(['role' => Role::Manager]));

    expect($actions->filter(fn (Action $action): bool => $action->isAuthorized())->map->getName()->values()->all())->toBe([]);
})->with([
    'carrier account' => [EditCarrierAccount::class, fn () => CarrierAccount::factory()->create()],
    'connection' => [EditDataSource::class, fn () => DataSource::factory()->create()],
    'user' => [EditUser::class, fn () => User::factory()->create()],
    'shipping method' => [EditShippingMethod::class, fn () => ShippingMethod::factory()->create()],
]);

describe('a shipping method\'s configuration is Admin-only', function (): void {
    it('lets a Manager see the list and a method, but not create or edit one', function (): void {
        $this->actingAs(User::factory()->manager()->create());
        $method = ShippingMethod::factory()->create();

        Livewire::test(ListShippingMethods::class)
            ->assertCanSeeTableRecords([$method])
            ->assertActionVisible(TestAction::make('view')->table($method))
            ->assertActionHidden(TestAction::make('edit')->table($method));
        Livewire::test(ViewShippingMethod::class, ['record' => $method->getKey()])
            ->assertSuccessful()
            ->assertActionHidden('edit');
        Livewire::test(EditShippingMethod::class, ['record' => $method->getKey()])->assertForbidden();
        Livewire::test(CreateShippingMethod::class)->assertForbidden();
    });

    it('lets an Admin create and edit a method', function (): void {
        $this->actingAs(User::factory()->admin()->create());
        $method = ShippingMethod::factory()->create();

        Livewire::test(ListShippingMethods::class)
            ->assertActionHidden(TestAction::make('view')->table($method))
            ->assertActionVisible(TestAction::make('edit')->table($method));
        Livewire::test(EditShippingMethod::class, ['record' => $method->getKey()])->assertSuccessful();
        Livewire::test(CreateShippingMethod::class)->assertSuccessful();
    });

    /*
     * On the Edit page, not the View page, so the policy refuses the actions
     * rather than the View page's read-only relation managers.
     */
    it('lets a Manager read a method\'s aliases and postage sources but not change them', function (string $manager, Closure $record): void {
        $this->actingAs(User::factory()->manager()->create());
        $method = ShippingMethod::factory()->create();
        $row = $record($method);

        Livewire::test($manager, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
            ->assertCanSeeTableRecords([$row])
            ->assertActionHidden(TestAction::make(CreateAction::class)->table())
            ->assertActionHidden(TestAction::make(EditAction::class)->table($row))
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($row))
            // Straight through Livewire, as a crafted request would.
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $row->getKey()])
            ->call('callMountedAction');

        expect($row->fresh())->not->toBeNull();
    })->with([
        'aliases' => [AliasesRelationManager::class, fn (ShippingMethod $method) => ShippingMethodAlias::factory()->for($method)->create()],
        'postage sources' => [PostageSourcesRelationManager::class, fn (ShippingMethod $method) => ShippingMethodPostageSource::factory()->amazon()->for($method)->create()],
    ]);

    it('lets an Admin change a method\'s aliases and postage sources', function (string $manager, Closure $record): void {
        $this->actingAs(User::factory()->admin()->create());
        $method = ShippingMethod::factory()->create();
        $row = $record($method);

        Livewire::test($manager, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
            ->assertActionVisible(TestAction::make(CreateAction::class)->table())
            ->assertActionVisible(TestAction::make(EditAction::class)->table($row))
            ->callAction(TestAction::make(DeleteAction::class)->table($row));

        expect($row->fresh())->toBeNull();
    })->with([
        'aliases' => [AliasesRelationManager::class, fn (ShippingMethod $method) => ShippingMethodAlias::factory()->for($method)->create()],
        'postage sources' => [PostageSourcesRelationManager::class, fn (ShippingMethod $method) => ShippingMethodPostageSource::factory()->amazon()->for($method)->create()],
    ]);

    it('lets a Manager view rules but not create, edit or delete them', function (): void {
        $this->actingAs(User::factory()->manager()->create());
        $rule = ShippingRule::factory()->blockForEveryone(carriers: [Carrier::factory()->create()])->create();

        Livewire::test(ListShippingRules::class)
            ->assertCanSeeTableRecords([$rule])
            ->assertActionHidden('create')
            ->assertActionVisible(TestAction::make('view')->table($rule))
            ->assertActionHidden(TestAction::make('edit')->table($rule))
            ->assertActionHidden(TestAction::make('delete')->table($rule))
            // Straight through Livewire, as a crafted request would.
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $rule->getKey()])
            ->call('callMountedAction');
        Livewire::test(ViewShippingRule::class, ['record' => $rule->getKey()])
            ->assertSuccessful()
            ->assertActionHidden('edit');
        Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])->assertForbidden();
        Livewire::test(CreateShippingRule::class)->assertForbidden();

        expect($rule->fresh())->not->toBeNull();
    });

    it('lets an Admin create, edit and delete rules', function (): void {
        $this->actingAs(User::factory()->admin()->create());
        $rule = ShippingRule::factory()->blockForEveryone(carriers: [Carrier::factory()->create()])->create();

        Livewire::test(EditShippingRule::class, ['record' => $rule->getKey()])->assertSuccessful();
        Livewire::test(CreateShippingRule::class)->assertSuccessful();
        Livewire::test(ListShippingRules::class)
            ->assertActionVisible('create')
            ->callAction(TestAction::make('delete')->table($rule));

        expect($rule->fresh())->toBeNull();
    });

    it('lets only an Admin switch a rule on or off', function (Role $role, bool $switches): void {
        $this->actingAs(User::factory()->create(['role' => $role]));
        $rule = ShippingRule::factory()->holdForPerson()->create(['enabled' => true]);

        Livewire::test(ListShippingRules::class)
            ->call('updateTableColumnState', 'enabled', (string) $rule->getKey(), false);

        expect($rule->fresh()->enabled)->toBe(! $switches);
    })->with([
        'Manager' => [Role::Manager, false],
        'Admin' => [Role::Admin, true],
    ]);

    it('shows a Manager the Automation Playbook for a method, read-only', function (string $page): void {
        $this->actingAs(User::factory()->manager()->create());
        $method = ShippingMethod::factory()->create();
        $guardrail = ShippingRule::factory()->holdForPerson()->forMethods($method)->create(['enabled' => true]);
        $service = CarrierService::factory()->uspsPriority()->create();
        $routing = ShippingRule::factory()->prefer([$service])->forMethods($method)->priority(1)->create(['enabled' => true]);
        $routing2 = ShippingRule::factory()->require([$service])->forMethods($method)->priority(2)->create(['enabled' => true]);

        expect(AutomationPlaybookRelationManager::canViewForRecord($method, $page))->toBeTrue();

        Livewire::test(AutomationPlaybookRelationManager::class, ['ownerRecord' => $method, 'pageClass' => $page])
            ->assertSuccessful()
            ->assertSee($guardrail->name)
            ->assertSee($routing->name);

        Livewire::test(MethodGuardrailRulesTable::class, [
            'shippingMethodId' => $method->id,
            'readOnly' => $page === ViewShippingMethod::class,
        ])
            ->assertCanSeeTableRecords([$guardrail])
            ->assertTableActionHidden('add_guardrail')
            ->assertTableActionHidden('edit', $guardrail)
            ->assertTableActionHidden('delete', $guardrail)
            ->call('updateTableColumnState', 'enabled', (string) $guardrail->getKey(), false);

        $routingWidget = Livewire::test(MethodRoutingRulesTable::class, [
            'shippingMethodId' => $method->id,
            'readOnly' => $page === ViewShippingMethod::class,
        ])
            ->assertCanSeeTableRecords([$routing, $routing2])
            ->assertTableActionHidden('add_routing_rule')
            ->assertTableActionHidden('edit', $routing)
            ->assertTableActionHidden('delete', $routing)
            ->call('reorderTable', [$routing2->id, $routing->id]);

        /** @var MethodRoutingRulesTable $routingInstance */
        $routingInstance = $routingWidget->instance();
        expect($routingInstance->getTable()->isReorderable())->toBeFalse();

        expect($guardrail->fresh())->not->toBeNull()
            ->and($guardrail->fresh()->enabled)->toBeTrue()
            ->and($routing->fresh()->priority)->toBe(1)
            ->and($routing2->fresh()->priority)->toBe(2);
    })->with([
        'View page' => [ViewShippingMethod::class],
        'Edit page' => [EditShippingMethod::class],
    ]);

    it('shows the services tabs to an Admin only', function (Role $role, bool $sees): void {
        $this->actingAs(User::factory()->create(['role' => $role]));
        $method = ShippingMethod::factory()->create();

        expect(CarrierServicesRelationManager::canViewForRecord($method, ViewShippingMethod::class))->toBe($sees)
            ->and(SpecialServicesRelationManager::canViewForRecord($method, ViewShippingMethod::class))->toBe($sees);
    })->with([
        'Manager' => [Role::Manager, false],
        'Admin' => [Role::Admin, true],
    ]);

    it('allows Admin and Manager to access TestShippingRules and forbids Packers', function (Role $role, bool $allowed): void {
        $this->actingAs(User::factory()->create(['role' => $role]));

        expect(TestShippingRules::canAccess())->toBe($allowed);

        $response = $this->get(TestShippingRules::getUrl());

        if ($allowed) {
            $response->assertSuccessful();
        } else {
            $response->assertForbidden();
        }
    })->with([
        'Packer' => [Role::Packer, false],
        'Manager' => [Role::Manager, true],
        'Admin' => [Role::Admin, true],
    ]);
});
