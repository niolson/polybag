<?php

use App\DataTransferObjects\OpenShipmentsBreakdownRow;
use App\DataTransferObjects\WaveFilters;
use App\Enums\PickingStatus;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentGrouping;
use App\Enums\ShipmentStatus;
use App\Filament\Pages\GeneratePickBatch;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Widgets\OpenShipmentsBreakdownWidget;
use App\Models\Channel;
use App\Models\Client;
use App\Models\Location;
use App\Models\PickBatch;
use App\Models\PickBatchShipment;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\OpenShipmentsBreakdown;
use App\Services\PackSlips\PackSlipQueue;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    Location::factory()->create(['is_default' => true, 'timezone' => 'America/New_York']);
    Location::clearDefaultCache();
    Cache::flush();
    $this->travelTo('2026-10-20 02:00:00 UTC'); // still Monday, Oct 19 in New York
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', true, 'boolean');
    $this->actingAs(User::factory()->create(['role' => Role::Packer]));
});

afterEach(function (): void {
    config()->set('features.multi_client_enabled', false);
    app(SettingsService::class)->clearCache();
});

/**
 * @return array<string, OpenShipmentsBreakdownRow>
 */
function breakdownByName(ShipmentGrouping $grouping): array
{
    Cache::flush();

    return collect(app(OpenShipmentsBreakdown::class)->rows($grouping))
        ->keyBy(fn (OpenShipmentsBreakdownRow $row): string => $row->name)
        ->all();
}

/**
 * Mount the unified Open Shipments breakdown widget on a given grouping.
 *
 * When testing the Channel grouping with only one channel present in the
 * database, ensure a second active channel exists so the grouping is offered
 * (single-channel tenants hide the Channel grouping).
 */
function testBreakdownWidget(ShipmentGrouping $grouping): Testable
{
    if ($grouping === ShipmentGrouping::Channel) {
        $missing = 2 - Channel::query()->where('active', true)->count();

        if ($missing > 0) {
            Channel::factory()->count($missing)->create(['active' => true]);
        }
    }

    return Livewire::test(OpenShipmentsBreakdownWidget::class, ['grouping' => $grouping->value]);
}

/**
 * The Shipments a Shipments list link shows.
 *
 * @return list<int>
 */
