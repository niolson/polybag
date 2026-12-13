<?php

namespace App\Filament\Resources\LabelBatchResource\RelationManagers;

use App\Filament\Resources\ShipmentResource;
use App\Filament\Support\CarrierLogoColumn;
use App\Models\LabelBatchItem;
use App\Models\Location;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Livewire\Attributes\On;

class LabelBatchItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Batch Items';

    /**
     * Sent by the batch page each time it polls its progress.
     */
    public const REFRESH_EVENT = 'label-batch-progress';

    /**
     * Re-render with the batch page's progress poll, and once the browser
     * reports a print run finished, so the Printed column needs no reload.
     */
    #[On(self::REFRESH_EVENT)]
    #[On('batch-print-finished')]
    public function refreshItems(): void {}

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['shipment', 'package.labels.carrierService']))
            ->columns([
                Tables\Columns\TextColumn::make('shipment.shipment_reference')
                    ->label('Reference')
                    ->url(fn ($record): ?string => $record->shipment_id
                        ? ShipmentResource::getUrl('view', ['record' => $record->shipment_id])
                        : null),
                Tables\Columns\TextColumn::make('status')
                    ->badge(),
                Tables\Columns\TextColumn::make('tracking_number')
                    ->label('Tracking')
                    ->placeholder('—')
                    ->copyable(),
                CarrierLogoColumn::make('carrier')
                    ->placeholder('—'),
                // As the Packages list shows it: the catalog's name, with the
                // source's own on hover where the two differ.
                Tables\Columns\TextColumn::make('service')
                    ->state(fn (LabelBatchItem $record): ?string => $record->serviceDisplayName())
                    ->tooltip(fn (LabelBatchItem $record): ?string => $record->service !== $record->serviceDisplayName()
                        ? $record->service
                        : null)
                    ->icon(fn (LabelBatchItem $record): ?string => $record->service !== $record->serviceDisplayName()
                        ? 'heroicon-o-information-circle'
                        : null)
                    ->iconPosition('after')
                    ->iconColor('gray')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('cost')
                    ->money('USD')
                    ->placeholder('—'),
                Tables\Columns\IconColumn::make('package.label_printed_at')
                    ->label('Printed')
                    ->boolean()
                    ->tooltip(fn ($record): string => $record->package?->label_printed_at
                        ? 'Last printed '.$record->package->label_printed_at->tz(Location::timezone())->format('M j, Y g:i A')
                        : 'Not printed'),
                Tables\Columns\TextColumn::make('error_message')
                    ->label('Error')
                    ->placeholder('—')
                    ->wrap()
                    ->color('danger'),
            ])
            ->defaultSort('id', 'asc');
    }
}
