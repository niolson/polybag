<?php

use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\ShipmentImport\SourceOrderReport;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\AuditAction;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Enums\VoidReason;
use App\Filament\Pages\Pack;
use App\Filament\Pages\Ship;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShipmentResource\Pages\EditShipment;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\BatchLabelService;
use App\Services\SettingsService;
use App\Services\ShipmentImport\AmazonClosedOrderCloser;
use App\Services\ShipmentImport\SourceClosureApplier;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function anyRate(): RateResponse
{
    return new RateResponse('USPS', 'USPS_GROUND_ADVANTAGE', 'Ground Advantage', 8.50);
}

/**
 * `order-reconciliation/02`: Shipment status `cancelled`, who set it, and a
 * shipped-elsewhere tracking number.
 */
describe('who set the status', function (): void {
    it('records PolyBag when a Label ships the order, and nothing once it reopens', function (): void {
        app(SettingsService::class)->set('packing_validation_enabled', false);
        $shipment = Shipment::factory()->create();
        ShipmentItem::factory()->for($shipment)->create();
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);

        $shipment->updateShippedStatus();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Shipped)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::PolyBag)
            ->and($fresh->status_changed_at)->not->toBeNull();

        $package->update(['status' => PackageStatus::Unshipped]);
        $shipment->updateShippedStatus();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBeNull();
    });

    it('keeps an order the source shipped as shipped by the source through a reship and its void', function (): void {
        app(SettingsService::class)->set('packing_validation_enabled', false);
        $shipment = Shipment::factory()->closedBySource('shipped')->create();
        ShipmentItem::factory()->for($shipment)->create();
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);

        // A reship bought here does not make it PolyBag's...
        $shipment->updateShippedStatus();

        expect($shipment->fresh()->status_origin)->toBe(ShipmentStatusOrigin::Source);

        // ...and voiding it does not reopen an order still shipped at the source.
        $package->update(['status' => PackageStatus::Unshipped]);
        $shipment->fresh()->updateShippedStatus();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Shipped)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Source);
    });

    it('leaves a cancelled order cancelled whatever its packages say', function (): void {
        $shipment = Shipment::factory()->cancelled()->create();
        Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);

        $shipment->updateShippedStatus();

        expect($shipment->fresh()->status)->toBe(ShipmentStatus::Cancelled);
    });
});

describe('a cancelled order', function (): void {
    it('is refused by the shipping workflow, attended and unattended, keeping the package', function (): void {
        $shipment = Shipment::factory()->cancelled()->create();
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
        $workflow = app(PackageShippingWorkflow::class);

        $attended = $workflow->ship($package, new PackageShippingRequest(selectedRate: anyRate()));
        $unattended = $workflow->autoShip($package, new PackageAutoShippingRequest(cleanupOnFailure: true));

        expect($attended->success)->toBeFalse()
            ->and($attended->title)->toBe('Shipment Cancelled')
            ->and($attended->leavePackageIntact)->toBeTrue()
            ->and($unattended->title)->toBe('Shipment Cancelled')
            ->and(Package::find($package->id))->not->toBeNull();
    });

    it('is refused when cancelled after the package was loaded', function (): void {
        $shipment = Shipment::factory()->create();
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
        $package->load('shipment');

        Shipment::whereKey($shipment->id)->update(['status' => ShipmentStatus::Cancelled]);

        expect(app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(selectedRate: anyRate()))->title)
            ->toBe('Shipment Cancelled');
    });

    it('is skipped by batch ship', function (): void {
        $shipment = Shipment::factory()->cancelled()->create();
        ShipmentItem::factory()->for($shipment)->create();

        $result = (new BatchLabelService)->validateShipmentsForBatch(collect([$shipment]));

        expect($result->eligible)->toBeEmpty()
            ->and($result->ineligible->first()['reason'])->toBe('Shipment cancelled');
    });

    it('turns the Ship page away before quoting', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $package = Package::factory()
            ->for(Shipment::factory()->cancelled())
            ->create(['status' => PackageStatus::Unshipped]);

        $workflow = Mockery::mock(PackageShippingWorkflow::class);
        $workflow->shouldNotReceive('prepareRates');
        app()->instance(PackageShippingWorkflow::class, $workflow);

        Livewire::test(Ship::class, ['package_id' => $package->id])
            ->assertNotified('Shipment Cancelled')
            ->assertRedirect();
    });

    it('cannot be packed, by anyone, and says when the source cancelled it', function (Role $role): void {
        $this->actingAs(User::factory()->create(['role' => $role]));
        $shipment = Shipment::factory()->closedBySource()->create();

        Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->assertNotified('Shipment Cancelled')
            ->assertSet('shipment', null)
            ->assertRedirect('/pack');
    })->with([Role::Packer, Role::Manager]);
});

