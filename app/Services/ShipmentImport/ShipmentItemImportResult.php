<?php

namespace App\Services\ShipmentImport;

class ShipmentItemImportResult
{
    /**
     * @param  array{items_created: int, items_updated: int, products_created: int, products_updated: int}  $stats
     * @param  bool  $itemsChanged  Whether a line was created or removed, or its product, quantity, value or
     *                              Transparency changed; `items_updated` counts lines written with no change too
     * @param  list<string>  $warnings  Unresolved-line summaries (missing SKU or unknown SKU when auto-create is off)
     */
    public function __construct(
        public readonly array $stats,
        public readonly bool $itemsChanged,
        public readonly array $warnings = [],
    ) {}
}
