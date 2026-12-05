<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\SpecialServiceMode;

/**
 * One special service added to a Package by a matching Policy
 * (shipping-rules-redesign PRD decision 2 & 3).
 */
readonly class RuleSpecialService
{
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public int $specialServiceId,
        public string $code,
        public string $name,
        public SpecialServiceMode $mode,
    ) {}

    public function isRequired(): bool
    {
        return $this->mode === SpecialServiceMode::Required;
    }
}
