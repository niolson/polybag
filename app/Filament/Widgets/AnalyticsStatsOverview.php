<?php

namespace App\Filament\Widgets;

use App\Enums\Role;
use App\Models\DailyShippingStat;
use App\Models\Location;
use App\Services\ShippingCostSpikeDetector;
use App\Support\PeriodChange;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

class AnalyticsStatsOverview extends BaseWidget
{
    protected static ?int $sort = 0;

    protected ?string $pollingInterval = '60s';

    protected int|array|null $columns = 3;

    public const CACHE_KEY = 'widget:analytics_stats:v2';

    /**
     * Packages counted but never priced.
     */
    private const UNCOSTED = 'SUM(package_count) - SUM(costed_package_count) as uncosted';

    public static function canView(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Manager) ?? false;
    }

    protected function getStats(): array
    {
        $data = Cache::remember(self::CACHE_KEY, 60, function (): array {
            $tz = Location::timezone();
            $localToday = now($tz)->startOfDay();
            $thisWeekStart = now($tz)->startOfWeek();
            $lastWeekStart = now($tz)->subWeek()->startOfWeek();
            // The same days of last week: Monday through today's weekday, so an
            // early-week total is not set against a whole week.
            $lastWeekEnd = now($tz)->subWeek()->endOfDay();

            $last30Start = $localToday->copy()->subDays(29);
            $prev30End = $last30Start->copy()->subDay();
            $prev30Start = $prev30End->copy()->subDays(29);

            return [
                'cost_this_week' => (float) DailyShippingStat::where('date', '>=', $thisWeekStart->toDateString())->sum('total_cost'),
                'cost_last_week' => (float) DailyShippingStat::whereBetween('date', [$lastWeekStart->toDateString(), $lastWeekEnd->toDateString()])->sum('total_cost'),
                'uncosted_week' => (int) DailyShippingStat::where('date', '>=', $thisWeekStart->toDateString())
                    ->selectRaw(self::UNCOSTED)
                    ->value('uncosted'),
                'uncosted_last_week' => (int) DailyShippingStat::whereBetween('date', [$lastWeekStart->toDateString(), $lastWeekEnd->toDateString()])
                    ->selectRaw(self::UNCOSTED)
                    ->value('uncosted'),
                'cost_last_30' => (float) DailyShippingStat::where('date', '>=', $last30Start->toDateString())->sum('total_cost'),
                'cost_prev_30' => (float) DailyShippingStat::whereBetween('date', [$prev30Start->toDateString(), $prev30End->toDateString()])->sum('total_cost'),
                'uncosted_last_30' => (int) DailyShippingStat::where('date', '>=', $last30Start->toDateString())
                    ->selectRaw(self::UNCOSTED)
                    ->value('uncosted'),
                'uncosted_prev_30' => (int) DailyShippingStat::whereBetween('date', [$prev30Start->toDateString(), $prev30End->toDateString()])
                    ->selectRaw(self::UNCOSTED)
                    ->value('uncosted'),
            ];
        });

        return [
            $this->buildWeeklyCostStat(
                $data['cost_this_week'],
                $data['cost_last_week'],
                $data['uncosted_week'],
                $data['uncosted_last_week'],
            ),
            $this->buildMonthlyCostStat(
                $data['cost_last_30'],
                $data['cost_prev_30'],
                $data['uncosted_last_30'],
                $data['uncosted_prev_30'],
            ),
            $this->buildAverageCostStat(),
        ];
    }

    /**
     * The total is a sum of what was reported, not of what was spent: postage
     * bought where the seller reports no price contributes nothing to it. Say
     * how many packages that covers rather than letting the figure read as
     * complete.
     *
     * Where either week left postage unpriced, the week-over-week change is
     * withheld along with its color and arrow. A percentage between two
     * subtotals is not a percentage between two spends, and an understated
     * last week inflates it without looking any different — the strongest
     * claim on the card would be the one nobody measured.
     */
    private function buildWeeklyCostStat(
        float $thisWeekCost,
        float $lastWeekCost,
        int $uncostedThisWeek,
        int $uncostedLastWeek,
    ): Stat {
        $stat = Stat::make('Shipping Cost This Week', '$'.number_format($thisWeekCost, 2));

        if ($uncostedThisWeek > 0 || $uncostedLastWeek > 0) {
            return $stat->description($this->weeklyUncostedNote($uncostedThisWeek, $uncostedLastWeek));
        }

        if ($lastWeekCost > 0 && ! PeriodChange::hasMeaningfulPercent($thisWeekCost, $lastWeekCost)) {
            return $stat->description('Up from $'.number_format($lastWeekCost, 2).' in the same days last week');
        }

        if ($lastWeekCost > 0) {
            $change = PeriodChange::percent($thisWeekCost, $lastWeekCost);
            $stat = $stat->description(($change >= 0 ? '+' : '').number_format($change, 1).'% vs same days last week')
                ->descriptionIcon($change <= 0 ? 'heroicon-m-arrow-trending-down' : 'heroicon-m-arrow-trending-up')
                ->color($change <= 0 ? 'success' : 'danger');
        }

        return $stat;
    }

    private function buildMonthlyCostStat(
        float $last30Cost,
        float $prev30Cost,
        int $uncostedLast30,
        int $uncostedPrev30,
    ): Stat {
        $stat = Stat::make('Shipping Cost Last 30 Days', '$'.number_format($last30Cost, 2));

        if ($uncostedLast30 > 0 || $uncostedPrev30 > 0) {
            return $stat->description($this->monthlyUncostedNote($uncostedLast30, $uncostedPrev30));
        }

        if ($prev30Cost > 0 && ! PeriodChange::hasMeaningfulPercent($last30Cost, $prev30Cost)) {
            return $stat->description('Up from $'.number_format($prev30Cost, 2).' in the previous 30 days');
        }

        if ($prev30Cost > 0) {
            $change = PeriodChange::percent($last30Cost, $prev30Cost);
            $stat = $stat->description(($change >= 0 ? '+' : '').number_format($change, 1).'% vs previous 30 days')
                ->descriptionIcon($change <= 0 ? 'heroicon-m-arrow-trending-down' : 'heroicon-m-arrow-trending-up')
                ->color($change <= 0 ? 'success' : 'danger');
        }

        return $stat;
    }

    private function buildAverageCostStat(): Stat
    {
        $summary = app(ShippingCostSpikeDetector::class)->summary();

        if ($summary->recentAverage === null) {
            return Stat::make('Avg Cost Per Package (7d)', '—')
                ->description('No priced packages in the last 7 completed days');
        }

        $stat = Stat::make('Avg Cost Per Package (7d)', '$'.number_format($summary->recentAverage, 2));

        if ($summary->isSpike && $summary->baselineAverage !== null && $summary->percentChange !== null) {
            return $stat
                ->description('+'.number_format($summary->percentChange, 1).'% spike vs prior 30-day avg ($'.number_format($summary->baselineAverage, 2).')')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color('danger');
        }

        if ($summary->baselineAverage !== null && $summary->percentChange !== null && $summary->baselineCostedCount >= ShippingCostSpikeDetector::MIN_BASELINE_PACKAGES) {
            $sign = $summary->percentChange >= 0 ? '+' : '';

            return $stat
                ->description($sign.number_format($summary->percentChange, 1).'% vs prior 30-day avg ($'.number_format($summary->baselineAverage, 2).')')
                ->descriptionIcon($summary->percentChange <= 0 ? 'heroicon-m-arrow-trending-down' : 'heroicon-m-arrow-trending-up')
                ->color($summary->percentChange <= 0 ? 'success' : 'gray');
        }

        $note = 'Last 7 completed days ('.number_format($summary->recentCostedCount).' priced)';

        if ($summary->recentUncostedCount > 0) {
            $note .= '; excludes '.number_format($summary->recentUncostedCount).' unpriced';
        }

        return $stat->description($note);
    }

    private function weeklyUncostedNote(int $uncostedThisWeek, int $uncostedLastWeek): string
    {
        if ($uncostedThisWeek > 0 && $uncostedLastWeek > 0) {
            return 'excludes '.number_format($uncostedThisWeek).' this week and '
                .number_format($uncostedLastWeek).' in the same days last week with no reported cost';
        }

        if ($uncostedThisWeek > 0) {
            return 'excludes '.number_format($uncostedThisWeek).' with no reported cost';
        }

        return 'no comparison — the same days last week exclude '
            .number_format($uncostedLastWeek).' with no reported cost';
    }

    private function monthlyUncostedNote(int $uncostedLast30, int $uncostedPrev30): string
    {
        if ($uncostedLast30 > 0 && $uncostedPrev30 > 0) {
            return 'excludes '.number_format($uncostedLast30).' in last 30d and '
                .number_format($uncostedPrev30).' in prior 30d with no reported cost';
        }

        if ($uncostedLast30 > 0) {
            return 'excludes '.number_format($uncostedLast30).' with no reported cost';
        }

        return 'no comparison — the previous 30 days exclude '
            .number_format($uncostedPrev30).' with no reported cost';
    }
}
