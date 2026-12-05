<?php

namespace App\Services;

use App\DataTransferObjects\Shipping\AlsoRateShopRule;
use App\DataTransferObjects\Shipping\RoutingRule;
use App\DataTransferObjects\Shipping\RuleContext;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\RuleSpecialService;
use App\DataTransferObjects\Shipping\RuleTrace;
use App\DataTransferObjects\Shipping\RuleTraceEntry;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Enums\PostageSourceKind;
use App\Enums\RuleConditionOutcome;
use App\Enums\ShippingRuleBlockScope;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingRule;
use App\Models\ShippingRuleAction;
use App\Services\ShippingRules\Actions\AddSpecialServiceAction;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\BlockAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RequireAction;
use App\Services\ShippingRules\ShippingRuleActions;
use App\Services\ShippingRules\ShippingRuleConditions;

/**
 * Evaluates in-scope shipping rules once per Package per operation and
 * produces an immutable {@see ShippingRulePlan} (shipping-rules-redesign PRD
 * decision 3).
 *
 * Supports top-level `all` and `any` condition matching with fail-safe
 * `Unreadable` precedence, and treats unregistered or malformed actions as
 * unreadable so automation declines and names the rule.
 */
class RuleEvaluator
{
    public function __construct(
        private readonly ShippingRuleConditions $conditions,
        private readonly ShippingRuleActions $actions,
    ) {}

    public function planFor(Shipment $shipment, ?Package $package = null): ShippingRulePlan
    {
        $rules = ShippingRule::query()
            ->active()
            ->forMethod($shipment->shipping_method_id)
            ->forClient($shipment->client_id)
            ->withCount('shippingMethods')
            ->with([
                'actions.targetServices',
                'actions.targetCarriers',
                'actions.targetSpecialServices',
            ])
            ->get();

        $holds = [];
        $hardBlocks = [];
        $automationBlocks = [];
        $priceLimits = [];
        $routingRules = [];
        $alsoRateShopRules = [];
        $extraCarrierServiceIds = [];
        $specialServices = [];
        $unreadable = [];
        $trace = [];
        $context = null;
        $contextFor = function () use (&$context, $shipment, $package): RuleContext {
            return $context ??= RuleContext::for($shipment, $package);
        };

        foreach ($rules as $rule) {
            $actionTypes = $rule->actions->pluck('type')->map(fn (mixed $t): string => (string) $t)->values()->all();
            $actionLabels = $rule->actions->map(fn (ShippingRuleAction $a): string => $a->handler()?->label() ?? (string) $a->type)->values()->all();
            $firstPriceLimit = $rule->actions
                ->first(fn (ShippingRuleAction $a): bool => $a->type === PriceLimitAction::KEY)
                ?->priceLimit();

            [$outcome, $conditionType] = $this->conditionsOutcome($rule, $shipment, $contextFor);

            if ($outcome instanceof UnreadableRule) {
                $unreadable[] = $outcome;
                $trace[] = new RuleTraceEntry(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    group: $rule->group,
                    outcome: RuleConditionOutcome::Unreadable,
                    actionTypes: $actionTypes,
                    actionLabels: $actionLabels,
                    conditionType: $conditionType,
                    conditionLabel: $conditionType === null ? null : $this->conditions->find($conditionType)?->label(),
                    priceLimit: $firstPriceLimit,
                );

                continue;
            }

            if ($outcome === RuleConditionOutcome::NotMatched) {
                $trace[] = new RuleTraceEntry(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    group: $rule->group,
                    outcome: RuleConditionOutcome::NotMatched,
                    actionTypes: $actionTypes,
                    actionLabels: $actionLabels,
                    conditionType: $conditionType,
                    conditionLabel: $conditionType === null ? null : $this->conditions->find($conditionType)?->label(),
                    priceLimit: $firstPriceLimit,
                );

                continue;
            }

            $unreadableAction = $this->validateRuleActions($rule, $shipment);

            if ($unreadableAction !== null) {
                $unreadable[] = $unreadableAction;
                $trace[] = new RuleTraceEntry(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    group: $rule->group,
                    outcome: RuleConditionOutcome::Unreadable,
                    actionTypes: $actionTypes,
                    actionLabels: $actionLabels,
                    unreadableActionType: $unreadableAction->actionType,
                    unreadableAction: true,
                    priceLimit: $firstPriceLimit,
                );

                continue;
            }

            foreach ($rule->actions as $action) {
                $this->collectAction(
                    $rule,
                    $action,
                    $holds,
                    $hardBlocks,
                    $automationBlocks,
                    $priceLimits,
                    $routingRules,
                    $alsoRateShopRules,
                    $extraCarrierServiceIds,
                    $specialServices,
                );
            }

            $ruleSpecialServiceNames = collect($specialServices)
                ->where('ruleId', $rule->id)
                ->pluck('name')
                ->unique()
                ->values()
                ->all();

            $trace[] = new RuleTraceEntry(
                ruleId: $rule->id,
                ruleName: $rule->name,
                group: $rule->group,
                outcome: RuleConditionOutcome::Matched,
                actionTypes: $actionTypes,
                actionLabels: $actionLabels,
                priceLimit: $firstPriceLimit,
                addedSpecialServices: $ruleSpecialServiceNames,
            );
        }

        return new ShippingRulePlan(
            holds: $holds,
            hardBlocks: $hardBlocks,
            automationBlocks: $automationBlocks,
            priceLimits: $priceLimits,
            unreadableRules: $unreadable,
            routingRules: $routingRules,
            alsoRateShopRules: $alsoRateShopRules,
            extraCarrierServiceIds: array_values(array_unique($extraCarrierServiceIds)),
            specialServices: $specialServices,
            trace: new RuleTrace($trace),
        );
    }

