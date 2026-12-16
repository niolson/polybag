<?php

use App\Enums\PackageStatus;
use App\Enums\PickBatchStatus;
use App\Enums\PickingStatus;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentStatus;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\PickBatches\PickBatchResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Widgets\StatsOverview;
use App\Models\DailyShippingStat;
use App\Models\Location;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\PickBatch;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('shows pending shipments count', function (): void {
    Shipment::factory()->count(3)->create(['status' => ShipmentStatus::Open]);
    Shipment::factory()->count(2)->create(['status' => ShipmentStatus::Shipped]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(StatsOverview::class)
        ->assertSee('Open Shipments')
        ->assertSee('3');
});

it('shows shipped today count', function (): void {
    Package::factory()->shipped()->count(2)->create(['shipped_at' => now()]);
    Package::factory()->shipped()->create(['shipped_at' => now()->subDay()]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(StatsOverview::class)
        ->assertSee('Shipped Today')
        ->assertSee('2');
});

it('shows shipped last 7 and 30 days counts on operations', function (): void {
    Package::factory()->shipped()->count(2)->create(['shipped_at' => now()]);

    $user = User::factory()->manager()->create();

    Livewire::actingAs($user)
        ->test(StatsOverview::class)
        ->assertSee('Shipped Last 7 Days')
        ->assertSee('Shipped Last 30 Days')
        ->assertDontSee('Shipping Cost This Week');
});

it('totals the last 7 and 30 days from the daily counts, today included', function (): void {
    $today = now(Location::timezone())->startOfDay();

    foreach ([[0, 3], [6, 4], [7, 5], [29, 6], [30, 100]] as [$daysAgo, $count]) {
        DailyShippingStat::create([
            'date' => $today->copy()->subDays($daysAgo)->toDateString(),
            'package_count' => $count,
            'costed_package_count' => $count,
            'total_cost' => 0,
            'total_weight' => 0,
        ]);
    }

    Cache::flush();

    $stats = (fn (): array => $this->getStats())->call(new StatsOverview);
    $values = collect($stats)->mapWithKeys(fn ($stat): array => [$stat->getLabel() => $stat->getValue()]);

    expect($values['Shipped Today'])->toBe('3')
        ->and($values['Shipped Last 7 Days'])->toBe('7')
        ->and($values['Shipped Last 30 Days'])->toBe('18');
});

it('compares the last 7 and 30 days with the period before', function (): void {
    $today = now(Location::timezone())->startOfDay();

    foreach ([[0, 6], [8, 4], [40, 2]] as [$daysAgo, $count]) {
        DailyShippingStat::create([
            'date' => $today->copy()->subDays($daysAgo)->toDateString(),
            'package_count' => $count,
            'costed_package_count' => $count,
            'total_cost' => 0,
            'total_weight' => 0,
        ]);
    }

    Cache::flush();

    $stats = (fn (): array => $this->getStats())->call(new StatsOverview);
    $descriptions = collect($stats)->mapWithKeys(fn ($stat): array => [$stat->getLabel() => $stat->getDescription()]);

    // 7 days: 6 against 4; 30 days: 10 against 2.
    expect($descriptions['Shipped Last 7 Days'])->toBe('50.0% increase on the previous 7 days')
        ->and($descriptions['Shipped Last 30 Days'])->toBe('400.0% increase on the previous 30 days');
});

it('gives no percentage when nothing shipped in the period before', function (): void {
    DailyShippingStat::create([
        'date' => now(Location::timezone())->toDateString(),
        'package_count' => 3,
        'costed_package_count' => 3,
        'total_cost' => 0,
        'total_weight' => 0,
    ]);

    Cache::flush();

    $stats = (fn (): array => $this->getStats())->call(new StatsOverview);

    expect(collect($stats)->first(fn ($stat): bool => $stat->getLabel() === 'Shipped Last 7 Days')->getDescription())
        ->toBe('Nothing shipped in the previous 7 days');
});

it('says up from the earlier count rather than a percentage against almost nothing', function (): void {
    $today = now(Location::timezone())->startOfDay();

    // 30 days: 594 against 1, which would read "59,300.0% increase".
    foreach ([[0, 594], [40, 1]] as [$daysAgo, $count]) {
        DailyShippingStat::create([
            'date' => $today->copy()->subDays($daysAgo)->toDateString(),
            'package_count' => $count,
            'costed_package_count' => $count,
            'total_cost' => 0,
            'total_weight' => 0,
        ]);
    }

    Cache::flush();

    $stats = (fn (): array => $this->getStats())->call(new StatsOverview);
    $stat = collect($stats)->first(fn ($stat): bool => $stat->getLabel() === 'Shipped Last 30 Days');

    expect($stat->getDescription())->toBe('Up from 1 in the previous 30 days')
        ->and($stat->getDescriptionIcon())->toBeNull();
});

it('shows packer workflow cards with Due to Ship and Pack Slips to Print when open shipments have ship-by dates', function (): void {
    app(SettingsService::class)->set('picking_enabled', false, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', true, 'boolean');

    $today = now(Location::timezone())->toDateString();
    $yesterday = now(Location::timezone())->subDay()->toDateString();
    $tomorrow = now(Location::timezone())->addDay()->toDateString();

    Shipment::factory()->create(['status' => ShipmentStatus::Open, 'ship_by' => $yesterday]);
    Shipment::factory()->count(2)->create(['status' => ShipmentStatus::Open, 'ship_by' => $today]);
    Shipment::factory()->create(['status' => ShipmentStatus::Open, 'ship_by' => $tomorrow]);
    Shipment::factory()->create(['status' => ShipmentStatus::Shipped, 'ship_by' => $today]);

    Cache::flush();

    $packer = User::factory()->create(['role' => Role::Packer]);
    $this->actingAs($packer);

    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());

    expect($stats->keys()->all())->toBe([
        'Open Shipments',
        'Due to Ship',
        'Pack Slips to Print',
        'Shipped by You Today',
    ])
        ->and($stats['Open Shipments']->getValue())->toBe('4')
        ->and($stats['Due to Ship']->getValue())->toBe('3')
        ->and($stats['Due to Ship']->getDescription())->toBe('1 past ship-by · 2 due today')
        ->and($stats['Due to Ship']->getColor())->toBe('danger')
        ->and($stats['Due to Ship']->getUrl())->toBe(ShipmentResource::openShipmentsUrl(shipByDue: ShipByDue::TodayOrOverdue))
        ->and($stats['Pack Slips to Print']->getValue())->toBe('4')
        ->and($stats['Pack Slips to Print']->getUrl())->toBe(PrintPackSlips::getUrl())
        ->and($stats['Shipped by You Today']->getValue())->toBe('0')
        ->and($stats['Shipped by You Today']->getDescription())->toBe('None shipped yet today');
});

it('hides Due to Ship when no open shipments have a ship-by date', function (): void {
    app(SettingsService::class)->set('picking_enabled', false, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', true, 'boolean');

    Shipment::factory()->count(3)->create(['status' => ShipmentStatus::Open, 'ship_by' => null]);

    Cache::flush();

    $packer = User::factory()->create(['role' => Role::Packer]);
    $this->actingAs($packer);

    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());

    expect($stats->keys()->all())->toBe([
        'Open Shipments',
        'Pack Slips to Print',
        'Shipped by You Today',
    ]);
});

it('describes Due to Ship accurately when only overdue, only today, or only future ship-by dates exist', function (): void {
    app(SettingsService::class)->set('picking_enabled', false, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', false, 'boolean');

    $packer = User::factory()->create(['role' => Role::Packer]);
    $this->actingAs($packer);

    $today = now(Location::timezone())->toDateString();
    $yesterday = now(Location::timezone())->subDay()->toDateString();
    $tomorrow = now(Location::timezone())->addDay()->toDateString();

    // Overdue only
    $overdue = Shipment::factory()->count(2)->create(['status' => ShipmentStatus::Open, 'ship_by' => $yesterday]);
    Cache::flush();
    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());
    expect($stats['Due to Ship']->getValue())->toBe('2')
        ->and($stats['Due to Ship']->getDescription())->toBe('2 past ship-by')
        ->and($stats['Due to Ship']->getColor())->toBe('danger');

    // Today only
    $overdue->each->delete();
    $dueToday = Shipment::factory()->create(['status' => ShipmentStatus::Open, 'ship_by' => $today]);
    Cache::flush();
    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());
    expect($stats['Due to Ship']->getValue())->toBe('1')
        ->and($stats['Due to Ship']->getDescription())->toBe('Due to ship today')
        ->and($stats['Due to Ship']->getColor())->toBe('warning');

    // Future ship-by only
    $dueToday->delete();
    Shipment::factory()->create(['status' => ShipmentStatus::Open, 'ship_by' => $tomorrow]);
    Cache::flush();
    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());
    expect($stats['Due to Ship']->getValue())->toBe('0')
        ->and($stats['Due to Ship']->getDescription())->toBe('None due today')
        ->and($stats['Due to Ship']->getColor())->toBe('success');
});

