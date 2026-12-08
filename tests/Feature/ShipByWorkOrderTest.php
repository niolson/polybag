<?php

use App\DataTransferObjects\WaveFilters;
use App\Enums\PickingStatus;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentStatus;
use App\Filament\Pages\Pack;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Widgets\ExceptionsWidget;
use App\Models\Location;
use App\Models\Shipment;
use App\Models\User;
use App\Services\PackSlips\PackSlipQueue;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Livewire\invade;

beforeEach(function (): void {
    Location::factory()->create(['is_default' => true, 'timezone' => 'America/New_York']);
    Location::clearDefaultCache();
    Cache::flush();
    $this->travelTo('2026-10-20 02:00:00 UTC'); // still Monday, Oct 19 in New York
});

afterEach(function (): void {
    app(SettingsService::class)->clearCache();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function workOrderShipment(array $attributes): Shipment
{
    return Shipment::factory()->create(['picking_status' => PickingStatus::Pending, ...$attributes]);
}

/**
 * The Pack header's ship-by badge, from its opening tag to its text, or null when there is none.
 */
function shipByBadge(Shipment $shipment): ?string
{
    $html = Livewire::test(Pack::class, ['shipment_id' => $shipment->id])->html();

    return preg_match('/<span[^>]*data-testid="ship-by"[^>]*>.*?Ship by [^<]*/s', $html, $match) === 1 ? $match[0] : null;
}

/**
 * @return list<int>
 */
function workOrderIds(): array
{
    return Shipment::query()->inWorkOrder()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
}

it('puts past ship-by first, then due today, then future and undated by order time', function (): void {
    $undatedNewer = workOrderShipment(['ship_by' => null, 'ordered_at' => now()->subHours(2)]);
    $today = workOrderShipment(['ship_by' => '2026-10-19', 'ordered_at' => now()->subHour()]);
    $pastLater = workOrderShipment(['ship_by' => '2026-10-18', 'ordered_at' => now()->subDays(9)]);
    $futureOldest = workOrderShipment(['ship_by' => '2026-10-23', 'ordered_at' => now()->subDays(6)]);
    $pastEarliest = workOrderShipment(['ship_by' => '2026-10-16', 'ordered_at' => now()->subDays(3)]);
    $undatedOlder = workOrderShipment(['ship_by' => null, 'ordered_at' => now()->subDays(4)]);
    $futureNewer = workOrderShipment(['ship_by' => '2026-10-21', 'ordered_at' => now()->subDays(2)]);

    expect(workOrderIds())->toBe([
        $pastEarliest->id,
        $pastLater->id,
        $today->id,
        $futureOldest->id,
        $undatedOlder->id,
        $futureNewer->id,
        $undatedNewer->id,
    ]);
});

it('does not let a future ship-by date jump ahead of an older undated order', function (): void {
    $future = workOrderShipment(['ship_by' => '2026-10-22', 'ordered_at' => now()->subDay()]);
    $undated = workOrderShipment(['ship_by' => null, 'ordered_at' => now()->subDays(2)]);

    expect(workOrderIds())->toBe([$undated->id, $future->id]);
});

it("orders by the channel's order time, falling back to import time", function (): void {
    $importedFirst = workOrderShipment(['created_at' => now()->subDays(5), 'ordered_at' => now()->subDay()]);
    $orderedFirst = workOrderShipment(['created_at' => now()->subDays(2), 'ordered_at' => now()->subDays(3)]);
    $noOrderTime = workOrderShipment(['created_at' => now()->subDays(2)->subHours(12), 'ordered_at' => null]);

    expect(workOrderIds())->toBe([$orderedFirst->id, $noOrderTime->id, $importedFirst->id]);
});

it('takes "today" from the default location, not UTC', function (): void {
    // At 02:00 UTC on Oct 20 it is Oct 19 in New York: Oct 19 is due, not late, and Oct 20 is not due yet.
    $dueUtcTomorrow = workOrderShipment(['ship_by' => '2026-10-20', 'ordered_at' => now()->subDays(3)]);
    $dueToday = workOrderShipment(['ship_by' => '2026-10-19', 'ordered_at' => now()->subDay()]);
    $late = workOrderShipment(['ship_by' => '2026-10-18', 'ordered_at' => now()]);
    // Ordered before Oct 20's Shipment: ahead of it only while Oct 20 is not yet "today".
    $undated = workOrderShipment(['ship_by' => null, 'ordered_at' => now()->subDays(4)]);

    expect(workOrderIds())->toBe([$late->id, $dueToday->id, $undated->id, $dueUtcTomorrow->id])
        ->and($late->shipByColor())->toBe('danger')
        ->and($dueToday->shipByColor())->toBe('warning')
        ->and($dueUtcTomorrow->shipByColor())->toBeNull();

    $this->travelTo('2026-10-20 04:00:00 UTC'); // midnight in New York

    expect(workOrderIds())->toBe([$late->id, $dueToday->id, $dueUtcTomorrow->id, $undated->id])
        ->and($dueToday->shipByColor())->toBe('danger')
        ->and($dueUtcTomorrow->shipByColor())->toBe('warning');
});

it('reads a ship-by date stored without a time, as an import writes it', function (): void {
    $undated = workOrderShipment(['ship_by' => null, 'ordered_at' => now()->subDays(5)]);
    $late = workOrderShipment(['ordered_at' => now()]);
    DB::table('shipments')->where('id', $late->id)->update(['ship_by' => '2026-10-18']);

    expect(workOrderIds())->toBe([$late->id, $undated->id]);
});

it('colors only an open Shipment with a ship-by date', function (): void {
    expect(workOrderShipment(['ship_by' => null])->shipByColor())->toBeNull()
        ->and(workOrderShipment(['ship_by' => '2026-10-10', 'status' => ShipmentStatus::Shipped])->shipByColor())->toBeNull()
        ->and(workOrderShipment(['ship_by' => '2026-10-10'])->shipByColor())->toBe('danger');
});

it('generates pick batches and queues pack slips in the same work order', function (): void {
    $undated = workOrderShipment(['ship_by' => null, 'ordered_at' => now()->subDays(4)]);
    $future = workOrderShipment(['ship_by' => '2026-10-25', 'ordered_at' => now()->subDays(3)]);
    $today = workOrderShipment(['ship_by' => '2026-10-19', 'ordered_at' => now()->subDay()]);
    $late = workOrderShipment(['ship_by' => '2026-10-17', 'ordered_at' => now()]);
    $expected = [$late->id, $today->id, $undated->id, $future->id];

    expect(app(PackSlipQueue::class)->next(10))->toBe($expected);

    $batch = app(PickBatchService::class)->autoGenerate(
        batchSize: 2,
        filters: new WaveFilters,
        user: User::factory()->create(),
    );

    expect($batch->pickBatchShipments()->orderBy('tote_code')->pluck('shipment_id')->map(fn (mixed $id): int => (int) $id)->all())
        ->toBe([$late->id, $today->id]);
});

it('shows the ship-by date on the Pack header, styled by how pressing it is', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin, 'auto_ship_enabled' => false]));

    expect(shipByBadge(workOrderShipment(['ship_by' => '2026-10-18'])))
        ->toContain('fi-color-danger')->toContain('Ship by Sun, Oct 18')
        ->and(shipByBadge(workOrderShipment(['ship_by' => '2026-10-19'])))
        ->toContain('fi-color-warning')->toContain('Ship by Mon, Oct 19')
        ->and(shipByBadge(workOrderShipment(['ship_by' => null])))->toBeNull();

    $future = shipByBadge(workOrderShipment(['ship_by' => '2026-10-24']));
    expect($future)->toContain('Ship by Sat, Oct 24');
    expect($future)->not->toContain('fi-color-danger');
    expect($future)->not->toContain('fi-color-warning');
});

