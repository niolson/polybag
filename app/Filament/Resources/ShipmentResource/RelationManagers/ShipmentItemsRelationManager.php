<?php

namespace App\Filament\Resources\ShipmentResource\RelationManagers;

use App\Enums\AuditAction;
use App\Filament\Resources\ProductResource;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\Audit\ShipmentAuditDiff;
use App\Services\SettingsService;
use App\Services\ShipmentImport\ShipmentItemImporter;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;

class ShipmentItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'shipmentItems';

    /**
     * The item's tracked values before an edit: after the save, Eloquent has
     * already synced its original values.
     *
     * @var array<string, mixed>|null
     */
    private ?array $itemBeforeEdit = null;

    /**
     * The selected items before a bulk delete, by ID: by `->after()` they are
     * gone, and only those that are gone were deleted.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $itemsBeforeBulkDelete = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\Select::make('product_id')
                    ->relationship('product', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                Forms\Components\TextInput::make('quantity')
                    ->required()
                    ->numeric(),
                Forms\Components\TextInput::make('value')
                    ->numeric()
                    ->suffix(fn (): string => $this->shipmentCurrency()),
                Forms\Components\Toggle::make('transparency')
                    ->visible(fn (): bool => app(SettingsService::class)->transparencyShown()),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('product.name')
            ->description(fn (): ?string => ($source = $this->sourceOwningItems()) instanceof DataSource
                ? "These items come from {$source->name}. Change them there, and the next import brings the change here."
                : null)
            ->columns([
                Tables\Columns\TextColumn::make('product.name')
                    ->label('Product')
                    ->url(fn ($record): ?string => $record->product instanceof Product && ProductResource::canEdit($record->product)
                        ? ProductResource::getUrl('edit', ['record' => $record->product])
                        : null),
                Tables\Columns\TextColumn::make('product.barcode')
                    ->label('Barcode'),
                Tables\Columns\TextColumn::make('quantity'),
                Tables\Columns\TextColumn::make('value')
                    ->money(fn (): string => $this->shipmentCurrency()),
                Tables\Columns\IconColumn::make('transparency')
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-minus-circle')
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->visible(fn (): bool => app(SettingsService::class)->transparencyShown()),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Actions\CreateAction::make()
                    ->after(function (Model $record): void {
                        $item = $this->item($record);
                        $this->auditItem('Item added by hand', ShipmentAuditDiff::item($item), [], ShipmentAuditDiff::item($item));
                    }),
            ])
            ->recordActions([
                Actions\EditAction::make()
                    ->before(function (Model $record): void {
                        $this->itemBeforeEdit = ShipmentAuditDiff::item($this->item($record));
                    })
                    ->after(function (Model $record): void {
                        $after = ShipmentAuditDiff::item($this->item($record)->load('product'));
                        $diff = ShipmentAuditDiff::betweenItems($this->itemBeforeEdit ?? [], $after);
                        $this->itemBeforeEdit = null;

                        if ($diff['new'] !== []) {
                            $this->auditItem('Item edited by hand', $after, $diff['old'], $diff['new']);
                        }
                    }),
                Actions\DeleteAction::make()
                    ->after(function (Model $record): void {
                        $item = $this->item($record);
                        $this->auditItem('Item removed by hand', ShipmentAuditDiff::item($item), ShipmentAuditDiff::item($item), []);
                    }),
            ])
            ->groupedBulkActions([
                Actions\DeleteBulkAction::make()
                    ->before(function (Collection $records): void {
                        $this->itemsBeforeBulkDelete = $records
                            ->mapWithKeys(fn (Model $record): array => [(int) $record->getKey() => ShipmentAuditDiff::item($this->item($record))])
                            ->all();
                    })
                    ->after(function (): void {
                        // A bulk delete reports each item it could not delete rather than throwing.
                        $kept = ShipmentItem::query()->whereKey(array_keys($this->itemsBeforeBulkDelete))->pluck('id')->all();

                        foreach ($this->itemsBeforeBulkDelete as $id => $values) {
                            if (! in_array($id, $kept, true)) {
                                $this->auditItem('Item removed by hand', $values, $values, []);
                            }
                        }

                        $this->itemsBeforeBulkDelete = [];
                    }),
            ]);
    }

    /**
     * An imported Shipment's items belong to its source: the next import
     * rewrites them, and a change made here in between would leave a printed
     * pack slip out of date (`manual-ship-contents/02`). Read-only also denies
     * the create, edit and delete actions, not only hides them.
     */
    public function isReadOnly(): bool
    {
        return $this->sourceOwningItems() instanceof DataSource || parent::isReadOnly();
    }

    /**
     * The Shipment's source, when it imports items.
     */
    private function sourceOwningItems(): ?DataSource
    {
        $shipment = $this->getOwnerRecord();
        $source = $shipment instanceof Shipment ? $shipment->dataSource : null;

        return $source !== null && app(ShipmentItemImporter::class)->isEnabledFor($source) ? $source : null;
    }

    /**
     * One row under the Shipment, so its history holds its items' too
     * (`audit-log-coverage/01`). The item is named by SKU and product name
     * whatever changed, so a quantity edit still says which item it was.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function auditItem(string $reason, array $item, array $old, array $new): void
    {
        AuditLog::record(
            AuditAction::ShipmentUpdated,
            $this->getOwnerRecord(),
            oldValues: $old,
            newValues: $new,
            metadata: [
                'source' => 'edit',
                'reason' => $reason,
                'sku' => $item['sku'] ?? null,
                'product_name' => $item['product_name'] ?? null,
            ],
        );
    }

    private function item(Model $record): ShipmentItem
    {
        if (! $record instanceof ShipmentItem) {
            throw new LogicException('The Shipment items table acted on a record that is not a Shipment item.');
        }

        return $record;
    }

    /**
     * The currency every item's value is in: the Shipment's (`order-currency/01`).
     */
    private function shipmentCurrency(): string
    {
        $shipment = $this->getOwnerRecord();

        return $shipment instanceof Shipment ? $shipment->currency : Shipment::DEFAULT_CURRENCY;
    }
}