it('shows Pick Batches instead of Pack Slips to Print for packers when picking is enabled', function (): void {
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', true, 'boolean');

    Shipment::factory()->count(2)->create([
        'status' => ShipmentStatus::Open,
        'picking_status' => PickingStatus::Picked,
        'ship_by' => null,
    ]);
    Shipment::factory()->count(3)->create([
        'status' => ShipmentStatus::Open,
        'picking_status' => PickingStatus::Pending,
        'ship_by' => null,
    ]);
    Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'picking_status' => PickingStatus::Batched,
        'ship_by' => null,
    ]);

    PickBatch::factory()->count(2)->create(['status' => PickBatchStatus::InProgress]);
    PickBatch::factory()->completed()->create();

    Cache::flush();

    $packer = User::factory()->create(['role' => Role::Packer]);
    $this->actingAs($packer);

    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());

    expect($stats->keys()->all())->toBe([
        'Open Shipments',
        'Pick Batches',
        'Shipped by You Today',
    ])
        ->and($stats['Pick Batches']->getValue())->toBe('2')
        ->and($stats['Pick Batches']->getDescription())->toBe('2 orders picked · 3 waiting to batch')
        ->and($stats['Pick Batches']->getUrl())->toBe(PickBatchResource::getUrl('index'));
});

it('uses a two-column row when neither pre-pack queue nor ship-by dates apply', function (): void {
    app(SettingsService::class)->set('picking_enabled', false, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', false, 'boolean');

    Cache::flush();

    $packer = User::factory()->create(['role' => Role::Packer]);
    $this->actingAs($packer);

    $widget = new StatsOverview;
    $stats = collect((fn (): array => $this->getStats())->call($widget))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());
    $columns = (fn (): int|array|null => $this->getColumns())->call($widget);

    expect($stats->keys()->all())->toBe([
        'Open Shipments',
        'Shipped by You Today',
    ])
        ->and($columns)->toBe(['@xl' => 2, '!@lg' => 2]);
});