    /**
     * Validate every action on a matched rule. Returns an {@see UnreadableRule}
     * if the rule has no actions, violates cardinality, names an unregistered
     * handler, mixes groups, or has malformed config/targets.
     */
    private function validateRuleActions(ShippingRule $rule, Shipment $shipment): ?UnreadableRule
    {
        if ($rule->actions->isEmpty()) {
            logger()->debug('A shipping rule has no actions and cannot be checked', [
                'shipping_rule_id' => $rule->id,
                'shipment_id' => $shipment->id,
            ]);

            return new UnreadableRule(
                ruleId: $rule->id,
                ruleName: $rule->name,
                conditionType: null,
                actionType: null,
                unreadableAction: true,
            );
        }

        if (! $rule->group->allowsMultipleActions() && $rule->actions->count() > 1) {
            $firstType = (string) $rule->actions->first()->type;
            logger()->debug('A shipping rule has more actions than its group permits', [
                'shipping_rule_id' => $rule->id,
                'group' => $rule->group->value,
                'action_count' => $rule->actions->count(),
                'shipment_id' => $shipment->id,
            ]);

            return new UnreadableRule(
                ruleId: $rule->id,
                ruleName: $rule->name,
                conditionType: null,
                actionType: $firstType,
                unreadableAction: true,
            );
        }

        foreach ($rule->actions as $action) {
            $type = (string) $action->type;
            $handler = $this->actions->find($type);
            $config = $action->parsedConfig();

            if ($handler === null
                || $handler->group() !== $rule->group
                || $config === null
                || $handler->validate($config, $action->targetIds()) !== null) {
                logger()->debug('A shipping rule has an action that cannot be checked', [
                    'shipping_rule_id' => $rule->id,
                    'action_type' => $type,
                    'shipment_id' => $shipment->id,
                ]);

                return new UnreadableRule(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    conditionType: null,
                    actionType: $type,
                    unreadableAction: true,
                );
            }
        }

        if ($rule->group->requiresShippingMethod() && (int) ($rule->shipping_methods_count ?? 0) === 0) {
            $firstType = (string) $rule->actions->first()->type;
            logger()->debug('A Service Routing rule has no shipping methods and cannot be checked', [
                'shipping_rule_id' => $rule->id,
                'action_type' => $firstType,
                'shipment_id' => $shipment->id,
            ]);

            return new UnreadableRule(
                ruleId: $rule->id,
                ruleName: $rule->name,
                conditionType: null,
                actionType: $firstType,
                unreadableAction: true,
            );
        }

        return null;
    }

