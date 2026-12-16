<?php

use App\Enums\Role;
use App\Filament\Pages\Pack;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\PickBatches\PickBatchResource;
use App\Filament\Widgets\DeviceStatusWidget;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('renders without errors', function (): void {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(DeviceStatusWidget::class)
        ->assertStatus(200);
});

it('loads PrinterSettings with the page, not inside the lazily loaded widget', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/')
        ->assertOk()
        ->assertSee('window.PrinterSettings = (function', false);

    Livewire::test(DeviceStatusWidget::class)
        ->assertDontSee('window.PrinterSettings', false);
});

it('shows Pick batches and Scan & Pack for a packer when picking is enabled', function (): void {
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', true, 'boolean');

    $packer = User::factory()->create(['role' => Role::Packer]);

    Livewire::actingAs($packer)
        ->test(DeviceStatusWidget::class)
        ->assertSee('Pick batches')
        ->assertSee('Scan & Pack')
        ->assertSee(PickBatchResource::getUrl('index'), false)
        ->assertSee(Pack::getUrl(), false)
        ->assertDontSee('Print pack slips')
        ->assertDontSee('Start packing');
});

it('shows Print pack slips and Scan & Pack for a packer when pack slips are enabled without picking', function (): void {
    app(SettingsService::class)->set('picking_enabled', false, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', true, 'boolean');

    $packer = User::factory()->create(['role' => Role::Packer]);

    Livewire::actingAs($packer)
        ->test(DeviceStatusWidget::class)
        ->assertSee('Print pack slips')
        ->assertSee('Scan & Pack')
        ->assertSee(PrintPackSlips::getUrl(), false)
        ->assertSee(Pack::getUrl(), false)
        ->assertDontSee('Pick batches')
        ->assertDontSee('Start packing');
});

it('shows only Start packing for a packer when neither picking nor pack slips are enabled', function (): void {
    app(SettingsService::class)->set('picking_enabled', false, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', false, 'boolean');

    $packer = User::factory()->create(['role' => Role::Packer]);

    Livewire::actingAs($packer)
        ->test(DeviceStatusWidget::class)
        ->assertSee('Start packing')
        ->assertSee(Pack::getUrl(), false)
        ->assertDontSee('Pick batches')
        ->assertDontSee('Print pack slips')
        ->assertDontSee('Scan & Pack');
});

it('hides packer workflow buttons for managers and admins', function (): void {
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');

    foreach ([User::factory()->manager()->create(), User::factory()->admin()->create()] as $user) {
        Livewire::actingAs($user)
            ->test(DeviceStatusWidget::class)
            ->assertDontSee('Pick batches')
            ->assertDontSee('Scan & Pack')
            ->assertDontSee('Start packing');
    }
});
