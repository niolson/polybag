<?php

namespace App\Services\ShippingRules\Conditions;

use App\DataTransferObjects\Shipping\RuleContext;

/**
 * Units ordered, across every item line.
 */
class ItemCountCondition extends NumericCondition
{
    public function key(): string
    {
        return 'item_count';
    }

    public function label(): string
    {
        return 'Item Count';
    }

    public function icon(): string
    {
        return 'heroicon-o-queue-list';
    }

    protected function summaryLabel(): string
    {
        return 'Items';
    }

    protected function clauseSubject(): string
    {
        return 'the item count';
    }

    protected function valueLabel(): string
    {
        return 'Count';
    }

    protected function maxValueLabel(): string
    {
        return 'Max Count';
    }

    protected function actual(RuleContext $context): int
    {
        return (int) $context->items->sum('quantity');
    }
}
