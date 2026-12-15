<?php

namespace App\Filament\Widgets;

use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Filament\Resources\ShipmentResource;
use App\Models\DailyShippingStat;
use App\Models\Location;
use App\Models\Shipment;
use App\Support\PeriodChange;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class StatsOverview extends BaseWidget
{
    protected static ?int $sort = -4;

    protected ?string $pollingInterval = '60s';

    public const CACHE_KEY = 'widget:stats_overview:v7';

    public const PACKER_CACHE_KEY = 'widget:stats_overview:packer:v1';

    protected function getStats(): array
    {
        if (auth()->user()?->role === Role::Packer) {
            $pending = Cache::remember(
                self::PACKER_CACHE_KEY,
                60,
                fn (): int => Shipment::query()->where('status', ShipmentStatus::Open)->count(),
            );

            return [
                Stat::make('Open Shipments', number_format($pending))
                    ->description('Not shipped yet')
                    ->descriptionIcon('heroicon-m-clock')
                    ->color('warning')
                    ->url(ShipmentResource::openShipmentsUrl()),
            ];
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