    /**
     * @param  list<RuleExclusion>  $holds
     * @param  list<RuleExclusion>  $hardBlocks
     * @param  list<RuleExclusion>  $automationBlocks
     * @param  list<RuleExclusion>  $priceLimits
     * @param  list<RoutingRule>  $routingRules
     * @param  list<AlsoRateShopRule>  $alsoRateShopRules
     * @param  list<int>  $extraCarrierServiceIds
     * @param  list<RuleSpecialService>  $specialServices
     */
    private function collectAction(
        ShippingRule $rule,
        ShippingRuleAction $action,
        array &$holds,
        array &$hardBlocks,
        array &$automationBlocks,
        array &$priceLimits,
        array &$routingRules,
        array &$alsoRateShopRules,
        array &$extraCarrierServiceIds,
        array &$specialServices,
    ): void {
        $targets = $action->targetIds();

        match ($action->type) {
            HoldForPersonAction::KEY => $holds[] = new RuleExclusion(
                ruleId: $rule->id,
                ruleName: $rule->name,
                everything: true,
            ),
            PriceLimitAction::KEY => $priceLimits[] = new RuleExclusion(
                ruleId: $rule->id,
                ruleName: $rule->name,
                kind: $action->soldThrough()->kind(),
                carrierServiceIds: $targets['carrier_service_ids'],
                carrierIds: $targets['carrier_ids'],
                everything: false,
                priceLimit: $action->priceLimit(),
            ),
            BlockAction::KEY => $action->blockScope() === ShippingRuleBlockScope::Everyone
                ? $hardBlocks[] = new RuleExclusion(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    kind: $action->soldThrough()->kind(),
                    carrierServiceIds: $targets['carrier_service_ids'],
                    carrierIds: $targets['carrier_ids'],
                )
                : $automationBlocks[] = new RuleExclusion(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    kind: $action->soldThrough()->kind(),
                    carrierServiceIds: $targets['carrier_service_ids'],
                    carrierIds: $targets['carrier_ids'],
                ),
            PreferAction::KEY, RequireAction::KEY => (function () use ($rule, $action, $targets, &$routingRules, &$extraCarrierServiceIds): void {
                $shopifyAuto = $action->isShopifyAuto();
                $serviceIds = $shopifyAuto ? [] : $targets['carrier_service_ids'];
                $routingRules[] = new RoutingRule(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    required: $action->type === RequireAction::KEY,
                    kind: $shopifyAuto ? PostageSourceKind::Shopify : $action->soldThrough()->kind(),
                    carrierServiceIds: $serviceIds,
                    shopifyAuto: $shopifyAuto,
                );
                array_push($extraCarrierServiceIds, ...$serviceIds);
            })(),
            AlsoRateShopAction::KEY => (function () use ($rule, $action, $targets, &$alsoRateShopRules, &$extraCarrierServiceIds): void {
                $serviceIds = $targets['carrier_service_ids'];
                $alsoRateShopRules[] = new AlsoRateShopRule(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    kind: $action->soldThrough()->kind(),
                    carrierServiceIds: $serviceIds,
                );
                array_push($extraCarrierServiceIds, ...$serviceIds);
            })(),
            AddSpecialServiceAction::KEY => (function () use ($rule, $action, &$specialServices): void {
                $service = $action->targetSpecialServices->first();

                if ($service === null) {
                    return;
                }

                $specialServices[] = new RuleSpecialService(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    specialServiceId: $service->id,
                    code: $service->code,
                    name: $service->name,
                    mode: $action->specialServiceMode(),
                );
            })(),
            default => null,
        };
    }

