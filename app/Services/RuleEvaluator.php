<?php

namespace App\Services;

use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RuleContext;
use App\DataTransferObjects\Shipping\RuleEvaluationResult;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\RuleRateScope;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Enums\PostageSourceKind;
use App\Enums\RuleConditionOutcome;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSource;
use App\Models\CarrierService;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PostageSources\MethodSourceAllowance;
use App\Services\ShippingRules\ShippingRuleConditions;

/**
 * Which rules apply to a shipment, and what they choose and exclude.
 *
 * A rule names its source and its service (`carrier-catalog-reset/07`), so
 * nothing here asks what kind of source a catalog row poses as. A *Use* rule
 * picks within what the shipment's method allows ({@see MethodSourceAllowance})
 * and is skipped, not bought, when it names something outside that.
 */
class RuleEvaluator
{
    public function __construct(
        private readonly MethodSourceAllowance $allowance,
        private readonly ShippingRuleConditions $conditions,
    ) {}

    public function evaluate(Shipment $shipment, ?Package $package = null): RuleEvaluationResult
    {
        $rules = ShippingRule::query()
            ->active()
            ->where(function ($query) use ($shipment): void {
                $query->whereNull('shipping_method_id')
                    ->orWhere('shipping_method_id', $shipment->shipping_method_id);
            })
            ->where(function ($query) use ($shipment): void {
                $query->whereNull('client_id')
                    ->orWhere('client_id', $shipment->client_id);
            })
            ->with(['carrierService.carrier', 'carrier', 'shippingMethod'])
            ->get();

        $shipment->loadMissing('shippingMethod.postageSources');
        $method = $shipment->shippingMethod;
        $exclusions = [];
        $unreadable = [];
        $chosen = null;
        $context = null;
        $contextFor = function () use (&$context, $shipment, $package): RuleContext {
            return $context ??= RuleContext::for($shipment, $package);
        };

        // Every rule is read, whatever its priority: an *Exclude* rule ranked
        // below the *Use* rule that wins still excludes, and priority orders
        // only the *Use* rules (shipping-rules PRD decision 2).
        foreach ($rules as $rule) {
            $outcome = $this->conditionsOutcome($rule, $shipment, $contextFor);

            if ($outcome instanceof UnreadableRule) {
                $unreadable[] = $outcome;

                continue;
            }

            if ($outcome === RuleConditionOutcome::NotMatched) {
                continue;
            }

            if ($rule->action === ShippingRuleAction::ExcludeService) {
                $exclusions[] = $this->exclusionFor($rule);

                continue;
            }

            if ($chosen !== null) {
                continue;
            }

            // A shipment with no method is allowed nothing, so no *Use* rule
            // picks for it (`carrier-catalog-reset/16`). Its exclusions still
            // stand; they narrow nothing that is there.
            if ($method === null || ! $this->allowance->permits($rule, $method)) {
                logger()->debug('Skipped a shipping rule naming something the shipping method does not allow', [
                    'shipping_rule_id' => $rule->id,
                    'shipment_id' => $shipment->id,
                    'shipping_method_id' => $method?->id,
                ]);

                continue;
            }

            $chosen = $rule;
        }

        if ($chosen === null || $method === null) {
            return new RuleEvaluationResult(exclusions: $exclusions, unreadableRules: $unreadable);
        }

        return $this->useResult($chosen, $method, $exclusions, $unreadable);
    }

