<?php

use App\DataTransferObjects\OpenShipmentsBreakdownRow;
use App\Enums\Role;
use App\Enums\ShipmentGrouping;
use App\Enums\ShipmentStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Widgets\OpenShipmentsBreakdownWidget;
use App\Models\Client;
use App\Models\Shipment;
use App\Models\User;
use App\Services\OpenShipmentsBreakdown;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(SettingsService::class)->clearCache();
    Cache::flush();
});

afterEach(function (): void {
    config()->set('features.multi_client_enabled', false);
    app(SettingsService::class)->clearCache();
});

it('omits the Client grouping when multi_client_enabled is false', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    $instance = Livewire::test(OpenShipmentsBreakdownWidget::class)->instance();
    assert($instance instanceof OpenShipmentsBreakdownWidget);

    expect($instance->availableGroupings())->not->toContain(ShipmentGrouping::Client);
});

it('offers the Client grouping to every role when multi_client_enabled is true', function (Role $role): void {
    config()->set('features.multi_client_enabled', true);

    $this->actingAs(User::factory()->create(['role' => $role]));

    $instance = Livewire::test(OpenShipmentsBreakdownWidget::class)->instance();
    assert($instance instanceof OpenShipmentsBreakdownWidget);

    expect($instance->availableGroupings())->toContain(ShipmentGrouping::Client);
})->with([Role::Packer, Role::Manager, Role::Admin]);

it('shows client names and open shipment counts', function (): void {
    config()->set('features.multi_client_enabled', true);

    $clientA = Client::factory()->create(['name' => 'Acme Corp', 'active' => true]);
    $clientB = Client::factory()->create(['name' => 'Beta LLC', 'active' => true]);

    Shipment::factory()->count(3)->create(['client_id' => $clientA->id, 'status' => ShipmentStatus::Open]);
    Shipment::factory()->count(1)->create(['client_id' => $clientA->id, 'status' => ShipmentStatus::Shipped]);
    Shipment::factory()->count(2)->create(['client_id' => $clientB->id, 'status' => ShipmentStatus::Open]);

    $this->actingAs(User::factory()->create(['role' => Role::Packer]));

    $rows = collect(app(OpenShipmentsBreakdown::class)->rows(ShipmentGrouping::Client))
        ->mapWithKeys(fn (OpenShipmentsBreakdownRow $row): array => [$row->name => $row->open])
        ->all();

    expect($rows)->toBe(['Acme Corp' => 3, 'Beta LLC' => 2]);

    Livewire::test(OpenShipmentsBreakdownWidget::class, ['grouping' => ShipmentGrouping::Client->value])
        ->assertSeeInOrder(['Acme Corp', ShipmentResource::openShipmentsUrl(clientId: $clientA->id), 'Beta LLC', ShipmentResource::openShipmentsUrl(clientId: $clientB->id)]);
});

it('lists an inactive client that still has open shipments, marked inactive', function (): void {
    config()->set('features.multi_client_enabled', true);

    $active = Client::factory()->create(['name' => 'Active Co', 'active' => true]);
    $inactive = Client::factory()->create(['name' => 'Retired Co', 'active' => false]);
    Client::factory()->create(['name' => 'Gone Co', 'active' => false]);

    Shipment::factory()->create(['client_id' => $active->id]);
    Shipment::factory()->create(['client_id' => $inactive->id]);

    Livewire::actingAs(User::factory()->create(['role' => Role::Packer]))
        ->test(OpenShipmentsBreakdownWidget::class, ['grouping' => ShipmentGrouping::Client->value])
        ->assertSee('Active Co')
        ->assertSee('Retired Co (inactive)')
        ->assertDontSee('Gone Co');
});

it('leaves out clients with no open shipments', function (): void {
    config()->set('features.multi_client_enabled', true);

    $client = Client::factory()->create(['name' => 'Empty Client', 'active' => true]);
    Shipment::factory()->create(['client_id' => $client->id, 'status' => ShipmentStatus::Shipped]);

    Livewire::actingAs(User::factory()->create(['role' => Role::Packer]))
        ->test(OpenShipmentsBreakdownWidget::class, ['grouping' => ShipmentGrouping::Client->value])
        ->assertDontSee('Empty Client');
});

it('links the client name to its edit page only for those who may edit it', function (Role $role): void {
    config()->set('features.multi_client_enabled', true);

    $client = Client::factory()->create(['name' => 'Acme Corp']);
    Shipment::factory()->create(['client_id' => $client->id]);
    $editUrl = ClientResource::getUrl('edit', ['record' => $client]);

    $component = Livewire::actingAs(User::factory()->create(['role' => $role]))
        ->test(OpenShipmentsBreakdownWidget::class, ['grouping' => ShipmentGrouping::Client->value])
        ->assertSee('Acme Corp');

    $role === Role::Admin ? $component->assertSee($editUrl) : $component->assertDontSee($editUrl);
})->with([Role::Packer, Role::Manager, Role::Admin]);
