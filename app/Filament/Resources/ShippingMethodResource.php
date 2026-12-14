<?php

namespace App\Filament\Resources;

use App\Enums\PostageSourceKind;
use App\Filament\Resources\ShippingMethodResource\Pages;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\AliasesRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\AutomationPlaybookRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\CarrierServicesRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\PostageSourcesRelationManager;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\SpecialServicesRelationManager;
use App\Models\Location;
use App\Models\ShippingMethod;
use BackedEnum;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

class ShippingMethodResource extends Resource
{
    protected static ?string $model = ShippingMethod::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-paper-airplane';

    protected static \UnitEnum|string|null $navigationGroup = 'Shipping Setup';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Forms\Components\Toggle::make('active')
                    ->inline(false)
                    ->default(true),
                Section::make('Delivery Deadline')
                    ->description('Used to mark on-time rates on the Ship page and guide automated purchases (batch ship, auto-ship, and rules).')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('commitment_days')
                            ->label('Default delivery commitment')
                            ->numeric()
                            ->minValue(1)
                            ->suffix('business days')
                            ->placeholder('None')
                            ->live(onBlur: true)
                            ->helperText('Used when an order has no deliver-by date, counted in business days, skipping weekends and, at a US location, federal holidays, from the first business day it can ship. Automation buys the cheapest on-time rate.'),
                        // `excludes_late_rates` only decides the fallback: an
                        // on-time rate always outranks a late one whenever
                        // there is a due-by date (RateSelector::classify()).
                        Forms\Components\Radio::make('excludes_late_rates')
                            ->label('If no rate arrives on time (automation)')
                            ->boolean(
                                trueLabel: 'Leave for a person to ship',
                                falseLabel: 'Buy the cheapest late rate',
                            )
                            ->default(true)
                            ->live()
                            ->helperText('Rates without a delivery date count as late. With "Leave for a person to ship", Amazon orders with no due-by date are also held. On the Ship page, people still see every rate.'),
                        // `project-review/20`: a rule naming Shopify, or Shopify
                        // being the method's only choice, is the operator's
                        // consent to a blind purchase, and it wins over the
                        // on-time requirement. Say so where the requirement is set.
                        Callout::make('Shopify Shipping has no delivery date')
                            ->key('shopify_due_by_notice')
                            ->warning()
                            ->description('If a rule chooses Shopify Shipping, or it is the method\'s only postage source, automation buys it even when the order has a due-by date, and Shopify may pick a service that arrives late. Set preferred carriers and services in the Shopify admin.')
                            ->visible(fn (?ShippingMethod $record, Get $get): bool => self::warnsOfUndatedShopifyPurchases($record, $get))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Whether the method allows Shopify Shipping and its orders can have a
     * due-by date that automation will not hold a blind purchase to.
     */
    private static function warnsOfUndatedShopifyPurchases(?ShippingMethod $record, Get $get): bool
    {
        if ($record === null || ! $record->postageSources()->where('source_kind', PostageSourceKind::Shopify)->exists()) {
            return false;
        }

        return filled($get('commitment_days')) || (bool) $get('excludes_late_rates');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable(),
                Tables\Columns\TextColumn::make('commitment_days')
                    ->label('Delivery commitment (business days)')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\IconColumn::make('active')
                    ->boolean(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                Actions\ViewAction::make()
                    ->hidden(fn (ShippingMethod $record): bool => auth()->user()?->can('update', $record) ?? false),
                Actions\EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            CarrierServicesRelationManager::class,
            SpecialServicesRelationManager::class,
            AliasesRelationManager::class,
            PostageSourcesRelationManager::class,
            AutomationPlaybookRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShippingMethods::route('/'),
            'create' => Pages\CreateShippingMethod::route('/create'),
            'view' => Pages\ViewShippingMethod::route('/{record}'),
            'edit' => Pages\EditShippingMethod::route('/{record}/edit'),
        ];
    }
}