    /**
     * Evaluate the rule's conditions under `all` or `any` semantics:
     *
     * - `all`: one `NotMatched` wins over `Unreadable`; otherwise any
     *   `Unreadable` makes the rule unreadable.
     * - `any`: one `Matched` wins over `Unreadable`; otherwise any
     *   `Unreadable` makes the rule unreadable.
     * - Empty conditions match every shipment in scope.
     *
     * @param  \Closure(): RuleContext  $context  built on first use, once per evaluation
     * @return array{0: RuleConditionOutcome|UnreadableRule, 1: string|null}
     */
    private function conditionsOutcome(ShippingRule $rule, Shipment $shipment, \Closure $context): array
    {
        $parsed = $rule->parsedConditions();

        if ($parsed === null) {
            $unreadable = new UnreadableRule($rule->id, $rule->name, conditionType: null);
            $this->logUnreadableCondition($rule, $shipment, null);

            return [$unreadable, null];
        }

        $match = $parsed['match'];
        $conditions = $parsed['conditions'];

        if ($conditions === []) {
            return [RuleConditionOutcome::Matched, null];
        }

        return $match === 'any'
            ? $this->evaluateAny($rule, $shipment, $conditions, $context)
            : $this->evaluateAll($rule, $shipment, $conditions, $context);
    }

    /**
     * @param  list<mixed>  $conditions
     * @param  \Closure(): RuleContext  $context
     * @return array{0: RuleConditionOutcome|UnreadableRule, 1: string|null}
     */
    private function evaluateAll(ShippingRule $rule, Shipment $shipment, array $conditions, \Closure $context): array
    {
        $unreadable = null;

        foreach ($conditions as $stored) {
            [$outcome, $type] = $this->evaluateCondition($stored, $context);

            if ($outcome === RuleConditionOutcome::NotMatched) {
                return [RuleConditionOutcome::NotMatched, $type];
            }

            if ($outcome === RuleConditionOutcome::Unreadable && $unreadable === null) {
                $unreadable = new UnreadableRule($rule->id, $rule->name, conditionType: $type);
            }
        }

        if ($unreadable !== null) {
            $this->logUnreadableCondition($rule, $shipment, $unreadable->conditionType);

            return [$unreadable, $unreadable->conditionType];
        }

        return [RuleConditionOutcome::Matched, null];
    }

    /**
     * @param  list<mixed>  $conditions
     * @param  \Closure(): RuleContext  $context
     * @return array{0: RuleConditionOutcome|UnreadableRule, 1: string|null}
     */
    private function evaluateAny(ShippingRule $rule, Shipment $shipment, array $conditions, \Closure $context): array
    {
        $unreadable = null;
        $firstNotMatchedType = null;

        foreach ($conditions as $stored) {
            [$outcome, $type] = $this->evaluateCondition($stored, $context);

            if ($outcome === RuleConditionOutcome::Matched) {
                return [RuleConditionOutcome::Matched, null];
            }

            if ($outcome === RuleConditionOutcome::NotMatched && $firstNotMatchedType === null) {
                $firstNotMatchedType = $type;
            }

            if ($outcome === RuleConditionOutcome::Unreadable && $unreadable === null) {
                $unreadable = new UnreadableRule($rule->id, $rule->name, conditionType: $type);
            }
        }

        if ($unreadable !== null) {
            $this->logUnreadableCondition($rule, $shipment, $unreadable->conditionType);

            return [$unreadable, $unreadable->conditionType];
        }

        return [RuleConditionOutcome::NotMatched, count($conditions) === 1 ? $firstNotMatchedType : null];
    }

    /**
     * @param  \Closure(): RuleContext  $context
     * @return array{0: RuleConditionOutcome, 1: string|null}
     */
    private function evaluateCondition(mixed $stored, \Closure $context): array
    {
        $type = is_array($stored) && is_string($stored['type'] ?? null) ? $stored['type'] : null;
        $data = is_array($stored) && is_array($stored['data'] ?? []) ? ($stored['data'] ?? []) : null;

        $condition = $type !== null ? $this->conditions->find($type) : null;

        $outcome = $condition === null || $data === null
            ? RuleConditionOutcome::Unreadable
            : $condition->evaluate($context(), $data);

        return [$outcome, $type];
    }

    private function logUnreadableCondition(ShippingRule $rule, Shipment $shipment, ?string $conditionType): void
    {
        logger()->debug('A shipping rule has a condition that cannot be checked', [
            'shipping_rule_id' => $rule->id,
            'condition_type' => $conditionType,
            'shipment_id' => $shipment->id,
        ]);
    }
}
