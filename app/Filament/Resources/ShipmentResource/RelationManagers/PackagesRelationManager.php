<?php

namespace App\Filament\Resources\ShipmentResource\RelationManagers;

use App\Enums\PackageDraftState;
use App\Enums\PackageStatus;
use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Services\PostageSources\OfferStore;
use App\Support\BillableWeight;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PackagesRelationManager extends RelationManager
{
    protected static string $relationship = 'packages';

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                // No tracking number, cost or status: those are the projection
                // of the package's active label and only the label writers set
                // them (ADR-0004 decision 3).
                Forms\Components\TextInput::make('weight')
                    ->numeric(),
                Forms\Components\TextInput::make('height')
                    ->numeric(),
                Forms\Components\TextInput::make('width')
                    ->numeric(),
                Forms\Components\TextInput::make('length')
                    ->numeric(),
                Forms\Components\Toggle::make('exported')
                    ->default(false),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('tracking_number')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->scopes('withDraftState')->with('activeLabel.carrierService'))
            ->columns([
                Tables\Columns\TextColumn::make('tracking_number'),
                Tables\Columns\TextColumn::make('tracking_status')
                    ->badge()
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('service')
                    ->state(fn (Package $record): ?string => $record->serviceDisplayName())
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('weight')
                    ->tooltip(fn (Package $record): ?string => $record->activeLabel?->billable_weight !== null
                        ? 'Billed weight: '.BillableWeight::format((float) $record->activeLabel->billable_weight)
                        : null)
                    ->icon(fn (Package $record): ?string => $record->activeLabel?->billable_weight !== null
                        ? 'heroicon-o-information-circle'
                        : null)
                    ->iconPosition('after')
                    ->iconColor('gray'),
                Tables\Columns\TextColumn::make('cost')
                    ->money('USD'),
                // As on the Packages list and Package page: an unshipped
                // package shows how far its draft has got (`release-polish/51`).
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->state(fn (Package $record): PackageStatus|PackageDraftState => $record->draftState() ?? $record->status)
                    ->tooltip(fn (Package $record): ?string => $record->status === PackageStatus::Unshipped ? 'Draft' : null),
                Tables\Columns\IconColumn::make('exported')
                    ->boolean(),
            ])
            ->recordUrl(fn ($record): string => PackageResource::getUrl('view', ['record' => $record]))
            ->filters([
                //
            ])
            ->recordActions([
                PackageResource::makeTrackAction(),
                Actions\EditAction::make(),
                Actions\DeleteAction::make()
                    ->before(function (Actions\DeleteAction $action, $record): void {
                        if ($record->status === PackageStatus::Shipped) {
                            Notification::make()
                                ->title('Cannot delete package')
                                ->body('This package has been shipped. Void the label first.')
                                ->danger()
                                ->send();

                            $action->cancel();
                        }

                        if (app(OfferStore::class)->hasUnresolvedPurchase($record)) {
                            Notification::make()
                                ->title('Cannot delete package')
                                ->body('A label purchase for this package has not been accounted for, so a label may exist. Settle it on the package page first.')
                                ->danger()
                                ->send();

                            $action->cancel();
                        }
                    }),
            ])
            ->groupedBulkActions([
                // The same guard as the row action: a shipped package has a live
                // label at the carrier and an active label record that would
                // cascade with it.
                Actions\DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->before(function (Actions\DeleteBulkAction $action, Collection $records): void {
                        if ($records->contains(fn (Package $record): bool => $record->status === PackageStatus::Shipped)) {
                            Notification::make()
                                ->title('Cannot delete packages')
                                ->body('At least one selected package has been shipped. Void its label first before deleting.')
                                ->danger()
                                ->send();

                            $action->cancel();
                        }

                        $offers = app(OfferStore::class);

                        if ($records->contains(fn (Package $record): bool => $offers->hasUnresolvedPurchase($record))) {
                            Notification::make()
                                ->title('Cannot delete packages')
                                ->body('A label purchase for at least one selected package has not been accounted for, so a label may exist. Settle it on the package page first.')
                                ->danger()
                                ->send();

                            $action->cancel();
                        }
                    }),
            ]);
    }
}
