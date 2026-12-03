<?php

namespace App\DataTransferObjects\ShipmentContents;

/**
 * The most common order make-ups among the listed Shipments, most orders first,
 * and how many orders the rest add up to.
 */
readonly class ContentsSummary
{
    public function __construct(
        /** @var list<ContentsMakeup> */
        public array $makeups,
        /** Orders whose make-up is not among `$makeups`. */
        public int $otherOrders,
    ) {}

    public function isEmpty(): bool
    {
        return $this->makeups === [];
    }
}
