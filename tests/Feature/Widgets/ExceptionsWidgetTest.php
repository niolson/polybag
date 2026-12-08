<?php

use App\Enums\Deliverability;
use App\Enums\LabelBatchItemStatus;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Enums\ShipmentGrouping;
use App\Enums\ShipmentStatus;
use App\Enums\TrackingStatus;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Widgets\CarrierBreakdownChart;
use App\Filament\Widgets\CostPerPackageTrend;
use App\Filament\Widgets\DatabaseHealthWidget;
use App\Filament\Widgets\ExceptionsWidget;
use App\Filament\Widgets\OpenShipmentsByChannelWidget;
use App\Filament\Widgets\OpenShipmentsByShippingMethodWidget;
use App\Filament\Widgets\OpenShipmentsPerClientWidget;
use App\Filament\Widgets\ShippedShipmentsChart;
use App\Filament\Widgets\StatsOverview;
use App\Listeners\InvalidateDashboardCache;
use App\Models\LabelBatchItem;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

use function Livewire\invade;

uses(RefreshDatabase::class);

it('shows undeliverable shipments count', function (): void {
    Shipment::factory()->count(2)->create([
        'status' => ShipmentStatus::Open,
        'deliverability' => Deliverability::No,
    ]);

    // Only positive evidence an address is wrong is an exception.
    foreach ([Deliverability::Yes, Deliverability::Verified, Deliverability::Partial, Deliverability::Unverified] as $deliverability) {
        Shipment::factory()->create([
            'status' => ShipmentStatus::Open,
            'deliverability' => $deliverability,
        ]);
    }

    $user = User::factory()->manager()->create();

    $component = Livewire::actingAs($user)
        ->test(ExceptionsWidget::class)
        ->assertSee('Undeliverable Shipments')
        ->assertSee('2');

    expect(invade($component->instance())->queryCounts()['undeliverable'])->toBe(2);
});

it('shows failed batch items count', function (): void {
    LabelBatchItem::factory()->count(3)->create([
        'status' => LabelBatchItemStatus::Failed,
        'created_at' => now(),
    ]);
    // Old failure - should not count
    LabelBatchItem::factory()->create([
        'status' => LabelBatchItemStatus::Failed,
        'created_at' => now()->subDays(10),
    ]);

    $user = User::factory()->manager()->create();

    Livewire::actingAs($user)
        ->test(ExceptionsWidget::class)
        ->assertSee('Failed Batch Items')
        ->assertSee('3');
});

it('shows unmapped shipping references count', function (): void {
    Shipment::factory()->count(2)->create([
        'status' => ShipmentStatus::Open,
        'shipping_method_reference' => 'UNKNOWN_METHOD',
        'shipping_method_id' => null,
    ]);

    $user = User::factory()->manager()->create();

    Livewire::actingAs($user)
        ->test(ExceptionsWidget::class)
        ->assertSee('Unmapped Shipping References');
});

it('renders when an entry cached before the shipping method count still exists', function (): void {
    // The shape cached under the old key, before `needs_shipping_method`.
    Cache::put('widget:exceptions', [
        'undeliverable' => 0,
        'failed_batch_items' => 0,
        'unmapped_references' => 0,
        'tracking_exceptions' => 0,
        'stuck_pre_transit' => 0,
    ], 300);
    Shipment::factory()->withoutShippingMethod()->create();

    Livewire::actingAs(User::factory()->manager()->create())
        ->test(ExceptionsWidget::class)
        ->assertSee('Needs Shipping Method');
});

it('links each count to a list filtered to what it counts', function (): void {
    Livewire::actingAs(User::factory()->manager()->create())
        ->test(ExceptionsWidget::class)
        ->assertSee(ShipmentResource::getUrl('index').'?status_tab='.ShipmentStatus::Open->value.'&deliverability_tab='.Deliverability::No->value)
        ->assertSee(PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::Exception->value)
        ->assertSee(PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::PreTransit->value);
});

it('is cleared by the dashboard cache invalidation, under the key it caches by', function (): void {
    Cache::flush();

    Livewire::actingAs(User::factory()->manager()->create())->test(ExceptionsWidget::class);

    expect(Cache::has(ExceptionsWidget::CACHE_KEY))->toBeTrue();

    InvalidateDashboardCache::invalidateAll();

    expect(Cache::has(ExceptionsWidget::CACHE_KEY))->toBeFalse();
});

