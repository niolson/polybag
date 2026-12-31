<?php

namespace App\Filament\Pages;

use App\DataTransferObjects\PackSlips\PackSlipRun;
use App\DataTransferObjects\WaveFilters;
use App\DataTransferObjects\WaveHoldCounts;
use App\Enums\DeliverabilityGroup;
use App\Enums\OrderShape;
use App\Enums\PackSlipQueueTab;
use App\Enums\PackSlipState;
use App\Enums\ShipByDue;
use App\Filament\Concerns\RefreshesNavigationBadges;
use App\Filament\Resources\PickBatches\PickBatchResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Support\NavigationBadgeCache;
use App\Models\PickBatch;
use App\Models\Shipment;
use App\Models\User;
use App\Services\PackSlips\PackSlipPrintRuns;
use App\Services\PackSlips\PackSlipQueue;
use App\Services\PackSlips\PackSlipViews;
use App\Services\SettingsService;
use App\Services\WaveFilterOptions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use LogicException;
use UnitEnum;

/**
 * Prints pack slips for open Shipments without any picking: the next N most urgent,
 * or a selection. A Shipment leaves the Not printed tab only once its slip is recorded
 * printed, by QZ Tray's acknowledgment or by Mark as printed on a view. The Printed tab
 * lists current slips, newest first, for reprinting a run that jammed.
 */
class PrintPackSlips extends Page implements HasTable
{
    use InteractsWithTable;
    use RefreshesNavigationBadges;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Print Pack Slips';

    protected static UnitEnum|string|null $navigationGroup = 'Picking';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'print-pack-slips';

    protected ?string $heading = 'Print Pack Slips';

    protected string $view = 'filament.pages.print-pack-slips';

    #[Url(as: 'tab')]
    public string $activeTab = PackSlipQueueTab::NotPrinted->value;

    /**
     * The filters live in the URL, in the shape the Shipments list reads, so a
     * Dashboard link (`waveUrl()`) opens the queue already narrowed.
     *
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    /**
     * Read once per request: the filter options, the warning and its message
     * all ask it.
     */
    private ?WaveFilterOptions $waveFilterOptions = null;

    /**
     * The queue with a Dashboard row's slice already selected.
     */
    public static function waveUrl(?int $clientId = null, ?int $channelId = null, ?int $shippingMethodId = null): string
    {
        $filters = array_filter([
            'client' => $clientId === null ? null : ['value' => $clientId],
            'channel' => $channelId === null ? null : ['values' => [$channelId]],
            'shipping_method' => $shippingMethodId === null ? null : ['values' => [$shippingMethodId]],
        ], fn (mixed $filter): bool => $filter !== null);

        return static::getUrl($filters === [] ? [] : ['filters' => $filters]);
    }

    public static function canAccess(): bool
    {
        return auth()->check() && app(SettingsService::class)->packSlipsEnabled();
    }

    /**
     * Takes a link's Client, Channel and Shipping Method IDs as `WaveFilters` reads
     * them, before Filament's option casts see them. Those casts drop a value that
     * is not a list of whole numbers, which would leave the filter empty, "All", one
     * click from "Print next N"; read here, it becomes 0 and matches nothing.
     */
    public function mount(): void
    {
        foreach (['client' => 'value', 'channel' => 'values', 'shipping_method' => 'values'] as $filter => $key) {
            if (! is_array($this->tableFilters[$filter] ?? null) || ! array_key_exists($key, $this->tableFilters[$filter])) {
                continue;
            }

            $state = $this->tableFilters[$filter][$key];

            $this->tableFilters[$filter][$key] = $key === 'value'
                ? (blank($state) ? null : (string) WaveFilters::id($state))
                : array_map(strval(...), WaveFilters::ids($state));
        }
    }

    /**
     * The Not Printed tab's count.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = NavigationBadgeCache::remember(NavigationBadgeCache::PACK_SLIPS_NOT_PRINTED, fn (): int => app(PackSlipQueue::class)
            ->notPrinted()
            ->reorder()
            ->count());

        return $count > 0 ? number_format($count) : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Pack slips not printed';
    }

    /**
     * QZ Tray's acknowledgment recorded a run, so its Shipments leave the list.
     */
    #[On('pack-slips-printed')]
    public function refreshQueue(): void
    {
        $this->deselectAllTableRecords();
        $this->refreshNavigationBadges(NavigationBadgeCache::PACK_SLIPS_NOT_PRINTED);
    }

    public function updatedActiveTab(): void
    {
        $this->resetPage();
        $this->deselectAllTableRecords();
    }

    public function activeTab(): PackSlipQueueTab
    {
        return PackSlipQueueTab::tryFrom($this->activeTab) ?? PackSlipQueueTab::NotPrinted;
    }

    /**
     * @return array{count: int, batches: EloquentCollection<int, PickBatch>}
     */
    public function leftOffForPickBatches(): array
    {
        return app(PackSlipQueue::class)->leftOffForPickBatches($this->queueFilters(), $this->activeTab());
    }

