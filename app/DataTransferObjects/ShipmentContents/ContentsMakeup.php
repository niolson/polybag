<?php

namespace App\DataTransferObjects\ShipmentContents;

/**
 * One order make-up in the Shipments list's Contents summary: the products an
 * order holds and how many of each, with the number of listed orders made up
 * exactly so (`shipments-product-filters/02`).
 */
readonly class ContentsMakeup
{
    public function __construct(
        /** The make-up as the Contents filter holds it; see `key()`. */
        public string $key,
        /** Its products and quantities by SKU, such as "1× MUG-BLU + 1× COASTER". */
        public string $label,
        public int $orders,
    ) {}

    /**
     * A make-up as a string: "productId:quantity" pairs by product ID, so the same
     * contents always make the same key.
     *
     * @param  array<int, int>  $makeup  quantity by product ID
     */
    public static function key(array $makeup): string
    {
        ksort($makeup);

        $pairs = [];

        foreach ($makeup as $productId => $quantity) {
            $pairs[] = "{$productId}:{$quantity}";
        }

        return implode(',', $pairs);
    }

    /**
     * The make-up a key names, or an empty one when the key is not well formed,
     * as it may not be when it comes back from the browser.
     *
     * @return array<int, int> quantity by product ID
     */
    public static function parse(mixed $key): array
    {
        if (! is_string($key) || preg_match('/^\d+:\d+(,\d+:\d+)*$/', $key) !== 1) {
            return [];
        }

        $makeup = [];

        foreach (explode(',', $key) as $pair) {
            [$productId, $quantity] = array_map(intval(...), explode(':', $pair));

            if ($productId < 1 || isset($makeup[$productId])) {
                return [];
            }

            $makeup[$productId] = $quantity;
        }

        return $makeup;
    }
}
