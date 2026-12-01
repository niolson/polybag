<?php

namespace App\DataTransferObjects\Shipping;

use App\Models\ShippingOffer;

/**
 * What the rules in scope do to one Package (shipping-rules PRD decision 2).
 *
 * Every matching Don't offer rule is in `$exclusions`: those apply to packers
 * and automation alike, at display and at purchase. Every matching Don't
 * auto-buy rule is in `$automationExclusions`, kept apart because only
 * automation reads them. The highest-priority matching Prefer rule is the
 * preference. A rule with a condition that can't be checked applies nothing,
 * and is named in `$unreadableRules` so automation declines.
 */
readonly class RuleEvaluationResult
{
    /**
     * @param  list<RuleExclusion>  $exclusions  Don't offer
     * @param  list<RuleExclusion>  $automationExclusions  Don't auto-buy
     * @param  list<UnreadableRule>  $unreadableRules
     */
    public function __construct(
        public ?RulePreference $preference = null,
        public array $exclusions = [],
        public array $automationExclusions = [],
        public array $unreadableRules = [],
    ) {}

    public function hasPreference(): bool
    {
        return $this->preference !== null;
    }

    public function hasUnreadableRules(): bool
    {
        return $this->unreadableRules !== [];
    }

    /**
     * One sentence per unreadable rule, for a decline reason or the Ship page.
     *
     * @return list<string>
     */
    public function unreadableRuleMessages(): array
    {
        return array_map(fn (UnreadableRule $rule): string => $rule->message(), $this->unreadableRules);
    }

    public function shouldFilterRates(): bool
    {
        return $this->exclusions !== [];
    }

    /**
     * Whether a Don't offer rule matches this rate. Nobody sees or buys it.
     */
    public function excludes(RateResponse $rate): bool
    {
        return $this->exclusionFor($rate) !== null;
    }

    /**
     * The Don't offer rule that matches this rate, if any.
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
     * The Don't offer rule that matches this Offer as it is redeemed, if any.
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
     * Whether a Don't offer rule matches this Offer, as it is redeemed.
     */
    public function excludesOffer(ShippingOffer $offer): bool
    {
        return $this->exclusionForOffer($offer) !== null;
    }

    /**
     * Whether a Don't offer rule matches this blind purchase.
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
     * The Don't auto-buy rule withholding this rate from automation, if any.
     * A rate a Don't offer rule removes is not withheld: nobody can buy it.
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
     * The Don't auto-buy rule withholding this blind purchase from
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

    /**
     * Whether this quoted rate is among the Prefer rule's targets, for the
     * Ship page's default highlight.
     */
    public function isPreSelected(RateResponse $rate): bool
    {
        return $this->preference?->matchesRate($rate) ?? false;
    }
}
