<?php

namespace App\Services\ShipmentImport;

use App\Models\Shipment;
use Illuminate\Support\Collection;

class ShipmentBatchWriteResult
{
    /**
     * @param  Collection<string, Shipment>  $shipmentsBySourceRecord
     * @param  array<int, string>  $sourceRecordIds
     * @param  array<int, string>  $existingSourceRecordIds  Existing shipments that were rewritten
     * @param  array<int, string>  $skippedSourceRecordIds  Existing shipments left untouched
     * @param  list<int>  $awaitingValidationIds  Shipments whose new or changed address now waits on validation
     * @param  array<int, array{old: array<string, mixed>, new: array<string, mixed>, pii_fields_changed: list<string>}>  $auditDiffs  What changed on each rewritten Shipment, by ID, for the Audit Log
     */
    public function __construct(
        public readonly Collection $shipmentsBySourceRecord,
        public readonly array $sourceRecordIds,
        public readonly array $existingSourceRecordIds,
        public readonly array $skippedSourceRecordIds,
        public readonly int $shipmentsCreated,
        public readonly int $shipmentsUpdated,
        public readonly int $shipmentsSkipped,
        public readonly array $awaitingValidationIds = [],
        public readonly array $auditDiffs = [],
    ) {}

    public function wasExisting(string $sourceRecordId): bool
    {
        return in_array($sourceRecordId, $this->existingSourceRecordIds, true);
    }

    public function wasSkipped(string $sourceRecordId): bool
    {
        return in_array($sourceRecordId, $this->skippedSourceRecordIds, true);
    }
}