it('counts unmapped references the way the Map Shipping Refs page lists them', function (): void {
    // Open or closed, any age, one row per (reference, client); an alias removes it.
    Shipment::factory()->count(2)->create(['status' => ShipmentStatus::Open, 'shipping_method_reference' => 'A', 'shipping_method_id' => null]);
    Shipment::factory()->create(['status' => ShipmentStatus::Shipped, 'shipping_method_reference' => 'B', 'shipping_method_id' => null, 'created_at' => now()->subDays(200)]);

    expect(UnmappedShippingReferences::unmappedCount())->toBe(2);

    Livewire::actingAs(User::factory()->manager()->create())
        ->test(ExceptionsWidget::class)
        ->assertSeeInOrder(['Unmapped Shipping References', '2']);
});

it('puts the exceptions between the stats and the charts', function (): void {
    $sorts = fn (string $class): int => (new ReflectionClass($class))->getStaticPropertyValue('sort');

    expect($sorts(StatsOverview::class))->toBeLessThan($sorts(ExceptionsWidget::class))
        ->and($sorts(ExceptionsWidget::class))->toBeLessThan($sorts(ShippedShipmentsChart::class))
        ->and($sorts(ShippedShipmentsChart::class))->toBeLessThan($sorts(CarrierBreakdownChart::class))
        ->and($sorts(CarrierBreakdownChart::class))->toBeLessThan($sorts(CostPerPackageTrend::class))
        ->and($sorts(CostPerPackageTrend::class))->toBeLessThan($sorts(DatabaseHealthWidget::class));
});

it('shows Packers only the open-shipment cards, and Managers every card', function (Role $role): void {
    $cards = ['Past Ship-By', 'Undeliverable Shipments', 'Needs Shipping Method'];
    $managerCards = ['Failed Batch Items', 'Tracking Exceptions', 'Stuck Pre-Transit', 'Unfinished Label Purchases', 'Unmapped Shipping References'];

    $component = Livewire::actingAs(User::factory()->create(['role' => $role]))
        ->test(ExceptionsWidget::class)
        ->assertSee($cards);

    foreach ($managerCards as $card) {
        $role === Role::Packer ? $component->assertDontSee($card) : $component->assertSee($card);
    }
})->with([Role::Packer, Role::Manager, Role::Admin]);

it('counts every open undeliverable Shipment, however old, as its link lists them', function (): void {
    $old = Shipment::factory()->create(['status' => ShipmentStatus::Open, 'deliverability' => Deliverability::No, 'created_at' => now()->subDays(200)]);
    $recent = Shipment::factory()->create(['status' => ShipmentStatus::Open, 'deliverability' => Deliverability::No]);
    Shipment::factory()->create(['status' => ShipmentStatus::Shipped, 'deliverability' => Deliverability::No]);
    Shipment::factory()->create(['status' => ShipmentStatus::Open, 'deliverability' => Deliverability::Yes]);

    $url = ShipmentResource::openShipmentsUrl(deliverability: Deliverability::No);
    $component = Livewire::actingAs(User::factory()->create(['role' => Role::Packer]))
        ->test(ExceptionsWidget::class)
        ->assertSee($url);

    expect(invade($component->instance())->queryCounts()['undeliverable'])->toBe(2);

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)
        ->test(ListShipments::class)
        ->assertCanSeeTableRecords([$old, $recent])
        ->assertCountTableRecords(2);
});

it('clears every cache entry the Dashboard writes when shipping data changes', function (): void {
    config()->set('features.multi_client_enabled', true);
    Cache::flush();
    $written = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
        $written[] = $event->key;
    });
    Shipment::factory()->create();

    $widgets = [StatsOverview::class, ExceptionsWidget::class, ShippedShipmentsChart::class, CarrierBreakdownChart::class, CostPerPackageTrend::class, OpenShipmentsByChannelWidget::class, OpenShipmentsByShippingMethodWidget::class, OpenShipmentsPerClientWidget::class];

    foreach ([Role::Packer, Role::Admin] as $role) {
        $user = User::factory()->create(['role' => $role]);

        foreach ($widgets as $widget) {
            $this->actingAs($user);

            if ($widget::canView()) {
                Livewire::actingAs($user)->test($widget);
            }
        }
    }

    // Database health is about the database, not shipping data, and keeps its hour.
    $dashboard = array_values(array_unique(array_filter($written, fn (string $key): bool => str_starts_with($key, 'widget:') && $key !== 'widget:database_health')));

    expect($dashboard)->toContain(StatsOverview::CACHE_KEY, StatsOverview::PACKER_CACHE_KEY, ExceptionsWidget::CACHE_KEY, CostPerPackageTrend::CACHE_KEY, ShipmentGrouping::Channel->cacheKey());

    InvalidateDashboardCache::invalidateAll();

    foreach ($dashboard as $key) {
        expect(Cache::has($key))->toBeFalse("{$key} survived invalidation");
    }
});
