<?php

use App\Contracts\AddressValidationPlan;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\ShipmentResource\Pages\CreateShipment;
use App\Filament\Resources\ShipmentResource\Pages\EditShipment;
use App\Filament\Resources\ShipmentResource\RelationManagers\ShipmentItemsRelationManager;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\PostageSources\OfferStore;
use App\Services\SettingsService;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Support\FixedValidationPlan;

/**
 * `audit-log-coverage/01`: what a Manager changes on a Shipment by hand, and
 * the conventions every audit row follows.
 */
beforeEach(function (): void {
    $this->manager = User::factory()->create(['role' => Role::Manager]);
    $this->actingAs($this->manager);
    // A changed address is validated on save; no validator means no outside call.
    app()->instance(AddressValidationPlan::class, new FixedValidationPlan([]));
});

function shipmentEditRows(Shipment $shipment): mixed
{
    return AuditLog::where('auditable_type', $shipment->getMorphClass())
        ->where('auditable_id', (string) $shipment->id)
        ->where('action', AuditAction::ShipmentUpdated)
        ->orderBy('id')
        ->get();
}

function editShipment(Shipment $shipment, array $form): void
{
    $page = Livewire::test(EditShipment::class, ['record' => $shipment->id]);

    if ($form !== []) {
        $page->fillForm($form);
    }

    $page->call('save')->assertHasNoFormErrors();
}

describe('editing a Shipment by hand', function (): void {
    it('records the names of changed address fields and none of their values', function (): void {
        $shipment = Shipment::factory()->create(['address1' => '1 Old Rd', 'city' => 'Tacoma', 'first_name' => 'Ada']);

        editShipment($shipment, ['address1' => '742 Evergreen Terrace', 'city' => 'Springfield', 'first_name' => 'Marge']);

        $row = shipmentEditRows($shipment)->sole();

        expect($row->user_id)->toBe($this->manager->id)
            ->and($row->old_values)->toBeNull()
            ->and($row->new_values)->toBeNull()
            ->and($row->metadata)->toBe([
                'source' => 'edit',
                'reason' => 'Edited by hand',
                'pii_fields_changed' => ['address1', 'city', 'first_name'],
            ]);

        $stored = json_encode($row->getAttributes());

        foreach (['742 Evergreen', 'Springfield', 'Marge', '1 Old Rd', 'Tacoma', 'Ada'] as $value) {
            expect($stored)->not->toContain($value);
        }
    });

    it('records old and new values for the method, location, dates and customs terms', function (): void {
        config(['features.multi_location_enabled' => true]);
        $oldLocation = Location::factory()->create(['active' => true]);
        $newLocation = Location::factory()->create(['active' => true]);
        $newMethod = ShippingMethod::factory()->create();
        $shipment = Shipment::factory()->create([
            'location_id' => $oldLocation->id,
            'ship_by' => '2026-12-20',
            'deliver_by' => null,
            'duties_terms' => null,
        ]);
        $oldMethod = $shipment->shipping_method_id;

        editShipment($shipment, [
            'shipping_method_id' => $newMethod->id,
            'location_id' => $newLocation->id,
            'ship_by' => '2026-12-23',
            'deliver_by' => '2026-12-30',
            'duties_terms' => 'ddp',
        ]);

        $row = shipmentEditRows($shipment)->sole();

        expect($row->old_values)->toBe([
            'shipping_method_id' => $oldMethod,
            'location_id' => $oldLocation->id,
            'ship_by' => '2026-12-20',
            'deliver_by' => null,
            'duties_terms' => null,
        ])->and($row->new_values)->toBe([
            'shipping_method_id' => $newMethod->id,
            'location_id' => $newLocation->id,
            'ship_by' => '2026-12-23',
            'deliver_by' => '2026-12-30',
            'duties_terms' => 'ddp',
        ])->and($row->metadata)->toBe(['source' => 'edit', 'reason' => 'Edited by hand']);
    });

    it('records old and new values for the reference and the channel', function (): void {
        $shipment = Shipment::factory()->create(['shipment_reference' => 'ORD-1']);
        $oldChannel = $shipment->channel_id;
        $newChannel = Channel::factory()->create();

        editShipment($shipment, ['shipment_reference' => 'ORD-2', 'channel_id' => $newChannel->id]);

        $row = shipmentEditRows($shipment)->sole();

        expect($row->old_values)->toBe(['shipment_reference' => 'ORD-1', 'channel_id' => $oldChannel])
            ->and($row->new_values)->toBe(['shipment_reference' => 'ORD-2', 'channel_id' => $newChannel->id]);
    });

    it('records nothing for a save that changes nothing', function (): void {
        $shipment = Shipment::factory()->create(['value' => 12.5]);

        editShipment($shipment, []);

        expect(shipmentEditRows($shipment))->toBeEmpty();
    });

    it('records nothing for a change the save normalizes away', function (array $stored, array $form): void {
        $shipment = Shipment::factory()->create($stored);

        editShipment($shipment, $form);

        expect(shipmentEditRows($shipment))->toBeEmpty();
    })->with([
        // Country first: changing it clears the state.
        'country case' => [['country' => 'US', 'state_or_province' => 'WA'], ['country' => 'us', 'state_or_province' => 'WA']],
        'address case and spacing' => [['address1' => '123 Main St'], ['address1' => '123  MAIN st ']],
        'trailing spaces on a phone' => [['phone' => '206-555-0100'], ['phone' => '206-555-0100  ']],
    ]);
});

