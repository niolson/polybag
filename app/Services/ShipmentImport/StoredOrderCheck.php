<?php

namespace App\Services\ShipmentImport;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Compares what an import stored for one written order with what the source
 * sent, so a missing reference or dropped/rounded unit is reported.
 */
class StoredOrderCheck
{
    /**
     * Messages for one written order if what is stored differs from what the
     * source sent. Reads the lines back inside the write's own transaction.
     *
     * When the Shipment already has Packages, `ShipmentItemImporter` keeps
     * existing lines rather than deleting removed ones, so stored unit totals
     * are not compared against the source (SKU-less lines are still reported).
     *
     * @param  array{row: array<string, mixed>, data: array<string, mixed>, items: Collection<int, array<string, mixed>>}  $order
     * @return list<string>
     */
    public function differencesFor(?Shipment $shipment, array $order, bool $itemsEnabled, bool $hasPackages = false): array
    {
        $label = SourceRecordId::labelFor($order['data']);

        if ($shipment === null || $shipment->shipment_reference !== (string) $order['row']['shipment_reference']) {
            return ["Shipment {$label} was read from the source but is not stored under its own reference. Check its record ID."];
        }

        if (! $itemsEnabled) {
            return [];
        }

        $stored = $hasPackages ? null : $this->storedUnits($shipment->id);
        $differences = $this->lineDifferences($order['items'], $stored);

        return $differences === []
            ? []
            : ["Shipment {$label} was imported, but its items differ from the source: ".implode('; ', $differences).'.'];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  array<string, float>|null  $stored  units by folded SKU, or null when stored totals should not be compared
     * @return list<string>
     */
    private function lineDifferences(Collection $items, ?array $stored): array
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

        if ($stored === null) {
            return $differences;
        }

        foreach ($sent as $key => $units) {
            $storedUnits = $stored[$key] ?? 0.0;

            if ($units !== $storedUnits) {
                $differences[] = "SKU {$names[$key]} has {$units} units at the source and {$storedUnits} here";
            }
        }

        return $differences;
    }

    /**
     * @return array<string, float> units by folded SKU
     */
    private function storedUnits(int $shipmentId): array
    {
        $units = [];

        $rows = ShipmentItem::query()
            ->join('products', 'products.id', '=', 'shipment_items.product_id')
            ->where('shipment_items.shipment_id', $shipmentId)
            ->toBase()
            ->get(['shipment_items.quantity', 'products.sku']);

        foreach ($rows as $row) {
            $key = self::fold((string) $row->sku);
            $units[$key] = ($units[$key] ?? 0.0) + (float) $row->quantity;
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
