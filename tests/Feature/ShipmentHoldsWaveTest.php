<?php

use App\DataTransferObjects\WaveFilters;
use App\Enums\PackSlipQueueTab;
use App\Enums\PickingStatus;
use App\Enums\Role;
use App\Filament\Pages\GeneratePickBatch;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Support\NavigationBadgeCache;
use App\Models\PickBatch;
use App\Models\PickBatchShipment;
use App\Models\Shipment;
use App\Models\User;
use App\Services\PackSlips\PackSlipQueue;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function (): void {
    Cache::flush();
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');
});

afterEach(function (): void {
    app(SettingsService::class)->clearCache();
});

function turnOnValidationGate(): void
{
    app(SettingsService::class)->set('address_validation_gate_enabled', true, 'boolean');
}

/**
 * An open Shipment pending picking, a never-printed slip: on every wave.
 *
 * @param  array<string, mixed>  $attributes
 */
function floorShipment(array $attributes = []): Shipment
{
    return Shipment::factory()->create(['picking_status' => PickingStatus::Pending, ...$attributes]);
}

/**
 * @return list<int>
 */
function idsOf(iterable $shipments): array
{
    return collect($shipments)->map(fn (Shipment $shipment): int => $shipment->id)->sort()->values()->all();
}

/**
 * @return list<int>
 */
function packSlipTabIds(PackSlipQueueTab $tab): array
{
    return app(PackSlipQueue::class)->tab($tab)
        ->pluck('shipments.id')
        ->map(fn (mixed $id): int => (int) $id)
        ->sort()
        ->values()
        ->all();
}

describe('pick batches', function (): void {
    it('generates a batch without held orders, and without gated ones only while the gate is on', function (): void {
        $ready = floorShipment();
        floorShipment()->forceFill(['on_hold' => true, 'hold_reason' => 'Fraud review'])->save();
        $waiting = Shipment::factory()->awaitingValidation()->create(['picking_status' => PickingStatus::Pending]);
        $user = User::factory()->create();

        $batch = app(PickBatchService::class)->autoGenerate(10, new WaveFilters, $user);

        expect(idsOf($batch->shipments))->toBe(idsOf([$ready, $waiting]));

        PickBatchShipment::query()->delete();
        PickBatch::query()->delete();
        Shipment::query()->update(['picking_status' => PickingStatus::Pending]);
        turnOnValidationGate();

        $batch = app(PickBatchService::class)->autoGenerate(10, new WaveFilters, $user);

        expect(idsOf($batch->shipments))->toBe([$ready->id]);
    });

    it('skips held and gated orders picked by hand', function (): void {
        turnOnValidationGate();
        $ready = floorShipment();
        $held = Shipment::factory()->held()->create(['picking_status' => PickingStatus::Pending]);
        $waiting = Shipment::factory()->awaitingValidation()->create(['picking_status' => PickingStatus::Pending]);

        $batch = app(PickBatchService::class)->createFromShipments(collect([$ready, $held, $waiting]), User::factory()->create());

        expect(idsOf($batch->shipments))->toBe([$ready->id])
            ->and($held->fresh()->picking_status)->toBe(PickingStatus::Pending)
            ->and($waiting->fresh()->picking_status)->toBe(PickingStatus::Pending);
    });

    it('previews without held and gated orders, and counts what it left off', function (): void {
        turnOnValidationGate();
        floorShipment();
        Shipment::factory()->held()->count(2)->create(['picking_status' => PickingStatus::Pending]);
        // On hold and waiting: counted once, as held.
        Shipment::factory()->held()->awaitingValidation()->create(['picking_status' => PickingStatus::Pending]);
        Shipment::factory()->awaitingValidation()->create(['picking_status' => PickingStatus::Pending]);
        // Not pending, so never on the wave.
        Shipment::factory()->held()->create(['picking_status' => PickingStatus::Batched]);

        $preview = app(PickBatchService::class)->preview(new WaveFilters);

        expect($preview->matching)->toBe(1)
            ->and($preview->leftOff->held)->toBe(3)
            ->and($preview->leftOff->awaitingValidation)->toBe(1);
    });

    it('counts no gated orders while the gate is off', function (): void {
        Shipment::factory()->awaitingValidation()->create(['picking_status' => PickingStatus::Pending]);

        $preview = app(PickBatchService::class)->preview(new WaveFilters);

        expect($preview->matching)->toBe(1)
            ->and($preview->leftOff->isEmpty())->toBeTrue();
    });

    it('shows the left-off notice on Generate Pick Batch, linking to every held order', function (): void {
        Livewire::actingAs(User::factory()->create(['role' => Role::Manager]));
        turnOnValidationGate();
        floorShipment();
        Shipment::factory()->held()->create(['picking_status' => PickingStatus::Pending]);
        Shipment::factory()->awaitingValidation()->count(2)->create(['picking_status' => PickingStatus::Pending]);

        Livewire::test(GeneratePickBatch::class)
            ->assertSeeText('1 order in this wave is on hold, so it was left off.')
            ->assertSeeText('2 orders in this wave are awaiting address validation, so they were left off.')
            ->assertSeeHtml(e(ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_HELD)))
            ->assertSeeHtml(e(ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_AWAITING_VALIDATION)));
    });

    it('shows no left-off notice when nothing is held', function (): void {
        Livewire::actingAs(User::factory()->create(['role' => Role::Manager]));
        floorShipment();

        Livewire::test(GeneratePickBatch::class)
            ->assertDontSeeText('left off');
    });

    it('tells the user how many selected orders Create Pick Batch left out for holds', function (): void {
        Livewire::actingAs(User::factory()->create(['role' => Role::Manager]));
        $ready = floorShipment();
        $held = Shipment::factory()->held()->create(['picking_status' => PickingStatus::Pending]);

        Livewire::test(ListShipments::class)
            ->callTableBulkAction('create-picking-batch', [$ready, $held])
            ->assertNotified('1 shipment left out');

        expect(idsOf(PickBatch::sole()->shipments))->toBe([$ready->id]);
    });

    it('creates no batch when every selected order is held, and says why', function (): void {
        Livewire::actingAs(User::factory()->create(['role' => Role::Manager]));
        $held = Shipment::factory()->held()->create(['picking_status' => PickingStatus::Pending]);

        Livewire::test(ListShipments::class)
            ->callTableBulkAction('create-picking-batch', [$held])
            ->assertNotified(Notification::make()
                ->warning()
                ->title('No eligible shipments')
                ->body('1 shipment on hold or awaiting address validation. Release them to pick them.'))
            ->assertNotNotified('1 shipment left out');

        expect(PickBatch::count())->toBe(0);
    });

    it('does not count a held order already in a pick batch as left out for its hold', function (): void {
        Livewire::actingAs(User::factory()->create(['role' => Role::Manager]));
        $ready = floorShipment();
        $heldAndBatched = Shipment::factory()->held()->create(['picking_status' => PickingStatus::Batched]);

        Livewire::test(ListShipments::class)
            ->callTableBulkAction('create-picking-batch', [$ready, $heldAndBatched])
            ->assertNotNotified('1 shipment left out');

        expect(idsOf(PickBatch::sole()->shipments))->toBe([$ready->id]);
    });
});