describe('editing a Shipment\'s items by hand', function (): void {
    beforeEach(function (): void {
        $this->shipment = Shipment::factory()->create(['currency' => 'USD']);
        $this->product = Product::factory()->create(['sku' => 'MUG-1', 'name' => 'Mug']);
        $this->item = ShipmentItem::factory()->create([
            'shipment_id' => $this->shipment->id,
            'product_id' => $this->product->id,
            'quantity' => 1,
            'value' => 12.5,
            'transparency' => false,
        ]);
    });

    function shipmentItemsTable(Shipment $shipment): mixed
    {
        return Livewire::test(ShipmentItemsRelationManager::class, [
            'ownerRecord' => $shipment,
            'pageClass' => EditShipment::class,
        ]);
    }

    it('records an added item under the Shipment', function (): void {
        $product = Product::factory()->create(['sku' => 'CAP-1', 'name' => 'Cap']);

        shipmentItemsTable($this->shipment)
            ->callAction(TestAction::make('create')->table(), ['product_id' => $product->id, 'quantity' => 2, 'value' => 5])
            ->assertHasNoFormErrors();

        $row = shipmentEditRows($this->shipment)->sole();

        expect($row->user_id)->toBe($this->manager->id)
            ->and($row->old_values)->toBeNull()
            ->and($row->new_values)->toBe([
                'product_id' => $product->id,
                'sku' => 'CAP-1',
                'product_name' => 'Cap',
                'quantity' => 2,
                'value' => '5.00',
                'transparency' => false,
            ])
            ->and($row->metadata)->toBe(['source' => 'edit', 'reason' => 'Item added by hand', 'sku' => 'CAP-1', 'product_name' => 'Cap']);
    });

    it('records an edited quantity with its old and new values, naming the item', function (): void {
        shipmentItemsTable($this->shipment)
            ->callAction(TestAction::make('edit')->table($this->item), ['quantity' => 4])
            ->assertHasNoFormErrors();

        $row = shipmentEditRows($this->shipment)->sole();

        expect($row->old_values)->toBe(['quantity' => 1])
            ->and($row->new_values)->toBe(['quantity' => 4])
            ->and($row->metadata)->toBe(['source' => 'edit', 'reason' => 'Item edited by hand', 'sku' => 'MUG-1', 'product_name' => 'Mug']);
    });

    it('records an edit to only the value', function (): void {
        shipmentItemsTable($this->shipment)
            ->callAction(TestAction::make('edit')->table($this->item), ['value' => 15])
            ->assertHasNoFormErrors();

        $row = shipmentEditRows($this->shipment)->sole();

        expect($row->old_values)->toBe(['value' => '12.50'])
            ->and($row->new_values)->toBe(['value' => '15.00']);
    });

    it('records an edit to only Transparency', function (): void {
        app(SettingsService::class)->set('amazon_features_enabled', true, 'boolean');
        app(SettingsService::class)->set('transparency_enabled', true, 'boolean');

        shipmentItemsTable($this->shipment)
            ->callAction(TestAction::make('edit')->table($this->item), ['transparency' => true])
            ->assertHasNoFormErrors();

        $row = shipmentEditRows($this->shipment)->sole();

        expect($row->old_values)->toBe(['transparency' => false])
            ->and($row->new_values)->toBe(['transparency' => true]);
    });

    it('records a change of product by its SKU and name', function (): void {
        $other = Product::factory()->create(['sku' => 'CAP-1', 'name' => 'Cap']);

        shipmentItemsTable($this->shipment)
            ->callAction(TestAction::make('edit')->table($this->item), ['product_id' => $other->id])
            ->assertHasNoFormErrors();

        $row = shipmentEditRows($this->shipment)->sole();

        expect($row->old_values)->toBe(['product_id' => $this->product->id, 'sku' => 'MUG-1', 'product_name' => 'Mug'])
            ->and($row->new_values)->toBe(['product_id' => $other->id, 'sku' => 'CAP-1', 'product_name' => 'Cap']);
    });

    it('records a change to another product of the same name when neither has a SKU', function (): void {
        $this->product->update(['sku' => null]);
        $twin = Product::factory()->create(['sku' => null, 'name' => 'Mug']);

        shipmentItemsTable($this->shipment)
            ->callAction(TestAction::make('edit')->table($this->item), ['product_id' => $twin->id])
            ->assertHasNoFormErrors();

        $row = shipmentEditRows($this->shipment)->sole();

        expect($row->old_values)->toBe(['product_id' => $this->product->id])
            ->and($row->new_values)->toBe(['product_id' => $twin->id]);
    });

    it('records nothing for an item edit that changes nothing', function (): void {
        shipmentItemsTable($this->shipment)
            ->callAction(TestAction::make('edit')->table($this->item), ['quantity' => 1, 'value' => '12.50'])
            ->assertHasNoFormErrors();

        expect(shipmentEditRows($this->shipment))->toBeEmpty();
    });

    it('records a deleted item', function (): void {
        shipmentItemsTable($this->shipment)->callAction(TestAction::make('delete')->table($this->item));

        $row = shipmentEditRows($this->shipment)->sole();

        expect($row->old_values)->toBe([
            'product_id' => $this->product->id,
            'sku' => 'MUG-1',
            'product_name' => 'Mug',
            'quantity' => 1,
            'value' => '12.50',
            'transparency' => false,
        ])->and($row->new_values)->toBeNull()
            ->and($row->metadata['reason'])->toBe('Item removed by hand');
    });

    it('records each item a bulk delete removes', function (): void {
        $other = ShipmentItem::factory()->create([
            'shipment_id' => $this->shipment->id,
            'product_id' => Product::factory()->create(['sku' => 'CAP-1', 'name' => 'Cap'])->id,
        ]);

        shipmentItemsTable($this->shipment)
            ->selectTableRecords([$this->item, $other])
            ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

        $rows = shipmentEditRows($this->shipment);

        expect($this->shipment->shipmentItems()->count())->toBe(0)
            ->and($rows)->toHaveCount(2)
            ->and($rows->pluck('metadata.sku')->sort()->values()->all())->toBe(['CAP-1', 'MUG-1'])
            ->and($rows->pluck('metadata.reason')->unique()->all())->toBe(['Item removed by hand']);
    });
});

