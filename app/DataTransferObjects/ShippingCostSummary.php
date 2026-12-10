<?php

namespace App\DataTransferObjects;

/**
 * Average shipping cost per costed package over the last 7 completed days
 * compared against the prior 30-day baseline.
 */
final readonly class ShippingCostSummary
{
    public function __construct(
        public ?float $recentAverage,
        public ?float $baselineAverage,
        public int $recentCostedCount,
        public int $recentUncostedCount,
        public int $baselineCostedCount,
        public ?float $percentChange,
        public ?float $absoluteChange,
        public bool $isSpike,
    ) {}

    /**
     * Plain-array form for caches with `serializable_classes` disabled.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            recentAverage: $data['recentAverage'],
            baselineAverage: $data['baselineAverage'],
            recentCostedCount: $data['recentCostedCount'],
            recentUncostedCount: $data['recentUncostedCount'],
            baselineCostedCount: $data['baselineCostedCount'],
            percentChange: $data['percentChange'],
            absoluteChange: $data['absoluteChange'],
            isSpike: $data['isSpike'],
        );
    }
}