describe('pack slip queue', function (): void {
    it('leaves held orders off both tabs, and gated ones only while the gate is on', function (): void {
        $ready = floorShipment();
        $held = Shipment::factory()->held()->create();
        $waiting = Shipment::factory()->awaitingValidation()->create();
        $printedReady = floorShipment(['pack_slip_printed_at' => now(), 'pack_slip_items_version' => 1, 'items_version' => 1]);
        Shipment::factory()->held()->create(['pack_slip_printed_at' => now(), 'pack_slip_items_version' => 1, 'items_version' => 1]);

        expect(packSlipTabIds(PackSlipQueueTab::NotPrinted))->toBe(idsOf([$ready, $waiting]))
            ->and(packSlipTabIds(PackSlipQueueTab::Printed))->toBe([$printedReady->id]);

        turnOnValidationGate();

        expect(packSlipTabIds(PackSlipQueueTab::NotPrinted))->toBe([$ready->id])
            ->and(app(PackSlipQueue::class)->next(10))->toBe([$ready->id])
            ->and($held->id)->not->toBeIn(app(PackSlipQueue::class)->next(10));
    });

    it('leaves held orders out of the Print Pack Slips badge', function (): void {
        floorShipment();
        Shipment::factory()->held()->create();

        expect(PrintPackSlips::getNavigationBadge())->toBe('1');

        NavigationBadgeCache::forget(NavigationBadgeCache::PACK_SLIPS_NOT_PRINTED);
        Shipment::factory()->held()->create();

        expect(PrintPackSlips::getNavigationBadge())->toBe('1');
    });

    it('drops an order held after it was chosen from the run', function (): void {
        $ready = floorShipment();
        $heldSince = floorShipment();
        $heldSince->forceFill(['on_hold' => true, 'hold_reason' => 'Address issue'])->save();

        expect(app(PackSlipQueue::class)->run([$ready->id, $heldSince->id])->shipmentIds)->toBe([$ready->id]);
    });

    it('opens no view when every selected order was held since the page loaded', function (): void {
        Livewire::actingAs(User::factory()->create(['role' => Role::Manager]));
        $heldSince = floorShipment();

        $page = Livewire::test(PrintPackSlips::class)->selectTableRecords([$heldSince]);
        $heldSince->forceFill(['on_hold' => true, 'hold_reason' => 'Address issue'])->save();

        $page->callAction(TestAction::make('viewSelected')->table()->bulk())
            ->assertNotified('No Pack Slips To Print')
            ->assertNotNotified('Pack Slips Opened in a New Tab');
    });

    it('counts held and gated orders left off a tab, but not one in an in-progress pick batch', function (): void {
        turnOnValidationGate();
        floorShipment();
        Shipment::factory()->held()->count(2)->create();
        Shipment::factory()->awaitingValidation()->create();
        $batched = Shipment::factory()->held()->create();
        PickBatchShipment::factory()->create(['pick_batch_id' => PickBatch::factory()->create()->id, 'shipment_id' => $batched->id]);

        $counts = app(PackSlipQueue::class)->leftOffForHolds();

        expect($counts->held)->toBe(2)
            ->and($counts->awaitingValidation)->toBe(1)
            ->and(app(PackSlipQueue::class)->leftOffForHolds(tab: PackSlipQueueTab::Printed)->isEmpty())->toBeTrue();
    });

    it('shows the left-off notice on Print Pack Slips, linking to every held order', function (): void {
        Livewire::actingAs(User::factory()->create(['role' => Role::Manager]));
        floorShipment();
        Shipment::factory()->held()->count(2)->create();

        Livewire::test(PrintPackSlips::class)
            ->assertSeeText('2 orders in this wave are on hold, so they were left off.')
            ->assertSeeHtml(e(ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_HELD)))
            ->assertDontSeeText('awaiting address validation');
    });
});
