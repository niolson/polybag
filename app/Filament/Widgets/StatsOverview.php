<?php

namespace App\Filament\Widgets;

use App\Enums\PackageStatus;
use App\Enums\PickBatchStatus;
use App\Enums\PickingStatus;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentStatus;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\PickBatches\PickBatchResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Support\LocalDateRange;
use App\Models\DailyShippingStat;
use App\Models\Location;
use App\Models\Package;
use App\Models\PickBatch;
use App\Models\Shipment;
use App\Services\PackSlips\PackSlipQueue;
use App\Services\SettingsService;
use App\Support\PeriodChange;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class StatsOverview extends BaseWidget
{
    protected static ?int $sort = -4;

    protected ?string $pollingInterval = '60s';

    public const CACHE_KEY = 'widget:stats_overview:v7';

    public const PACKER_CACHE_KEY = 'widget:stats_overview:packer:v2';

    /**
     * @return int|array<string, ?int>|null
     */
    protected function getColumns(): int|array|null
    {
        if (count($this->getCachedStats()) === 2) {
            return ['@xl' => 2, '!@lg' => 2];
        }

        return parent::getColumns();
    }

    protected function getStats(): array
    {
        if (auth()->user()?->role === Role::Packer) {
            return $this->packerStats();
        }

        $data = Cache::remember(self::CACHE_KEY, 60, function (): array {
            $localToday = now(Location::timezone())->startOfDay();

            return [
                'pending' => Shipment::query()->where('status', ShipmentStatus::Open)->count(),
                'daily_counts' => $this->dailyCounts($localToday, 60),
            ];
        });

        $last7 = array_slice($data['daily_counts'], -7);
        $previous7 = array_slice($data['daily_counts'], -14, 7);
        $last30 = array_slice($data['daily_counts'], -30);
        $previous30 = array_slice($data['daily_counts'], 0, 30);

        return [
            Stat::make('Open Shipments', number_format($data['pending']))
                ->description('Awaiting shipment')
                ->descriptionIcon('heroicon-m-clock')
                ->color('warning')
                ->url(ShipmentResource::openShipmentsUrl()),
            Stat::make('Shipped Today', number_format(end($last7)))
                ->description('Since midnight')
                ->descriptionIcon('heroicon-m-check-circle')
                ->color('success'),
            $this->buildShippedStat('Shipped Last 7 Days', $last7, $previous7, 'previous 7 days'),
            $this->buildShippedStat('Shipped Last 30 Days', $last30, $previous30, 'previous 30 days'),
        ];
    }

    /**
     * @return list<Stat>
     */
    private function packerStats(): array
    {
        $settings = app(SettingsService::class);
        $picking = (bool) $settings->get('picking_enabled', false);
        $packSlips = $settings->packSlipsEnabled();
        $today = LocalDateRange::now()->toDateString();

        $warehouse = $this->packerWarehouseSummary($today, $picking, $packSlips);
        $shippedByYou = $this->packerShippedToday((int) auth()->id(), $today);

        $stats = [
            Stat::make('Open Shipments', number_format($warehouse['open']))
                ->description('Not shipped yet')
                ->descriptionIcon('heroicon-m-clock')
                ->color('warning')
                ->url(ShipmentResource::openShipmentsUrl()),
        ];

        if ($warehouse['with_ship_by'] > 0) {
            $stats[] = $this->buildDueToShipStat($warehouse['past_ship_by'], $warehouse['due_today']);
        }

        if ($picking) {
            $stats[] = Stat::make('Pick Batches', number_format($warehouse['active_batches']))
                ->description($this->pickBatchesDescription($warehouse['picked_orders'], $warehouse['pending_orders']))
                ->descriptionIcon('heroicon-m-inbox-stack')
                ->color($warehouse['active_batches'] > 0 ? 'primary' : 'gray')
                ->url(PickBatchResource::getUrl('index'));
        } elseif ($packSlips) {
            $stats[] = Stat::make('Pack Slips to Print', number_format($warehouse['to_print']))
                ->description($warehouse['to_print'] > 0 ? 'Not printed yet' : 'All slips printed')
                ->descriptionIcon('heroicon-m-document-text')
                ->color($warehouse['to_print'] > 0 ? 'primary' : 'success')
                ->url(PrintPackSlips::getUrl());
        }

        $stats[] = Stat::make('Shipped by You Today', number_format($shippedByYou['packages']))
            ->description($this->packerShippedDescription($shippedByYou))
            ->descriptionIcon('heroicon-m-check-circle')
            ->color($shippedByYou['packages'] > 0 ? 'success' : 'gray');

        return $stats;
    }

    /**
     * The card counts batches; its description counts orders, so it names them.
     */
    private function pickBatchesDescription(int $pickedOrders, int $pendingOrders): string
    {
        $picked = number_format($pickedOrders).' '.($pickedOrders === 1 ? 'order' : 'orders').' picked';

        return "{$picked} · ".number_format($pendingOrders).' waiting to batch';
    }

    private function buildDueToShipStat(int $pastShipBy, int $dueToday): Stat
    {
        $total = $pastShipBy + $dueToday;

        if ($pastShipBy > 0 && $dueToday > 0) {
            $description = number_format($pastShipBy).' past ship-by · '.number_format($dueToday).' due today';
            $icon = 'heroicon-m-exclamation-triangle';
            $color = 'danger';
        } elseif ($pastShipBy > 0) {
            $description = number_format($pastShipBy).' past ship-by';
            $icon = 'heroicon-m-exclamation-triangle';
            $color = 'danger';
        } elseif ($dueToday > 0) {
            $description = 'Due to ship today';
            $icon = 'heroicon-m-calendar-days';
            $color = 'warning';
        } else {
            $description = 'None due today';
            $icon = 'heroicon-m-check-circle';
            $color = 'success';
        }

        return Stat::make('Due to Ship', number_format($total))
            ->description($description)
            ->descriptionIcon($icon)
            ->color($color)
            ->url(ShipmentResource::openShipmentsUrl(shipByDue: ShipByDue::TodayOrOverdue));
    }

    /**
     * Warehouse-wide counts shared by every Packer viewing the dashboard.
     *
     * @return array{
     *     date: string,
     *     picking: bool,
     *     pack_slips: bool,
     *     open: int,
     *     with_ship_by: int,
     *     past_ship_by: int,
     *     due_today: int,
     *     active_batches: int,
     *     picked_orders: int,
     *     pending_orders: int,
     *     to_print: int,
     * }
     */
    private function packerWarehouseSummary(string $today, bool $picking, bool $packSlips): array
    {
        $cached = Cache::get(self::PACKER_CACHE_KEY);

        if (
            is_array($cached)
            && ($cached['date'] ?? null) === $today
            && ($cached['picking'] ?? null) === $picking
            && ($cached['pack_slips'] ?? null) === $packSlips
        ) {
            return $cached;
        }

        $shipments = Shipment::query()
            ->toBase()
            ->where('status', ShipmentStatus::Open->value)
            ->selectRaw('count(*) as open_count')
            ->selectRaw('coalesce(sum(case when ship_by is not null then 1 else 0 end), 0) as with_ship_by')
            ->selectRaw('coalesce(sum(case when date(ship_by) < ? then 1 else 0 end), 0) as past_ship_by', [$today])
            ->selectRaw('coalesce(sum(case when date(ship_by) = ? then 1 else 0 end), 0) as due_today', [$today])
            ->when($picking, fn (Builder $query): Builder => $query
                ->selectRaw('coalesce(sum(case when picking_status = ? then 1 else 0 end), 0) as picked_orders', [PickingStatus::Picked->value])
                ->selectRaw('coalesce(sum(case when picking_status = ? then 1 else 0 end), 0) as pending_orders', [PickingStatus::Pending->value]))
            ->first();

        $summary = [
            'date' => $today,
            'picking' => $picking,
            'pack_slips' => $packSlips,
            'open' => (int) ($shipments->open_count ?? 0),
            'with_ship_by' => (int) ($shipments->with_ship_by ?? 0),
            'past_ship_by' => (int) ($shipments->past_ship_by ?? 0),
            'due_today' => (int) ($shipments->due_today ?? 0),
            'active_batches' => $picking
                ? PickBatch::query()->where('status', PickBatchStatus::InProgress)->count()
                : 0,
            'picked_orders' => (int) ($shipments->picked_orders ?? 0),
            'pending_orders' => (int) ($shipments->pending_orders ?? 0),
            'to_print' => (! $picking && $packSlips)
                ? app(PackSlipQueue::class)->notPrinted()->count()
                : 0,
        ];

        Cache::put(self::PACKER_CACHE_KEY, $summary, 60);

        return $summary;
    }

    /**
     * Packages, items, and distinct SKUs this user shipped today, by when the
     * Label was bought (`shipped_at`) in the default Location's timezone rather
     * than carrier `ship_date`, so post-cutoff work still counts today.
     *
     * @return array{packages: int, items: int, skus: int}
     */
    private function packerShippedToday(int $userId, string $today): array
    {
        $packages = Package::query()
            ->toBase()
            ->where('packages.status', PackageStatus::Shipped->value)
            ->where('packages.shipped_by_user_id', $userId);

        LocalDateRange::apply($packages, 'packages.shipped_at', $today, $today);

        $packageCount = (int) (clone $packages)->count();

        if ($packageCount === 0) {
            return ['packages' => 0, 'items' => 0, 'skus' => 0];
        }

        $items = (clone $packages)
            ->join('package_items', 'package_items.package_id', '=', 'packages.id')
            ->selectRaw('coalesce(sum(package_items.quantity), 0) as item_count')
            ->selectRaw('count(distinct package_items.product_id) as sku_count')
            ->first();

        return [
            'packages' => $packageCount,
            'items' => (int) ($items->item_count ?? 0),
            'skus' => (int) ($items->sku_count ?? 0),
        ];
    }

    /**
     * @param  array{packages: int, items: int, skus: int}  $shipped
     */
    private function packerShippedDescription(array $shipped): string
    {
        if ($shipped['items'] > 0) {
            $items = number_format($shipped['items']).' '.($shipped['items'] === 1 ? 'item' : 'items');
            $skus = number_format($shipped['skus']).' '.($shipped['skus'] === 1 ? 'SKU' : 'SKUs');

            return "{$items} · {$skus}";
        }

        if ($shipped['packages'] > 0) {
            return 'Packages shipped today';
        }

        return 'None shipped yet today';
    }

    /**
     * A shipped-package total with its daily sparkline and how it moved against
     * the period before. With nothing shipped before, there is no percentage
     * to give, so the card stays neutral.
     *
     * @param  list<float>  $days
     * @param  list<float>  $previousDays
     */
    private function buildShippedStat(string $label, array $days, array $previousDays, string $previousLabel): Stat
    {
        $total = array_sum($days);
        $previous = array_sum($previousDays);

        $stat = Stat::make($label, number_format($total))->chart($days)->color('primary');

        if ($previous <= 0) {
            return $stat->description('Nothing shipped in the '.$previousLabel);
        }

        if (! PeriodChange::hasMeaningfulPercent($total, $previous)) {
            return $stat->description('Up from '.number_format($previous).' in the '.$previousLabel);
        }

        $change = PeriodChange::percent($total, $previous);

        return $stat
            ->description(number_format(abs($change), 1).'% '.($change >= 0 ? 'increase' : 'decrease').' on the '.$previousLabel)
            ->descriptionIcon($change >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
            ->color($change >= 0 ? 'success' : 'danger');
    }

    /**
     * Packages shipped on each of the last $days local days, oldest first,
     * today last, with days that shipped nothing as zero.
     *
     * @return list<float> floats because that is what a Stat chart takes
     */
    private function dailyCounts(Carbon $localToday, int $days): array
    {
        $from = $localToday->copy()->subDays($days - 1);

        $counts = DailyShippingStat::query()
            ->where('date', '>=', $from->toDateString())
            ->selectRaw('date, SUM(package_count) as packages')
            ->groupBy('date')
            ->pluck('packages', 'date');

        return collect(range(0, $days - 1))
            ->map(fn (int $offset): float => (float) ($counts[$from->copy()->addDays($offset)->toDateString()] ?? 0))
            ->all();
    }
}
