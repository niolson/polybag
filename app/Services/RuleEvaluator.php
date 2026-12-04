<?php

namespace App\Services;

use App\DataTransferObjects\Shipping\RuleComparison;
use App\DataTransferObjects\Shipping\RuleContext;
use App\DataTransferObjects\Shipping\RuleEvaluationResult;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\RulePreference;
use App\DataTransferObjects\Shipping\RuleTrace;
use App\DataTransferObjects\Shipping\RuleTraceEntry;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Enums\ShippingRuleAction;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingRule;
use App\Services\ShippingRules\ShippingRuleConditions;

/**
 * Which rules apply to a Package, and what they withhold and try first
 * (shipping-rules PRD decision 2, `shipping-rules/09`).
 *
 * A rule is in scope when it lists the Shipment's method or no method, and
 * its client or no client. Every matching Never use, Don't buy automatically
 * and Hold for a person rule applies, whatever its priority. Of the matching
 * Try first rules, only the highest-priority one counts: they never merge.
 * Whether the method's allowance permits what a Try first rule names is
 * decided where it is bought, not here, so a rule that permits nothing falls
 * back to rate shopping rather than to the next Try first rule. Every
 * matching Also compare rule applies too, whatever its priority: its
 * services, by Sold through, compete in rate shopping where the method lists
 * them as *Only by rules* (`shipping-rules/09` decisions 6 and 7).
 *
 * It also records the trace (PRD decision 10): each rule in scope, whether it
 * matched, the condition that decided it, and whatever effect is known before
 * rates are: a lower-priority Try first rule is outranked. The rest is filled in
 * where rates are known. Recording it reads nothing more than evaluating does.
 */
class RuleEvaluator
{
    public function __construct(
        private readonly ShippingRuleConditions $conditions,
    ) {}

    public function evaluate(Shipment $shipment, ?Package $package = null): RuleEvaluationResult
    {
        $rules = ShippingRule::query()
            ->active()
            ->forMethod($shipment->shipping_method_id)
            ->forClient($shipment->client_id)
            ->with(['targetServices', 'targetCarriers'])
            ->get();

        $exclusions = [];
        $automationExclusions = [];
        $unreadable = [];
        $preference = null;
        $comparisons = [];
        $trace = [];
        $context = null;
        $contextFor = function () use (&$context, $shipment, $package): RuleContext {
            return $context ??= RuleContext::for($shipment, $package);
        };

        foreach ($rules as $rule) {
            [$outcome, $conditionType] = $this->conditionsOutcome($rule, $shipment, $contextFor);
            $entry = new RuleTraceEntry(
                ruleId: $rule->id,
                ruleName: $rule->name,
                action: $rule->action,
                outcome: $outcome instanceof UnreadableRule ? RuleConditionOutcome::Unreadable : $outcome,
                conditionType: $conditionType,
                conditionLabel: $conditionType === null ? null : $this->conditions->find($conditionType)?->label(),
                priceLimit: $rule->priceLimit(),
            );

            if ($outcome instanceof UnreadableRule) {
                $unreadable[] = $outcome;
                $trace[] = $entry;

                continue;
            }

            if ($outcome === RuleConditionOutcome::NotMatched) {
                $trace[] = $entry;

                continue;
            }

            if ($rule->action === ShippingRuleAction::TryFirst && $preference !== null) {
                $entry = $entry->withEffect(RuleTraceEffect::Outranked);
            }

            $trace[] = $entry;

            match ($rule->action) {
                ShippingRuleAction::NeverUse => $exclusions[] = $this->exclusionFor($rule),
                ShippingRuleAction::DontBuyAutomatically,
                ShippingRuleAction::HoldForPerson => $automationExclusions[] = $this->exclusionFor($rule),
                ShippingRuleAction::TryFirst => $preference ??= $this->preferenceFor($rule),
                ShippingRuleAction::AlsoCompare => $comparisons[] = $this->comparisonFor($rule),
            };
        }

        // Hold for a person first: a rate it and a Don't buy automatically
        // rule both match is credited to the first, and the hold is what a
        // decline should name. Their hidden priority means nothing.
        usort($automationExclusions, fn (RuleExclusion $a, RuleExclusion $b): int => (int) $b->everything <=> (int) $a->everything);

        $trace = new RuleTrace($trace);

        // A shipment with no method is allowed nothing, so nothing is
        // preferred for it (`carrier-catalog-reset/16`). Its exclusions
        // still stand; they narrow nothing that is there.
        if ($shipment->shipping_method_id === null && $preference !== null) {
            $trace = $trace->preferring($preference->ruleId, RuleTraceEffect::DoesNothingOnMethod);
            $preference = null;
        }

        return new RuleEvaluationResult(
            preference: $preference,
            exclusions: $exclusions,
            automationExclusions: $automationExclusions,
            unreadableRules: $unreadable,
            comparisons: $comparisons,
            trace: $trace,
        );
    }