describe('an order shipped after a batch chose it', function (): void {
    it('is refused by the batch purchase, keeping the package', function (ShipmentStatusOrigin $origin): void {
        $shipment = Shipment::factory()->create();
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
        $package->load('shipment');

        // An import, a manager or a packer ships it between selection and the job.
        Shipment::whereKey($shipment->id)->update([
            'status' => ShipmentStatus::Shipped,
            'status_origin' => $origin,
        ]);

        $result = app(PackageShippingWorkflow::class)->autoShip(
            $package,
            new PackageAutoShippingRequest(cleanupOnFailure: false, fromBatch: true),
        );

        expect($result->success)->toBeFalse()
            ->and($result->title)->toBe('Shipment Already Shipped')
            ->and($result->leavePackageIntact)->toBeTrue()
            ->and(Package::find($package->id))->not->toBeNull();
    })->with([ShipmentStatusOrigin::Source, ShipmentStatusOrigin::Manager, ShipmentStatusOrigin::PolyBag]);

    it('is not refused for being shipped when a person buys, since a manager may reship', function (): void {
        $shipment = Shipment::factory()->create();
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
        $package->load('shipment');

        Shipment::whereKey($shipment->id)->update([
            'status' => ShipmentStatus::Shipped,
            'status_origin' => ShipmentStatusOrigin::Source,
        ]);

        $result = app(PackageShippingWorkflow::class)->autoShip(
            $package,
            new PackageAutoShippingRequest(cleanupOnFailure: false),
        );

        expect($result->title)->not->toBe('Shipment Already Shipped');
    });
});

