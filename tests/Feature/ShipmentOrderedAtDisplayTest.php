<?php

use App\Filament\Resources\ShipmentResource\Pages\ViewShipment;
use App\Models\Location;
use App\Models\Shipment;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('shows when the order was placed in the warehouse timezone', function (): void {
    Location::factory()->create(['is_default' => true, 'timezone' => 'America/Los_Angeles']);
    Location::clearDefaultCache();
    $shipment = Shipment::factory()->create(['ordered_at' => '2026-11-28 02:30:00']);

    Livewire::test(ViewShipment::class, ['record' => $shipment->id])
        ->assertSee('Ordered')
        ->assertSee('Nov 27, 2026 6:30 PM');
});
