<?php

namespace App\DataTransferObjects;

use Carbon\CarbonImmutable;

/**
 * The pending Shipments a pick batch generated now would draw on, as Generate
 * Pick Batch shows them before the operator submits.
 */
final readonly class PickBatchPreview
{
    public function __construct(
        public int $matching,
        public int $pastShipBy,
        public int $dueToday,
        public ?CarbonImmutable $oldestOrderedAt,
    ) {}
}
