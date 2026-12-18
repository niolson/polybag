<?php

namespace App\Filament\Resources\PickBatches\RelationManagers;

use App\Filament\Resources\ShipmentResource;
use App\Models\Location;
use App\Models\PickBatchShipment;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Livewire\Attributes\On;

class PickBatchShipmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'pickBatchShipments';

    protected static ?string $title = 'Shipments';

    protected static ?string $modelLabel = 'shipment';

    /**
     * Re-render the table when the batch is changed by the parent page (e.g. "Mark All Picked"),
     * or when the browser records its pack slips as printed, either of which otherwise leaves
     * this nested Livewire component showing stale rows.
     */
    #[On('pick-batch-updated')]
    #[On('pack-slips-printed')]
    public function refreshShipments(): void {}

    /**
     * Columns are keyed by name, so each timestamp column needs a name of its own: sharing
     * `picked_at` with the Picked icon once replaced that icon with a hidden-by-default column.
     */
    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['shipment']))
            ->columns([
                Tables\Columns\TextColumn::make('tote_code')
                    ->label('Tote')
                    ->badge()
                    ->color('info')
                    ->visible(fn (): bool => PickBatchShipment::query()
                        ->where('pick_batch_id', $this->getOwnerRecord()->getKey())
                        ->whereNotNull('tote_code')
                        ->exists()),
                Tables\Columns\TextColumn::make('shipment.shipment_reference')
                    ->label('Reference')
                    ->url(fn ($record): ?string => $record->shipment_id
                        ? ShipmentResource::getUrl('view', ['record' => $record->shipment_id])
                        : null),
                // Holding a batched Shipment leaves its tote alone; the row
                // says so, and Scan & Pack stops it (`shipment-holds/03`).
                Tables\Columns\TextColumn::make('floor_block')
                    ->label('Hold')
                    ->badge()
                    ->state(fn (PickBatchShipment $record): ?string => match (true) {
                        $record->shipment?->hasActiveHold() ?? false => 'On Hold',
                        $record->shipment?->hasActiveValidationGate() ?? false => 'Awaiting validation',
                        default => null,
                    })
                    ->color(fn (string $state): string => $state === 'On Hold' ? 'danger' : 'info')
                    ->tooltip(fn (PickBatchShipment $record): ?string => $record->shipment?->hasActiveHold() ? $record->shipment->hold_reason : null),
                Tables\Columns\TextColumn::make('shipment.first_name')
                    ->label('Name')
                    ->formatStateUsing(fn ($record): string => trim(($record->shipment?->first_name ?? '').' '.($record->shipment?->last_name ?? ''))),
                Tables\Columns\TextColumn::make('shipment.city')
                    ->label('City')
                    ->placeholder('—'),
                Tables\Columns\IconColumn::make('picked_at')
                    ->label('Picked')
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->trueColor('success')
                    ->falseIcon('heroicon-o-clock')
                    ->falseColor('gray'),
                Tables\Columns\TextColumn::make('picked_at_time')
                    ->label('Picked At')
                    ->state(fn (PickBatchShipment $record): mixed => $record->picked_at)
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\IconColumn::make('shipment.pack_slip_printed_at')
                    ->label('Slip Printed')
                    ->boolean()
                    ->trueIcon('heroicon-o-printer')
                    ->trueColor('success')
                    ->falseIcon('heroicon-o-minus-circle')
                    ->falseColor('gray')
                    ->visible(fn (): bool => app(SettingsService::class)->packSlipsEnabled()),
                Tables\Columns\TextColumn::make('pack_slip_printed_at_time')
                    ->label('Slip Printed At')
                    ->state(fn (PickBatchShipment $record): mixed => $record->shipment?->pack_slip_printed_at)
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => app(SettingsService::class)->packSlipsEnabled()),
            ])
            ->recordActions([
                Action::make('markPicked')
                    ->label('Mark Picked')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn ($record): bool => $record->picked_at === null)
                    ->action(function ($record): void {
                        $record->update(['picked_at' => now()]);

                        $batch = $record->pickBatch;
                        $allPicked = $batch->pickBatchShipments()->whereNull('picked_at')->doesntExist();

                        if ($allPicked) {
                            app(PickBatchService::class)->complete($batch);
                            Notification::make()->success()->title('All items picked — batch completed.')->send();
                        } else {
                            Notification::make()->success()->title(($record->tote_code ?? $record->shipment->shipment_reference ?? 'Shipment').' marked picked.')->send();
                        }

                        $this->dispatch('pick-batch-updated');
                    }),
            ])
            ->defaultSort('id', 'asc');
    }
}
