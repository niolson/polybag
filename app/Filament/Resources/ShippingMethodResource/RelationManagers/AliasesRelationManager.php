<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Models\Location;
use App\Models\ShippingMethodAlias;
use App\Services\ClientContext;
use App\Services\SettingsService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

class AliasesRelationManager extends RelationManager
{
    protected static string $relationship = 'aliases';

    public function form(Schema $form): Schema
    {
        $multiClient = app(SettingsService::class)->get('multi_client_enabled', false);

        return $form
            ->schema([
                Forms\Components\Select::make('client_id')
                    ->label('Client')
                    ->relationship('client', 'name')
                    ->required($multiClient)
                    ->visible($multiClient)
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('reference')
                    ->required()
                    ->maxLength(255)
                    ->unique(
                        table: 'shipping_method_aliases',
                        column: 'reference',
                        ignoreRecord: true,
                        modifyRuleUsing: fn ($rule, Get $get) => $rule->where(
                            'client_id',
                            $get('client_id') ?? app(ClientContext::class)->id()
                        ),
                    ),
            ]);
    }

    public function table(Table $table): Table
    {
        $multiClient = app(SettingsService::class)->get('multi_client_enabled', false);

        return $table
            ->recordTitleAttribute('reference')
            ->columns([
                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->visible($multiClient),
                Tables\Columns\TextColumn::make('reference')
                    ->searchable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Actions\CreateAction::make()
                    ->after(fn (ShippingMethodAlias $record) => $this->mapWaitingShipments($record)),
            ])
            ->recordActions([
                Actions\EditAction::make()
                    ->after(fn (ShippingMethodAlias $record) => $this->mapWaitingShipments($record)),
                Actions\DeleteAction::make(),
            ])
            ->groupedBulkActions([
                Actions\DeleteBulkAction::make(),
            ]);
    }

    /**
     * Map the shipments that were imported with this reference before it had
     * an alias, as the Map Shipping References page does, and say how many.
     */
    private function mapWaitingShipments(ShippingMethodAlias $alias): void
    {
        $mapped = $alias->mapUnmappedShipments();

        if ($mapped > 0) {
            Notification::make()
                ->success()
                ->title(trans_choice('{1} 1 unmapped shipment now uses this method|[2,*] :count unmapped shipments now use this method', $mapped, ['count' => $mapped]))
                ->send();
        }
    }
}