function idsListedAt(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $list = Livewire::withQueryParams($query)->test(ListShipments::class)->instance();

    if (! $list instanceof ListShipments) {
        throw new LogicException('Expected the Shipments list.');
    }

    return $list->getFilteredTableQuery()->pluck('shipments.id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
}

it('counts every open Shipment per Channel, with a row for those with none', function (): void {
    $amazon = Channel::factory()->create(['name' => 'Amazon']);
    $retired = Channel::factory()->create(['name' => 'Old Store', 'active' => false]);
    $quiet = Channel::factory()->create(['name' => 'Quiet']);

    Shipment::factory()->create(['channel_id' => $amazon->id, 'picking_status' => PickingStatus::Pending, 'ship_by' => '2026-10-18']);
    Shipment::factory()->create(['channel_id' => $amazon->id, 'picking_status' => PickingStatus::Batched, 'ship_by' => '2026-10-19']);
    Shipment::factory()->create(['channel_id' => $amazon->id, 'picking_status' => PickingStatus::Picked, 'ship_by' => '2026-10-25']);
    Shipment::factory()->create(['channel_id' => $amazon->id, 'status' => ShipmentStatus::Draft]);
    Shipment::factory()->shipped()->create(['channel_id' => $amazon->id]);
    Shipment::factory()->create(['channel_id' => $amazon->id, 'status' => ShipmentStatus::Cancelled]);
    Shipment::factory()->create(['channel_id' => $retired->id]);
    Shipment::factory()->shipped()->create(['channel_id' => $quiet->id]);
    Shipment::factory()->count(2)->create(['channel_id' => null]);

    $rows = breakdownByName(ShipmentGrouping::Channel);

    expect(array_keys($rows))->toEqualCanonicalizing(['Amazon', 'Old Store', 'No channel']);
    $amazonRow = $rows['Amazon'];
    expect($amazonRow->recordId)->toBe($amazon->id);
    expect($amazonRow->inactive)->toBeFalse();
    expect($amazonRow->open)->toBe(3);
    expect($amazonRow->pending)->toBe(1);
    expect($amazonRow->batched)->toBe(1);
    expect($amazonRow->picked)->toBe(1);
    expect($amazonRow->pastShipBy)->toBe(1);
    expect($amazonRow->dueToday)->toBe(1);
    expect($rows['Old Store']->inactive)->toBeTrue();
    expect($rows['Old Store']->open)->toBe(1);
    expect($rows['No channel']->recordId)->toBeNull();
    expect($rows['No channel']->open)->toBe(2);
});

it('counts past ship-by and due today as the Shipments list filters do', function (): void {
    $channel = Channel::factory()->create();

    foreach (['2026-10-01', '2026-10-18', '2026-10-19', '2026-10-20', null] as $shipBy) {
        Shipment::factory()->create(['channel_id' => $channel->id, 'ship_by' => $shipBy]);
    }

    $row = breakdownByName(ShipmentGrouping::Channel)[$channel->name];

    expect($row->pastShipBy)->toBe(Shipment::query()->dueToShip(includeToday: false)->count())
        ->and($row->pastShipBy)->toBe(2);
    expect($row->dueToday)->toBe(Shipment::query()->shipByToday()->count())
        ->and($row->dueToday)->toBe(1);
});

it('orders rows by past ship-by, then due today, then open, then name', function (): void {
    $make = function (string $name, int $past, int $today, int $other): void {
        $channel = Channel::factory()->create(['name' => $name]);
        Shipment::factory()->count($past)->create(['channel_id' => $channel->id, 'ship_by' => '2026-10-18']);
        Shipment::factory()->count($today)->create(['channel_id' => $channel->id, 'ship_by' => '2026-10-19']);
        Shipment::factory()->count($other)->create(['channel_id' => $channel->id, 'ship_by' => null]);
    };

    $make('Busy', 0, 0, 9);
    $make('Late', 2, 0, 0);
    $make('Later', 3, 0, 0);
    $make('Today', 0, 1, 0);
    $make('Today and more', 0, 1, 4);
    $make('b quiet', 0, 0, 1);
    $make('A quiet', 0, 0, 1);

    expect(array_keys(breakdownByName(ShipmentGrouping::Channel)))
        ->toBe(['Later', 'Late', 'Today and more', 'Today', 'Busy', 'A quiet', 'b quiet']);
});

it('finds the oldest waiting order by its order time, ties broken by ID, in the default location timezone', function (): void {
    $channel = Channel::factory()->create();
    // Imported first, but ordered last.
    Shipment::factory()->create(['channel_id' => $channel->id, 'ordered_at' => '2026-10-19 12:00:00', 'created_at' => '2026-10-01 00:00:00']);
    $first = Shipment::factory()->create(['channel_id' => $channel->id, 'ordered_at' => '2026-10-15 15:42:00']);
    Shipment::factory()->create(['channel_id' => $channel->id, 'ordered_at' => '2026-10-15 15:42:00']);
    // No order time: its import time stands in.
    Shipment::factory()->create(['channel_id' => $channel->id, 'ordered_at' => null, 'created_at' => '2026-10-16 00:00:00']);

    $row = breakdownByName(ShipmentGrouping::Channel)[$channel->name];

    expect($row->oldestShipmentId)->toBe($first->id);
    expect($row->oldestWaitingAt?->toIso8601String())->toBe('2026-10-15T11:42:00-04:00');
});

it('counts Pending and To Print as the wave pages do, for every grouping', function (ShipmentGrouping $grouping): void {
    config()->set('features.multi_client_enabled', true);
    $clients = Client::factory()->count(2)->create();
    $channels = Channel::factory()->count(2)->create();
    $methods = ShippingMethod::factory()->count(2)->create();
    $batch = PickBatch::factory()->create();
    $cancelledBatch = PickBatch::factory()->cancelled()->create();

    foreach ([0, 1] as $i) {
        $slice = ['client_id' => $clients[$i]->id, 'channel_id' => $channels[$i]->id, 'shipping_method_id' => $methods[$i]->id];

        Shipment::factory()->count($i + 1)->create($slice);
        Shipment::factory()->create([...$slice, 'picking_status' => PickingStatus::Batched]);
        Shipment::factory()->create([...$slice, 'items_version' => 2, 'pack_slip_items_version' => 2]);
        Shipment::factory()->create([...$slice, 'items_version' => 3, 'pack_slip_items_version' => 2]);
        $inBatch = Shipment::factory()->create([...$slice, 'picking_status' => PickingStatus::Batched]);
        PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id, 'shipment_id' => $inBatch->id]);
        $inCancelledBatch = Shipment::factory()->create($slice);
        PickBatchShipment::factory()->create(['pick_batch_id' => $cancelledBatch->id, 'shipment_id' => $inCancelledBatch->id]);
    }

    $rows = collect(app(OpenShipmentsBreakdown::class)->rows($grouping));

    expect($rows)->toHaveCount(2);

    foreach ($rows as $row) {
        $waveFilters = match ($grouping) {
            ShipmentGrouping::Channel => new WaveFilters(channelIds: [$row->recordId]),
            ShipmentGrouping::ShippingMethod => new WaveFilters(shippingMethodIds: [$row->recordId]),
            ShipmentGrouping::Client => new WaveFilters(clientId: $row->recordId),
        };

        expect($row->pending)->toBe(app(PickBatchService::class)->preview($waveFilters)->matching);
        expect($row->toPrint)->toBe(app(PackSlipQueue::class)->notPrinted($waveFilters)->count());
    }

    expect($rows->sum('pending'))->toBe(9);
    // Unprinted (plain, batched, in a cancelled batch) and out of date, not in an
    // in-progress batch: 4 and 5.
    expect($rows->sum('toPrint'))->toBe(9);
})->with([ShipmentGrouping::Channel, ShipmentGrouping::ShippingMethod, ShipmentGrouping::Client]);

