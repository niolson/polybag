<?php

namespace App\DataTransferObjects;

use App\Enums\DeliverabilityGroup;
use App\Enums\OrderShape;
use App\Enums\ShipByDue;

/**
 * The slice of open work a pick batch or pack-slip run is pulled from, applied by
 * `Shipment::scopeInWave()`. A null or empty filter means no filter.
 *
 * An ID never resolves to "no filter": one that is not a whole number becomes 0,
 * which no record has, so a broken link matches nothing instead of everything.
 */
final readonly class WaveFilters
{
    /**
     * @param  list<int>  $channelIds
     * @param  list<int>  $shippingMethodIds
     */
    public function __construct(
        public ?int $clientId = null,
        public array $channelIds = [],
        public array $shippingMethodIds = [],
        public ?ShipByDue $shipByDue = null,
        public ?OrderShape $orderShape = null,
        public ?DeliverabilityGroup $deliverability = null,
        public ?string $search = null,
    ) {}

    /**
     * A search term from table or form state: blank is no filter.
     */
    public static function search(mixed $state): ?string
    {
        if (! is_string($state)) {
            return null;
        }

        $trimmed = trim($state);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * One ID from form or query state: blank is no filter, anything else an ID.
     */
    public static function id(mixed $state): ?int
    {
        return blank($state) ? null : self::toId($state);
    }

    /**
     * IDs from form or query state. Every entry stays, so a filter that named
     * something keeps filtering.
     *
     * @return list<int>
     */
    public static function ids(mixed $state): array
    {
        if ($state === null || $state === []) {
            return [];
        }

        return array_values(array_map(self::toId(...), is_array($state) ? $state : [$state]));
    }

    private static function toId(mixed $value): int
    {
        $id = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return $id === false ? 0 : $id;
    }
}