    /**
     * The Shipments the tab leaves off because they are on hold or awaiting
     * address validation.
     */
    public function leftOffForHolds(): WaveHoldCounts
    {
        return app(PackSlipQueue::class)->leftOffForHolds($this->queueFilters(), $this->activeTab());
    }

    public function pickBatchUrl(PickBatch $batch): ?string
    {
        if (! PickBatchResource::canAccess()) {
            return null;
        }

        return PickBatchResource::getUrl('view', ['record' => $batch]);
    }

    public function table(Table $table): Table
    {
        $multiClient = $this->multiClient();

        return $table
            ->query(fn (): Builder => app(PackSlipQueue::class)->tab($this->activeTab(), $this->queueFilters()))
            ->defaultKeySort(false)
            ->columns([
                Tables\Columns\TextColumn::make('shipment_reference')
                    ->label('Reference')
                    ->url(fn (Shipment $record): string => ShipmentResource::getUrl('view', ['record' => $record]))
                    // The queue applies the search, so the table and "Print next N" read the same state.
                    ->searchable(query: fn (Builder $query): Builder => $query),
                Tables\Columns\TextColumn::make('pack_slip_state')
                    ->label('Pack Slip')
                    ->state(fn (Shipment $record): ?PackSlipState => $record->packSlipIsOutOfDate() ? PackSlipState::ChangedSincePrinted : null)
                    ->badge()
                    ->visible(fn (): bool => $this->activeTab() === PackSlipQueueTab::NotPrinted),
                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->visible($multiClient),
                Tables\Columns\TextColumn::make('channel.name')
                    ->label('Channel'),
                Tables\Columns\TextColumn::make('shippingMethod.name')
                    ->label('Shipping Method'),
                Tables\Columns\TextColumn::make('full_name')
                    ->label('Name')
                    ->state(fn (Shipment $record): string => trim("{$record->first_name} {$record->last_name}")),
                // Ship By and Ordered are what the Not Printed tab is ordered by. Neither
                // sorts: the table and "Print next N" read one order.
                Tables\Columns\TextColumn::make('ship_by')
                    ->label('Ship By')
                    ->date()
                    ->placeholder('—')
                    ->color(fn (Shipment $record): ?string => $record->shipByColor()),
                Tables\Columns\TextColumn::make('ordered')
                    ->label('Ordered')
                    ->state(fn (Shipment $record): mixed => $record->ordered_at ?? $record->created_at)
                    ->since()
                    ->dateTimeTooltip(),
                Tables\Columns\TextColumn::make('pack_slip_printed_at')
                    ->label('Printed')
                    ->since()
                    ->dateTimeTooltip()
                    ->visible(fn (): bool => $this->activeTab() === PackSlipQueueTab::Printed),
                Tables\Columns\TextColumn::make('packSlipPrintedBy.name')
                    ->label('Printed by')
                    ->placeholder('—')
                    ->visible(fn (): bool => $this->activeTab() === PackSlipQueueTab::Printed),
            ])
            ->filters([
                // The queue applies these, so the table and "Print next N" read the same state.
                Tables\Filters\SelectFilter::make('client')
                    ->options(fn (): array => $this->waveFilterOptions()->clients())
                    ->query(fn (Builder $query): Builder => $query)
                    ->visible($multiClient),
                Tables\Filters\SelectFilter::make('channel')
                    ->multiple()
                    ->options(fn (): array => $this->waveFilterOptions()->channels())
                    ->query(fn (Builder $query): Builder => $query),
                Tables\Filters\SelectFilter::make('shipping_method')
                    ->label('Shipping Method')
                    ->multiple()
                    ->options(fn (): array => $this->waveFilterOptions()->shippingMethods())
                    ->query(fn (Builder $query): Builder => $query),
                Tables\Filters\SelectFilter::make('ship_by_due')
                    ->label('Ship By')
                    ->options(ShipByDue::class)
                    ->query(fn (Builder $query): Builder => $query),
                Tables\Filters\SelectFilter::make('order_shape')
                    ->label('Order Shape')
                    ->options(OrderShape::class)
                    ->query(fn (Builder $query): Builder => $query),
                Tables\Filters\SelectFilter::make('deliverability')
                    ->label('Deliverability')
                    ->options(DeliverabilityGroup::class)
                    ->query(fn (Builder $query): Builder => $query),
            ])
            ->deferFilters(false)
            ->toolbarActions([
                BulkAction::make('printSelected')
                    ->label('Print selected')
                    ->icon('heroicon-o-printer')
                    ->visible(fn (): bool => $this->activeTab() === PackSlipQueueTab::NotPrinted)
                    ->action(fn (EloquentCollection $records) => $this->print(
                        app(PackSlipQueue::class)->run($records->modelKeys()),
                    ))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('reprintSelected')
                    ->label('Reprint')
                    ->icon('heroicon-o-printer')
                    ->visible(fn (): bool => $this->activeTab() === PackSlipQueueTab::Printed)
                    ->action(fn (EloquentCollection $records) => $this->print(
                        app(PackSlipQueue::class)->run($records->modelKeys()),
                    ))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('viewSelected')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->action(function (EloquentCollection $records): void {
                        // Read again: an order held or closed since the page
                        // loaded leaves the run, and an empty one opens nothing.
                        $run = app(PackSlipQueue::class)->run($records->modelKeys());

                        if ($run->count() === 0) {
                            Notification::make()->warning()->title('No Pack Slips To Print')->send();

                            return;
                        }

                        $url = route('pack-slips.view', app(PackSlipViews::class)->put($run, $this->user()));

                        $this->js('window.open('.json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG).', "_blank")');

                        Notification::make()
                            ->title('Pack Slips Opened in a New Tab')
                            ->body('Mark them as printed there once they are on paper.')
                            ->actions([
                                Action::make('open')
                                    ->label('Open again')
                                    ->url($url, shouldOpenInNewTab: true),
                            ])
                            ->send();
                    }),
            ])
            ->emptyStateHeading(fn (): string => match ($this->activeTab()) {
                PackSlipQueueTab::NotPrinted => 'No pack slips waiting',
                PackSlipQueueTab::Printed => 'No pack slips printed',
            })
            ->emptyStateDescription(fn (): string => match ($this->activeTab()) {
                PackSlipQueueTab::NotPrinted => 'Every open Shipment has a current pack slip.',
                PackSlipQueueTab::Printed => 'Open Shipments appear here once their pack slip is printed.',
            })
            ->maxSelectableRecords(1000);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printNext')
                ->label(fn (): string => 'Print next '.$this->user()->pack_slip_batch_size)
                ->icon('heroicon-o-printer')
                ->hidden(fn (): bool => $this->activeTab() === PackSlipQueueTab::Printed)
                ->action(fn () => $this->print(app(PackSlipQueue::class)->run(
                    app(PackSlipQueue::class)->next($this->user()->pack_slip_batch_size, $this->queueFilters()),
                ))),
            Action::make('batchSize')
                ->label('Batch size')
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('gray')
                ->hidden(fn (): bool => $this->activeTab() === PackSlipQueueTab::Printed)
                ->fillForm(fn (): array => ['pack_slip_batch_size' => $this->user()->pack_slip_batch_size])
                ->schema([
                    TextInput::make('pack_slip_batch_size')
                        ->label('Batch size')
                        ->helperText('How many pack slips "Print next" takes. Remembered for you.')
                        ->integer()
                        ->minValue(1)
                        ->maxValue(1000)
                        ->required(),
                ])
                ->modalWidth('sm')
                ->action(function (array $data): void {
                    $this->user()->update(['pack_slip_batch_size' => (int) $data['pack_slip_batch_size']]);
                }),
        ];
    }

    private function print(PackSlipRun $run): void
    {
        if ($run->count() === 0) {
            Notification::make()->warning()->title('No Pack Slips To Print')->send();

            return;
        }

        // Each job is drawn by its own request as the browser sends it, and recorded on
        // its Shipments only when the browser redeems that job's receipt, once QZ Tray
        // reports the job sent.
        $this->dispatch('print-pack-slips', jobs: app(PackSlipPrintRuns::class)->stage($run, $this->user()));
    }

    /**
     * The filters naming a Client, Channel or Shipping Method the page does not
     * offer, as a link to a since-deleted record would. They stay applied and
     * match nothing, since "Print next N" is one click away.
     *
     * @return list<string>
     */
    public function unresolvedFilters(): array
    {
        return $this->waveFilterOptions()->unresolvedIn($this->queueFilters());
    }

    public function unresolvedFiltersMessage(): string
    {
        return WaveFilterOptions::describeUnresolved($this->unresolvedFilters(), 'no Shipments match');
    }

    /**
     * The table's filters as the queue reads them. The Client filter is hidden
     * with one Client, so a Client a link carries then is ignored: nothing on the
     * page would show or clear it.
     */
    private function queueFilters(): WaveFilters
    {
        $state = fn (string $filter, string $key): mixed => $this->getTableFilterState($filter)[$key] ?? null;

        return new WaveFilters(
            clientId: $this->multiClient() ? WaveFilters::id($state('client', 'value')) : null,
            channelIds: WaveFilters::ids($state('channel', 'values')),
            shippingMethodIds: WaveFilters::ids($state('shipping_method', 'values')),
            shipByDue: ShipByDue::fromState($state('ship_by_due', 'value')),
            orderShape: OrderShape::fromState($state('order_shape', 'value')),
            deliverability: DeliverabilityGroup::fromState($state('deliverability', 'value')),
            search: WaveFilters::search($this->getTableSearch()),
        );
    }

    private function waveFilterOptions(): WaveFilterOptions
    {
        return $this->waveFilterOptions ??= app(WaveFilterOptions::class);
    }

    private function multiClient(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false);
    }

    private function user(): User
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            throw new LogicException('Print Pack Slips needs a signed-in user.');
        }

        return $user;
    }
}
