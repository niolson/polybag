<?php

namespace App\DataTransferObjects\Shipping;

use App\Models\ShippingOffer;

/**
 * What the rules in scope do to one Package (shipping-rules PRD decision 2).
 *
 * Every matching Never use rule is in `$exclusions`: those apply to packers
 * and automation alike, at display and at purchase. Every matching Don't buy
 * automatically and Hold for a person rule is in `$automationExclusions`,
 * kept apart because only automation reads them. The highest-priority
 * matching Try first rule is the preference. Every matching Also compare rule
 * is in `$comparisons`: rate shopping lets what they name compete
 * (`shipping-rules/09` decision 6). A rule with a condition that can't be checked applies nothing,
 * and is named in `$unreadableRules` so automation declines. The trace records
 * every rule in scope, matched or not (PRD decision 10).
 */
readonly class RuleEvaluationResult
{
    /**
     * @param  list<RuleExclusion>  $exclusions  Never use
     * @param  list<RuleExclusion>  $automationExclusions  Don't buy automatically and Hold for a person
     * @param  list<UnreadableRule>  $unreadableRules
     * @param  list<RuleComparison>  $comparisons  Also compare
     */
    public function __construct(
        public ?RulePreference $preference = null,
        public array $exclusions = [],
        public array $automationExclusions = [],
        public array $unreadableRules = [],
        public RuleTrace $trace = new RuleTrace,
        public array $comparisons = [],
    ) {}

    /**
     * The Also compare rules that let this rate compete in rate shopping.
     *
     * @return list<RuleComparison>
     */
    public function comparisonsFor(RateResponse $rate): array
    {
        return array_values(array_filter($this->comparisons, fn (RuleComparison $comparison): bool => $comparison->matchesRate($rate)));
    }

    public function hasPreference(): bool
    {
        return $this->preference !== null;
    }

    public function hasUnreadableRules(): bool
    {
        return $this->unreadableRules !== [];
    }

    public function shouldFilterRates(): bool
    {
        return $this->exclusions !== [];
    }

    /**
     * Whether a Never use rule matches this rate. Nobody sees or buys it.
     */
    public function excludes(RateResponse $rate): bool
    {
        return $this->exclusionFor($rate) !== null;
    }

    /**
     * The Never use rule that matches this rate, if any.
     */
    public function exclusionFor(RateResponse $rate): ?RuleExclusion
    {
        foreach ($this->exclusions as $exclusion) {
            if ($exclusion->matchesRate($rate)) {
                return $exclusion;
            }
        }

        return null;
    }

    /**
     * The Never use rule that matches this Offer as it is redeemed, if any.
     */
    public function exclusionForOffer(ShippingOffer $offer): ?RuleExclusion
    {
        foreach ($this->exclusions as $exclusion) {
            if ($exclusion->matchesOffer($offer)) {
                return $exclusion;
            }
        }

        return null;
    }

    /**
     * Whether a Never use rule matches this Offer, as it is redeemed.
     */
    public function excludesOffer(ShippingOffer $offer): bool
    {
        return $this->exclusionForOffer($offer) !== null;
    }

    /**
     * Whether a Never use rule matches this blind purchase.
     */
    public function excludesBlindOffer(BlindPurchaseOffer $offer): bool
    {
        foreach ($this->exclusions as $exclusion) {
            if ($exclusion->matchesBlindOffer($offer)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Don't buy automatically or Hold for a person rule withholding this rate from automation, if any.
     * A rate a Never use rule removes is not withheld: nobody can buy it.
     */
    public function withholdingRuleFor(RateResponse $rate): ?RuleExclusion
    {
        if ($this->excludes($rate)) {
            return null;
        }

        foreach ($this->automationExclusions as $exclusion) {
            if ($exclusion->matchesRate($rate)) {
                return $exclusion;
            }
        }

        return null;
    }

    /**
     * The Don't buy automatically or Hold for a person rule withholding this blind purchase from
     * automation, if any.
     */
    public function withholdingRuleForBlindOffer(BlindPurchaseOffer $offer): ?RuleExclusion
    {
        if ($this->excludesBlindOffer($offer)) {
            return null;
        }

        foreach ($this->automationExclusions as $exclusion) {
            if ($exclusion->matchesBlindOffer($offer)) {
                return $exclusion;
            }
        }

        return null;
    }

    /**
     * Whether automation may not buy this blind purchase, for either reason.
     */
    public function excludesBlindOfferFromAutomation(BlindPurchaseOffer $offer): bool
    {
        return $this->excludesBlindOffer($offer) || $this->withholdingRuleForBlindOffer($offer) !== null;
    }
}