describe('a manager changing the status', function (): void {
    it('records the change as a manager\'s, with an audit row', function (): void {
        $manager = User::factory()->create(['role' => Role::Manager]);
        $this->actingAs($manager);
        $shipment = Shipment::factory()->closedBySource()->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['status' => ShipmentStatus::Open])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Manager);

        $audit = AuditLog::where('action', AuditAction::ShipmentUpdated)->sole();

        expect($audit->user_id)->toBe($manager->id)
            ->and($audit->old_values)->toBe(['status' => 'cancelled', 'status_origin' => 'source'])
            ->and($audit->new_values)->toBe(['status' => 'open', 'status_origin' => 'manager']);
    });

    it('leaves the origin alone when the status did not change', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $shipment = Shipment::factory()->closedBySource('shipped')->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['shipment_reference' => 'REF-CHANGED-0001'])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $shipment->fresh();

        $audit = AuditLog::where('action', AuditAction::ShipmentUpdated)->sole();

        expect($fresh->status_origin)->toBe(ShipmentStatusOrigin::Source)
            ->and($fresh->shipment_reference)->toBe('REF-CHANGED-0001')
            ->and($audit->new_values)->toBe(['shipment_reference' => 'REF-CHANGED-0001']);
    });

    it('says the source closed the order', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $source = DataSource::factory()->create(['name' => 'Test Shop']);
        $shipment = Shipment::factory()->closedBySource()->create(['data_source_id' => $source->id]);

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->assertSee('Test Shop reported this order cancelled on')
            ->assertSee('Changing it here overrides the connection.');

        expect(ShipmentResource::closedBySourceNotice(Shipment::factory()->cancelled()->create()))->toBeNull();
    });

    it('is not open to a shipper', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Packer]));
        $shipment = Shipment::factory()->closedBySource()->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])->assertForbidden();
    });

    it('restores the manager origin after a void so the next import does not close the order again', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $source = DataSource::factory()->create(['name' => 'Amazon Store']);
        $product = Product::factory()->create();
        $shipment = Shipment::factory()->closedBySource()->create([
            'data_source_id' => $source->id,
            'source_record_id' => '111-2222222-3333333',
        ]);
        $item = ShipmentItem::factory()->for($shipment)->create([
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        // Manager reopens the source-cancelled order.
        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['status' => ShipmentStatus::Open])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Manager)
            ->and($fresh->reopened_by_manager)->toBeTrue();

        // A packer buys a Label, marking it shipped by PolyBag.
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'shipment_item_id' => $item->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $shipment->refresh()->load('shipmentItems');
        $shipment->updateShippedStatus();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Shipped)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::PolyBag)
            ->and($fresh->reopened_by_manager)->toBeTrue();

        // The packer voids the Label; the Shipment returns to Open/Manager.
        $package->clearShipping(VoidReason::Operator);

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Manager)
            ->and($fresh->reopened_by_manager)->toBeTrue();

        // Neither SourceClosureApplier nor an import closer closes it again.
        $applier = app(SourceClosureApplier::class);
        $closedByApplier = $applier->apply(
            $source,
            $fresh,
            SourceOrderReport::cancelled('Amazon reported the order cancelled'),
        );
        $closedByImport = app(AmazonClosedOrderCloser::class)->close($source, [
            '111-2222222-3333333' => ['fulfillment' => ['fulfillmentStatus' => 'CANCELLED']],
        ]);

        $fresh = $shipment->fresh();

        expect($closedByApplier)->toBeFalse()
            ->and($closedByImport->closed)->toBe(0)
            ->and($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Manager);
    });

    it('preserves the manager origin through a multi-package partial ship and a partial void', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $source = DataSource::factory()->create(['name' => 'Shopify Store']);
        $product = Product::factory()->create();
        $shipment = Shipment::factory()->closedBySource()->create(['data_source_id' => $source->id]);
        $item = ShipmentItem::factory()->for($shipment)->create([
            'product_id' => $product->id,
            'quantity' => 2,
        ]);

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['status' => ShipmentStatus::Open])
            ->call('save')
            ->assertHasNoFormErrors();

        // First box ships only 1 of 2 units; updateShippedStatus() calls reopen().
        $package1 = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);
        PackageItem::factory()->create([
            'package_id' => $package1->id,
            'shipment_item_id' => $item->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $shipment->refresh()->load('shipmentItems');
        $shipment->updateShippedStatus();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Manager)
            ->and($fresh->reopened_by_manager)->toBeTrue()
            ->and(app(SourceClosureApplier::class)->apply($source, $fresh, SourceOrderReport::cancelled('Shopify reported the order cancelled')))->toBeFalse();

        // Second box ships the remaining unit; Shipment becomes Shipped/PolyBag.
        $package2 = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);
        PackageItem::factory()->create([
            'package_id' => $package2->id,
            'shipment_item_id' => $item->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $shipment->refresh()->load('shipmentItems');
        $shipment->updateShippedStatus();

        expect($shipment->fresh()->status)->toBe(ShipmentStatus::Shipped)
            ->and($shipment->fresh()->status_origin)->toBe(ShipmentStatusOrigin::PolyBag);

        // Voiding the second box reopens it with Manager origin intact.
        $package2->clearShipping(VoidReason::Operator);

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Manager)
            ->and($fresh->reopened_by_manager)->toBeTrue();
    });

    it('clears the manager reopen flag when a manager sets the status to Cancelled or Shipped', function (ShipmentStatus $targetStatus): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $shipment = Shipment::factory()->reopenedByManager()->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['status' => $targetStatus])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe($targetStatus)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Manager)
            ->and($fresh->reopened_by_manager)->toBeFalse();
    })->with([ShipmentStatus::Cancelled, ShipmentStatus::Shipped]);

    it('does not restore the manager origin on void after a manager explicitly marks the order Shipped', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $shipment = Shipment::factory()->reopenedByManager()->create();
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['status' => ShipmentStatus::Shipped])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($shipment->fresh()->reopened_by_manager)->toBeFalse();

        $package->clearShipping(VoidReason::Operator);

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBeNull()
            ->and($fresh->reopened_by_manager)->toBeFalse();
    });

    it('keeps the manager reopen flag when editing another field without changing status', function (): void {
        $this->actingAs(User::factory()->create(['role' => Role::Manager]));
        $product = Product::factory()->create();
        $shipment = Shipment::factory()->reopenedByManager()->create();
        $item = ShipmentItem::factory()->for($shipment)->create([
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'shipment_item_id' => $item->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $shipment->refresh()->load('shipmentItems');
        $shipment->updateShippedStatus();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['shipment_reference' => 'REF-EDITED-AFTER-SHIP'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($shipment->fresh()->reopened_by_manager)->toBeTrue();

        $package->clearShipping(VoidReason::Operator);

        expect($shipment->fresh()->status)->toBe(ShipmentStatus::Open)
            ->and($shipment->fresh()->status_origin)->toBe(ShipmentStatusOrigin::Manager);
    });

    it('clears status_origin on void for an ordinary shipment so an import can close it', function (): void {
        $source = DataSource::factory()->create(['name' => 'Shopify Store']);
        $product = Product::factory()->create();
        $shipment = Shipment::factory()->create(['data_source_id' => $source->id]);
        $item = ShipmentItem::factory()->for($shipment)->create([
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Shipped]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'shipment_item_id' => $item->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $shipment->refresh()->load('shipmentItems');
        $shipment->updateShippedStatus();

        expect($shipment->fresh()->status)->toBe(ShipmentStatus::Shipped)
            ->and($shipment->fresh()->status_origin)->toBe(ShipmentStatusOrigin::PolyBag)
            ->and($shipment->fresh()->reopened_by_manager)->toBeFalse();

        $package->clearShipping(VoidReason::Operator);

        $fresh = $shipment->fresh();

        expect($fresh->status)->toBe(ShipmentStatus::Open)
            ->and($fresh->status_origin)->toBeNull()
            ->and($fresh->reopened_by_manager)->toBeFalse();

        $closed = app(SourceClosureApplier::class)->apply(
            $source,
            $fresh,
            SourceOrderReport::cancelled('Shopify reported the order cancelled'),
        );

        $fresh = $shipment->fresh();

        expect($closed)->toBeTrue()
            ->and($fresh->status)->toBe(ShipmentStatus::Cancelled)
            ->and($fresh->status_origin)->toBe(ShipmentStatusOrigin::Source);
    });
});

describe('the Shipments list', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->admin()->create());
    });

    it('has a Cancelled tab', function (): void {
        $cancelled = Shipment::factory()->cancelled()->create();
        $open = Shipment::factory()->create();

        Livewire::withQueryParams(['status_tab' => ShipmentStatus::Cancelled->value])
            ->test(ListShipments::class)
            ->assertCanSeeTableRecords([$cancelled])
            ->assertCanNotSeeTableRecords([$open]);
    });
});

