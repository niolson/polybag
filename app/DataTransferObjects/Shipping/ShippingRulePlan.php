<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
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
