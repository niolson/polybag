<?php

namespace App\Services\ShipmentImport;

use App\Models\ShipmentItem;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Compares what an import stored with what the source sent, so an order or a
 * unit that went missing is reported whatever the cause.
 */
class StoredOrderCheck
{
    /**
     * One message for each written order that is not stored as the source has
     * it. Reads the lines back rather than trusting the writer, so call it in
     * the write's own transaction. A skipped Shipment was not written, and a
     * line the source did not send is not compared.
     *
     * @param  array<array-key, array{rows: list<array<string, mixed>>, data: array<string, mixed>, items: Collection<int, array<string, mixed>>}>  $orders
     * @return list<string>
     */
    public function differences(array $orders, ShipmentBatchWriteResult $writeResult, bool $itemsEnabled): array
    {
        $written = array_filter(
            $orders,
            fn (int|string $sourceRecordId): bool => ! $writeResult->wasSkipped((string) $sourceRecordId),
            ARRAY_FILTER_USE_KEY,
        );
        $shipments = $writeResult->shipmentsBySourceRecord;
        $storedUnits = $itemsEnabled ? $this->storedUnits(array_column(array_intersect_key($shipments->all(), $written), 'id')) : [];
        $messages = [];

        foreach ($written as $sourceRecordId => $order) {
            $label = SourceRecordId::labelFor($order['data']);
            $shipment = $shipments->get($sourceRecordId);

            if ($shipment === null || $shipment->shipment_reference !== (string) Arr::last($order['rows'])['shipment_reference']) {
                $messages[] = "Shipment {$label} was read from the source but is not stored under its own reference. Check its record ID.";

                continue;
            }

            $differences = $itemsEnabled ? $this->lineDifferences($order['items'], $storedUnits[$shipment->id] ?? []) : [];

            if ($differences !== []) {
                $messages[] = "Shipment {$label} was imported, but its items differ from the source: ".implode('; ', $differences).'.';
            }
        }

        return $messages;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  array<string, float>  $stored  units by folded SKU
     * @return list<string>
     */
    private function lineDifferences(Collection $items, array $stored): array
    {
        $sent = [];
        $names = [];
        $unidentified = [];

        // A query that joins barcodes repeats a line for each of them.
        $lines = $items->unique(fn (array $item): string => serialize(array_map(
            fn (string $field): mixed => $item[$field] ?? null,
            ['source_item_id', blank($item['sku'] ?? null) ? 'name' : 'sku', 'quantity', 'value', 'transparency'],
        )));

        foreach ($lines as $item) {
            if (blank($item['sku'] ?? null)) {
                // With no quantity either, it is a comment, not goods.
                if ((float) ($item['quantity'] ?? 0) > 0) {
                    $unidentified[] = $item['quantity'].' × '.Str::limit((string) ($item['name'] ?? 'unnamed item'), 60);
                }

                continue;
            }

            $key = self::fold((string) $item['sku']);
            $names[$key] ??= Str::limit(trim((string) $item['sku']), 60);
            $sent[$key] = ($sent[$key] ?? 0.0) + (float) ($item['quantity'] ?? 1);
        }

        $differences = $unidentified === [] ? [] : ['left out for having no SKU: '.implode(', ', $unidentified)];

        foreach ($sent as $key => $units) {
            $storedUnits = $stored[$key] ?? 0.0;

            if ($units !== $storedUnits) {
                $differences[] = "SKU {$names[$key]} has {$units} units at the source and {$storedUnits} here";
            }
        }

        return $differences;
    }

    /**
     * @param  list<int>  $shipmentIds
     * @return array<int, array<string, float>> units by folded SKU, by Shipment ID
     */
    private function storedUnits(array $shipmentIds): array
    {
        $units = [];

        $rows = ShipmentItem::query()
            ->join('products', 'products.id', '=', 'shipment_items.product_id')
            ->whereIn('shipment_items.shipment_id', $shipmentIds)
            ->toBase()
            ->get(['shipment_items.shipment_id', 'shipment_items.quantity', 'products.sku']);

        foreach ($rows as $row) {
            $key = self::fold((string) $row->sku);
            $units[$row->shipment_id][$key] = ($units[$row->shipment_id][$key] ?? 0.0) + (float) $row->quantity;
        }

        return $units;
    }

    /**
     * SKUs that MySQL matches to one Product, ignoring case, accents and
     * padding, are the same here.
     */
    private static function fold(string $sku): string
    {
        return Str::lower(Str::ascii(trim($sku)));
    }
}