it('finds a Shipment by the tracking number it shipped elsewhere with', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $shipment = Shipment::factory()->closedBySource('shipped')->create([
        'shipment_reference' => 'ORD-ELSEWHERE-1',
        'external_tracking_number' => '9400100000000000000001',
    ]);
    Shipment::factory()->create(['shipment_reference' => 'ORD-OTHER-1']);

    $results = ShipmentResource::getGlobalSearchResults('9400100000000000000001');

    expect($results)->toHaveCount(1)
        ->and((string) $results->first()->title)->toBe('ORD-ELSEWHERE-1')
        ->and($results->first()->url)->toContain((string) $shipment->id);
});

it('backfills reopened_by_manager only for open shipments with manager origin', function (): void {
    $migration = require database_path('migrations/2026_12_30_201055_add_reopened_by_manager_to_shipments_table.php');

    $reopened = Shipment::factory()->create(['status' => ShipmentStatus::Open, 'status_origin' => ShipmentStatusOrigin::Manager]);
    $ordinaryOpen = Shipment::factory()->create(['status' => ShipmentStatus::Open, 'status_origin' => null]);
    $managerCancelled = Shipment::factory()->cancelled()->create();
    $managerShipped = Shipment::factory()->create(['status' => ShipmentStatus::Shipped, 'status_origin' => ShipmentStatusOrigin::Manager]);

    $migration->down();
    $migration->up();

    expect((bool) DB::table('shipments')->where('id', $reopened->id)->value('reopened_by_manager'))->toBeTrue()
        ->and((bool) DB::table('shipments')->where('id', $ordinaryOpen->id)->value('reopened_by_manager'))->toBeFalse()
        ->and((bool) DB::table('shipments')->where('id', $managerCancelled->id)->value('reopened_by_manager'))->toBeFalse()
        ->and((bool) DB::table('shipments')->where('id', $managerShipped->id)->value('reopened_by_manager'))->toBeFalse();
});
