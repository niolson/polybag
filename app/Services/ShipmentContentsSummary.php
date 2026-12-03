<?php

namespace App\Services;

use App\DataTransferObjects\ShipmentContents\ContentsMakeup;
use App\DataTransferObjects\ShipmentContents\ContentsSummary;
use App\Models\Product;
use App\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;

/**
 * Groups listed Shipments by their make-up, the products they hold and how many
 * of each, for the Shipments list's Contents summary (`shipments-product-filters/02`).
 */
class ShipmentContentsSummary
{
    public const LIMIT = 10;

    /**
     * The `$limit` most common make-ups among the given Shipments, and how many
     * orders the rest add up to. A Shipment with no items has no make-up and is
     * left out.
     *
     * Only the given Shipments' items are read, each Shipment's from
     * `shipment_items_contents_index`; grouping `shipment_items` as a whole reads
     * every item ever imported, about 13 s against 3 million orders
     * (`shipments-product-filters/01`). Make-ups are grouped products first, so two
     * lines of one product count as one quantity, and by product, not SKU text:
     * two clients' identical SKUs are different make-ups.
     *
     * @param  Builder<Shipment>  $shipments
     */
    public function summarize(Builder $shipments, bool $nameClients, int $limit = self::LIMIT): ContentsSummary
    {
        $listed = $shipments->clone()
            ->reorder()
            ->select($shipments->qualifyColumn('id'))
            ->toBase();

        $lines = $listed->newQuery()
            ->fromSub($listed, 'listed')
            ->join('shipment_items', 'shipment_items.shipment_id', '=', 'listed.id')
            ->groupBy('shipment_items.shipment_id', 'shipment_items.product_id')
            ->select(['shipment_items.shipment_id', 'shipment_items.product_id'])
            ->selectRaw('sum(shipment_items.quantity) as quantity')
            ->get();

        /** @var array<int, array<int, int>> $makeups */
        $makeups = [];

        foreach ($lines as $line) {
            $makeups[(int) $line->shipment_id][(int) $line->product_id] = (int) $line->quantity;
        }

        /** @var array<string, int> $orders */
        $orders = [];

        foreach ($makeups as $makeup) {
            $key = ContentsMakeup::key($makeup);
            $orders[$key] = ($orders[$key] ?? 0) + 1;
        }

        uksort($orders, fn (string $a, string $b): int => [$orders[$b], $a] <=> [$orders[$a], $b]);

        $top = array_slice($orders, 0, $limit, preserve_keys: true);
        $labels = $this->labels(array_keys($top), $nameClients);

        return new ContentsSummary(
            makeups: array_map(
                fn (string $key, int $count): ContentsMakeup => new ContentsMakeup($key, $labels[$key], $count),
                array_keys($top),
                array_values($top),
            ),
            otherOrders: array_sum($orders) - array_sum($top),
        );
    }

    /**
     * A make-up's products and quantities by SKU, such as "1× MUG-BLU + 1× COASTER",
     * each product with its client's name when `$nameClients`.
     *
     * @param  array<int, int>  $makeup  quantity by product ID
     */
    public function label(array $makeup, bool $nameClients): string
    {
        return $this->labels([ContentsMakeup::key($makeup)], $nameClients)[ContentsMakeup::key($makeup)];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string> label by make-up key
     */
    private function labels(array $keys, bool $nameClients): array
    {
        $makeups = array_map(ContentsMakeup::parse(...), array_combine($keys, $keys));

        $products = Product::query()
            ->with('client')
            ->whereKey(array_unique(array_merge([], ...array_map(array_keys(...), array_values($makeups)))))
            ->get()
            ->keyBy('id');

        return array_map(fn (array $makeup): string => collect($makeup)
            ->map(function (int $quantity, int $productId) use ($products, $nameClients): array {
                $product = $products->get($productId);
                $name = $product === null ? "Product {$productId}" : ($product->sku ?: $product->name);
                $client = $nameClients && $product?->client !== null ? " ({$product->client->name})" : '';

                return ['sku' => $name, 'text' => "{$quantity}× {$name}{$client}"];
            })
            ->sortBy('sku', SORT_NATURAL | SORT_FLAG_CASE)
            ->pluck('text')
            ->implode(' + '), $makeups);
    }
}
