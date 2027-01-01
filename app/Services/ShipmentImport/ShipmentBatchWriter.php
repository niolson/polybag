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
use BackedEnum;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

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
     * Lightweight read-only lookup of existing Shipments for a batch of source
     * record IDs, used to fast-skip closed or unchanged orders without opening
     * a transaction or taking any row locks.
     *
     * @param  list<string>  $sourceRecordIds
     * @return array<string, array{id: int, status: string, source_checksum: ?string}>
     */
    public function existingSummaries(DataSource $importSource, array $sourceRecordIds): array
    {
        if ($sourceRecordIds === []) {
            return [];
        }

        $summaries = [];

        foreach (DB::table('shipments')
            ->where('data_source_id', $importSource->id)
            ->whereIn('source_record_id', $sourceRecordIds)
            ->get(['id', 'source_record_id', 'status', 'source_checksum']) as $row) {
            $summaries[(string) $row->source_record_id] = [
                'id' => (int) $row->id,
                'status' => (string) $row->status,
                'source_checksum' => $row->source_checksum === null ? null : (string) $row->source_checksum,
            ];
        }

        return $summaries;
    }

    /**
     * Find a single Shipment's primary key by source record ID.
     */
    public function existingIdFor(DataSource $importSource, string $sourceRecordId): ?int
    {
        $id = DB::table('shipments')
            ->where('data_source_id', $importSource->id)
            ->where('source_record_id', $sourceRecordId)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Whether a pre-fetched summary proves the order can be skipped without
     * taking a row lock: closed Shipments are historical records, `skip` never
     * touches existing Shipments, and `update_if_changed` skips when the
     * source checksum matches.
     *
     * @param  array{id: int, status: string, source_checksum: ?string}  $summary
     * @param  array<string, mixed>  $preparedRow
     */
    public function shouldFastSkip(array $summary, array $preparedRow, DataSource $importSource): bool
    {
        if ($summary['status'] !== ShipmentStatus::Open->value) {
            return true;
        }

        return match ($this->existingBehavior($importSource)) {
            ImportExistingBehavior::Skip => true,
            ImportExistingBehavior::UpdateIfChanged => $summary['source_checksum'] === ($preparedRow['source_checksum'] ?? null),
            ImportExistingBehavior::Update => false,
        };
    }

    /**
     * Persist one prepared Shipment row inside the caller's transaction:
     *
     *  - An existing Shipment is locked by primary key (`WHERE id = ? FOR UPDATE`),
     *    re-read so any concurrent close, edit, or packing start is respected, and
     *    updated in place (never via a blind upsert that could reopen a closed order).
     *  - A new Shipment is inserted directly without locking surrounding index gaps.
     *
     * @param  array<string, mixed>  $preparedRow
     * @param  array<string, mixed>  $data  the raw mapped source row
     */
    public function persistOrder(array $preparedRow, array $data, DataSource $importSource, ?int $existingId): ShipmentWriteOutcome
    {
        $now = now();
        $preserveExistingFields = $preparedRow['_preserve_existing_fields'] ?? [];
        $customsWarnings = $preparedRow['_customs_warnings'] ?? [];
        unset($preparedRow['_preserve_existing_fields'], $preparedRow['_customs_warnings']);

        $preparedRow['client_id'] ??= $importSource->client_id;
        // A written row carries the recipient's data again, so a Shipment an
        // earlier purge cleared needs its retention clock back.
        $preparedRow['pii_purged_at'] = null;
        $preparedRow['updated_at'] = $now;

        if ($existingId !== null) {
            $existing = Shipment::query()->whereKey($existingId)->lockForUpdate()->first();

            if ($existing !== null) {
                return $this->updateLocked($existing, $preparedRow, $data, $importSource, $preserveExistingFields, $customsWarnings, $now);
            }
        }

        return $this->createNew($preparedRow, $now);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function createNew(array $row, mixed $now): ShipmentWriteOutcome
    {
        $row['created_at'] = $now;

        if (self::closesShipment($row)) {
            $row['status_origin'] = ShipmentStatusOrigin::Source->value;
            $row['status_changed_at'] = $now;
        }

        $id = (int) DB::table('shipments')->insertGetId($row);
        $shipment = Shipment::with(['client', 'shippingMethod.postageSources'])->findOrFail($id);
        $awaiting = $this->scheduledValidation->markAwaiting([$shipment]);

        return new ShipmentWriteOutcome(
            action: ShipmentWriteOutcome::CREATED,
            shipment: $shipment,
            awaitingValidationId: $awaiting[0] ?? null,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $data
     * @param  array<int, mixed>  $preserveExistingFields
     * @param  array<int, string>  $customsWarnings
     */
    private function updateLocked(
        Shipment $existing,
        array $row,
        array $data,
        DataSource $importSource,
        array $preserveExistingFields,
        array $customsWarnings,
        mixed $now,
    ): ShipmentWriteOutcome {
        if ($existing->status !== ShipmentStatus::Open) {
            return new ShipmentWriteOutcome(ShipmentWriteOutcome::SKIPPED, $existing);
        }

        // Asked in a second query after the PK lock, so MySQL sees any Package
        // committed before this transaction acquired the lock.
        $hasPackages = $existing->packages()->exists();

        if (isset($data['source_location'])
            && $existing->location_id !== ($data['location_id'] ?? null)
            && $hasPackages) {
            return new ShipmentWriteOutcome(ShipmentWriteOutcome::REASSIGNED, $existing);
        }

        // A manager's status change wins (`order-reconciliation` decision 7):
        // a Shipment they reopened keeps its status, and the rest of the row
        // still updates.
        if ($existing->status_origin === ShipmentStatusOrigin::Manager) {
            $row['status'] = ShipmentStatus::Open->value;
        }

        if (! $this->shouldUpdate($existing, $row, $this->existingBehavior($importSource), $hasPackages)) {
            return new ShipmentWriteOutcome(ShipmentWriteOutcome::SKIPPED, $existing);
        }

        foreach ($preserveExistingFields as $field) {
            if (is_string($field) && in_array($field, self::PRESERVABLE_FIELDS, true)) {
                $row[$field] = $existing->getAttribute($field);
            }
        }

        // An order whose reference has no alias keeps the channel it has, such
        // as one set by hand, until it reports another reference, which is then
        // listed for mapping.
        if (($row['channel_id'] ?? null) === null
            && (string) ($row['channel_reference'] ?? '') === (string) $existing->channel_reference) {
            $row['channel_id'] = $existing->channel_id;
        }

        $addressChanged = Shipment::addressChanged($existing->getAttributes(), $row);
        $updatePayload = Arr::except($row, ['data_source_id', 'source_record_id', 'created_at']);

        if ($addressChanged) {
            // A changed address discards the old validation result, while
            // keeping the import's own `validation_message`.
            foreach (Arr::except(Shipment::UNVALIDATED, 'validation_message') as $column => $value) {
                $updatePayload[$column] = $value instanceof BackedEnum ? $value->value : $value;
            }
        } else {
            // The validation result stays, so its message must too:
            // `validation_message` also carries import phone/email warnings, and
            // a re-import would otherwise replace a validator's reason with them.
            if ($existing->deliverability !== Deliverability::NotChecked) {
                $row['validation_message'] = self::withWarnings($existing->validation_message, $customsWarnings);
                $updatePayload['validation_message'] = $row['validation_message'];
            }

            if (array_key_exists('shipping_method_id', $row) && (string) $row['shipping_method_id'] !== (string) $existing->shipping_method_id) {
                $updatePayload['validation_attempted_at'] = null;
            }
        }

        $closing = self::closesShipment($row);

        if ($closing) {
            $updatePayload['status_origin'] = ShipmentStatusOrigin::Source->value;
            $updatePayload['status_changed_at'] = $now;
        }

        $auditDiff = ShipmentAuditDiff::between(
            ShipmentAuditDiff::snapshot($existing),
            $closing ? [...$row, 'status_origin' => ShipmentStatusOrigin::Source] : $row,
        );

        DB::table('shipments')->where('id', $existing->id)->update($updatePayload);

        if ($addressChanged) {
            Shipment::stampAddressChanged($existing->id);
        }

        $shipment = Shipment::with(['client', 'shippingMethod.postageSources'])->findOrFail($existing->id);
        $awaiting = $addressChanged ? $this->scheduledValidation->markAwaiting([$shipment]) : [];

        return new ShipmentWriteOutcome(
            action: ShipmentWriteOutcome::UPDATED,
            shipment: $shipment,
            awaitingValidationId: $awaiting[0] ?? null,
            auditDiff: $auditDiff,
        );
    }

    private function existingBehavior(DataSource $importSource): ImportExistingBehavior
    {
        return ImportExistingBehavior::tryFrom((string) ($importSource->settings['on_existing'] ?? ''))
            ?? ImportExistingBehavior::default();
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
     * @param  array<string, mixed>  $row
     */
    private function shouldUpdate(Shipment $existing, array $row, ImportExistingBehavior $behavior, bool $hasPackages): bool
    {
        if ($existing->status !== ShipmentStatus::Open) {
            return false;
        }

        $incomingStatus = ShipmentStatus::tryFrom((string) ($row['status'] ?? '')) ?? ShipmentStatus::Open;

        if ($incomingStatus !== ShipmentStatus::Open && $hasPackages) {
            return false;
        }

        return match ($behavior) {
            ImportExistingBehavior::Update => true,
            ImportExistingBehavior::Skip => false,
            ImportExistingBehavior::UpdateIfChanged => $existing->source_checksum !== ($row['source_checksum'] ?? null),
        };
    }
}
