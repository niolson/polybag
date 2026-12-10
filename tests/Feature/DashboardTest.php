<?php

use App\Enums\Role;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AnalyticsStatsOverview;
use App\Filament\Widgets\CarrierBreakdownChart;
use App\Filament\Widgets\CostPerPackageTrend;
use App\Filament\Widgets\ExceptionsWidget;
use App\Filament\Widgets\OpenShipmentsBreakdownWidget;
use App\Filament\Widgets\ShippedShipmentsChart;
use App\Filament\Widgets\StatsOverview;
use App\Models\DailyShippingStat;
use App\Models\Location;
use App\Models\User;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

it('defaults to Operations for Managers and switches to Analytics on demand', function (): void {
    $manager = User::factory()->manager()->create();

    $component = Livewire::actingAs($manager)
        ->test(Dashboard::class)
        ->assertSee('Operations')
        ->assertSee('Analytics')
        ->assertDontSee('Database Health');

    $dashboard = $component->instance();
    assert($dashboard instanceof Dashboard);

    expect($dashboard->resolvedTab())->toBe(Dashboard::TAB_OPERATIONS)
        ->and($dashboard->getWidgets())->toContain(
            StatsOverview::class,
            ExceptionsWidget::class,
            OpenShipmentsBreakdownWidget::class,
        )
        ->and($dashboard->getWidgets())->not->toContain(
            AnalyticsStatsOverview::class,
            CostPerPackageTrend::class,
        );

    $component->call('setTab', Dashboard::TAB_ANALYTICS);

    $analyticsDashboard = $component->instance();
    assert($analyticsDashboard instanceof Dashboard);

    expect($analyticsDashboard->resolvedTab())->toBe(Dashboard::TAB_ANALYTICS)
        ->and($analyticsDashboard->getWidgets())->toContain(
            AnalyticsStatsOverview::class,
            CostPerPackageTrend::class,
        );
});

it('hides the Analytics tab from Packers and falls back to Operations if requested by URL', function (): void {
    $packer = User::factory()->create(['role' => Role::Packer]);

    $component = Livewire::actingAs($packer)
        ->withQueryParams(['tab' => Dashboard::TAB_ANALYTICS])
        ->test(Dashboard::class)
        ->assertDontSee('Analytics');

    $dashboard = $component->instance();
    assert($dashboard instanceof Dashboard);

    expect($dashboard->resolvedTab())->toBe(Dashboard::TAB_OPERATIONS)
        ->and($dashboard->getWidgets())->toContain(
            StatsOverview::class,
            ExceptionsWidget::class,
            OpenShipmentsBreakdownWidget::class,
        );
});

it('shows a cost spike badge on the Analytics tab only when average package cost spikes', function (): void {
    $manager = User::factory()->manager()->create();

    Livewire::actingAs($manager)
        ->test(Dashboard::class)
        ->assertDontSee('% cost');

    $today = now(Location::timezone())->startOfDay();
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(15)->toDateString(),
        'package_count' => 25,
        'costed_package_count' => 25,
        'total_cost' => '250.00',
        'total_weight' => '25.00',
    ]);
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(2)->toDateString(),
        'package_count' => 12,
        'costed_package_count' => 12,
        'total_cost' => '168.00', // $14.00 vs $10.00 (+40%)
        'total_weight' => '12.00',
    ]);
    Cache::flush();

    Livewire::actingAs($manager)
        ->test(Dashboard::class)
        ->assertSee('+40% cost');
});

it('hides Carrier Breakdown on Analytics when only one carrier was used in the last 30 days', function (): void {
    $manager = User::factory()->manager()->create();
    $today = now(Location::timezone())->startOfDay();

    DailyShippingStat::create([
        'date' => $today->copy()->subDay()->toDateString(),
        'carrier' => 'USPS',
        'package_count' => 10,
        'costed_package_count' => 10,
        'total_cost' => '80.00',
        'total_weight' => '10.00',
    ]);

    $single = Livewire::actingAs($manager)
        ->test(Dashboard::class)
        ->call('setTab', Dashboard::TAB_ANALYTICS);

    $singleDashboard = $single->instance();
    assert($singleDashboard instanceof Dashboard);

    $singleWidgets = $singleDashboard->getWidgets();
    expect($singleWidgets)->not->toContain(CarrierBreakdownChart::class);

    $shippedConfig = collect($singleWidgets)->first(fn ($widget): bool => $widget instanceof WidgetConfiguration && $widget->widget === ShippedShipmentsChart::class);
    expect($shippedConfig)->not->toBeNull()
        ->and($shippedConfig->getProperties()['fullWidth'] ?? false)->toBeTrue();

    // Once a second carrier ships, Carrier Breakdown appears alongside Packages Shipped.
    DailyShippingStat::create([
        'date' => $today->copy()->subDay()->toDateString(),
        'carrier' => 'UPS',
        'package_count' => 5,
        'costed_package_count' => 5,
        'total_cost' => '60.00',
        'total_weight' => '5.00',
    ]);
    Cache::flush();

    $multi = Livewire::actingAs($manager)
        ->test(Dashboard::class)
        ->call('setTab', Dashboard::TAB_ANALYTICS);

    $multiDashboard = $multi->instance();
    assert($multiDashboard instanceof Dashboard);

    expect($multiDashboard->getWidgets())->toContain(
        ShippedShipmentsChart::class,
        CarrierBreakdownChart::class,
    );
});
