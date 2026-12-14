<?php

namespace App\DataTransferObjects\Shipping;

use App\Models\Carrier;
use App\Models\CarrierAlias;
use App\Services\RateSelector;
use Illuminate\Support\Collection;

/**
 * What automation may buy, and what it declined to buy on nobody's authority.
 *
 * {@see RateSelector::selectBest()} answers only the first half, because that
 * is the answer the ADR names and a caller must not be able to get a rate out
 * of it that the shipping method does not allow. The second half is here so
 * that the refusal can be reported rather than presented as "no rates
 * available" — a packer told that goes looking at the carrier, when what
 * actually happened is that a service was quoted and the shipping method does
 * not allow automation to buy it (`carrier-catalog-reset/13`).
 *
 * Both halves come out of one pass, so reporting the reason costs no extra
 * query on a batch of several hundred labels.
 */
readonly class UnattendedRateSelection
{
    /**
     * @param  RateResponse|null  $rate  The quoted rate to buy
     * @param  BlindPurchaseOffer|null  $blindOffer  The explicitly authorized blind purchase to buy
     * @param  Collection<int, RateResponse>  $notAllowed  Rates that were quoted and are outside the shipping method's allowance
     * @param  string|null  $shippingMethodName  The shipping method whose allowance they are outside, for refusal messages
     * @param  bool  $attendedAlternativeAvailable  Whether a person can make a choice automation is forbidden to make
     * @param  Collection<int, RateResponse>|null  $late  Allowed rates refused because the shipping method excludes late rates
     * @param  Collection<int, RateResponse>|null  $unprotected  Allowed rates refused because the shipping method requires OTDR protection
     * @param  OfferRequirements|null  $requirements  What the order's shipping method required, if anything
     * @param  bool  $deadlineMissing  Whether on-time delivery was required of an Amazon order with no due-by date, so no rate could meet it
     * @param  Collection<int, RateResponse>|null  $contentRestricted  Rates refused because they are valid only for contents nothing in PolyBag vouches for. Not `notAllowed`: no allowance can release them
     * @param  Collection<int, RateResponse>|null  $deactivated  Rates refused because they name a catalog service or carrier somebody deactivated. Not `notAllowed`: no allowance can release them
     * @param  Collection<int, RateResponse>|null  $heldForSourceTerms  Rates whose source decides the duties terms, refused because the destination is one whose source-decided terms nobody has verified (ADR-0008 decision 5). Decided before the allowance, so not `notAllowed`: no method can release them
     * @param  Collection<int, BlindPurchaseOffer>|null  $blindOffersHeldForSourceTerms  Blind offers a rule or the sole-choice rule would have bought, refused for the same reason
     * @param  string|null  $sourceTermsDestination  The destination country that held them
     * @param  list<UnreadableRule>  $unreadableRules  Shipping rules in scope with a condition or action that can't be checked. Automation declines while there is one
     * @param  Collection<int, RateResponse>|null  $withheldByRules  Rates a Guardrail rule withheld from automation. A packer can still buy them
     * @param  list<string>  $withholdingRuleNames  The Block (Automation only) or Price limit rules that withheld a rate or blind purchase, as a decline reason names them
     * @param  array<string, string>  $blindOffersStoppedByPriceLimits  Each source whose blind purchase automation would have bought but a price-limit rule withheld, as a packer reads it, with that rule's name
     * @param  list<string>  $holdingRuleNames  Hold for a person rules that held the shipment, as a decline reason names them
     * @param  string|null  $requiredRuleName  The Require routing rule that held the package because none of its targets qualified
     * @param  string|null  $requiredRuleReason  Why the Require routing rule's targets did not qualify
     * @param  RuleTrace  $trace  What each shipping rule in scope did, for the Ship page's panel, the decline reason and the decision log
     * @param  int|null  $selectedByRuleId  The Prefer or Require routing rule that selected `$rate` or `$blindOffer`, or null when chosen by rate shopping / sole blind offer
     * @param  string|null  $selectedByRuleName  The name of the Prefer or Require routing rule that selected `$rate` or `$blindOffer`
     * @param  Collection<int, RateResponse>|null  $qualifyingWithheld  Rates that met the shipping method's requirements but a rule withheld from automation, cheapest first, so a refusal for the requirements doesn't claim none met them
     * @param  bool  $qualifyingWithheldByPriceLimitsOnly  Whether every one of `$qualifyingWithheld` was withheld by a Price limit rule
     */
    public function __construct(
        public ?RateResponse $rate,
        public Collection $notAllowed,
        public ?string $shippingMethodName = null,
        public ?BlindPurchaseOffer $blindOffer = null,
        public bool $attendedAlternativeAvailable = false,
        public ?Collection $late = null,
        public ?Collection $unprotected = null,
        public ?OfferRequirements $requirements = null,
        public bool $deadlineMissing = false,
        public ?Collection $contentRestricted = null,
        public ?Collection $deactivated = null,
        public ?Collection $heldForSourceTerms = null,
        public ?Collection $blindOffersHeldForSourceTerms = null,
        public ?string $sourceTermsDestination = null,
        public array $unreadableRules = [],
        public ?Collection $withheldByRules = null,
        public array $withholdingRuleNames = [],
        public array $blindOffersStoppedByPriceLimits = [],
        public array $holdingRuleNames = [],
        public ?string $requiredRuleName = null,
        public ?string $requiredRuleReason = null,
        public RuleTrace $trace = new RuleTrace,
        public ?int $selectedByRuleId = null,
        public ?string $selectedByRuleName = null,
        public ?Collection $qualifyingWithheld = null,
        public bool $qualifyingWithheldByPriceLimitsOnly = false,
    ) {
        if ($rate !== null && $blindOffer !== null) {
            throw new \InvalidArgumentException('Unattended shipping may select either a rate or a blind purchase, never both.');
        }
    }

    /**
     * Nothing bought because a shipping rule in scope can't be checked: which
     * way it would go is unknown, so automation buys nothing rather than
     * guess. A person can still buy from the Ship page.
     *
     * @param  list<UnreadableRule>  $unreadableRules
     */
    public static function declinedForUnreadableRules(array $unreadableRules): self
    {
        return new self(
            rate: null,
            notAllowed: collect(),
            attendedAlternativeAvailable: true,
            unreadableRules: $unreadableRules,
        );
    }

    public function hasUnreadableRules(): bool
    {
        return $this->unreadableRules !== [];
    }

    /**
     * Whether a Require Service Routing rule stopped automation because none
     * of its targets qualified.
     */
    public function heldByRequiredRule(): bool
    {
        return $this->requiredRuleName !== null;
    }

    /**
     * Whether the shipping method's on-time or protection requirement is
     * what stood between automation and a rate.
     */
    public function refusedForRequirements(): bool
    {
        return ($this->late?->isNotEmpty() ?? false) || ($this->unprotected?->isNotEmpty() ?? false);
    }

    public function contentRestrictedAnything(): bool
    {
        return $this->contentRestricted?->isNotEmpty() ?? false;
    }

    /**
     * The content-restricted services as an operator would name them.
     */
    public function contentRestrictedSummary(): string
    {
        return ($this->contentRestricted ?? collect())
            ->map(fn (RateResponse $rate): string => trim("{$rate->carrier} {$rate->serviceName}"))
            ->unique()
            ->implode(', ');
    }

    public function deactivatedAnything(): bool
    {
        return $this->deactivated?->isNotEmpty() ?? false;
    }

    /**
     * The deactivated services as an operator would name them.
     */
    public function deactivatedSummary(): string
    {
        return ($this->deactivated ?? collect())
            ->map(fn (RateResponse $rate): string => trim("{$rate->carrier} {$rate->serviceName}"))
            ->unique()
            ->implode(', ');
    }

    /**
     * Whether a destination whose source-decided terms are unverified is what
     * stood between automation and an offer (ADR-0008 decision 5).
     */
    public function heldForSourceTermsAnything(): bool
    {
        return ($this->heldForSourceTerms?->isNotEmpty() ?? false)
            || ($this->blindOffersHeldForSourceTerms?->isNotEmpty() ?? false);
    }

    /**
     * Whether Amazon Shipping sold on a connection is among the held rates.
     */
    public function heldAmazonShipping(): bool
    {
        return ($this->heldForSourceTerms ?? collect())
            ->contains(fn (RateResponse $rate): bool => CarrierAlias::lookupKey($rate->carrier) === CarrierAlias::lookupKey(Carrier::AMAZON_SHIPPING));
    }

    /**
     * The offers held for the destination, as an operator would name them.
     */
    public function heldForSourceTermsSummary(): string
    {
        return ($this->heldForSourceTerms ?? collect())
            ->map(fn (RateResponse $rate): string => trim("{$rate->carrier} {$rate->serviceName}"))
            ->merge(($this->blindOffersHeldForSourceTerms ?? collect())
                ->map(fn (BlindPurchaseOffer $offer): string => "{$offer->sourceLabel} {$offer->selectionLabel}"))
            ->unique()
            ->implode(', ');
    }

    /**
     * The same selection, also holding back these blind offers, which a rule
     * or the sole-choice rule would have bought, but whose source-decided
     * duties terms the destination makes unverified.
     *
     * @param  Collection<int, BlindPurchaseOffer>  $heldForSourceTerms
     */
    public function holdingBlindOffers(Collection $heldForSourceTerms, ?string $sourceTermsDestination): self
    {
        if ($heldForSourceTerms->isEmpty()) {
            return $this;
        }

        return $this->copy([
            'attendedAlternativeAvailable' => true,
            'blindOffersHeldForSourceTerms' => ($this->blindOffersHeldForSourceTerms ?? collect())->merge($heldForSourceTerms)->values(),
            'sourceTermsDestination' => $sourceTermsDestination,
        ]);
    }

    /**
     * The same selection, naming the Block (Automation only), Price limit, and
     * Hold for a person rules that withheld something a packer can still buy,
     * which makes a person the buyer.
     *
     * @param  list<string>  $ruleNames  Block (Automation only) or Price limit
     * @param  array<string, string>  $blindOffersStoppedByPriceLimits  Source label => the price-limit rule that withheld its blind purchase
     * @param  list<string>  $holdingRuleNames  Hold for a person
     */
    public function withholdingRules(array $ruleNames, array $blindOffersStoppedByPriceLimits = [], array $holdingRuleNames = []): self
    {
        if ($ruleNames === [] && $holdingRuleNames === []) {
            return $this;
        }

        return $this->copy([
            'attendedAlternativeAvailable' => true,
            'withholdingRuleNames' => array_values(array_unique([...$this->withholdingRuleNames, ...$ruleNames])),
            'holdingRuleNames' => array_values(array_unique([...$this->holdingRuleNames, ...$holdingRuleNames])),
            'blindOffersStoppedByPriceLimits' => [...$this->blindOffersStoppedByPriceLimits, ...$blindOffersStoppedByPriceLimits],
        ]);
    }

    /**
     * The same selection, with what each shipping rule in scope did.
     */
    public function withTrace(RuleTrace $trace): self
    {
        return $this->copy(['trace' => $trace]);
    }

    /**
     * The same selection, attributing the chosen offer to the Prefer or
     * Require routing rule that selected it.
     */
    public function selectedByRule(int $ruleId, string $ruleName): self
    {
        return $this->copy([
            'selectedByRuleId' => $ruleId,
            'selectedByRuleName' => $ruleName,
        ]);
    }

    /**
     * A copy with these constructor arguments replaced. Every property is a
     * promoted constructor parameter of the same name.
     *
     * @param  array<string, mixed>  $changes
     */
    private function copy(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }

    /**
     * The same selection, naming the rates that met the shipping method's
     * requirements but a rule withheld from automation.
     *
     * @param  Collection<int, RateResponse>  $rates
     */
    public function withQualifyingWithheld(Collection $rates, bool $byPriceLimitsOnly): self
    {
        return $this->copy([
            'qualifyingWithheld' => $rates->values(),
            'qualifyingWithheldByPriceLimitsOnly' => $byPriceLimitsOnly,
        ]);
    }

    public function qualifyingWithheldAnything(): bool
    {
        return $this->qualifyingWithheld?->isNotEmpty() ?? false;
    }

    /**
     * "FedEx 2Day® ($97.35) and FedEx 2Day® A.M. ($117.45)", as a packer
     * finds them on the Ship page.
     */
    public function qualifyingWithheldSummary(): string
    {
        $names = ($this->qualifyingWithheld ?? collect())
            ->map(fn (RateResponse $rate): string => (str_starts_with($rate->serviceName, $rate->carrier)
                ? $rate->serviceName
                : trim("{$rate->carrier} {$rate->serviceName}"))
                ." ({$rate->priceDescription()})")
            ->unique()
            ->values();

        return $names->count() > 1
            ? $names->slice(0, -1)->implode(', ').' and '.$names->last()
            : (string) $names->first();
    }

    /**
     * Whether a Block (Automation only), Price limit, or Hold for a person rule
     * withheld anything automation would otherwise have considered.
     */
    public function withheldByRulesAnything(): bool
    {
        return $this->withholdingRuleNames !== [] || $this->holdingRuleNames !== [];
    }

    /**
     * Whether only Hold for a person rules stood in the way.
     */
    public function heldForPersonOnly(): bool
    {
        return $this->holdingRuleNames !== [] && $this->withholdingRuleNames === [];
    }

    /**
     * "Held for a person by “International review”." and "Not bought
     * automatically: rule “Over $40”."
     *
     * When a price limit is what stopped a blind purchase automation would
     * otherwise have bought, a sentence says so, because the rule names no
     * source and a reader wouldn't expect it to reach Shopify: "Shopify
     * Shipping skipped: rule “Over $40” sets a price limit, …"
     */
    public function ruleDeclineReason(): string
    {
        $quoted = fn (array $names): string => implode(', ', array_map(fn (string $name): string => "“{$name}”", $names));

        $sentences = [];

        if ($this->holdingRuleNames !== []) {
            $sentences[] = "Held for a person by {$quoted($this->holdingRuleNames)}.";
        }

        if ($this->withholdingRuleNames !== []) {
            $sentences[] = 'Not bought automatically: '.(count($this->withholdingRuleNames) === 1 ? 'rule' : 'rules')." {$quoted($this->withholdingRuleNames)}.";
        }

        return trim(implode(' ', $sentences).' '.$this->blindPriceLimitNote());
    }

    /**
     * "Shopify Shipping skipped: rule “Over $40” sets a price limit, and a
     * Shopify Shipping label has no price until it is bought." One sentence
     * per blind purchase a price limit stopped; empty when none did.
     */
    public function blindPriceLimitNote(): string
    {
        $sentences = [];

        foreach ($this->blindOffersStoppedByPriceLimits as $source => $rule) {
            $sentences[] = "{$source} skipped: rule “{$rule}” sets a price limit, and a {$source} label has no price until it is bought.";
        }

        return implode(' ', $sentences);
    }

    public function notAllowedAnything(): bool
    {
        return $this->notAllowed->isNotEmpty();
    }

    /**
     * The services outside the allowance as an operator would name them, for
     * a notification and for the log line beside it.
     */
    public function notAllowedSummary(): string
    {
        return $this->notAllowed
            ->map(fn (RateResponse $rate): string => trim("{$rate->carrier} {$rate->serviceName}")
                .($rate->observedService === null ? '' : " (via {$rate->sourceKind()->label()})"))
            ->unique()
            ->implode(', ');
    }

    /**
     * @return array<int, array{source: string, carrier: string, service: string, carrier_service_id: int|null}>
     */
    public function notAllowedForLog(): array
    {
        return $this->notAllowed
            ->map(fn (RateResponse $rate): array => [
                'source' => $rate->sourceKind()->value,
                'carrier' => $rate->observedService->externalCarrierId ?? $rate->carrier,
                'service' => $rate->observedService->externalServiceId ?? $rate->serviceCode,
                'carrier_service_id' => $rate->carrierServiceId,
            ])
            ->values()
            ->all();
    }
}