it('leaves Pending out when picking is off and To Print when pack slips are, even from cache', function (): void {
    $channel = Channel::factory()->create();
    Shipment::factory()->create(['channel_id' => $channel->id]);
    $settings = app(SettingsService::class);

    $row = fn (): OpenShipmentsBreakdownRow => app(OpenShipmentsBreakdown::class)->rows(ShipmentGrouping::Channel)[0];

    expect($row()->pending)->toBe(1);
    expect($row()->toPrint)->toBe(1);

    $settings->set('picking_enabled', false, 'boolean');
    expect($row()->pending)->toBeNull();

    $settings->set('pack_slips_enabled', false, 'boolean');
    expect($row()->toPrint)->toBeNull();

    // Turned back on within the cache's minute, the counts come back.
    $settings->set('picking_enabled', true, 'boolean');
    $settings->set('pack_slips_enabled', true, 'boolean');
    expect($row()->pending)->toBe(1);
    expect($row()->toPrint)->toBe(1);
});

it('serves a breakdown from cache for a minute', function (): void {
    $channel = Channel::factory()->create();
    Shipment::factory()->create(['channel_id' => $channel->id]);
    $rows = fn (): array => app(OpenShipmentsBreakdown::class)->rows(ShipmentGrouping::Channel);

    expect($rows()[0]->open)->toBe(1);

    Shipment::factory()->create(['channel_id' => $channel->id]);
    expect($rows()[0]->open)->toBe(1);

    $this->travel(OpenShipmentsBreakdown::CACHE_SECONDS + 1)->seconds();
    expect($rows()[0]->open)->toBe(2);
});

