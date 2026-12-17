<?php

namespace App\Listeners;

use App\Enums\ShipmentGrouping;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AnalyticsStatsOverview;
use App\Filament\Widgets\CostPerPackageTrend;
use App\Filament\Widgets\ExceptionsWidget;
use App\Filament\Widgets\StatsOverview;
use App\Services\ShippingCostSpikeDetector;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;

class InvalidateDashboardCache implements ShouldQueue
{
    public bool $afterCommit = true;

    /**
     * All widget cache keys that should be invalidated when shipping data changes.
     */
    private const CACHE_KEYS = [
        StatsOverview::CACHE_KEY,
        StatsOverview::PACKER_CACHE_KEY,
        AnalyticsStatsOverview::CACHE_KEY,
        'widget:shipped_chart:week',
        'widget:shipped_chart:month',
        CostPerPackageTrend::CACHE_KEY,
        ShippingCostSpikeDetector::CACHE_KEY,
        Dashboard::CARRIER_COUNT_CACHE_KEY,
        'widget:carrier_breakdown:week',
        'widget:carrier_breakdown:month',
        ExceptionsWidget::CACHE_KEY,
    ];

    public function handle(object $event): void
    {
        static::invalidateAll();
    }

    /**
     * Clear all dashboard widget caches.
     *
     * Used by event listeners and artisan commands.
     */
    public static function invalidateAll(): void
    {
        $breakdowns = array_map(fn (ShipmentGrouping $grouping): string => $grouping->cacheKey(), ShipmentGrouping::cases());

        foreach ([...self::CACHE_KEYS, ...$breakdowns] as $key) {
            Cache::forget($key);
        }
    }

    /**
     * Clear only the Exceptions widget's counts: for a change, such as a
     * Shipment hold, that no other widget counts.
     */
    public static function invalidateExceptions(): void
    {
        Cache::forget(ExceptionsWidget::CACHE_KEY);
    }
}
