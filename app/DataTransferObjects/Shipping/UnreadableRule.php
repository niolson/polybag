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
        public ?string $shippingMethodName = null,
    ) {}

    /**
     * Names where the rule lives, so whoever reads it can find it: a rule on
     * one method is on that method's page, and a rule for every method is
     * on none (until `shipping-rules/03`).
     */
    public function message(): string
    {
        $where = $this->shippingMethodName !== null
            ? "on the shipping method “{$this->shippingMethodName}”"
            : 'for every shipping method';

        return "Rule “{$this->ruleName}” {$where} has a condition that can't be checked.";
    }
}
