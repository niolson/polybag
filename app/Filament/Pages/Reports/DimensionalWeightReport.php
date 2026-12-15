<?php

namespace App\Filament\Pages\Reports;

use App\Enums\Role;
use App\Filament\Concerns\DescribesReportRange;
use App\Filament\Resources\LabelBatchResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Support\LocalDateRange;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\Location;
use App\Models\PackageLabel;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\BillableWeight;
use App\Support\Csv;
use App\Support\DimensionalWeight;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Dimensional weight exposure over active (unvoided) Labels (`billable-weight/03`).
 *
 * Uses one consistent definition of a DIM-billed Label everywhere: a Label with
 * a carrier-reported `billable_weight` and a positive `packages.weight` where
 * `billable_weight > ceil(packages.weight)`. Every DIM-billed Label therefore
 * contributes positive excess billed pounds (`billable_weight - ceil(weight)`),
 * so counts, percentages, and excess-pound totals always agree.
 *
 * Active Labels with no recorded `billable_weight` (Shopify blind purchases,
 * FedEx One Rate, non-DIM USPS rates, or Labels bought before `billable-weight/01`)
 * are left out of the DIM-rate denominator and counted separately so percentages
 * are not skewed.
 */
class DimensionalWeightReport extends Page implements HasTable
{
    use DescribesReportRange;
    use InteractsWithTable;

    public const VIEW_BREAKDOWN = 'breakdown';

    public const VIEW_PACKAGES = 'packages';

    public const CUSTOM_BOX = 'custom';

    public const UNKNOWN_USER = 'unknown';

    public const NO_CATALOG_SERVICE = 'none';

    public const SOURCE_SINGLE = 'single';

    public const SOURCE_BATCH = 'batch';

    /**
     * The Group by choices, in the order the control lists them.
     *
     * @var array<string, string>
     */
    public const GROUPINGS = [
        'box_size' => 'Box Size',
        'user' => 'User (Label Buyer)',
        'source' => 'Workflow Source',
        'carrier_service' => 'Carrier / Service',
        'client' => 'Client',
    ];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationLabel = 'Dimensional Weight';

    protected static ?string $title = 'Dimensional Weight';

    protected static UnitEnum|string|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 34;

    protected string $view = 'filament.pages.reports.dimensional-weight-report';

    public string $viewMode = self::VIEW_BREAKDOWN;

    public string $groupBy = 'box_size';

    /**
     * Headline summary cached per filter state for the current render.
     *
     * @var array<string, array{active_labels: int, total_labels: int, excluded_labels: int, dim_labels: int, dim_rate: ?float, excess_lbs: float, dim_spend: float, unpriced_dim_labels: int}>
     */
    private array $summaryCache = [];

