<?php

namespace App\Services\ShippingRules\Conditions;

use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;

/**
 * Whole-pound excess of reference ÷139 dimensional weight over rounded-up
 * actual weight (`max(0, dimWeight - ceil(actualWeight))`, `billable-weight/04`).
 *
 * Flat-rate packaging evaluates as 0 lbs of excess. When dimensions or positive
 * actual weight are absent, the condition does not match rather than marking
 * the rule unreadable.
 */
class DimExcessCondition extends NumericCondition
{
    public function key(): string
    {
        return 'dim_excess';
    }

    public function label(): string
    {
        return 'DIM Weight Excess';
    }

    public function icon(): string
    {
        return 'heroicon-o-arrows-pointing-out';
    }

    protected function summaryLabel(): string
    {
        return 'DIM excess';
    }

    protected function clauseSubject(): string
    {
        return 'the dimensional weight excess';
    }

    protected function valueLabel(): string
    {
        return 'Excess Weight (lbs)';
    }

    protected function maxValueLabel(): string
    {
        return 'Max Excess Weight (lbs)';
    }

    protected function unit(): string
    {
        return 'lbs';
    }

    protected function valueHelperText(): ?string
    {
        return 'Pounds by which reference ÷139 dimensional weight exceeds the whole-pound actual weight. Does not match when dimensions are absent.';
    }

    protected function missingValueOutcome(): RuleConditionOutcome
    {
        return RuleConditionOutcome::NotMatched;
    }

    protected function actual(RuleContext $context): ?float
    {
        return $context->dimExcess();
    }
}