    private function exclusionFor(ShippingRule $rule): RuleExclusion
    {
        return new RuleExclusion(
            ruleId: $rule->id,
            ruleName: $rule->name,
            kind: $rule->sold_through->kind(),
            carrierServiceIds: $rule->targetServices->map(fn (CarrierService $service): int => $service->id)->values()->all(),
            carrierIds: $rule->targetCarriers->map(fn (Carrier $carrier): int => $carrier->id)->values()->all(),
            everything: $rule->withholdsEverything(),
            priceLimit: $rule->priceLimit(),
        );
    }

    private function preferenceFor(ShippingRule $rule): RulePreference
    {
        return new RulePreference(
            ruleId: $rule->id,
            ruleName: $rule->name,
            kind: $rule->sold_through->kind(),
            carrierServiceIds: $rule->targetServices->map(fn (CarrierService $service): int => $service->id)->values()->all(),
        );
    }

    private function comparisonFor(ShippingRule $rule): RuleComparison
    {
        return new RuleComparison(
            ruleId: $rule->id,
            ruleName: $rule->name,
            kind: $rule->sold_through->kind(),
            carrierServiceIds: $rule->targetServices->map(fn (CarrierService $service): int => $service->id)->values()->all(),
        );
    }

    /**
     * Whether every condition matches. One that definitely does not match
     * decides it, whatever another could not read: the rule would not apply
     * either way. Otherwise one unreadable condition makes the rule
     * unreadable, never a match and never a non-match.
     *
     * With the outcome comes the deciding condition's type, for the trace:
     * the one that didn't match, or the first that couldn't be checked. A
     * match has none.
     *
     * @param  \Closure(): RuleContext  $context  built on first use, once per evaluation
     * @return array{0: RuleConditionOutcome|UnreadableRule, 1: string|null}
     */
    private function conditionsOutcome(ShippingRule $rule, Shipment $shipment, \Closure $context): array
    {
        $conditions = $this->storedConditions($rule);

        if ($conditions === []) {
            return [RuleConditionOutcome::Matched, null];
        }

        $unreadable = null;

        foreach ($conditions as $stored) {
            $type = is_array($stored) && is_string($stored['type'] ?? null) ? $stored['type'] : null;
            $data = is_array($stored) && is_array($stored['data'] ?? []) ? ($stored['data'] ?? []) : null;

            $condition = $type !== null ? $this->conditions->find($type) : null;

            $outcome = $condition === null || $data === null
                ? RuleConditionOutcome::Unreadable
                : $condition->evaluate($context(), $data);

            if ($outcome === RuleConditionOutcome::NotMatched) {
                return [RuleConditionOutcome::NotMatched, $type];
            }

            if ($outcome === RuleConditionOutcome::Unreadable && $unreadable === null) {
                $unreadable = new UnreadableRule($rule->id, $rule->name, $type);
            }
        }

        if ($unreadable !== null) {
            // Debug only: rules are evaluated several times per package. The
            // decline and the Ship page each log it once, with the rule.
            logger()->debug('A shipping rule has a condition that cannot be checked', [
                'shipping_rule_id' => $rule->id,
                'condition_type' => $unreadable->conditionType,
                'shipment_id' => $shipment->id,
            ]);

            return [$unreadable, $unreadable->conditionType];
        }

        return [RuleConditionOutcome::Matched, null];
    }

    /**
     * The rule's conditions, or one unreadable condition when the stored
     * value can't be read ({@see ShippingRule::conditionList()}).
     *
     * @return list<mixed>
     */
    private function storedConditions(ShippingRule $rule): array
    {
        return $rule->conditionList() ?? [null];
    }
}
