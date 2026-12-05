<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Services\RuleEvaluator;

/**
 * Immutable evaluation plan built once per Package per operation by
 * {@see RuleEvaluator::planFor()} (shipping-rules-redesign PRD decision 3).
 *
 * Every consumer (`ShippingRateService`, `SpecialServiceResolver`,
 * `UnattendedRateSelector`, the Ship page, and the dry-run simulator) reads
 * this same plan so quoted services, special services, blocks, price caps,
 * selection, and trace can never disagree or drift mid-request.
 */
readonly class ShippingRulePlan
{
    /**
     * @param  list<RuleExclusion>  $holds  Hold for a person actions (`everything = true`)
     * @param  list<RuleExclusion>  $hardBlocks  Block (Everyone) actions — hidden on Ship and refused at purchase
     * @param  list<RuleExclusion>  $automationBlocks  Block (Automation only) actions — skipped by automation, visible to packers
     * @param  list<RuleExclusion>  $priceLimits  Price limit actions — skipped by automation when over limit / unknown / blind
     * @param  list<UnreadableRule>  $unreadableRules  Rules whose conditions or actions cannot be checked
     * @param  list<RoutingRule>  $routingRules  Ordered Prefer / Require routing rules (sorted by priority, then id)
     * @param  list<AlsoRateShopRule>  $alsoRateShopRules  Additive Also rate-shop rules
     * @param  list<int>  $extraCarrierServiceIds  Union of active candidate services introduced by matching Service Routing rules
     * @param  list<RuleSpecialService>  $specialServices  Rule-added special services from matching Guardrails & Options rules
     * @param  RuleTrace  $trace  Initial trace of every rule in scope
     */
    public function __construct(
        public array $holds = [],
        public array $hardBlocks = [],
        public array $automationBlocks = [],
        public array $priceLimits = [],
        public array $unreadableRules = [],
        public array $routingRules = [],
        public array $alsoRateShopRules = [],
        public array $extraCarrierServiceIds = [],
        public array $specialServices = [],
        public RuleTrace $trace = new RuleTrace,
    ) {}

    public function hasUnreadableRules(): bool
    {
        return $this->unreadableRules !== [];
    }

    public function isHeld(): bool
    {
        return $this->holds !== [];
    }

    /**
     * Names of every matching Hold for a person rule, deduplicated in order.
     *
     * @return list<string>
     */
    public function holdingRuleNames(): array
    {
        return array_values(array_unique(array_map(
            fn (RuleExclusion $hold): string => $hold->ruleName,
            $this->holds,
        )));
    }

    public function shouldFilterRates(): bool
    {
        return $this->hardBlocks !== [];
    }

    /**
     * Every automation-only guardrail in precedence order: holds first, then
     * automation blocks, then price limits.
     *
     * @return list<RuleExclusion>
     */
    public function automationExclusions(): array
    {
        return [...$this->holds, ...$this->automationBlocks, ...$this->priceLimits];
    }

    /**
     * Whether a Block (Everyone) rule matches this rate. Nobody sees or buys it.
     */
    public function excludes(RateResponse $rate): bool
    {
        return $this->exclusionFor($rate) !== null;
    }

    /**
     * The Block (Everyone) rule matching this rate, if any.
     */
    public function exclusionFor(RateResponse $rate): ?RuleExclusion
    {
        foreach ($this->hardBlocks as $block) {
            if ($block->matchesRate($rate)) {
                return $block;
            }
        }

        return null;
    }

    /**
     * The Block (Everyone) rule matching this Offer at redemption, if any.
     */
    public function exclusionForOffer(ShippingOffer $offer): ?RuleExclusion
    {
        foreach ($this->hardBlocks as $block) {
            if ($block->matchesOffer($offer)) {
                return $block;
            }
        }

        return null;
    }

    /**
     * Whether a Block (Everyone) rule matches this Offer at redemption.
     */
    public function excludesOffer(ShippingOffer $offer): bool
    {
        return $this->exclusionForOffer($offer) !== null;
    }

    /**
     * Whether a Block (Everyone) rule matches this blind purchase.
     */
    public function excludesBlindOffer(BlindPurchaseOffer $offer): bool
    {
        foreach ($this->hardBlocks as $block) {
            if ($block->matchesBlindOffer($offer)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Hold, Block (Automation only), or Price limit withholding this rate
     * from automation, if any. A rate removed by Block (Everyone) is not
     * withheld: nobody can buy it.
     */
    public function withholdingRuleFor(RateResponse $rate): ?RuleExclusion
    {
        if ($this->excludes($rate)) {
            return null;
        }

        foreach ($this->automationExclusions() as $exclusion) {
            if ($exclusion->matchesRate($rate)) {
                return $exclusion;
            }
        }

        return null;
    }

    /**
     * The Hold, Block (Automation only), or Price limit withholding this blind
     * purchase from automation, if any.
     */
    public function withholdingRuleForBlindOffer(BlindPurchaseOffer $offer): ?RuleExclusion
    {
        if ($this->excludesBlindOffer($offer)) {
            return null;
        }

        foreach ($this->automationExclusions() as $exclusion) {
            if ($exclusion->matchesBlindOffer($offer)) {
                return $exclusion;
            }
        }

        return null;
    }

    /**
     * Whether automation may not buy this blind purchase (hard block or automation guardrail).
     */
    public function excludesBlindOfferFromAutomation(BlindPurchaseOffer $offer): bool
    {
        return $this->excludesBlindOffer($offer) || $this->withholdingRuleForBlindOffer($offer) !== null;
    }

    /**
     * Whether any matching Service Routing rule introduces `$carrierServiceId`
     * for `$sourceKind`, so quoting only asks sources that a matching rule
     * could actually use.
     */
    public function introducesServiceFor(PostageSourceKind $sourceKind, int $carrierServiceId): bool
    {
        foreach ($this->routingRules as $routing) {
            if ($routing->introducesServiceFor($sourceKind, $carrierServiceId)) {
                return true;
            }
        }

        foreach ($this->alsoRateShopRules as $also) {
            if ($also->introducesServiceFor($sourceKind, $carrierServiceId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Matching Service Routing rules that introduced this rate's service beyond
     * the shipping method's default list.
     *
     * When `$method` is provided, rules that cannot act on the method's postage
     * sources (and sources whose row already allows unlisted services, such as
     * Amazon Buy Shipping set to *any service*) are excluded so the badge only
     * credits rules that actually brought the rate in.
     *
     * @param  list<int>  $methodDefaultServiceIds
     * @return list<array{ruleId: int, ruleName: string}>
     */
    public function introducingRulesFor(RateResponse $rate, array $methodDefaultServiceIds, ?ShippingMethod $method = null): array
    {
        if ($rate->carrierServiceId === null || in_array($rate->carrierServiceId, $methodDefaultServiceIds, true)) {
            return [];
        }

        if ($method !== null) {
            $method->loadMissing('postageSources');

            if ($method->allowsUnlistedServices($rate->sourceKind())) {
                return [];
            }
        }

        $rules = [];

        foreach ($this->routingRules as $routing) {
            if (($method === null || $routing->allowsForMethod($method)) && $routing->matchesRate($rate)) {
                $rules[$routing->ruleId] = [
                    'ruleId' => $routing->ruleId,
                    'ruleName' => $routing->ruleName,
                ];
            }
        }

        foreach ($this->alsoRateShopRules as $also) {
            if (($method === null || $also->allowsForMethod($method)) && $also->matchesRate($rate)) {
                $rules[$also->ruleId] = [
                    'ruleId' => $also->ruleId,
                    'ruleName' => $also->ruleName,
                ];
            }
        }

        return array_values($rules);
    }

    /**
     * Matching Service Routing rules that introduced this blind purchase
     * offer's service beyond the shipping method's default list.
     *
     * @param  list<int>  $methodDefaultServiceIds
     * @return list<array{ruleId: int, ruleName: string}>
     */
    public function introducingRulesForBlindOffer(BlindPurchaseOffer $offer, array $methodDefaultServiceIds, ?ShippingMethod $method = null): array
    {
        if ($offer->carrierServiceId === null || in_array($offer->carrierServiceId, $methodDefaultServiceIds, true)) {
            return [];
        }

        $rules = [];

        foreach ($this->routingRules as $routing) {
            if (($method === null || $routing->allowsForMethod($method))
                && ! $routing->shopifyAuto
                && $routing->matchesBlindOffer($offer)) {
                $rules[$routing->ruleId] = [
                    'ruleId' => $routing->ruleId,
                    'ruleName' => $routing->ruleName,
                ];
            }
        }

        return array_values($rules);
    }

    /**
     * Block (Automation only) and Price limit rules that skip this rate during
     * automated selection while leaving it selectable by a packer.
     *
     * @return list<array{ruleId: int, ruleName: string, reason: 'block'|'price_limit'}>
     */
    public function automationSkippingRulesFor(RateResponse $rate): array
    {
        if ($this->excludes($rate)) {
            return [];
        }

        $rules = [];

        foreach ([...$this->automationBlocks, ...$this->priceLimits] as $exclusion) {
            if ($exclusion->matchesRate($rate)) {
                $rules[$exclusion->ruleId] ??= [
                    'ruleId' => $exclusion->ruleId,
                    'ruleName' => $exclusion->ruleName,
                    'reason' => $exclusion->setsPriceLimit() ? 'price_limit' : 'block',
                ];
            }
        }

        return array_values($rules);
    }

    /**
     * Block (Automation only) and Price limit rules that skip this blind offer
     * during automated selection while leaving it selectable by a packer.
     *
     * @return list<array{ruleId: int, ruleName: string, reason: 'block'|'price_limit'}>
     */
    public function automationSkippingRulesForBlindOffer(BlindPurchaseOffer $offer): array
    {
        if ($this->excludesBlindOffer($offer)) {
            return [];
        }

        $rules = [];

        foreach ([...$this->automationBlocks, ...$this->priceLimits] as $exclusion) {
            if ($exclusion->matchesBlindOffer($offer)) {
                $rules[$exclusion->ruleId] ??= [
                    'ruleId' => $exclusion->ruleId,
                    'ruleName' => $exclusion->ruleName,
                    'reason' => $exclusion->setsPriceLimit() ? 'price_limit' : 'block',
                ];
            }
        }

        return array_values($rules);
    }

    /**
     * Every Block (Everyone) rule matching this rate.
     *
     * @return list<RuleExclusion>
     */
    public function hardBlockingRulesFor(RateResponse $rate): array
    {
        return array_values(array_filter(
            $this->hardBlocks,
            fn (RuleExclusion $block): bool => $block->matchesRate($rate),
        ));
    }

    /**
     * Every Block (Everyone) rule matching this blind offer.
     *
     * @return list<RuleExclusion>
     */
    public function hardBlockingRulesForBlindOffer(BlindPurchaseOffer $offer): array
    {
        return array_values(array_filter(
            $this->hardBlocks,
            fn (RuleExclusion $block): bool => $block->matchesBlindOffer($offer),
        ));
    }

    /**
     * Special service codes added by matching rules, grouped into `required`
     * and `default` (When supported). When multiple rules add the same code in
     * different modes, `required` wins.
     *
     * @return array{required: list<string>, default: list<string>}
     */
    public function specialServiceCodesByMode(): array
    {
        $required = [];
        $default = [];

        foreach ($this->specialServices as $specialService) {
            if ($specialService->isRequired()) {
                $required[] = $specialService->code;
            } else {
                $default[] = $specialService->code;
            }
        }

        $required = array_values(array_unique($required));
        $default = array_values(array_diff(array_unique($default), $required));

        return [
            'required' => $required,
            'default' => $default,
        ];
    }

    /**
     * The matching rule that requested `$code`, preferring a Required entry
     * over a When-supported entry when multiple rules add the same code.
     */
    public function specialServiceRuleFor(string $code): ?RuleSpecialService
    {
        $fallback = null;

        foreach ($this->specialServices as $specialService) {
            if ($specialService->code !== $code) {
                continue;
            }

            if ($specialService->isRequired()) {
                return $specialService;
            }

            $fallback ??= $specialService;
        }

        return $fallback;
    }
}
