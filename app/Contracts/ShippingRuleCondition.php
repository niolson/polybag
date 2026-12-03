<?php

namespace App\Contracts;

use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Schemas\Components\Component;

/**
 * One kind of shipping-rule condition (shipping-rules PRD decision 8).
 *
 * Everything about a condition lives in its class: the form, the summary and
 * the check. Adding a condition is a new class plus one line in
 * {@see ShippingRuleConditions}.
 */
interface ShippingRuleCondition
{
    /**
     * The `type` a rule stores the condition under. Never change it: a stored
     * condition whose type nobody registers is unreadable.
     */
    public function key(): string;

    public function label(): string;

    /**
     * The Heroicon shown on the condition's form block.
     */
    public function icon(): string;

    /**
     * The fields that edit the condition's `data`.
     *
     * @return array<Component>
     */
    public function formSchema(): array;

    /**
     * How the condition reads in a list of rules: "Weight >= 16lbs". Null when
     * the data says nothing summarizable.
     *
     * @param  array<string, mixed>  $data
     */
    public function summarize(array $data): ?string;

    /**
     * How the condition reads in a rule's sentence, after "When": "the
     * weight is at least 16 lbs". Null when the data can't be read, so the
     * sentence says it has an unreadable condition
     * (`shipping-rules/09` decision 3).
     *
     * @param  array<string, mixed>  $data
     */
    public function clause(array $data): ?string;

    /**
     * Matched, not matched, or unreadable: data the condition needs and does
     * not have, or a fact the context lacks. Never guess either way.
     *
     * @param  array<string, mixed>  $data
     */
    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome;

    /**
     * Whether a person may add the condition on this install. An unavailable
     * condition stays on, and is still evaluated for, rules that have it.
     */
    public function isAvailable(): bool;
}
