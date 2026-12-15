<?php

namespace App\Services\ShippingRules\Conditions;

use App\DataTransferObjects\Shipping\RuleContext;

/**
 * Greater of actual package weight and reference ÷139 dimensional weight
 * (`billable-weight/04`). Falls back to actual weight (or summed item product
 * weights when no Package exists yet) when dimensions are absent or flat-rate.
 */
class EffectiveWeightCondition extends NumericCondition
{
    public function key(): string
    {
        return 'effective_weight';
    }

    public function label(): string
    {
        return 'Effective Weight';
    }

    public function icon(): string
    {
        return 'heroicon-o-cube';
    }

    protected function summaryLabel(): string
    {
        return 'Effective weight';
    }

    protected function clauseSubject(): string
    {
        return 'the effective weight';
    }

    protected function valueLabel(): string
    {
        return 'Effective Weight (lbs)';
    }

    protected function maxValueLabel(): string
    {
        return 'Max Effective Weight (lbs)';
    }

    protected function unit(): string
    {
        return 'lbs';
    }

    protected function valueHelperText(): ?string
    {
        return 'Greater of actual weight and reference ÷139 dimensional weight. Falls back to actual weight when dimensions are absent or flat-rate.';
    }

    protected function actual(RuleContext $context): float
    {
        return $context->effectiveWeight();
    }
}
