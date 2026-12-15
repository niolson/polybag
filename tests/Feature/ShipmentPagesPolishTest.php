<?php

use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Resources\ShipmentResource\Pages\ViewShipment;
use App\Models\Shipment;
use App\Models\User;
use Filament\Actions\EditAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('offers Pack on an open shipment, and Pack Again on a shipped one only to whoever may reship', function (ShipmentStatus $status, Role $role, ?string $label): void {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $shipment = Shipment::factory()->create(['status' => $status]);

    $page = Livewire::test(ViewShipment::class, ['record' => $shipment->id]);

    $label === null
        ? $page->assertActionHidden('pack')
        : $page->assertActionVisible('pack')->assertActionHasLabel('pack', $label);
})->with([
    'open, packer' => [ShipmentStatus::Open, Role::Packer, 'Pack'],
    'shipped, manager' => [ShipmentStatus::Shipped, Role::Manager, 'Pack Again'],
    'shipped, packer' => [ShipmentStatus::Shipped, Role::Packer, null],
    'cancelled, manager' => [ShipmentStatus::Cancelled, Role::Manager, null],
]);

it('makes Pack the only primary action in the header', function (): void {
    $shipment = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    Livewire::test(ViewShipment::class, ['record' => $shipment->id])
        ->assertActionHasColor('pack', 'primary')
        ->assertActionHasColor('validateAddress', 'gray')
        ->assertActionHasColor(EditAction::class, 'gray');
});

it('names a Title Case field in lowercase when Batch Ship refuses it', function (): void {
    $shipment = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    $page = Livewire::test(ListShipments::class)
        ->callTableBulkAction('batch-ship', [$shipment], data: ['box_size_id' => null])
        ->assertHasTableBulkActionErrors(['box_size_id']);

    expect(collect($page->errors()->all()))->toContain('The box size field is required.');
});

it('lets the status and deliverability tabs wrap rather than overflow the page', function (): void {
    Livewire::test(ListShipments::class)
        ->assertSeeHtml('fi-resource-list-tab-groups flex flex-wrap')
        ->assertDontSeeHtml('lg:flex-row lg:items-end lg:justify-center');
});
