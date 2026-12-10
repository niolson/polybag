<?php

namespace App\Services;

use App\DataTransferObjects\ShippingCostSummary;
use App\Models\DailyShippingStat;
use App\Models\Location;
use Illuminate\Support\Facades\Cache;

/**
 * Compares the last 7 completed days' average package cost against the prior
 * 30 completed days so managers are alerted to cost spikes without having to
 * watch the cost chart every day.
 *
 * Today is excluded because partial days skew averages; unpriced packages
 * (such as blind Shopify purchases without a recovered cost) are excluded
 * from both numerator and denominator.
 */
class ShippingCostSpikeDetector
{
    public const CACHE_KEY = 'widget:cost_spike:v1';

    public const RECENT_DAYS = 7;

    public const BASELINE_DAYS = 30;

    public const MIN_RECENT_PACKAGES = 10;

    public const MIN_BASELINE_PACKAGES = 20;

    public const MIN_PERCENT_INCREASE = 20.0;

    public const MIN_ABSOLUTE_INCREASE = 1.00;

    public function summary(): ShippingCostSummary
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return ShippingCostSummary::fromArray($cached);
        }

        $summary = $this->compute();

        Cache::put(self::CACHE_KEY, $summary->toArray(), 300);

        return $summary;
    }

    private function compute(): ShippingCostSummary
    {
        $yesterday = now(Location::timezone())->subDay()->startOfDay();
        $recentStart = $yesterday->copy()->subDays(self::RECENT_DAYS - 1);
        $baselineEnd = $recentStart->copy()->subDay();
        $baselineStart = $baselineEnd->copy()->subDays(self::BASELINE_DAYS - 1);

        $recent = $this->windowTotals($recentStart->toDateString(), $yesterday->toDateString());
        $baseline = $this->windowTotals($baselineStart->toDateString(), $baselineEnd->toDateString());

        $recentAvg = $recent['costed'] > 0 ? $recent['cost'] / $recent['costed'] : null;
        $baselineAvg = $baseline['costed'] > 0 ? $baseline['cost'] / $baseline['costed'] : null;

        $absoluteChange = ($recentAvg !== null && $baselineAvg !== null)
            ? $recentAvg - $baselineAvg
            : null;

        $percentChange = ($absoluteChange !== null && $baselineAvg > 0)
            ? ($absoluteChange / $baselineAvg) * 100
            : null;

        $isSpike = $recent['costed'] >= self::MIN_RECENT_PACKAGES
            && $baseline['costed'] >= self::MIN_BASELINE_PACKAGES
            && $percentChange !== null
            && $percentChange >= self::MIN_PERCENT_INCREASE
            && $absoluteChange >= self::MIN_ABSOLUTE_INCREASE;

        return new ShippingCostSummary(
            recentAverage: $recentAvg !== null ? round($recentAvg, 2) : null,
            baselineAverage: $baselineAvg !== null ? round($baselineAvg, 2) : null,
            recentCostedCount: $recent['costed'],
            recentUncostedCount: $recent['uncosted'],
            baselineCostedCount: $baseline['costed'],
            percentChange: $percentChange !== null ? round($percentChange, 1) : null,
            absoluteChange: $absoluteChange !== null ? round($absoluteChange, 2) : null,
            isSpike: $isSpike,
        );
    }

    /**
     * @return array{cost: float, costed: int, uncosted: int}
     */
    private function windowTotals(string $from, string $to): array
    {
        $row = DailyShippingStat::query()
            ->whereBetween('date', [$from, $to])
            ->selectRaw('COALESCE(SUM(total_cost), 0) as total_cost, COALESCE(SUM(costed_package_count), 0) as costed, COALESCE(SUM(package_count) - SUM(costed_package_count), 0) as uncosted')
            ->first();

        return [
            'cost' => (float) ($row?->getAttribute('total_cost') ?? 0),
            'costed' => (int) ($row?->getAttribute('costed') ?? 0),
            'uncosted' => (int) ($row?->getAttribute('uncosted') ?? 0),
        ];
    }
}
