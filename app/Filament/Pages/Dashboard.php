<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Filament\Widgets\AnalyticsStatsOverview;
use App\Filament\Widgets\CarrierBreakdownChart;
use App\Filament\Widgets\CostPerPackageTrend;
use App\Filament\Widgets\DemoModeWidget;
use App\Filament\Widgets\DeviceStatusWidget;
use App\Filament\Widgets\ExceptionsWidget;
use App\Filament\Widgets\MfaRecommendedWidget;
use App\Filament\Widgets\OpenShipmentsBreakdownWidget;
use App\Filament\Widgets\ShippedShipmentsChart;
use App\Filament\Widgets\StatsOverview;
use App\Models\DailyShippingStat;
use App\Models\Location;
use App\Services\ShippingCostSpikeDetector;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Url;

class Dashboard extends BaseDashboard
{
    public const TAB_OPERATIONS = 'operations';

    public const TAB_ANALYTICS = 'analytics';

    public const CARRIER_COUNT_CACHE_KEY = 'widget:dashboard_carrier_count:v1';

    #[Url(as: 'tab')]
    public string $activeTab = self::TAB_OPERATIONS;

    public function canViewAnalytics(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Manager) ?? false;
    }

    public function resolvedTab(): string
    {
        if ($this->activeTab === self::TAB_ANALYTICS && $this->canViewAnalytics()) {
            return self::TAB_ANALYTICS;
        }

        return self::TAB_OPERATIONS;
    }

    public function setTab(string $tab): void
    {
        if ($tab === self::TAB_ANALYTICS && $this->canViewAnalytics()) {
            $this->activeTab = self::TAB_ANALYTICS;

            return;
        }

        $this->activeTab = self::TAB_OPERATIONS;
    }

    public function hasCostSpike(): bool
    {
        if (! $this->canViewAnalytics()) {
            return false;
        }

        return app(ShippingCostSpikeDetector::class)->summary()->isSpike;
    }

    public function costSpikeBadge(): ?string
    {
        if (! $this->canViewAnalytics()) {
            return null;
        }

        $summary = app(ShippingCostSpikeDetector::class)->summary();

        if (! $summary->isSpike || $summary->percentChange === null) {
            return null;
        }

        return '+'.number_format($summary->percentChange, 0).'% cost';
    }

    protected function getHeaderWidgets(): array
    {
        return [
            DemoModeWidget::class,
            MfaRecommendedWidget::class,
        ];
    }

    public function getWidgets(): array
    {
        if ($this->resolvedTab() === self::TAB_ANALYTICS) {
            return $this->analyticsWidgets();
        }

        return [
            DeviceStatusWidget::class,
            StatsOverview::class,
            ExceptionsWidget::class,
            OpenShipmentsBreakdownWidget::class,
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.pages.dashboard-tabs')
                    ->visible(fn (): bool => $this->canViewAnalytics()),
                $this->getWidgetsContentComponent(),
            ]);
    }

    /**
     * @return array<class-string|WidgetConfiguration>
     */
    private function analyticsWidgets(): array
    {
        $hasMultipleCarriers = $this->distinctCarriersLast30Days() > 1;

        if ($hasMultipleCarriers) {
            return [
                AnalyticsStatsOverview::class,
                ShippedShipmentsChart::class,
                CarrierBreakdownChart::class,
                CostPerPackageTrend::class,
            ];
        }

        return [
            AnalyticsStatsOverview::class,
            ShippedShipmentsChart::make(['fullWidth' => true]),
            CostPerPackageTrend::class,
        ];
    }

    private function distinctCarriersLast30Days(): int
    {
        return Cache::remember(self::CARRIER_COUNT_CACHE_KEY, 60, function (): int {
            $startDate = now(Location::timezone())->subDays(29)->startOfDay()->toDateString();

            return (int) DailyShippingStat::query()
                ->whereNotNull('carrier')
                ->where('date', '>=', $startDate)
                ->where('package_count', '>', 0)
                ->distinct('carrier')
                ->count('carrier');
        });
    }
}