describe('creating and deleting a Shipment by hand', function (): void {
    beforeEach(function (): void {
        // Only an Admin may delete a Shipment.
        $this->actingAs(User::factory()->create(['role' => Role::Admin]));
    });

    it('records a Shipment created by hand, with only its reference', function (): void {
        Livewire::test(CreateShipment::class)
            ->fillForm([
                'shipment_reference' => 'HAND-1',
                'channel_id' => Channel::factory()->create()->id,
                'shipping_method_id' => ShippingMethod::factory()->create()->id,
                'first_name' => 'Ada',
                // Country first: changing it clears the state.
                'country' => 'US',
                'address1' => '1 Main St',
                'city' => 'Seattle',
                'state_or_province' => 'WA',
                'postal_code' => '98101',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $shipment = Shipment::where('shipment_reference', 'HAND-1')->sole();
        $row = AuditLog::where('action', AuditAction::ModelCreated)
            ->where('auditable_type', $shipment->getMorphClass())
            ->where('auditable_id', (string) $shipment->id)
            ->sole();

        expect($row->new_values)->toBe(['shipment_reference' => 'HAND-1'])
            ->and($row->metadata)->toBe(['source' => 'edit', 'reason' => 'Created by hand']);
    });

    it('records a deleted Shipment with the Package Drafts deleted with it', function (): void {
        $shipment = Shipment::factory()->create(['shipment_reference' => 'DEL-1']);
        $drafts = Package::factory()->count(2)->for($shipment)->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])->callAction(DeleteAction::class);

        $row = AuditLog::where('action', AuditAction::ModelDeleted)->sole();

        expect(Shipment::find($shipment->id))->toBeNull()
            ->and($row->auditable_id)->toBe((string) $shipment->id)
            ->and($row->old_values)->toBe(['shipment_reference' => 'DEL-1'])
            ->and($row->metadata)->toBe([
                'source' => 'edit',
                'reason' => 'Deleted by hand',
                'deleted_package_ids' => $drafts->modelKeys(),
            ]);
    });

    it('lists no Packages when the deleted Shipment had none', function (): void {
        $shipment = Shipment::factory()->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])->callAction(DeleteAction::class);

        expect(AuditLog::where('action', AuditAction::ModelDeleted)->sole()->metadata['deleted_package_ids'])->toBe([]);
    });

    it('records nothing when a shipped Package blocks the delete', function (): void {
        $shipment = Shipment::factory()->create();
        Package::factory()->shipped()->for($shipment)->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])->callAction(DeleteAction::class);

        expect(Shipment::find($shipment->id))->not->toBeNull()
            ->and(AuditLog::where('action', AuditAction::ModelDeleted)->exists())->toBeFalse();
    });

    it('records nothing when an unsettled purchase blocks the delete', function (): void {
        $shipment = Shipment::factory()->create();
        Package::factory()->for($shipment)->create();
        $this->partialMock(OfferStore::class, fn ($mock) => $mock->shouldReceive('hasUnresolvedPurchase')->andReturn(true));

        Livewire::test(EditShipment::class, ['record' => $shipment->id])->callAction(DeleteAction::class);

        expect(Shipment::find($shipment->id))->not->toBeNull()
            ->and(AuditLog::where('action', AuditAction::ModelDeleted)->exists())->toBeFalse();
    });
});

