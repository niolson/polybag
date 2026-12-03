<?php

namespace App\Services\ShippingRules\Conditions;

use App\DataTransferObjects\Shipping\RuleContext;

class OrderValueCondition extends NumericCondition
{
    public function key(): string
    {
        return 'order_value';
    }

    public function label(): string
    {
        return 'Order Value';
    }

    public function icon(): string
    {
        return 'heroicon-o-currency-dollar';
    }

    protected function summaryLabel(): string
    {
        return 'Value';
    }

    protected function clauseSubject(): string
    {
        return 'the order value';
    }

    protected function valueLabel(): string
    {
        return 'Value ($)';
    }

    protected function maxValueLabel(): string
    {
        return 'Max Value ($)';
    }

    protected function unit(): string
    {
        return '$';
    }

    protected function unitIsPrefix(): bool
    {
        return true;
    }

    protected function actual(RuleContext $context): float
    {
        return (float) $context->shipment->value;
    }
}
