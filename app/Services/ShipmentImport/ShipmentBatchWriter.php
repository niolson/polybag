<?php

namespace App\Services\ShipmentImport;

use App\Enums\Deliverability;
use App\Enums\ImportExistingBehavior;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Models\DataSource;
use App\Models\Shipment;
use App\Services\Audit\ShipmentAuditDiff;
use App\Services\Validation\ScheduledAddressValidation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class ShipmentBatchWriter
{
    private const PRESERVABLE_FIELDS = [
        'first_name', 'last_name', 'company', 'address1', 'address2', 'city',
        'state_or_province', 'postal_code', 'country', 'phone', 'phone_e164',
        'phone_extension', 'email', 'residential', 'currency',
        ...Shipment::CUSTOMS_FIELDS,
    ];

    public function __construct(
        private readonly ScheduledAddressValidation $scheduledValidation,
    ) {}

    /**
     * Write prepared shipment rows, honoring the source's behavior for rows
     * that already exist locally:
     *
     *  - Shipped/void shipments are never updated — they are historical records.
     *  - `update` always rewrites open shipments from the source.
     *  - `skip` never touches existing shipments.
     *  - `update_if_changed` rewrites only when the row's source_checksum differs
     *    from the one stored at the previous import.
     *
     * @param  array<int, array<string, mixed>>  $preparedRows
     * @param  Collection<string, Shipment>  $existingShipments  from {@see lockExisting()}, in the same transaction
     */
    public function write(array $preparedRows, DataSource $importSource, Collection $existingShipments): ShipmentBatchWriteResult
    {
        if ($preparedRows === []) {
            return new ShipmentBatchWriteResult(collect(), [], [], [], 0, 0, 0);
        }

        $behavior = ImportExistingBehavior::tryFrom((string) ($importSource->settings['on_existing'] ?? ''))
            ?? ImportExistingBehavior::default();

        $now = now();

        foreach ($preparedRows as &$preparedRow) {
            $preparedRow['client_id'] ??= $importSource->client_id;
            $preparedRow['created_at'] = $now;
            $preparedRow['updated_at'] = $now;
        }
        unset($preparedRow);

        $sourceRecordIds = array_column($preparedRows, 'source_record_id');

        $rowsToWrite = [];
        $readdressed = [];
        $createdSourceRecordIds = [];
        $remethodedIds = [];
        $updatedSourceRecordIds = [];
        $skippedSourceRecordIds = [];
        $auditDiffs = [];

        foreach ($preparedRows as $row) {
            $existing = $existingShipments->get($row['source_record_id']);
            $preserveExistingFields = $row['_preserve_existing_fields'] ?? [];
            $customsWarnings = $row['_customs_warnings'] ?? [];
            unset($row['_preserve_existing_fields'], $row['_customs_warnings']);

            if (! $existing) {
                $rowsToWrite[] = $row;
                $createdSourceRecordIds[(string) $row['source_record_id']] = true;

                continue;
            }

            // A manager's status change wins (`order-reconciliation` decision 7):
            // a Shipment they reopened keeps its status, and the rest of the
            // row still updates.
            if ($existing->status === ShipmentStatus::Open && $existing->status_origin === ShipmentStatusOrigin::Manager) {
                $row['status'] = ShipmentStatus::Open->value;
            }

            if ($this->shouldUpdate($existing, $row, $behavior)) {
                foreach ($preserveExistingFields as $field) {
                    if (is_string($field) && in_array($field, self::PRESERVABLE_FIELDS, true)) {
                        $row[$field] = $existing->getAttribute($field);
                    }
                }

                $changes = Shipment::addressChanges($existing->getAttributes(), $row);

                if ($changes !== null) {
                    $readdressed[$existing->id] = $changes;
                } else {
                    // The validation result stays, so its message must too:
                    // `validation_message` also carries the import's phone and
                    // email warnings, and a re-import would otherwise replace
                    // a validator's reason with them (usually with null).
                    if ($existing->deliverability !== Deliverability::NotChecked) {
                        $row['validation_message'] = self::withWarnings($existing->validation_message, $customsWarnings);
                    }

                    if (array_key_exists('shipping_method_id', $row) && (string) $row['shipping_method_id'] !== (string) $existing->shipping_method_id) {
                        $remethodedIds[] = $existing->id;
                    }
                }

                // The origin a closed row is given after the upsert, below.
                $auditDiffs[$existing->id] = ShipmentAuditDiff::between(
                    ShipmentAuditDiff::snapshot($existing),
                    self::closesShipment($row) ? [...$row, 'status_origin' => ShipmentStatusOrigin::Source] : $row,
                );

                $rowsToWrite[] = $row;
                $updatedSourceRecordIds[] = $row['source_record_id'];
            } else {
                $skippedSourceRecordIds[] = $row['source_record_id'];
            }
        }

        $updateColumns = [
            'client_id',
            'location_id', 'data_source_location_id',
            'shipment_reference', 'source_checksum',
            'first_name', 'last_name', 'company',
            'address1', 'address2', 'city', 'state_or_province', 'postal_code', 'country',
            'phone', 'phone_e164', 'phone_extension', 'email', 'value', 'currency',
            'residential',
            'validation_message', 'shipping_method_reference', 'shipping_method_id',
            'channel_reference', 'deliver_by', 'ship_by', 'ordered_at', 'metadata', 'updated_at',
            'channel_id', 'status', 'pii_purged_at',
            ...Shipment::CUSTOMS_FIELDS,
        ];

        // A written row carries the recipient's data again, so a Shipment an
        // earlier purge cleared needs its retention clock back.
        $rowsToWrite = array_map(fn (array $row): array => [...$row, 'pii_purged_at' => null], $rowsToWrite);

        if ($rowsToWrite !== []) {
            Shipment::upsert($rowsToWrite, ['data_source_id', 'source_record_id'], $updateColumns);
        }

        // `upsert()` skips the Shipment saving hook, so apply what it would:
        // a changed address discards the old validation result (rating and
        // labels prefer the validated address), and a changed method gives
        // the validators it allows a turn on the schedule. The import's own
        // `validation_message` was just written, so it is kept.
        if ($readdressed !== []) {
            Shipment::whereIn('id', array_keys($readdressed))
                ->update(Arr::except(Shipment::UNVALIDATED, 'validation_message'));

            foreach ($readdressed as $shipmentId => $changes) {
                Shipment::stampAddressChanged($shipmentId, $changes);
            }
        }

        if ($remethodedIds !== []) {
            Shipment::whereIn('id', $remethodedIds)->update(['validation_attempted_at' => null]);
        }

        // A status the source wrote is the source's (`order-reconciliation/02`):
        // a closed row here is a closure applied by this import, since
        // `shouldUpdate()` never rewrites a closed Shipment, and a reopened one
        // was written back as open above.
        $closedSourceRecordIds = array_column(array_filter(
            $rowsToWrite,
            self::closesShipment(...),
        ), 'source_record_id');

        if ($closedSourceRecordIds !== []) {
            Shipment::where('data_source_id', $importSource->id)
                ->whereIn('source_record_id', $closedSourceRecordIds)
                ->update(['status_origin' => ShipmentStatusOrigin::Source, 'status_changed_at' => now()]);
        }

        $shipmentsBySourceRecord = Shipment::where('data_source_id', $importSource->id)
            ->whereIn('source_record_id', $sourceRecordIds)
            ->with('client')
            ->get()
            ->keyBy('source_record_id');

        // A new or changed address waits on validation, gate on or off
        // (`shipment-holds/04`); the import dispatches it once every batch is written.
        $newAddresses = $shipmentsBySourceRecord->filter(
            fn (Shipment $shipment): bool => isset($createdSourceRecordIds[(string) $shipment->source_record_id])
                || array_key_exists($shipment->id, $readdressed),
        );
        $awaitingValidationIds = $newAddresses->isEmpty()
            ? []
            : $this->scheduledValidation->markAwaiting($newAddresses->load('shippingMethod.postageSources'));

        return new ShipmentBatchWriteResult(
            shipmentsBySourceRecord: $shipmentsBySourceRecord,
            sourceRecordIds: $sourceRecordIds,
            existingSourceRecordIds: $updatedSourceRecordIds,
            skippedSourceRecordIds: $skippedSourceRecordIds,
            shipmentsCreated: count($rowsToWrite) - count($updatedSourceRecordIds),
            shipmentsUpdated: count($updatedSourceRecordIds),
            shipmentsSkipped: count($skippedSourceRecordIds),
            awaitingValidationIds: $awaitingValidationIds,
            auditDiffs: $auditDiffs,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function closesShipment(array $row): bool
    {
        return ($row['status'] ?? ShipmentStatus::Open->value) !== ShipmentStatus::Open->value;
    }

    /**
     * A kept validator message with this import's customs warnings added, so
     * a re-import that drops a malformed recipient tax ID or ITN still says
     * so on the Shipment. A warning already there is not repeated.
     *
     * @param  array<int, string>  $warnings
     */
    private static function withWarnings(?string $message, array $warnings): ?string
    {
        $missing = array_filter($warnings, fn (string $warning): bool => ! str_contains((string) $message, $warning));

        return $missing === [] ? $message : implode('; ', array_filter([$message, ...$missing]));
    }

    /**
     * The IDs of the Shipments these records already have, for
     * {@see lockExisting()}. Call it before the transaction opens.
     *
     * @param  list<string>  $sourceRecordIds
     * @return list<int>
     */
    public function existingIds(DataSource $importSource, array $sourceRecordIds): array
    {
        return Shipment::where('data_source_id', $importSource->id)
            ->whereIn('source_record_id', $sourceRecordIds)
            ->pluck('id')
            ->all();
    }

    /**
     * Lock the Shipments and read them as they are now, by record ID, so
     * nothing changes them between this read and the write
     * (`import-reopens-shipped/01`). It must be the transaction's first read:
     * MySQL answers every later one from the moment of the first that takes no
     * lock, which would be before any change this waited for.
     *
     * For the same reason, which have Packages is a second query. It takes no
     * lock, since buying a Label locks the Package and then its Shipment, and
     * needs none: a new Package waits for its Shipment's lock.
     *
     * Locked by primary key, because a record ID with no Shipment yet locks the
     * gap that another connection's import inserts into, and the two deadlock.
     * The index is forced, or MySQL scans a small table and locks all of it.
     *
     * @param  list<int>  $shipmentIds
     * @return Collection<string, Shipment>
     */
    public function lockExisting(array $shipmentIds): Collection
    {
        return Shipment::query()
            ->forceIndex('PRIMARY')
            ->whereKey($shipmentIds)
            ->lockForUpdate()
            ->get()
            ->loadExists('packages')
            ->keyBy('source_record_id');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function shouldUpdate(Shipment $existing, array $row, ImportExistingBehavior $behavior): bool
    {
        if ($existing->status !== ShipmentStatus::Open) {
            return false;
        }

        $incomingStatus = ShipmentStatus::tryFrom((string) ($row['status'] ?? '')) ?? ShipmentStatus::Open;

        if ($incomingStatus !== ShipmentStatus::Open && (bool) $existing->getAttribute('packages_exists')) {
            return false;
        }

        return match ($behavior) {
            ImportExistingBehavior::Update => true,
            ImportExistingBehavior::Skip => false,
            ImportExistingBehavior::UpdateIfChanged => $existing->source_checksum !== ($row['source_checksum'] ?? null),
        };
    }
}
