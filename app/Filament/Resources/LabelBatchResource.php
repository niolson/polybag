<?php

namespace App\Filament\Resources;

use App\Enums\LabelBatchItemStatus;
use App\Enums\LabelBatchStatus;
use App\Enums\Role;
use App\Filament\Resources\LabelBatchResource\Pages;
use App\Filament\Resources\LabelBatchResource\RelationManagers\LabelBatchItemsRelationManager;
use App\Filament\Support\NavigationBadgeCache;
use App\Models\LabelBatch;
use App\Models\LabelBatchItem;
use App\Models\Location;
use App\Models\Package;
use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Cache;

class LabelBatchResource extends Resource
{
    protected static ?string $model = LabelBatch::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?string $navigationLabel = 'Label Batches';

    protected static ?string $modelLabel = 'Label Batch';

    protected static ?string $pluralModelLabel = 'Label Batches';

    protected static ?string $slug = 'batch-shipments';

    protected static \UnitEnum|string|null $navigationGroup = 'Fulfillment';

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        // Manager, as the Batch Ship action is: whoever starts a batch must be
        // able to open it to print the labels and read the failures.
        return (auth()->user()?->role->isAtLeast(Role::Manager) ?? false)
            && app(SettingsService::class)->get('batch_shipping_enabled', true);
    }

    /**
     * Batches needing someone: holding Labels still to print, or stalled.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = count(self::batchesNeedingAttention()['ids']);

        return $count > 0 ? number_format($count) : null;
    }

    /**
     * Warning while a batch in flight has stopped making progress, which is
     * what a stopped label queue worker looks like.
     */
    public static function getNavigationBadgeColor(): ?string
    {
        return self::batchesNeedingAttention()['stalled'] ? 'warning' : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return self::batchesNeedingAttention()['stalled']
            ? 'A label batch has stalled — is the label queue worker running?'
            : 'Batches with labels to print';
    }

    /**
     * Batches with `unprintedItems()`, read from the few shipped packages not
     * yet printed rather than every batch item, plus batches in flight that
     * have stalled. A stall usually comes before any Label succeeds, so it
     * counts on its own.
     *
     * @return array{ids: list<int>, stalled: bool}
     */
    private static function batchesNeedingAttention(): array
    {
        return Cache::remember(NavigationBadgeCache::LABEL_BATCHES_ATTENTION, NavigationBadgeCache::TTL, function (): array {
            $unprinted = LabelBatchItem::query()
                ->where('status', LabelBatchItemStatus::Success)
                ->whereIn('package_id', Package::query()->select('id')->whereNull('label_printed_at')->printable())
                ->distinct()
                ->pluck('label_batch_id');

            $stalled = LabelBatch::query()
                ->whereIn('status', [LabelBatchStatus::Pending, LabelBatchStatus::Processing])
                ->get()
                ->filter(fn (LabelBatch $batch): bool => $batch->isStalled())
                ->modelKeys();

            return [
                'ids' => $unprinted->merge($stalled)->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
                'stalled' => $stalled !== [],
            ];
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query
                ->with(['user', 'boxSize'])
                ->withCount([
                    'printableItems as printable_count',
                    'unprintedItems as unprinted_count',
                ]))
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->badge(),
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Started By'),
                Tables\Columns\TextColumn::make('boxSize.label')
                    ->label('Box Size'),
                Tables\Columns\TextColumn::make('total_shipments')
                    ->label('Total')
                    ->numeric(),
                Tables\Columns\TextColumn::make('successful_shipments')
                    ->label('Succeeded')
                    ->numeric()
                    ->color('success'),
                Tables\Columns\TextColumn::make('failed_shipments')
                    ->label('Failed')
                    ->numeric()
                    ->color('danger'),
                Tables\Columns\TextColumn::make('printed')
                    ->label('Printed')
                    ->badge()
                    // Counted against printable labels, not successful shipments: a
                    // label voided after the batch ran drops out of both figures.
                    ->state(fn (LabelBatch $record): string => ($record->printable_count - $record->unprinted_count)
                        .' / '.$record->printable_count)
                    ->color(fn (LabelBatch $record): string => $record->unprinted_count > 0 ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('total_cost')
                    ->label('Total Cost')
                    ->money('USD')
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->sortable(),
                Tables\Columns\TextColumn::make('completed_at')
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(LabelBatchStatus::class),
                Tables\Filters\SelectFilter::make('user')
                    ->relationship('user', 'name')
                    ->preload(),
                Tables\Filters\TernaryFilter::make('fully_printed')
                    ->label('Labels Printed')
                    ->trueLabel('All printed')
                    ->falseLabel('Has unprinted')
                    ->queries(
                        true: fn ($query) => $query->whereDoesntHave('unprintedItems'),
                        false: fn ($query) => $query->whereHas('unprintedItems'),
                    ),
                Tables\Filters\Filter::make('created_at')
                    ->columnSpan(2)
                    ->columns(2)
                    ->form([
                        Forms\Components\DatePicker::make('created_from')
                            ->label('Created From'),
                        Forms\Components\DatePicker::make('created_until')
                            ->label('Created Until'),
                    ])
                    ->query(function ($query, array $data) {
                        return $query
                            ->when($data['created_from'], fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                            ->when($data['created_until'], fn ($q, $d) => $q->whereDate('created_at', '<=', $d));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['created_from'] ?? null) {
                            $indicators['created_from'] = 'From '.$data['created_from'];
                        }
                        if ($data['created_until'] ?? null) {
                            $indicators['created_until'] = 'Until '.$data['created_until'];
                        }

                        return $indicators;
                    }),
            ], layout: FiltersLayout::Dropdown)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Actions\ViewAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            LabelBatchItemsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLabelBatches::route('/'),
            'view' => Pages\ViewLabelBatch::route('/{record}'),
        ];
    }
}