it('reads a breakdown in the same number of queries however many rows it has', function (ShipmentGrouping $grouping): void {
    $queries = function () use ($grouping): int {
        Cache::flush();
        // Settings and the default location's timezone are read before counting.
        app(SettingsService::class)->packSlipsEnabled();
        Location::timezone();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(OpenShipmentsBreakdown::class)->rows($grouping);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    Shipment::factory()->create();
    $few = $queries();

    Shipment::factory()->count(6)->create(['client_id' => Client::factory()]);
    $many = $queries();

    expect(count(app(OpenShipmentsBreakdown::class)->rows($grouping)))->toBeGreaterThan(1);
    expect($many)->toBe($few);
    // The aggregate, the records' names, Pending and To Print.
    expect($few)->toBe(4);
})->with([ShipmentGrouping::Channel, ShipmentGrouping::ShippingMethod, ShipmentGrouping::Client]);

it('links each row\'s counts to the Shipments list showing exactly those Shipments', function (ShipmentGrouping $grouping): void {
    config()->set('features.multi_client_enabled', true);
    $client = Client::factory()->create();
    $channel = Channel::factory()->create();
    $method = ShippingMethod::factory()->create();

    Shipment::factory()->create(['client_id' => $client->id, 'channel_id' => $channel->id, 'shipping_method_id' => $method->id, 'ship_by' => '2026-10-18']);
    Shipment::factory()->create(['client_id' => $client->id, 'channel_id' => $channel->id, 'shipping_method_id' => $method->id, 'ship_by' => '2026-10-19']);
    Shipment::factory()->create(['client_id' => $client->id, 'channel_id' => null, 'shipping_method_id' => null, 'ship_by' => '2026-10-18']);
    Shipment::factory()->create(['channel_id' => $channel->id]);
    Shipment::factory()->shipped()->create(['client_id' => $client->id, 'channel_id' => null, 'shipping_method_id' => null]);

    $rows = app(OpenShipmentsBreakdown::class)->rows($grouping);
    $html = testBreakdownWidget($grouping)->html();

    foreach ($rows as $row) {
        $filters = $grouping->listFilters($row->recordId);
        $expected = fn (?ShipByDue $due): array => Shipment::query()
            ->where('status', ShipmentStatus::Open)
            ->when($row->recordId === null, fn ($query) => $query->whereNull($grouping->column()), fn ($query) => $query->where($grouping->column(), $row->recordId))
            ->when($due, fn ($query, ShipByDue $due): Builder => $due->apply($query))
            ->orderBy('id')->pluck('id')->all();

        foreach ([null, ShipByDue::Overdue, ShipByDue::Today] as $due) {
            $url = ShipmentResource::openShipmentsUrl(...$filters, shipByDue: $due);

            expect(idsListedAt($url))->toBe($expected($due));

            if ($due === null || $expected($due) !== []) {
                expect($html)->toContain(e($url));
            }
        }
    }
})->with([ShipmentGrouping::Channel, ShipmentGrouping::ShippingMethod, ShipmentGrouping::Client]);

it('links Pending and To Print to the wave pages for rows they can select', function (): void {
    $channel = Channel::factory()->create();
    $onlyBatched = Channel::factory()->create();
    Shipment::factory()->create(['channel_id' => $channel->id]);
    Shipment::factory()->create(['channel_id' => $onlyBatched->id, 'picking_status' => PickingStatus::Batched, 'items_version' => 1, 'pack_slip_items_version' => 1]);

    testBreakdownWidget(ShipmentGrouping::Channel)
        ->assertSee(GeneratePickBatch::waveUrl(channelId: $channel->id))
        ->assertSee(PrintPackSlips::waveUrl(channelId: $channel->id))
        // Nothing for a batch to take or a slip to print: no link.
        ->assertDontSee(GeneratePickBatch::waveUrl(channelId: $onlyBatched->id))
        ->assertDontSee(PrintPackSlips::waveUrl(channelId: $onlyBatched->id));
});

it('gives the "none" rows no wave links', function (ShipmentGrouping $grouping): void {
    Shipment::factory()->create(['channel_id' => null, 'shipping_method_id' => null]);

    $rows = breakdownByName($grouping);

    expect($rows[$grouping->noneLabel()]->pending)->toBe(1);
    expect($rows[$grouping->noneLabel()]->toPrint)->toBe(1);

    testBreakdownWidget($grouping)
        ->assertSee($grouping->noneLabel())
        ->assertDontSee(GeneratePickBatch::getUrl())
        ->assertDontSee(PrintPackSlips::getUrl());
})->with([ShipmentGrouping::Channel, ShipmentGrouping::ShippingMethod]);

it('carries no Client from a Channel or Method row in multi-client mode, and a Client row\'s own', function (): void {
    config()->set('features.multi_client_enabled', true);
    $client = Client::factory()->create();
    $channel = Channel::factory()->create();
    $method = ShippingMethod::factory()->create();
    Shipment::factory()->create(['client_id' => $client->id, 'channel_id' => $channel->id, 'shipping_method_id' => $method->id]);

    testBreakdownWidget(ShipmentGrouping::Channel)
        ->assertSee(GeneratePickBatch::waveUrl(channelId: $channel->id))
        ->assertDontSee('client_id')
        ->assertDontSee('filters[client]', escape: false);
    testBreakdownWidget(ShipmentGrouping::ShippingMethod)
        ->assertSee(PrintPackSlips::waveUrl(shippingMethodId: $method->id))
        ->assertDontSee('client_id');
    testBreakdownWidget(ShipmentGrouping::Client)
        ->assertSee(GeneratePickBatch::waveUrl(clientId: $client->id))
        ->assertSee(PrintPackSlips::waveUrl(clientId: $client->id));
});

it('shows the stage columns the enabled features call for', function (bool $picking, bool $packSlips): void {
    app(SettingsService::class)->set('picking_enabled', $picking, 'boolean');
    app(SettingsService::class)->set('pack_slips_enabled', $packSlips, 'boolean');
    Shipment::factory()->create();

    $component = testBreakdownWidget(ShipmentGrouping::ShippingMethod);

    foreach (['pending', 'batched', 'picked'] as $column) {
        $picking ? $component->assertTableColumnVisible($column) : $component->assertTableColumnHidden($column);
    }

    $packSlips ? $component->assertTableColumnVisible('to_print') : $component->assertTableColumnHidden('to_print');
})->with([
    'both on' => [true, true],
    'picking only' => [true, false],
    'pack slips only' => [false, true],
    'both off' => [false, false],
]);

it('marks an inactive record and the "No shipping method" row', function (): void {
    $retired = ShippingMethod::factory()->create(['name' => 'Retired Ground', 'active' => false]);
    Shipment::factory()->create(['shipping_method_id' => $retired->id]);
    Shipment::factory()->withoutShippingMethod()->create();

    $html = testBreakdownWidget(ShipmentGrouping::ShippingMethod)
        ->assertSee('Retired Ground (inactive)')
        ->assertSee('No shipping method')
        ->html();

    expect(preg_match('/fi-color-warning[^>]*>(?:(?!<\/td>).)*No shipping method/s', $html))->toBe(1);
    expect(preg_match('/fi-color-warning[^>]*>(?:(?!<\/td>).)*Retired Ground/s', $html))->toBe(0);
});

it('links Oldest Waiting to the oldest Shipment and shows its order time', function (): void {
    $channel = Channel::factory()->create();
    $oldest = Shipment::factory()->create(['channel_id' => $channel->id, 'ordered_at' => '2026-10-04 19:15:00']);
    Shipment::factory()->create(['channel_id' => $channel->id, 'ordered_at' => '2026-10-19 15:42:00']);

    testBreakdownWidget(ShipmentGrouping::Channel)
        ->assertSee(ShipmentResource::getUrl('view', ['record' => $oldest]))
        ->assertSee('Oct 4, 3:15 PM')
        ->assertSee('Oct 4, 2026 3:15 PM EDT');
});

it('formats an order time as today, this year or another year', function (string $at, string $shown): void {
    expect(OpenShipmentsBreakdownWidget::formatWaitingSince(CarbonImmutable::parse($at)))->toBe($shown);
})->with([
    'today' => ['2026-10-19 11:42:00 America/New_York', 'Today, 11:42 AM'],
    'yesterday' => ['2026-10-18 23:59:00 America/New_York', 'Oct 18, 11:59 PM'],
    'last year' => ['2025-12-04 15:15:00 America/New_York', 'Dec 4, 2025, 3:15 PM'],
]);

it('shows the breakdown widget to every role', function (Role $role): void {
    $this->actingAs(User::factory()->create(['role' => $role]));

    expect(OpenShipmentsBreakdownWidget::canView())->toBeTrue();
})->with([Role::Packer, Role::Manager, Role::Admin]);

it('hides the Channel grouping for single-channel tenants and shows it for multi-channel tenants', function (): void {
    $onlyChannel = Channel::factory()->create(['name' => 'Shopify', 'active' => true]);
    Shipment::factory()->create(['channel_id' => $onlyChannel->id]);

    $single = Livewire::test(OpenShipmentsBreakdownWidget::class);
    $singleWidget = $single->instance();
    assert($singleWidget instanceof OpenShipmentsBreakdownWidget);

    expect($singleWidget->availableGroupings())->toBe([ShipmentGrouping::ShippingMethod]);
    $single->assertSee('Open Shipments by Shipping Method')
        ->assertDontSee('role="tablist"', escape: false);

    // Attempting to switch to Channel when single-channel falls back to Shipping Method.
    $single->call('setGrouping', ShipmentGrouping::Channel->value);
    $singleAfter = $single->instance();
    assert($singleAfter instanceof OpenShipmentsBreakdownWidget);
    expect($singleAfter->activeGrouping())->toBe(ShipmentGrouping::ShippingMethod);

    // Adding a second active channel exposes the Channel tab in the switcher.
    Channel::factory()->create(['name' => 'Amazon', 'active' => true]);

    $multi = Livewire::test(OpenShipmentsBreakdownWidget::class);
    $multiWidget = $multi->instance();
    assert($multiWidget instanceof OpenShipmentsBreakdownWidget);

    expect($multiWidget->availableGroupings())->toBe([ShipmentGrouping::ShippingMethod, ShipmentGrouping::Channel]);
    $multi->assertSee('role="tablist"', escape: false)
        ->call('setGrouping', ShipmentGrouping::Channel->value)
        ->assertSee('Shopify');
});

it('lists open Shipments with no Channel on the Shipments list', function (): void {
    $none = Shipment::factory()->create(['channel_id' => null]);
    $hasOne = Shipment::factory()->create();
    $closed = Shipment::factory()->shipped()->create(['channel_id' => null]);

    // On the All tab, so the filter itself leaves the closed one out.
    Livewire::withQueryParams(['status_tab' => 'all'])
        ->test(ListShipments::class)
        ->filterTable('no_channel')
        ->assertCanSeeTableRecords([$none])
        ->assertCanNotSeeTableRecords([$hasOne, $closed]);

    expect(idsListedAt(ShipmentResource::openShipmentsUrl(withoutChannel: true)))->toBe([$none->id]);
});

it('reads a breakdown back from a cache that will not unserialize objects', function (): void {
    // As Redis stores it: serialized, with `serializable_classes` off.
    config()->set('cache.serializable_classes', false);
    config()->set('cache.stores.array.serialize', true);
    Cache::forgetDriver('array');

    $channel = Channel::factory()->create(['name' => 'Amazon']);
    Shipment::factory()->create(['channel_id' => $channel->id, 'ordered_at' => '2026-10-04 19:15:00', 'ship_by' => '2026-10-18']);

    $fresh = app(OpenShipmentsBreakdown::class)->rows(ShipmentGrouping::Channel);
    $cached = app(OpenShipmentsBreakdown::class)->rows(ShipmentGrouping::Channel);

    expect($cached)->toEqual($fresh);
    expect($cached[0]->oldestWaitingAt?->format('M j, Y g:i A T'))->toBe('Oct 4, 2026 3:15 PM EDT');

    testBreakdownWidget(ShipmentGrouping::Channel)
        ->assertSee('Amazon')
        ->assertSee('Oct 4, 2026 3:15 PM EDT');
});

it('refreshes the breakdown table every minute', function (): void {
    $instance = Livewire::test(OpenShipmentsBreakdownWidget::class)->instance();

    if (! $instance instanceof OpenShipmentsBreakdownWidget) {
        throw new LogicException('Expected a breakdown widget.');
    }

    expect($instance->getTable()->getPollingInterval())->toBe('60s');
});
