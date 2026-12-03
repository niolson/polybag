<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Filament\Support\CarrierLogoColumn;
use App\Models\CarrierService;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

class CarrierServicesRelationManager extends RelationManager
{
    /**
     * What the flag means (shipping-rules PRD decision 1).
     */
    private const EXCLUDED_FROM_RATE_SHOPPING_HELP = 'Automation buys this service only when a Try first shipping rule picks it. Packers can still choose it.';

    protected static string $relationship = 'carrierServices';

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->description('Exclude from rate shopping: '.self::EXCLUDED_FROM_RATE_SHOPPING_HELP)
            ->columns([
                CarrierLogoColumn::make('carrier.name', fn ($record) => $record->carrier),
                Tables\Columns\TextColumn::make('service_code'),
                Tables\Columns\TextColumn::make('name'),
                // Nothing buys a service unless it and its carrier are both
                // active; the Ship page shows its offers grayed out.
                Tables\Columns\IconColumn::make('active')
                    ->label('Active')
                    ->boolean()
                    ->state(fn (CarrierService $record): bool => $record->active && $record->carrier?->active)
                    ->tooltip(fn (CarrierService $record): ?string => match (true) {
                        ! $record->active => 'Inactive: nothing buys this service. Its offers show grayed out on the Ship page.',
                        ! $record->carrier?->active => "{$record->carrier?->label()} is inactive: nothing buys this service. Its offers show grayed out on the Ship page.",
                        default => null,
                    }),
                Tables\Columns\CheckboxColumn::make('excluded_from_rate_shopping')
                    ->label('Exclude from rate shopping')
                    ->tooltip(self::EXCLUDED_FROM_RATE_SHOPPING_HELP)
                    // An editable column never asks the policy, so the
                    // Admin-only rule (`warehouse-permissions/02`) is said here.
                    ->disabled(fn (): bool => ! (auth()->user()?->can('update', $this->getOwnerRecord()) ?? false)),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Actions\AttachAction::make()
                    ->preloadRecordSelect()
                    ->schema(fn (Actions\AttachAction $action): array => [
                        $action->getRecordSelect(),
                        Forms\Components\Checkbox::make('excluded_from_rate_shopping')
                            ->label('Exclude from rate shopping')
                            ->helperText(self::EXCLUDED_FROM_RATE_SHOPPING_HELP),
                    ]),
            ])
            ->recordActions([
                Actions\DetachAction::make(),
            ])
            ->groupedBulkActions([
                Actions\DetachBulkAction::make(),
            ]);
    }
}
