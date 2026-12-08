<?php

namespace App\DataTransferObjects;

use Carbon\CarbonImmutable;

/**
 * One row of a Dashboard breakdown of open Shipments: a Channel, Shipping
 * Method or Client, or the Shipments with none (`recordId` null).
 *
 * `pending` is null when picking is off, and `toPrint` when pack slips are.
 */
final readonly class OpenShipmentsBreakdownRow
{
    public function __construct(
        public ?int $recordId,
        public string $name,
        public bool $inactive,
        public int $open,
        public ?int $pending,
        public int $batched,
        public int $picked,
        public ?int $toPrint,
        public int $pastShipBy,
        public int $dueToday,
        public ?CarbonImmutable $oldestWaitingAt,
        public ?int $oldestShipmentId,
    ) {}

    /**
     * Plain-array form for the cache, which will not unserialize objects
     * (`serializable_classes` is off). The time keeps its timezone's name.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...get_object_vars($this),
            'oldestWaitingAt' => $this->oldestWaitingAt?->format('Y-m-d\TH:i:s.uP'),
            'oldestWaitingTimezone' => $this->oldestWaitingAt?->getTimezone()->getName(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  a value produced by {@see toArray()}
     */
    public static function fromArray(array $data): self
    {
        return new self(
            recordId: $data['recordId'],
            name: $data['name'],
            inactive: $data['inactive'],
            open: $data['open'],
            pending: $data['pending'],
            batched: $data['batched'],
            picked: $data['picked'],
            toPrint: $data['toPrint'],
            pastShipBy: $data['pastShipBy'],
            dueToday: $data['dueToday'],
            oldestWaitingAt: $data['oldestWaitingAt'] === null
                ? null
                : CarbonImmutable::parse($data['oldestWaitingAt'])->setTimezone($data['oldestWaitingTimezone']),
            oldestShipmentId: $data['oldestShipmentId'],
        );
    }
}
