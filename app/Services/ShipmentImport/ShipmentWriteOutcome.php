<?php

namespace App\Services\ShipmentImport;

use App\Models\Shipment;

/**
 * The result of persisting one imported order inside its own transaction.
 */
final readonly class ShipmentWriteOutcome
{
    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string SKIPPED = 'skipped';

    public const string REASSIGNED = 'reassigned';

    /**
     * @param  self::CREATED|self::UPDATED|self::SKIPPED|self::REASSIGNED  $action
     * @param  array{old: array<string, mixed>, new: array<string, mixed>, pii_fields_changed: list<string>}|null  $auditDiff
     */
    public function __construct(
        public string $action,
        public ?Shipment $shipment,
        public bool $hasPackages = false,
        public ?int $awaitingValidationId = null,
        public ?array $auditDiff = null,
    ) {}

    public function wasWritten(): bool
    {
        return $this->action === self::CREATED || $this->action === self::UPDATED;
    }

    public function isCreated(): bool
    {
        return $this->action === self::CREATED;
    }

    public function isUpdated(): bool
    {
        return $this->action === self::UPDATED;
    }

    public function isSkipped(): bool
    {
        return $this->action === self::SKIPPED;
    }

    public function isReassigned(): bool
    {
        return $this->action === self::REASSIGNED;
    }
}
