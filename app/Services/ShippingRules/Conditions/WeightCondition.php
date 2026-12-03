<?php

namespace App\Services\ShippingRules\Conditions;

use App\DataTransferObjects\Shipping\RuleContext;
use App\Models\ShipmentItem;

/**
 * The Package's weight, or, before there is a Package, the item lines'
 * product weights added up.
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
        if ($context->package !== null) {
            return (float) $context->package->weight;
        }

        return (float) $context->items->sum(fn (ShipmentItem $item): int|float => $item->quantity * ($item->product->weight ?? 0));
    }
}