describe('audit conventions', function (): void {
    it('records no user and no IP for a system entry, even in an authenticated request', function (): void {
        $shipment = Shipment::factory()->create();

        $system = AuditLog::record(AuditAction::ShipmentUpdated, $shipment, system: true);
        $person = AuditLog::record(AuditAction::ShipmentUpdated, $shipment);

        expect($system->fresh()->user_id)->toBeNull()
            ->and($system->fresh()->ip_address)->toBeNull()
            ->and($person->fresh()->user_id)->toBe($this->manager->id)
            ->and($person->fresh()->ip_address)->not->toBeNull();
    });

    it('stores the record ID as a string, and no record as null', function (): void {
        $shipment = Shipment::factory()->create();

        expect(AuditLog::record(AuditAction::ShipmentUpdated, $shipment)->auditable_id)->toBe((string) $shipment->id)
            ->and(AuditLog::record(AuditAction::ImportCompleted)->fresh()->auditable_id)->toBeNull();
    });

    it('never logs the value of a PII field', function (): void {
        expect(array_intersect(Shipment::AUDIT_VALUE_FIELDS, Shipment::PII_FIELDS))->toBe([])
            ->and(array_intersect(Shipment::AUDIT_VALUE_FIELDS, Shipment::AUDIT_NAME_ONLY_FIELDS))->toBe([]);
    });

    it('filters the Audit Log to one exact record ID', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Admin]));
        $rows = collect(['42', '142', '420'])->mapWithKeys(fn (string $id): array => [$id => AuditLog::create([
            'action' => AuditAction::ShipmentUpdated,
            'auditable_type' => (new Shipment)->getMorphClass(),
            'auditable_id' => $id,
        ])]);

        Livewire::test(ListAuditLogs::class)
            ->filterTable('auditable_id', ['auditable_id' => '42'])
            ->assertCanSeeTableRecords([$rows['42']])
            ->assertCanNotSeeTableRecords([$rows['142'], $rows['420']]);
    });
});