it('counts only the current packer packages shipped today with item and distinct SKU totals', function (): void {
    $packer = User::factory()->create(['role' => Role::Packer]);
    $otherPacker = User::factory()->create(['role' => Role::Packer]);

    $skuA = Product::factory()->create();
    $skuB = Product::factory()->create();
    $skuC = Product::factory()->create();

    // Two packages shipped today by this packer, including one with tomorrow's carrier ship_date (post-cutoff).
    $pkg1 = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $packer->id,
        'shipped_at' => now(),
        'ship_date' => now(Location::timezone())->toDateString(),
    ]);
    PackageItem::factory()->create(['package_id' => $pkg1->id, 'product_id' => $skuA->id, 'quantity' => 2]);
    PackageItem::factory()->create(['package_id' => $pkg1->id, 'product_id' => $skuB->id, 'quantity' => 1]);

    $pkg2 = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $packer->id,
        'shipped_at' => now(),
        'ship_date' => now(Location::timezone())->addDay()->toDateString(),
    ]);
    PackageItem::factory()->create(['package_id' => $pkg2->id, 'product_id' => $skuA->id, 'quantity' => 3]);
    PackageItem::factory()->create(['package_id' => $pkg2->id, 'product_id' => $skuC->id, 'quantity' => 1]);

    // Excluded: another user today, this user yesterday, and an unshipped draft.
    $otherPkg = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $otherPacker->id,
        'shipped_at' => now(),
    ]);
    PackageItem::factory()->create(['package_id' => $otherPkg->id, 'product_id' => $skuA->id, 'quantity' => 10]);

    Package::factory()->shipped()->create([
        'shipped_by_user_id' => $packer->id,
        'shipped_at' => now()->subDay(),
    ]);
    Package::factory()->create([
        'status' => PackageStatus::Unshipped,
        'shipped_by_user_id' => $packer->id,
        'shipped_at' => now(),
    ]);

    Cache::flush();
    $this->actingAs($packer);

    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());

    expect($stats['Shipped by You Today']->getValue())->toBe('2')
        ->and($stats['Shipped by You Today']->getDescription())->toBe('7 items · 3 SKUs');
});

it('falls back cleanly when the current packer shipped packages without recorded items', function (): void {
    $packer = User::factory()->create(['role' => Role::Packer]);

    Package::factory()->shipped()->create([
        'shipped_by_user_id' => $packer->id,
        'shipped_at' => now(),
    ]);

    Cache::flush();
    $this->actingAs($packer);

    $stats = collect((fn (): array => $this->getStats())->call(new StatsOverview))
        ->keyBy(fn ($stat): string => (string) $stat->getLabel());

    expect($stats['Shipped by You Today']->getValue())->toBe('1')
        ->and($stats['Shipped by You Today']->getDescription())->toBe('Packages shipped today');
});
