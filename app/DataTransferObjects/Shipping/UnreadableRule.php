<?php

namespace App\DataTransferObjects\Shipping;

/**
 * A shipping rule in scope with a condition that can't be checked.
 *
 * Automation declines while one exists, and names it; a packer sees the same
 * warning and can still buy (shipping-rules PRD decision 8).
 */
readonly class UnreadableRule
{
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ?string $conditionType,
    ) {}

    /**
     * Names the rule, which lives on the Shipping Rules page whatever its
     * scope, so whoever reads this can find it there.
     */
    public function message(): string
    {
        return "Rule “{$this->ruleName}” has a condition that can't be checked.";
    }
}