    /**
     * Breakdown rows cached per filter state and grouping for the current render.
     *
     * @var array<string, Collection<string, array<string, mixed>>>
     */
    private array $breakdownCache = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->role->isAtLeast(Role::Manager) ?? false;
    }

    /**
     * The Group by choices this install offers: Client only in multi-client
     * mode.
     *
     * @return array<string, string>
     */
    public function groupings(): array
    {
        return $this->multiClientEnabled()
            ? self::GROUPINGS
            : array_diff_key(self::GROUPINGS, ['client' => true]);
    }

    public function updatedViewMode(): void
    {
        if (! in_array($this->viewMode, [self::VIEW_BREAKDOWN, self::VIEW_PACKAGES], true)) {
            $this->viewMode = self::VIEW_BREAKDOWN;
        }

        $this->rebuildTablePreservingFilters();
    }

    public function updatedGroupBy(): void
    {
        if (! array_key_exists($this->groupBy, $this->groupings())) {
            $this->groupBy = 'box_size';
        }

        $this->rebuildTablePreservingFilters();
    }

    /**
     * Jump from a Breakdown row into the DIM-Billed Packages drilldown filtered
     * to that group while keeping the current date range and other filters.
     *
     * @param  array<string, mixed>  $record
     */
    public function drillDownToGroup(array $record): void
    {
        $filters = $this->tableFilters ?? [];

        foreach ($record['filters'] ?? [] as $filterKey => $filterValue) {
            if (is_string($filterKey) && $filterValue !== null && $filterValue !== '') {
                $filters[$filterKey] = ['value' => (string) $filterValue];
            }
        }

        $this->tableFilters = $filters;
        $this->viewMode = self::VIEW_PACKAGES;
        $this->rebuildTablePreservingFilters();
    }

    public function table(Table $table): Table
    {
        return $this->viewMode === self::VIEW_PACKAGES
            ? $this->packagesTable($table)
            : $this->breakdownTable($table);
    }

    private function breakdownTable(Table $table): Table
    {
        $groupings = $this->groupings();
        $heading = $groupings[$this->groupBy] ?? self::GROUPINGS['box_size'];

        return $table
            ->records(fn (?string $sortColumn, ?string $sortDirection, int $page, int $recordsPerPage): LengthAwarePaginator => $this->paginate(
                $this->sortedBreakdownRows($sortColumn, $sortDirection),
                $page,
                $recordsPerPage,
            ))
            ->columns([
                Tables\Columns\TextColumn::make('group')
                    ->label($heading)
                    ->description(fn (array $record): ?string => $record['description'] ?? null)
                    ->sortable(),
                Tables\Columns\TextColumn::make('total_labels')
                    ->label('Rated Labels')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('dim_labels')
                    ->label('DIM-Billed')
                    ->numeric()
                    ->color(fn (array $record): ?string => $record['dim_labels'] > 0 ? 'warning' : null)
                    ->sortable(),
                Tables\Columns\TextColumn::make('dim_rate')
                    ->label('DIM %')
                    ->formatStateUsing(fn (?float $state): string => self::percent($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('avg_actual_weight')
                    ->label('Avg Actual')
                    ->formatStateUsing(fn (?float $state): string => self::weight($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('avg_billable_weight')
                    ->label('Avg Billed')
                    ->formatStateUsing(fn (?float $state): string => self::weight($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('excess_lbs')
                    ->label('Excess Weight')
                    ->formatStateUsing(fn (float $state): string => self::excessWeight($state))
                    ->color(fn (array $record): ?string => $record['excess_lbs'] > 0 ? 'warning' : null)
                    ->sortable(),
                Tables\Columns\TextColumn::make('dim_spend')
                    ->label('DIM Postage')
                    ->money('USD')
                    ->description(fn (array $record): ?string => $record['unpriced_dim_labels'] > 0
                        ? number_format($record['unpriced_dim_labels']).' unpriced'
                        : null)
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('view_dim_labels')
                    ->label('View DIM labels')
                    ->icon('heroicon-o-magnifying-glass')
                    ->color('gray')
                    ->visible(fn (array $record): bool => $record['dim_labels'] > 0)
                    ->action(fn (array $record) => $this->drillDownToGroup($record)),
            ])
            ->filters($this->reportFilters(), layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            ->emptyStateHeading('No labels with billable weight in this range')
            ->emptyStateDescription(function (): ?string {
                $excluded = $this->getSummary()['excluded_labels'];

                return $excluded > 0
                    ? number_format($excluded).' active '.str('label')->plural($excluded).' in this range had no carrier-reported billable weight.'
                    : null;
            });
    }

    private function packagesTable(Table $table): Table
    {
        return $table
            ->query($this->drilldownQuery())
            ->defaultSort('package_labels.purchased_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('purchased_at')
                    ->label('Shipped')
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderBy('package_labels.purchased_at', $direction)),
                Tables\Columns\TextColumn::make('order_reference')
                    ->label('Order')
                    ->url(fn (PackageLabel $record): ?string => $record->getAttribute('shipment_id') !== null
                        ? ShipmentResource::getUrl('view', ['record' => $record->getAttribute('shipment_id')])
                        : null)
                    ->color('primary')
                    ->searchable(query: fn (EloquentBuilder $query, string $search): EloquentBuilder => $query->where('shipments.shipment_reference', 'like', "%{$search}%")),
                Tables\Columns\TextColumn::make('package_id')
                    ->label('Package')
                    ->formatStateUsing(fn (mixed $state): string => '#'.$state)
                    ->description(fn (PackageLabel $record): ?string => $record->tracking_number)
                    ->url(fn (PackageLabel $record): string => PackageResource::getUrl('view', ['record' => $record->package_id]))
                    ->color('primary')
                    ->searchable(query: fn (EloquentBuilder $query, string $search): EloquentBuilder => $query->where('package_labels.tracking_number', 'like', "%{$search}%")),
                Tables\Columns\TextColumn::make('client_name')
                    ->label('Client')
                    ->placeholder('—')
                    ->visible(fn (): bool => $this->multiClientEnabled()),
                Tables\Columns\TextColumn::make('box_size_label')
                    ->label('Box Size')
                    ->state(fn (PackageLabel $record): string => $record->getAttribute('box_size_label') ?? 'Custom box')
                    ->description(fn (PackageLabel $record): ?string => self::dimensionsLabel(
                        $record->getAttribute('box_length'),
                        $record->getAttribute('box_width'),
                        $record->getAttribute('box_height'),
                    ))
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderByRaw('COALESCE(box_sizes.label, ?) '.$direction, ['Custom box'])),
                Tables\Columns\TextColumn::make('actual_weight')
                    ->label('Actual')
                    ->formatStateUsing(fn (mixed $state): string => BillableWeight::format((float) $state))
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderBy('packages.weight', $direction)),
                Tables\Columns\TextColumn::make('billable_weight')
                    ->label('Billed')
                    ->formatStateUsing(fn (mixed $state): string => BillableWeight::format((float) $state))
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderBy('package_labels.billable_weight', $direction)),
                Tables\Columns\TextColumn::make('excess_lbs')
                    ->label('Excess')
                    ->formatStateUsing(fn (mixed $state): string => '+'.BillableWeight::format((float) $state))
                    ->color('warning')
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderByRaw('(package_labels.billable_weight - CEIL(packages.weight)) '.$direction)),
                Tables\Columns\TextColumn::make('carrier_service')
                    ->label('Carrier / Service')
                    ->state(fn (PackageLabel $record): string => self::formatCarrierService(
                        $record->carrier,
                        $record->carrierService->name ?? $record->service,
                    ))
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query
                        ->orderBy('package_labels.carrier', $direction)
                        ->orderByRaw('COALESCE(carrier_services.name, package_labels.service, ?) '.$direction, [''])),
                Tables\Columns\TextColumn::make('workflow_source')
                    ->label('Source')
                    ->badge()
                    ->state(fn (PackageLabel $record): string => $record->label_batch_id !== null
                        ? 'Batch #'.$record->label_batch_id
                        : 'Single Ship')
                    ->color(fn (PackageLabel $record): string => $record->label_batch_id !== null ? 'info' : 'gray')
                    ->url(fn (PackageLabel $record): ?string => $record->label_batch_id !== null
                        ? LabelBatchResource::getUrl('view', ['record' => $record->label_batch_id])
                        : null)
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderByRaw('(package_labels.label_batch_id IS NOT NULL) '.$direction)),
                Tables\Columns\TextColumn::make('purchasedBy.name')
                    ->label('User')
                    ->placeholder('—')
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderBy('users.name', $direction)),
                Tables\Columns\TextColumn::make('cost')
                    ->label('Cost')
                    ->money('USD')
                    ->placeholder('Not reported')
                    ->sortable(query: fn (EloquentBuilder $query, string $direction): EloquentBuilder => $query->orderBy('package_labels.cost', $direction)),
            ])
            ->filters($this->reportFilters(), layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            ->emptyStateHeading('No DIM-billed labels in this range');
    }

    /**
     * Filters shared by both views so switching between Breakdown and
     * DIM-Billed Packages preserves every active filter.
     *
     * @return list<Tables\Filters\BaseFilter>
     */
    private function reportFilters(): array
    {
        return [
            Tables\Filters\Filter::make('date_range')
                ->form([
                    DatePicker::make('from')
                        ->default(LocalDateRange::now()->subDays(30)->format('Y-m-d')),
                    DatePicker::make('until'),
                ])
                ->columns(2)
                ->columnSpan(2)
                ->default()
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => LocalDateRange::apply(
                    $query,
                    'package_labels.purchased_at',
                    $data['from'] ?? null,
                    $data['until'] ?? null,
                )),
            Tables\Filters\SelectFilter::make('box_size')
                ->label('Box Size')
                ->options(fn (): array => [self::CUSTOM_BOX => 'Custom box']
                    + BoxSize::query()->orderBy('label')->pluck('label', 'id')->all())
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => match ($value = $data['value'] ?? null) {
                    null, '' => $query,
                    self::CUSTOM_BOX => $query->whereNull('packages.box_size_id'),
                    default => $query->where('packages.box_size_id', $value),
                }),
            Tables\Filters\SelectFilter::make('source')
                ->label('Workflow Source')
                ->options([
                    self::SOURCE_SINGLE => 'Single Ship',
                    self::SOURCE_BATCH => 'Batch Ship',
                ])
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => match ($data['value'] ?? null) {
                    self::SOURCE_BATCH => $query->whereNotNull('package_labels.label_batch_id'),
                    self::SOURCE_SINGLE => $query->whereNull('package_labels.label_batch_id'),
                    default => $query,
                }),
            Tables\Filters\SelectFilter::make('user')
                ->label('User (Label Buyer)')
                ->options(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all()
                    + [self::UNKNOWN_USER => 'Unknown user'])
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => match ($value = $data['value'] ?? null) {
                    null, '' => $query,
                    self::UNKNOWN_USER => $query->whereNull('package_labels.purchased_by_user_id'),
                    default => $query->where('package_labels.purchased_by_user_id', $value),
                }),
            Tables\Filters\SelectFilter::make('carrier')
                ->label('Carrier')
                ->options(fn (): array => PackageLabel::query()
                    ->whereNull('voided_at')
                    ->whereNotNull('carrier')
                    ->distinct()
                    ->pluck('carrier')
                    ->mapWithKeys(fn (string $carrier): array => [$carrier => Carrier::labelForName($carrier)])
                    ->sort()
                    ->all())
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => $query->when(
                    $data['value'] ?? null,
                    fn (EloquentBuilder $query, string $carrier): EloquentBuilder => $query->where('package_labels.carrier', $carrier),
                )),
            Tables\Filters\SelectFilter::make('service')
                ->label('Service')
                ->options(fn (): array => CarrierService::query()
                    ->with('carrier')
                    ->whereIn('id', PackageLabel::query()
                        ->whereNull('voided_at')
                        ->whereNotNull('carrier_service_id')
                        ->select('carrier_service_id'))
                    ->get()
                    ->mapWithKeys(fn (CarrierService $service): array => [$service->id => $service->displayName()])
                    ->sort()
                    ->all()
                    + [self::NO_CATALOG_SERVICE => 'Not a catalog service'])
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => match ($value = $data['value'] ?? null) {
                    null, '' => $query,
                    self::NO_CATALOG_SERVICE => $query->whereNull('package_labels.carrier_service_id'),
                    default => $query->where('package_labels.carrier_service_id', $value),
                }),
            Tables\Filters\SelectFilter::make('client')
                ->label('Client')
                ->options(fn (): array => Client::query()->orderBy('name')->pluck('name', 'id')->all())
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => $query->when(
                    $data['value'] ?? null,
                    fn (EloquentBuilder $query, string $clientId): EloquentBuilder => $query->where('shipments.client_id', $clientId),
                ))
                ->visible(fn (): bool => $this->multiClientEnabled()),
            Tables\Filters\SelectFilter::make('location')
                ->label('Location')
                ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                ->query(fn (EloquentBuilder $query, array $data): EloquentBuilder => $query->when(
                    $data['value'] ?? null,
                    fn (EloquentBuilder $query, string $locationId): EloquentBuilder => $query->where('packages.location_id', $locationId),
                ))
                ->visible(fn (): bool => $this->multiLocationEnabled()),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_csv')
                ->label('Export CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (): StreamedResponse => $this->exportCsv()),
        ];
    }

    public function exportCsv(int $chunkSize = 500): StreamedResponse
    {
        if ($this->viewMode === self::VIEW_PACKAGES) {
            return $this->streamPackagesCsv($chunkSize);
        }

        return $this->streamBreakdownCsv();
    }

    private function streamBreakdownCsv(): StreamedResponse
    {
        $rows = $this->sortedBreakdownRows($this->getTableSortColumn(), $this->getTableSortDirection());
        $heading = $this->groupings()[$this->groupBy] ?? self::GROUPINGS['box_size'];
        $filename = 'dimensional-weight-by-'.str_replace('_', '-', $this->groupBy).'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows, $heading): void {
            $out = fopen('php://output', 'w');
            Csv::writeRow($out, [
                $heading,
                'Rated Labels',
                'DIM-Billed Labels',
                'DIM %',
                'Avg Actual Weight (lb)',
                'Avg Billed Weight (lb)',
                'Excess Billed Weight (lb)',
                'DIM Postage',
                'Unpriced DIM Labels',
            ]);

            foreach ($rows as $row) {
                Csv::writeRow($out, [
                    $row['group'],
                    $row['total_labels'],
                    $row['dim_labels'],
                    self::decimal($row['dim_rate'], 1),
                    self::decimal($row['avg_actual_weight'], 2),
                    self::decimal($row['avg_billable_weight'], 2),
                    self::decimal($row['excess_lbs'], 2),
                    number_format((float) $row['dim_spend'], 2, '.', ''),
                    $row['unpriced_dim_labels'],
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    private function streamPackagesCsv(int $chunkSize = 500): StreamedResponse
    {
        $query = $this->getFilteredSortedTableQuery();
        $filename = 'dimensional-weight-packages-'.now()->format('Y-m-d').'.csv';
        $timezone = Location::timezone();
        $multiClient = $this->multiClientEnabled();

        return response()->streamDownload(function () use ($query, $chunkSize, $timezone, $multiClient): void {
            $out = fopen('php://output', 'w');

            $headers = ['Shipped', 'Order', 'Package ID', 'Tracking'];
            if ($multiClient) {
                $headers[] = 'Client';
            }
            $headers = [
                ...$headers,
                'Box Size',
                'Actual Weight (lb)',
                'Billable Weight (lb)',
                'Excess Weight (lb)',
                'Carrier',
                'Service',
                'Workflow Source',
                'Label Batch ID',
                'User',
                'Cost',
            ];
            Csv::writeRow($out, $headers);

            foreach ($query?->orderBy('package_labels.id')->lazy($chunkSize) ?? [] as $label) {
                if (! $label instanceof PackageLabel) {
                    continue;
                }

                $row = [
                    $label->purchased_at?->setTimezone($timezone)->format('Y-m-d H:i:s P'),
                    $label->getAttribute('order_reference'),
                    $label->package_id,
                    $label->tracking_number,
                ];
                if ($multiClient) {
                    $row[] = $label->getAttribute('client_name');
                }
                $row = [
                    ...$row,
                    $label->getAttribute('box_size_label') ?? 'Custom box',
                    self::decimal((float) $label->getAttribute('actual_weight'), 2),
                    self::decimal((float) $label->billable_weight, 2),
                    self::decimal((float) $label->getAttribute('excess_lbs'), 2),
                    filled($label->carrier) ? Carrier::labelForName($label->carrier) : null,
                    $label->carrierService->name ?? $label->service,
                    $label->label_batch_id !== null ? 'Batch Ship' : 'Single Ship',
                    $label->label_batch_id,
                    $label->purchasedBy?->name,
                    $label->cost,
                ];

                Csv::writeRow($out, $row);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Headline metrics across the active filters.
     *
     * @return array{active_labels: int, total_labels: int, excluded_labels: int, dim_labels: int, dim_rate: ?float, excess_lbs: float, dim_spend: float, unpriced_dim_labels: int}
     */
    public function getSummary(): array
    {
        $filters = $this->activeFilters();
        $key = json_encode($filters);

        if (isset($this->summaryCache[$key])) {
            return $this->summaryCache[$key];
        }

        $row = $this->baseActiveLabelsQuery($filters)
            ->selectRaw('COUNT(*) as active_labels')
            ->selectRaw('SUM(CASE WHEN package_labels.billable_weight IS NOT NULL AND packages.weight IS NOT NULL AND packages.weight > 0 THEN 1 ELSE 0 END) as total_labels')
            ->selectRaw('SUM(CASE WHEN package_labels.billable_weight IS NOT NULL AND packages.weight IS NOT NULL AND packages.weight > 0 AND package_labels.billable_weight > CEIL(packages.weight) THEN 1 ELSE 0 END) as dim_labels')
            ->selectRaw('COALESCE(SUM(CASE WHEN package_labels.billable_weight IS NOT NULL AND packages.weight IS NOT NULL AND packages.weight > 0 AND package_labels.billable_weight > CEIL(packages.weight) THEN package_labels.billable_weight - CEIL(packages.weight) ELSE 0 END), 0) as excess_lbs')
            ->selectRaw('COALESCE(SUM(CASE WHEN package_labels.billable_weight IS NOT NULL AND packages.weight IS NOT NULL AND packages.weight > 0 AND package_labels.billable_weight > CEIL(packages.weight) THEN COALESCE(package_labels.cost, 0) ELSE 0 END), 0) as dim_spend')
            ->selectRaw('SUM(CASE WHEN package_labels.billable_weight IS NOT NULL AND packages.weight IS NOT NULL AND packages.weight > 0 AND package_labels.billable_weight > CEIL(packages.weight) AND package_labels.cost IS NULL THEN 1 ELSE 0 END) as unpriced_dim_labels')
            ->first();

        $activeLabels = (int) ($row->active_labels ?? 0);
        $totalLabels = (int) ($row->total_labels ?? 0);
        $dimLabels = (int) ($row->dim_labels ?? 0);

        return $this->summaryCache[$key] = [
            'active_labels' => $activeLabels,
            'total_labels' => $totalLabels,
            'excluded_labels' => max(0, $activeLabels - $totalLabels),
            'dim_labels' => $dimLabels,
            'dim_rate' => $totalLabels > 0 ? round($dimLabels / $totalLabels * 100, 1) : null,
            'excess_lbs' => round((float) ($row->excess_lbs ?? 0), 2),
            'dim_spend' => round((float) ($row->dim_spend ?? 0), 2),
            'unpriced_dim_labels' => (int) ($row->unpriced_dim_labels ?? 0),
        ];
    }

    public static function percent(?float $rate): string
    {
        return $rate === null ? '—' : number_format($rate, 1).'%';
    }

    public static function weight(?float $pounds): string
    {
        return $pounds === null ? '—' : BillableWeight::format(round($pounds, 2));
    }

    public static function excessWeight(float $pounds): string
    {
        $rounded = round($pounds, 2);

        return $rounded > 0 ? '+'.BillableWeight::format($rounded) : '0 lb';
    }

    private static function decimal(?float $value, int $places): ?string
    {
        return $value === null ? null : number_format($value, $places, '.', '');
    }

    private static function dimensionsLabel(mixed $length, mixed $width, mixed $height): ?string
    {
        if ($length === null || $width === null || $height === null) {
            return null;
        }

        return sprintf(
            '%s" × %s" × %s"',
            DimensionalWeight::formatInches((float) $length),
            DimensionalWeight::formatInches((float) $width),
            DimensionalWeight::formatInches((float) $height),
        );
    }

    private static function formatCarrierService(?string $carrier, ?string $serviceName): string
    {
        $carrierLabel = filled($carrier) ? Carrier::labelForName($carrier) : 'Unknown carrier';

        if (blank($serviceName)) {
            return $carrierLabel.' (not a catalog service)';
        }

        if (stripos($serviceName, $carrierLabel) === 0) {
            return $serviceName;
        }

        return $carrierLabel.' '.$serviceName;
    }

    /**
     * Active DIM-billed Labels for the drilldown table.
     *
     * @return EloquentBuilder<PackageLabel>
     */
    private function drilldownQuery(): EloquentBuilder
    {
        return PackageLabel::query()
            ->whereNull('package_labels.voided_at')
            ->join('packages', 'package_labels.package_id', '=', 'packages.id')
            ->join('shipments', 'packages.shipment_id', '=', 'shipments.id')
            ->leftJoin('box_sizes', 'packages.box_size_id', '=', 'box_sizes.id')
            ->leftJoin('users', 'package_labels.purchased_by_user_id', '=', 'users.id')
            ->leftJoin('carrier_services', 'package_labels.carrier_service_id', '=', 'carrier_services.id')
            ->leftJoin('clients', 'shipments.client_id', '=', 'clients.id')
            ->whereNotNull('package_labels.billable_weight')
            ->whereNotNull('packages.weight')
            ->where('packages.weight', '>', 0)
            ->whereRaw('package_labels.billable_weight > CEIL(packages.weight)')
            ->select([
                'package_labels.*',
                'shipments.id as shipment_id',
                'shipments.shipment_reference as order_reference',
                'clients.name as client_name',
                'box_sizes.label as box_size_label',
                'box_sizes.length as box_length',
                'box_sizes.width as box_width',
                'box_sizes.height as box_height',
                'packages.weight as actual_weight',
            ])
            ->selectRaw('(package_labels.billable_weight - CEIL(packages.weight)) as excess_lbs')
            ->with(['purchasedBy', 'carrierService']);
    }

    /**
     * Base query over active Labels matching the current filter state, shared by
     * both the headline summary and the grouped breakdown.
     *
     * @param  array{from: ?string, until: ?string, box_size: ?string, source: ?string, user: ?string, carrier: ?string, service: ?string, client: ?string, location: ?string}  $filters
     */
    private function baseActiveLabelsQuery(array $filters): QueryBuilder
    {
        $bounds = LocalDateRange::utcBounds($filters['from'], $filters['until']);

        return DB::table('package_labels')
            ->join('packages', 'package_labels.package_id', '=', 'packages.id')
            ->join('shipments', 'packages.shipment_id', '=', 'shipments.id')
            ->whereNull('package_labels.voided_at')
            ->when($bounds['from'], fn (QueryBuilder $query, string $bound): QueryBuilder => $query->where('package_labels.purchased_at', '>=', $bound))
            ->when($bounds['until'], fn (QueryBuilder $query, string $bound): QueryBuilder => $query->where('package_labels.purchased_at', '<', $bound))
            ->when($filters['box_size'] !== null, fn (QueryBuilder $query): QueryBuilder => $filters['box_size'] === self::CUSTOM_BOX
                ? $query->whereNull('packages.box_size_id')
                : $query->where('packages.box_size_id', $filters['box_size']))
            ->when($filters['source'] === self::SOURCE_BATCH, fn (QueryBuilder $query): QueryBuilder => $query->whereNotNull('package_labels.label_batch_id'))
            ->when($filters['source'] === self::SOURCE_SINGLE, fn (QueryBuilder $query): QueryBuilder => $query->whereNull('package_labels.label_batch_id'))
            ->when($filters['user'] !== null, fn (QueryBuilder $query): QueryBuilder => $filters['user'] === self::UNKNOWN_USER
                ? $query->whereNull('package_labels.purchased_by_user_id')
                : $query->where('package_labels.purchased_by_user_id', $filters['user']))
            ->when($filters['carrier'] !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('package_labels.carrier', $filters['carrier']))
            ->when($filters['service'] !== null, fn (QueryBuilder $query): QueryBuilder => $filters['service'] === self::NO_CATALOG_SERVICE
                ? $query->whereNull('package_labels.carrier_service_id')
                : $query->where('package_labels.carrier_service_id', $filters['service']))
            ->when($filters['client'] !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('shipments.client_id', $filters['client']))
            ->when($filters['location'] !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('packages.location_id', $filters['location']));
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $rows
     * @return LengthAwarePaginator<string, array<string, mixed>>
     */
    private function paginate(Collection $rows, int $page, int $recordsPerPage): LengthAwarePaginator
    {
        return new LengthAwarePaginator($rows->forPage($page, $recordsPerPage), $rows->count(), $recordsPerPage, $page);
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    private function sortedBreakdownRows(?string $sortColumn, ?string $sortDirection): Collection
    {
        $column = filled($sortColumn) ? $sortColumn : 'dim_labels';
        $descending = blank($sortColumn) ? true : $sortDirection === 'desc';

        return $this->groupedBreakdownRows()
            ->sortBy(fn (array $row): mixed => $row[$column] ?? -1, SORT_REGULAR, $descending);
    }

    /**
     * One aggregated row per active group, computed in SQL so large date ranges
     * do not load individual Labels into PHP.
     *
     * @return Collection<string, array<string, mixed>>
     */
    private function groupedBreakdownRows(): Collection
    {
        $filters = $this->activeFilters();
        $cacheKey = json_encode([$this->groupBy, $filters]);

        if (isset($this->breakdownCache[$cacheKey])) {
            return $this->breakdownCache[$cacheKey];
        }

        $query = $this->baseActiveLabelsQuery($filters)
            ->whereNotNull('package_labels.billable_weight')
            ->whereNotNull('packages.weight')
            ->where('packages.weight', '>', 0);

        $this->applyGrouping($query);

        $query
            ->selectRaw('COUNT(*) as total_labels')
            ->selectRaw('SUM(CASE WHEN package_labels.billable_weight > CEIL(packages.weight) THEN 1 ELSE 0 END) as dim_labels')
            ->selectRaw('AVG(packages.weight) as avg_actual_weight')
            ->selectRaw('AVG(package_labels.billable_weight) as avg_billable_weight')
            ->selectRaw('COALESCE(SUM(CASE WHEN package_labels.billable_weight > CEIL(packages.weight) THEN package_labels.billable_weight - CEIL(packages.weight) ELSE 0 END), 0) as excess_lbs')
            ->selectRaw('COALESCE(SUM(CASE WHEN package_labels.billable_weight > CEIL(packages.weight) THEN COALESCE(package_labels.cost, 0) ELSE 0 END), 0) as dim_spend')
            ->selectRaw('SUM(CASE WHEN package_labels.billable_weight > CEIL(packages.weight) AND package_labels.cost IS NULL THEN 1 ELSE 0 END) as unpriced_dim_labels');

        /** @var Collection<string, array<string, mixed>> $rows */
        $rows = $query->get()->mapWithKeys(function (stdClass $row): array {
            $totalLabels = (int) $row->total_labels;
            $dimLabels = (int) $row->dim_labels;
            $meta = $this->formatGroupMeta($row);

            return [
                $meta['key'] => [
                    'group' => $meta['label'],
                    'description' => $meta['description'],
                    'filters' => $meta['filters'],
                    'total_labels' => $totalLabels,
                    'dim_labels' => $dimLabels,
                    'dim_rate' => $totalLabels > 0 ? round($dimLabels / $totalLabels * 100, 1) : null,
                    'avg_actual_weight' => round((float) $row->avg_actual_weight, 2),
                    'avg_billable_weight' => round((float) $row->avg_billable_weight, 2),
                    'excess_lbs' => round((float) $row->excess_lbs, 2),
                    'dim_spend' => round((float) $row->dim_spend, 2),
                    'unpriced_dim_labels' => (int) $row->unpriced_dim_labels,
                ],
            ];
        });

        return $this->breakdownCache[$cacheKey] = $rows;
    }

    private function applyGrouping(QueryBuilder $query): void
    {
        match ($this->groupBy) {
            'user' => $query
                ->leftJoin('users', 'package_labels.purchased_by_user_id', '=', 'users.id')
                ->addSelect([
                    'package_labels.purchased_by_user_id as group_id',
                    'users.name as group_label',
                ])
                ->groupBy('package_labels.purchased_by_user_id', 'users.name'),
            'source' => $query
                ->selectRaw("CASE WHEN package_labels.label_batch_id IS NOT NULL THEN 'batch' ELSE 'single' END as source_key")
                ->groupByRaw("CASE WHEN package_labels.label_batch_id IS NOT NULL THEN 'batch' ELSE 'single' END"),
            'carrier_service' => $query
                ->leftJoin('carrier_services', 'package_labels.carrier_service_id', '=', 'carrier_services.id')
                ->addSelect([
                    'package_labels.carrier as carrier_name',
                    'package_labels.carrier_service_id as service_id',
                    'carrier_services.name as service_name',
                ])
                ->groupBy('package_labels.carrier', 'package_labels.carrier_service_id', 'carrier_services.name'),
            'client' => $query
                ->leftJoin('clients', 'shipments.client_id', '=', 'clients.id')
                ->addSelect([
                    'shipments.client_id as group_id',
                    'clients.name as group_label',
                ])
                ->groupBy('shipments.client_id', 'clients.name'),
            default => $query
                ->leftJoin('box_sizes', 'packages.box_size_id', '=', 'box_sizes.id')
                ->addSelect([
                    'packages.box_size_id as group_id',
                    'box_sizes.label as group_label',
                    'box_sizes.length as box_length',
                    'box_sizes.width as box_width',
                    'box_sizes.height as box_height',
                ])
                ->groupBy('packages.box_size_id', 'box_sizes.label', 'box_sizes.length', 'box_sizes.width', 'box_sizes.height'),
        };
    }

    /**
     * @return array{key: string, label: string, description: ?string, filters: array<string, ?string>}
     */
    private function formatGroupMeta(stdClass $row): array
    {
        return match ($this->groupBy) {
            'user' => [
                'key' => 'user:'.($row->group_id ?? self::UNKNOWN_USER),
                'label' => $row->group_label ?? 'Unknown user',
                'description' => null,
                'filters' => ['user' => $row->group_id === null ? self::UNKNOWN_USER : (string) $row->group_id],
            ],
            'source' => [
                'key' => 'source:'.$row->source_key,
                'label' => $row->source_key === self::SOURCE_BATCH ? 'Batch Ship' : 'Single Ship',
                'description' => null,
                'filters' => ['source' => (string) $row->source_key],
            ],
            'carrier_service' => [
                'key' => 'carrier_service:'.($row->carrier_name ?? '').'|'.($row->service_id ?? ''),
                'label' => self::formatCarrierService($row->carrier_name, $row->service_name),
                'description' => null,
                'filters' => [
                    'carrier' => filled($row->carrier_name) ? (string) $row->carrier_name : null,
                    'service' => $row->service_id === null ? self::NO_CATALOG_SERVICE : (string) $row->service_id,
                ],
            ],
            'client' => [
                'key' => 'client:'.($row->group_id ?? 'none'),
                'label' => $row->group_label ?? 'No client',
                'description' => null,
                'filters' => ['client' => $row->group_id === null ? null : (string) $row->group_id],
            ],
            default => [
                'key' => 'box:'.($row->group_id ?? self::CUSTOM_BOX),
                'label' => $row->group_id === null ? 'Custom box' : (string) ($row->group_label ?? 'Box #'.$row->group_id),
                'description' => $row->group_id === null
                    ? null
                    : self::dimensionsLabel($row->box_length, $row->box_width, $row->box_height),
                'filters' => ['box_size' => $row->group_id === null ? self::CUSTOM_BOX : (string) $row->group_id],
            ],
        };
    }

    /**
     * @return array{from: ?string, until: ?string, box_size: ?string, source: ?string, user: ?string, carrier: ?string, service: ?string, client: ?string, location: ?string}
     */
    private function activeFilters(): array
    {
        $dateRange = $this->tableFilters['date_range'] ?? [];

        return [
            'from' => filled($dateRange['from'] ?? null) ? (string) $dateRange['from'] : null,
            'until' => filled($dateRange['until'] ?? null) ? (string) $dateRange['until'] : null,
            'box_size' => $this->filterValue('box_size'),
            'source' => $this->filterValue('source'),
            'user' => $this->filterValue('user'),
            'carrier' => $this->filterValue('carrier'),
            'service' => $this->filterValue('service'),
            'client' => $this->filterValue('client', $this->multiClientEnabled()),
            'location' => $this->filterValue('location', $this->multiLocationEnabled()),
        ];
    }

    private function filterValue(string $filter, bool $enabled = true): ?string
    {
        if (! $enabled) {
            return null;
        }

        $value = $this->tableFilters[$filter]['value'] ?? null;

        return filled($value) ? (string) $value : null;
    }

    private function rebuildTablePreservingFilters(): void
    {
        $this->summaryCache = [];
        $this->breakdownCache = [];
        $this->tableSort = null;
        $this->tableSearch = '';
        $this->bootedInteractsWithTable();
        $this->getTableFiltersForm()->fill($this->tableFilters);
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    private function multiClientEnabled(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false);
    }

    private function multiLocationEnabled(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_location_enabled', false);
    }
}
