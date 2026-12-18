<?php

use App\Enums\Deliverability;
use App\Enums\LabelBatchItemStatus;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Enums\ShipmentGrouping;
use App\Enums\ShipmentStatus;
use App\Enums\TrackingStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Widgets\AnalyticsStatsOverview;
use App\Filament\Widgets\CarrierBreakdownChart;
use App\Filament\Widgets\CostPerPackageTrend;
use App\Filament\Widgets\ExceptionsWidget;
use App\Filament\Widgets\OpenShipmentsBreakdownWidget;
use App\Filament\Widgets\ShippedShipmentsChart;
use App\Filament\Widgets\StatsOverview;
use App\Listeners\InvalidateDashboardCache;
use App\Models\DailyShippingStat;
use App\Models\LabelBatchItem;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShippingCostSpikeDetector;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

use function Livewire\invade;

uses(RefreshDatabase::class);

it('shows a compact all-clear state when there are no exceptions', function (): void {
    $user = User::factory()->manager()->create();

    Livewire::actingAs($user)
        ->test(ExceptionsWidget::class)
        ->assertSee('All clear')
        ->assertDontSee('Needs Attention')
        ->assertDontSee('Undeliverable Shipments')
        ->call('toggleClear')
        ->assertSee('Undeliverable Shipments');
});

it('shows only active exceptions by default and hides zero-count checks until expanded', function (): void {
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
        ->assertSee('Needs Attention')
        ->assertSee('Undeliverable Shipments')
        ->assertSee('2')
        ->assertDontSee('Failed Batch Items')
        ->assertSee('8 other checks clear')
        ->call('toggleClear')
        ->assertSee('Failed Batch Items');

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
    Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'deliverability' => Deliverability::No,
    ]);
    Package::factory()->shipped()->create([
        'tracking_status' => TrackingStatus::Exception,
    ]);
    Package::factory()->shipped()->create([
        'tracking_status' => TrackingStatus::PreTransit,
        'shipped_at' => now()->subHours(72),
    ]);

    Livewire::actingAs(User::factory()->manager()->create())
        ->test(ExceptionsWidget::class)
        ->assertSee(ShipmentResource::openShipmentsUrl(deliverability: Deliverability::No))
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

it('shows Packers only the open-shipment checks, and Managers every check', function (Role $role): void {
    $cards = ['Past Ship-By', 'Undeliverable Shipments', 'Needs Shipping Method', 'On Hold'];
    $managerCards = ['Failed Batch Items', 'Tracking Exceptions', 'Stuck Pre-Transit', 'Unfinished Label Purchases', 'Unmapped Shipping References'];

    $component = Livewire::actingAs(User::factory()->create(['role' => $role]))
        ->test(ExceptionsWidget::class)
        ->call('toggleClear')
        ->assertSee($cards);

    foreach ($managerCards as $card) {
        $role === Role::Packer ? $component->assertDontSee($card) : $component->assertSee($card);
    }
})->with([Role::Packer, Role::Manager, Role::Admin]);

it('surfaces an average package cost spike for Managers linking to Analytics, and hides it from Packers', function (): void {
    $today = now(Location::timezone())->startOfDay();

    // Baseline (days 8..37 ago): 30 packages at $10.00 avg.
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(15)->toDateString(),
        'package_count' => 30,
        'costed_package_count' => 30,
        'total_cost' => '300.00',
        'total_weight' => '30.00',
    ]);

    // Recent (days 1..7 ago): 15 packages at $14.00 avg (+40%, +$4.00).
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(2)->toDateString(),
        'package_count' => 15,
        'costed_package_count' => 15,
        'total_cost' => '210.00',
        'total_weight' => '15.00',
    ]);

    Cache::flush();

    Livewire::actingAs(User::factory()->manager()->create())
        ->test(ExceptionsWidget::class)
        ->assertSee('Avg Package Cost Spike')
        ->assertSee('+40%')
        ->assertSee(Dashboard::getUrl(['tab' => Dashboard::TAB_ANALYTICS]));

    Livewire::actingAs(User::factory()->create(['role' => Role::Packer]))
        ->test(ExceptionsWidget::class)
        ->assertDontSee('Avg Package Cost Spike');
});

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

    $widgets = [
        StatsOverview::class,
        AnalyticsStatsOverview::class,
        ExceptionsWidget::class,
        ShippedShipmentsChart::class,
        CarrierBreakdownChart::class,
        CostPerPackageTrend::class,
        OpenShipmentsBreakdownWidget::class,
    ];

    foreach ([Role::Packer, Role::Admin] as $role) {
        $user = User::factory()->create(['role' => $role]);

        foreach ($widgets as $widget) {
            $this->actingAs($user);

            if ($widget::canView()) {
                Livewire::actingAs($user)->test($widget);
            }
        }
    }

    // Also exercise the Dashboard page's analytics carrier-count cache.
    Livewire::actingAs(User::factory()->admin()->create())
        ->test(Dashboard::class)
        ->call('setTab', Dashboard::TAB_ANALYTICS);

    $dashboard = array_values(array_unique(array_filter($written, fn (string $key): bool => str_starts_with($key, 'widget:'))));

    expect($dashboard)->toContain(
        StatsOverview::CACHE_KEY,
        StatsOverview::PACKER_CACHE_KEY,
        AnalyticsStatsOverview::CACHE_KEY,
        ExceptionsWidget::CACHE_KEY,
        CostPerPackageTrend::CACHE_KEY,
        ShippingCostSpikeDetector::CACHE_KEY,
        Dashboard::CARRIER_COUNT_CACHE_KEY,
        ShipmentGrouping::ShippingMethod->cacheKey(),
    );

    InvalidateDashboardCache::invalidateAll();

    foreach ($dashboard as $key) {
        expect(Cache::has($key))->toBeFalse("{$key} survived invalidation");
    }
});

it('counts open held Shipments on a warning card linking to the held list, and keeps them in Past Ship-By', function (): void {
    Shipment::factory()->count(2)->held()->create(['ship_by' => now()->subDays(3)]);
    // Closed Shipments keep their hold fields, but the hold is not in force.
    Shipment::factory()->held()->shipped()->create();
    Shipment::factory()->held()->cancelled()->create();

    $component = Livewire::actingAs(User::factory()->create(['role' => Role::Packer]))
        ->test(ExceptionsWidget::class);

    $component->assertSeeInOrder(['On Hold', '2'])
        ->assertSee(ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_HELD))
        ->assertDontSee('confirmed address');

    $widget = invade($component->instance());
    $counts = $widget->queryCounts();

    expect($counts['on_hold'])->toBe(2)
        ->and($counts['past_ship_by'])->toBe(2);

    $onHold = collect($widget->getItems()['active'])->firstWhere('key', 'on_hold');

    expect($onHold['severity'])->toBe('warning');
});

it('says how many held Shipments now have a confirmed address, linking to them', function (): void {
    Shipment::factory()->count(2)->held()->validated()->create();
    Shipment::factory()->held()->create(['deliverability' => Deliverability::Verified]);
    Shipment::factory()->held()->undeliverable()->create();
    Shipment::factory()->validated()->create();

    Livewire::actingAs(User::factory()->manager()->create())
        ->test(ExceptionsWidget::class)
        ->assertSee('3 now have a confirmed address')
        ->assertSee(ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_HELD, addressConfirmed: true));
});
