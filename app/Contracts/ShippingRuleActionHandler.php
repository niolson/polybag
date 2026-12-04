<?php

namespace App\Contracts;

use App\Enums\ShippingRuleGroup;
use App\Models\ShippingRuleAction;
use App\Services\ShippingRules\ShippingRuleActions;
use Filament\Schemas\Components\Component;

/**
 * One kind of shipping-rule action (shipping-rules-redesign PRD decision 3).
 *
 * Everything about an action lives in its handler: which group it belongs to,
 * its authoring form schema, its validation rules, and its plain-English
 * phrase. Registering a new action is a handler class plus one line in
 * {@see ShippingRuleActions}.
 */
interface ShippingRuleActionHandler
{
    /**
     * The `type` stored in `shipping_rule_actions.type`. Never change it: a
     * stored action whose type nobody registers is treated as unreadable.
     */
    public function key(): string;

    /**
     * Which rule group this action belongs to (Guardrails & Options or Service Routing).
     */
    public function group(): ShippingRuleGroup;

    public function label(): string;

    public function description(): string;

    /**
     * The form fields that edit this action's config and targets inside the
     * rule form's action repeater.
     *
     * @return array<Component>
     */
    public function formSchema(): array;

    /**
     * Validate scalar config and FK targets for this action. Returns a
     * human-readable error message when invalid, or null when valid.
     *
     * @param  array<string, mixed>  $config
     * @param  array{carrier_service_ids?: list<int>, carrier_ids?: list<int>, special_service_ids?: list<int>}  $targets
     */
    public function validate(array $config, array $targets): ?string;

    /**
     * Plain-English phrase following "When …, " (e.g., "hold for a person",
     * "skip any rate over $40.00", "block OnTrac for everyone").
     */
    public function phrase(ShippingRuleAction $action): string;
}