    /**
     * @param  list<RuleExclusion>  $exclusions
     * @param  list<UnreadableRule>  $unreadable
     */
    private function useResult(ShippingRule $rule, ShippingMethod $method, array $exclusions, array $unreadable): RuleEvaluationResult
    {
        $service = $rule->carrierService;

        return match ($rule->source) {
            // A blind purchase has no rate to pre-select, and nothing invents
            // one (ADR-0003 decision 5). *Any service* is Shopify's own choice.
            ShippingRuleSource::Shopify => new RuleEvaluationResult(
                preSelectedBlindPurchaseId: BlindPurchaseOffer::identifier(
                    ShopifyAdapter::CARRIER_NAME,
                    $rule->any_service ? ShopifyAdapter::AUTO_SERVICE_CODE : (string) ShopifyAdapter::serviceCodeFor($service->id),
                ),
                exclusions: $exclusions,
                unreadableRules: $unreadable,
            ),

            ShippingRuleSource::Direct => $this->directResult($service, $exclusions, $unreadable),

            // Amazon's services are discovered per quote, so there is no rate
            // to pre-select: the caller chooses among what it quotes. An
            // acceptable Amazon offer or nothing (`amazon-buy-shipping/19`).
            ShippingRuleSource::Amazon => new RuleEvaluationResult(
                preSelectedScope: new RuleRateScope(
                    kinds: [PostageSourceKind::Amazon],
                    carrierServiceId: $rule->any_service ? null : $service?->id,
                    strict: true,
                ),
                exclusions: $exclusions,
                unreadableRules: $unreadable,
            ),

            ShippingRuleSource::AnyPriced => new RuleEvaluationResult(
                preSelectedScope: new RuleRateScope(
                    kinds: $this->allowance->pricedKindsFor($method),
                    carrierServiceId: $service->id,
                    strict: false,
                ),
                exclusions: $exclusions,
                unreadableRules: $unreadable,
            ),

            ShippingRuleSource::Any => throw new \LogicException('A Use rule cannot name any source.'),
        };
    }

    /**
     * A *Use* rule naming a service sold directly.
     *
     * The rule selects among the direct rates rate shopping quoted for its
     * service, never a rate built here: a quote carries the price, the
     * delivery date and the Offer the purchase is bought against, and the
     * method's on-time requirement is judged on it (`project-review/18`).
     * Selecting among quoted rates is also what drops the ones an earlier
     * *Exclude* rule matches (`project-review/17`). A rule names a service,
     * never a packaging (ADR-0005 decision 4), so every variant of the service
     * rate shopping kept for this Package's packaging is in scope. An empty
     * scope falls through to rate shopping (`carrier-catalog-reset/15`).
     *
     * @param  list<RuleExclusion>  $exclusions
     * @param  list<UnreadableRule>  $unreadable
     */
    private function directResult(CarrierService $service, array $exclusions, array $unreadable): RuleEvaluationResult
    {
        return new RuleEvaluationResult(
            preSelectedScope: new RuleRateScope(
                kinds: [PostageSourceKind::Direct],
                carrierServiceId: $service->id,
                strict: false,
            ),
            exclusions: $exclusions,
            unreadableRules: $unreadable,
        );
    }

    private function exclusionFor(ShippingRule $rule): RuleExclusion
    {
        $service = $rule->any_service ? null : $rule->carrierService;

        return new RuleExclusion(
            kind: $rule->source->kind(),
            carrierId: $rule->carrier_id,
            carrierServiceId: $service?->id,
        );
    }

    /**
     * Whether every condition matches. One that definitely does not match
     * decides it, whatever another could not read: the rule would not apply
     * either way. Otherwise one unreadable condition makes the rule
     * unreadable, never a match and never a non-match.
     *
     * @param  \Closure(): RuleContext  $context  built on first use, once per evaluation
     */
    private function conditionsOutcome(ShippingRule $rule, Shipment $shipment, \Closure $context): RuleConditionOutcome|UnreadableRule
    {
        $conditions = $this->storedConditions($rule);

        if ($conditions === []) {
            return RuleConditionOutcome::Matched;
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
                return RuleConditionOutcome::NotMatched;
            }

            if ($outcome === RuleConditionOutcome::Unreadable && $unreadable === null) {
                $unreadable = new UnreadableRule($rule->id, $rule->name, $type, $rule->shippingMethod?->name);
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

            return $unreadable;
        }

        return RuleConditionOutcome::Matched;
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
