<?php

namespace App\Services\ShippingRules\Conditions;

use App\DataTransferObjects\Shipping\RuleContext;

/**
 * The Package's weight, or, before there is a Package or while its weight is
 * not yet recorded, the item lines' product weights added up.
 */
class WeightCondition extends NumericCondition
{
    public function key(): string
    {
        return 'weight';
    }

    public function label(): string
    {
        return 'Package Weight';
    }

    public function icon(): string
    {
        return 'heroicon-o-scale';
    }

    protected function summaryLabel(): string
    {
        return 'Weight';
    }

    protected function clauseSubject(): string
    {
        return 'the weight';
    }

    protected function valueLabel(): string
    {
        return 'Weight (lbs)';
    }

    protected function maxValueLabel(): string
    {
        return 'Max Weight (lbs)';
    }

    protected function unit(): string
    {
        return 'lbs';
    }

    protected function actual(RuleContext $context): float
    {
        return $context->actualWeight();
    }
}
