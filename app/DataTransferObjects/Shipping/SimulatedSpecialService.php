<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\SpecialServiceMode;

/**
 * One rule-added special service reported by the dry-run shipping rule
 * simulator (`shipping-rules-redesign/06`).
 */
final readonly class SimulatedSpecialService
{
    public const HYPOTHETICAL_DECLARED_VALUE_NOTE = 'Will be added (amount computed from package value at shipping)';

    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public string $code,
        public string $name,
        public SpecialServiceMode $mode,
        public ?float $declaredValueUsd = null,
        public ?string $declaredValueNote = null,
    ) {}

    public function modeLabel(): string
    {
        return $this->mode === SpecialServiceMode::Required ? 'Required' : 'When supported';
    }
}
