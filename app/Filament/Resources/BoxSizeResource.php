<?php

namespace App\Filament\Resources;

use App\Enums\BoxSizeType;
use App\Enums\CarrierPackaging;
use App\Filament\Resources\BoxSizeResource\Pages;
use App\Models\BoxSize;
use App\Services\SettingsService;
use App\Support\DimensionalWeight;
use BackedEnum;
use Filament\Actions;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

class BoxSizeResource extends Resource
{
    protected static ?string $model = BoxSize::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-square-3-stack-3d';

    protected static \UnitEnum|string|null $navigationGroup = 'Shipping Setup';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Components\Section::make('Identification')
                    ->schema([
                        Forms\Components\TextInput::make('label')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\Select::make('type')
                            ->options(BoxSizeType::class)
                            ->required(),
                        Forms\Components\Toggle::make('active')
                            ->default(true)
                            ->inline(false)
                            ->helperText('Inactive box sizes stay here but are left off the barcode sheet, the Pack lookup and the box pickers.'),
                    ])->columns(3),
                Components\Section::make('Dimensions')
                    ->schema([
                        Forms\Components\TextInput::make('length')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(999)
                            ->suffix('in')
                            ->live(onBlur: true),
                        Forms\Components\TextInput::make('width')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(999)
                            ->suffix('in')
                            ->live(onBlur: true),
                        Forms\Components\TextInput::make('height')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(999)
                            ->suffix('in')
                            ->live(onBlur: true),
                        Forms\Components\TextInput::make('max_weight')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(150)
                            ->suffix('lbs'),
                        Forms\Components\TextInput::make('empty_weight')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(50)
                            ->suffix('lbs'),
                        TextEntry::make('dimensional_weight_summary')
                            ->hiddenLabel()
                            ->state(fn (Get $get): ?HtmlString => self::renderDimensionalWeightSummary($get))
                            ->visible(fn (Get $get): bool => self::dimensionalWeightSummary($get) !== null)
                            ->columnSpanFull(),
                    ])->columns(5),
                Components\Section::make('Carrier Settings')
                    ->schema([
                        Forms\Components\Select::make('carrier_packaging')
                            ->label('Carrier Packaging')
                            ->options(CarrierPackaging::groupedOptions())
                            ->nullable()
                            ->placeholder('Own packaging')
                            ->live()
                            ->helperText('A carrier packaging is only useful for a carrier whose account or reseller can rate it: declaring a FedEx Pak on a UPS-only install simply yields no matching rates.'),
                    ]),
                Components\Section::make('Billing')
                    ->visible(fn () => app(SettingsService::class)->get('multi_client_enabled', false))
                    ->schema([
                        Forms\Components\TextInput::make('materials_cost')
                            ->label('Materials Cost')
                            ->numeric()
                            ->prefix('$')
                            ->step(0.01)
                            ->minValue(0)
                            ->rules(['min:0'])
                            ->placeholder('0.00')
                            ->helperText('Packaging material cost charged per shipment using this box.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('label')
                    ->searchable(),
                Tables\Columns\TextColumn::make('type')
                    ->formatStateUsing(fn ($state) => $state?->getLabel()),
                Tables\Columns\ToggleColumn::make('active'),
                Tables\Columns\TextColumn::make('length')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('width')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('height')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('dim_weight')
                    ->label('DIM (÷139)')
                    ->state(function (BoxSize $record): string {
                        if ($record->isFlatRatePackaging()) {
                            return 'Flat rate';
                        }

                        $dimWeight = $record->referenceDimensionalWeight();

                        return $dimWeight !== null ? "{$dimWeight} lb" : '—';
                    })
                    ->color(fn (BoxSize $record): ?string => $record->isFlatRatePackaging() ? 'gray' : null),
                Tables\Columns\TextColumn::make('max_weight')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('empty_weight')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('materials_cost')
                    ->label('Materials Cost')
                    ->money('USD')
                    ->sortable()
                    ->placeholder('—')
                    ->visible(fn () => app(SettingsService::class)->get('multi_client_enabled', false)),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw('length * width * height')->orderBy('label'))
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->options(BoxSizeType::class),
                Tables\Filters\SelectFilter::make('carrier')
                    ->label('Packaging')
                    ->options(fn (): array => [
                        'own' => 'Own packaging',
                        ...collect(CarrierPackaging::groupedOptions())->keys()->mapWithKeys(fn (string $carrier): array => [$carrier => $carrier])->all(),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'own' => $query->whereNull('carrier_packaging'),
                        default => $query->whereIn('carrier_packaging', array_keys(CarrierPackaging::groupedOptions()[$data['value']] ?? [])),
                    }),
            ])
            ->recordActions([
                Actions\EditAction::make(),
            ])
            ->toolbarActions([
                Actions\BulkActionGroup::make([
                    Actions\BulkAction::make('activate')
                        ->label('Activate')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->action(fn (Collection $records) => static::setActive($records, true))
                        ->deselectRecordsAfterCompletion(),
                    Actions\BulkAction::make('deactivate')
                        ->label('Deactivate')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->action(fn (Collection $records) => static::setActive($records, false))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * What the form's DIM summary shows, or null when there is nothing to show:
     * flat-rate packaging always explains itself; own and weight-rated carrier
     * packaging need all three dimensions.
     *
     * @return array{dim: ?DimensionalWeight, carrierPackaging: ?CarrierPackaging}|null
     */
    private static function dimensionalWeightSummary(Get $get): ?array
    {
        $carrierPackaging = DimensionalWeight::resolveCarrierPackaging($get('carrier_packaging'));
        $dim = DimensionalWeight::fromDimensions($get('length'), $get('width'), $get('height'), $carrierPackaging);

        if ($dim === null && ! $carrierPackaging?->isFlatRate()) {
            return null;
        }

        return ['dim' => $dim, 'carrierPackaging' => $carrierPackaging];
    }

    private static function renderDimensionalWeightSummary(Get $get): ?HtmlString
    {
        $summary = self::dimensionalWeightSummary($get);

        return $summary === null
            ? null
            : new HtmlString(view('filament.resources.box-size.dimensional-weight-summary', $summary)->render());
    }

    /**
     * Saved one at a time so the audit log and the box size cache see each change.
     *
     * @param  Collection<int, BoxSize>  $records
     */
    public static function setActive(Collection $records, bool $active): void
    {
        $records->each(fn (BoxSize $boxSize) => $boxSize->update(['active' => $active]));
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBoxSizes::route('/'),
            'create' => Pages\CreateBoxSize::route('/create'),
            'edit' => Pages\EditBoxSize::route('/{record}/edit'),
        ];
    }
}
