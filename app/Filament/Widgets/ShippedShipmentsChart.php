<?php

namespace App\Filament\Widgets;

use App\Enums\Role;
use App\Models\DailyShippingStat;
use App\Models\Location;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;

class ShippedShipmentsChart extends ChartWidget
{
    protected ?string $heading = 'Packages Shipped';

    protected ?string $description = 'Total packages shipped per day';

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 1;

    public bool $fullWidth = false;

    public function getColumnSpan(): int|string|array
    {
        return $this->fullWidth ? 'full' : $this->columnSpan;
    }

    protected function getMaxHeight(): ?string
    {
        return $this->fullWidth ? '260px' : null;
    }

    protected function getOptions(): ?array
    {
        return $this->fullWidth ? ['maintainAspectRatio' => false] : null;
    }

    public ?string $filter = 'week';

    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Manager) ?? false;
    }

    protected function getFilters(): ?array
    {
        return [
            'week' => 'Last 7 days',
            'month' => 'Last 30 days',
        ];
    }

    protected function getData(): array
    {
        return Cache::remember("widget:shipped_chart:{$this->filter}", 60, function (): array {
            $days = $this->filter === 'month' ? 30 : 7;
            $startDate = now(Location::timezone())->subDays($days - 1)->startOfDay();

            $shipments = DailyShippingStat::query()
                ->where('date', '>=', $startDate->toDateString())
                ->selectRaw('date, SUM(package_count) as count')
                ->groupBy('date')
                ->orderBy('date')
                ->pluck('count', 'date')
                ->toArray();

            $labels = [];
            $data = [];

            for ($i = 0; $i < $days; $i++) {
                $date = $startDate->copy()->addDays($i);
                $dateKey = $date->format('Y-m-d');
                $labels[] = $date->format('M j');
                $data[] = $shipments[$dateKey] ?? 0;
            }

            return [
                'datasets' => [
                    [
                        'label' => 'Packages',
                        'data' => $data,
                        'backgroundColor' => 'rgba(79, 106, 245, 0.65)',
                        'borderColor' => 'rgb(79, 106, 245)',
                        'borderWidth' => 0,
                        'borderRadius' => 6,
                    ],
                ],
                'labels' => $labels,
            ];
        });
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
