<?php

namespace App\Services\ShipmentImport;

use App\Models\DataSource;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ShipmentItemImporter
{
    public function __construct(
        private readonly ImportReferenceResolver $references,
    ) {}

    /**
     * Import pre-fetched item rows for a shipment. Items are fetched upstream
     * (before the batch write) so they can feed the source checksum.
     *
     * Runs inside the caller's per-order transaction so item writes and
     * `items_version` increments commit or roll back atomically.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $items
     */
    public function import(Shipment $shipment, Collection $items, DataSource $record): ShipmentItemImportResult
    {
        if (! $this->isEnabledFor($record)) {
            return new ShipmentItemImportResult($this->emptyStats(), itemsChanged: false);
        }

        return $this->importItems($shipment, $items);
    }

    /**
     * Refuse an order when different lines share a line ID, since one would
     * replace the other (`import-bad-record-ids/06`). Lines are different when
     * anything stored on a line differs; one repeated for each of a Product's
     * barcodes is still one line. Lines with no SKU are never written.
     *
     * Without a line ID, lines are matched by Product, so two of one SKU are
     * refused too, unless only their barcodes differ.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $items
     */
    public function refuseSharedLineIds(Collection $items): void
    {
        $firsts = [];
        $withIdSkus = [];
        $withoutId = [];

        foreach ($items as $item) {
            $id = (string) ($item['source_item_id'] ?? '');

            if (blank($item['sku'] ?? null)) {
                continue;
            }

            $skuKey = mb_strtolower(trim((string) $item['sku']));

            if (blank($id)) {
                $withoutId[$skuKey][] = $item;

                continue;
            }

            $withIdSkus[$skuKey] = true;

            // The ID as the source typed it, since two long numbers can be
            // equal once they are text.
            $line = array_map(
                fn (string $field): mixed => $item[$field] ?? null,
                ['source_item_id', 'sku', 'quantity', 'value', 'transparency'],
            );
            $first = $firsts[$id] ??= $line;

            if ($first !== $line) {
                throw new InvalidArgumentException(mb_scrub(
                    "Different lines share the source_item_id '{$id}' ({$first[1]}, {$line[1]}). Map source_item_id to an ID that is different for every line.",
                    'UTF-8',
                ));
            }
        }

        foreach ($withoutId as $skuKey => $lines) {
            $lines = collect($lines);
            $stored = $lines->unique(fn (array $line): string => serialize([$line['quantity'] ?? null, $line['value'] ?? null, $line['transparency'] ?? null]));

            if (isset($withIdSkus[$skuKey]) || $stored->count() > 1 || $lines->unique(fn (array $line): string => serialize($line['barcode'] ?? null))->count() < $lines->count()) {
                throw new InvalidArgumentException(mb_scrub(
                    "More than one line has the SKU '{$lines[0]['sku']}' and no line ID, so they cannot be told apart. Select an ID that is different for every line AS source_item_id in the items query.",
                    'UTF-8',
                ));
            }
        }
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $items
     */
    private function importItems(Shipment $shipment, Collection $items): ShipmentItemImportResult
    {
        $stats = $this->emptyStats();
        $importedShipmentItemIds = [];
        $hasUnresolvedItems = false;
        $seenUnresolved = [];
        $missingSku = [];
        $unresolvedNames = [];
        $unresolvedUnits = [];

        // Read once and matched in memory, rather than looked up line by line.
        $existingItems = $shipment->shipmentItems()->orderBy('id')->get();
        $before = $this->trackedValues($existingItems);

        foreach ($items as $itemData) {
            // An order line's price is what one buyer paid, so an order never sets a
            // Product's customs value; the catalog sync fills it (`manual-ship-contents/03`).
            $product = $this->references->productIdFor(Arr::except($itemData, ['customs_value']), $shipment->client);
            $productId = $product['id'];

            if (! $productId) {
                if (! self::isComment($itemData)) {
                    $hasUnresolvedItems = true;
                    $lineKey = serialize(array_map(
                        fn (string $field): mixed => $itemData[$field] ?? null,
                        ['source_item_id', blank($itemData['sku'] ?? null) ? 'name' : 'sku', 'quantity', 'value', 'transparency'],
                    ));

                    if (! isset($seenUnresolved[$lineKey])) {
                        $seenUnresolved[$lineKey] = true;

                        if (blank($itemData['sku'] ?? null)) {
                            $missingSku[] = ($itemData['quantity'] ?? 1).' × '.Str::limit((string) ($itemData['name'] ?? 'unnamed item'), 60);
                        } else {
                            $sku = Str::limit(trim((string) $itemData['sku']), 60);
                            $skuKey = Str::lower(Str::ascii($sku));
                            $unresolvedNames[$skuKey] ??= $sku;
                            $unresolvedUnits[$skuKey] = ($unresolvedUnits[$skuKey] ?? 0.0) + (float) ($itemData['quantity'] ?? 1);
                        }
                    }
                }

                continue;
            }

            // As text: looked up as a number, MySQL would match line 12 to "12-A".
            $sourceItemId = (string) ($itemData['source_item_id'] ?? '');
            // A Database source can pad its values, and the model's decimal
            // cast refuses anything but a clean number.
            $value = is_string($itemData['value'] ?? null) ? trim($itemData['value']) : ($itemData['value'] ?? null);
            $values = [
                'product_id' => $productId,
                'quantity' => $itemData['quantity'] ?? 1,
                'value' => $value === '' ? null : $value,
                'transparency' => $itemData['transparency'] ?? false,
            ];

            if (filled($sourceItemId)) {
                $shipmentItem = $existingItems->first(
                    fn (ShipmentItem $item): bool => $item->source_item_id === $sourceItemId,
                ) ?? $existingItems->first(
                    fn (ShipmentItem $item): bool => $item->source_item_id === null
                        && (int) $item->product_id === (int) $productId
                        && ! in_array($item->id, $importedShipmentItemIds, true),
                );
                $matchValues = $values + ['source_item_id' => $sourceItemId];
                $newKey = ['shipment_id' => $shipment->id, 'source_item_id' => $sourceItemId];
            } else {
                $shipmentItem = $existingItems->first(
                    fn (ShipmentItem $item): bool => (int) $item->product_id === (int) $productId,
                );
                $matchValues = $values;
                $newKey = ['shipment_id' => $shipment->id, 'product_id' => $productId];
            }

            $created = false;

            if ($shipmentItem) {
                $shipmentItem->update($matchValues);
            } else {
                // Still an upsert by its key: another import may have written
                // the line since the items were read.
                $shipmentItem = ShipmentItem::query()->updateOrCreate($newKey, $values);
                $created = $shipmentItem->wasRecentlyCreated;
                $existingItems->push($shipmentItem);
            }

            $importedShipmentItemIds[] = $shipmentItem->id;

            if ($created) {
                $stats['items_created']++;
            } else {
                $stats['items_updated']++;
            }

            if ($product['created']) {
                $stats['products_created']++;
            } elseif ($product['updated']) {
                $stats['products_updated']++;
            }
        }

        // Compared once every line is written: two rows for one line can move
        // it away from its value and back.
        $itemsChanged = $this->trackedValues($existingItems) !== $before;

        // Every source sends all the lines still to ship, so one it leaves out
        // is gone. With a line that could not be identified, there is no
        // telling which stored line it is, so none is removed.
        if ($importedShipmentItemIds !== []
            && ! $hasUnresolvedItems
            && ! $shipment->packages()->exists()) {
            $removed = $shipment->shipmentItems()
                ->whereNotIn('id', $importedShipmentItemIds)
                ->delete();

            // A bulk delete fires no model events, so it increments the version itself.
            if ($removed > 0) {
                Shipment::incrementItemsVersion($shipment->id);
                $itemsChanged = true;
            }
        }

        $warnings = $missingSku === [] ? [] : ['left out for having no SKU: '.implode(', ', $missingSku)];

        foreach (array_filter($unresolvedUnits) as $skuKey => $units) {
            $warnings[] = "SKU {$unresolvedNames[$skuKey]} has {$units} units at the source and 0 here";
        }

        return new ShipmentItemImportResult($stats, $itemsChanged, $warnings);
    }

    /**
     * Whether a source line is a comment rather than goods: it has neither a
     * SKU nor a quantity.
     *
     * @param  array<string, mixed>  $item
     */
    public static function isComment(array $item): bool
    {
        return blank($item['sku'] ?? null) && (float) ($item['quantity'] ?? 0) <= 0;
    }

    /**
     * What the Audit Log counts as an item change, by item ID: the fields a
     * hand edit records. A line that only gains its source ID has not changed.
     *
     * @param  Collection<int, ShipmentItem>  $items
     * @return array<int, array{int, int, ?string, bool}>
     */
    private function trackedValues(Collection $items): array
    {
        return $items->mapWithKeys(fn (ShipmentItem $item): array => [$item->id => [
            (int) $item->product_id,
            (int) $item->quantity,
            $item->value,
            (bool) $item->transparency,
        ]])->all();
    }

    public function isEnabledFor(DataSource $record): bool
    {
        return (bool) ($record->settings['shipment_items_enabled'] ?? true);
    }

    /**
     * @return array{items_created: int, items_updated: int, products_created: int, products_updated: int}
     */
    private function emptyStats(): array
    {
        return [
            'items_created' => 0,
            'items_updated' => 0,
            'products_created' => 0,
            'products_updated' => 0,
        ];
    }
}