it('shows Ship By and order time on Print Pack Slips, neither sortable', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Packer]));

    $orderedAt = Carbon::parse('2026-10-15 13:00:00 UTC');
    $late = workOrderShipment(['ship_by' => '2026-10-18', 'ordered_at' => $orderedAt]);
    $today = workOrderShipment(['ship_by' => '2026-10-19', 'ordered_at' => null, 'created_at' => now()->subDay()]);

    Livewire::test(PrintPackSlips::class)
        ->assertTableColumnExists('ship_by', fn (TextColumn $column): bool => ! $column->isSortable() && $column->getColor($column->getState()) === 'danger', $late)
        ->assertTableColumnExists('ship_by', fn (TextColumn $column): bool => $column->getColor($column->getState()) === 'warning', $today)
        ->assertTableColumnExists('ordered', fn (TextColumn $column): bool => ! $column->isSortable() && $column->getState()->equalTo($orderedAt), $late)
        ->assertTableColumnExists('ordered', fn (TextColumn $column): bool => $column->getState()->equalTo($today->created_at), $today);
});

it('shows Ship By on the Shipments list by default, colored for open Shipments', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    $late = workOrderShipment(['ship_by' => '2026-10-18']);
    $today = workOrderShipment(['ship_by' => '2026-10-19']);
    $future = workOrderShipment(['ship_by' => '2026-10-24']);

    Livewire::test(ListShipments::class)
        ->assertTableColumnVisible('ship_by')
        ->assertTableColumnExists('ship_by', fn (TextColumn $column): bool => $column->getColor($column->getState()) === 'danger', $late)
        ->assertTableColumnExists('ship_by', fn (TextColumn $column): bool => $column->getColor($column->getState()) === 'warning', $today)
        ->assertTableColumnExists('ship_by', fn (TextColumn $column): bool => $column->getColor($column->getState()) === null, $future);
});

it('counts past ship-by Shipments as the list filter does, and links to that filter', function (): void {
    $user = User::factory()->manager()->create();
    $late = workOrderShipment(['ship_by' => '2026-10-18']);
    $alsoLate = workOrderShipment(['ship_by' => '2026-10-01']);
    $today = workOrderShipment(['ship_by' => '2026-10-19']);
    $undated = workOrderShipment(['ship_by' => null]);
    $shippedLate = workOrderShipment(['ship_by' => '2026-10-10', 'status' => ShipmentStatus::Shipped]);

    $url = ShipmentResource::openShipmentsUrl(shipByDue: ShipByDue::Overdue);
    $component = Livewire::actingAs($user)
        ->test(ExceptionsWidget::class)
        ->assertSee('Past Ship-By')
        ->assertSee($url);

    expect(invade($component->instance())->queryCounts()['past_ship_by'])->toBe(2);

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($query['status_tab'])->toBe(ShipmentStatus::Open->value);

    Livewire::withQueryParams($query)
        ->test(ListShipments::class)
        ->assertCanSeeTableRecords([$late, $alsoLate])
        ->assertCanNotSeeTableRecords([$today, $undated, $shippedLate])
        ->assertCountTableRecords(2);
});
