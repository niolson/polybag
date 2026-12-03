<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
use App\Models\ShippingOffer;

/**
 * What one Never use, Don't buy automatically or Hold for a person rule
 * matches (shipping-rules PRD decision 7, `shipping-rules/09` decision 1).
 *
 * An offer matches when its service is listed or its carrier is. The carrier
 * is the one expected to carry the parcel, so a rule naming OnTrac matches an
 * Amazon offer for an OnTrac service nobody has mapped. A source narrows that:
 * the offer must also be sold through it. With no services or carriers, the
 * source alone is the match. Hold for a person (`everything`) matches every
 * offer.
 *
 * A price limit (shipping-rules PRD decision 4) applies within those targets:
 * a rate they match is withheld when its quoted total is over the limit or
 * unknown. With no targets, that is every rate. A blind purchase has no price,
 * so one the targets match counts as over it, and Shopify's own choice, which
 * names no carrier or service until it is bought, is within a price rule's
 * targets whatever they name, so long as its Sold through allows Shopify:
 * "UPS over $30" could not otherwise rule it out.
 */
readonly class RuleExclusion
{
    /**
     * @param  int  $ruleId  The rule, for the trace and the log
     * @param  string  $ruleName  The rule, as a decline reason names it
     * @param  PostageSourceKind|null  $kind  The kind of source that must sell it, or null for any source
     * @param  list<int>  $carrierServiceIds  Catalog services it matches
     * @param  list<int>  $carrierIds  Carriers whose every offer it matches
     * @param  bool  $everything  Whether it matches every offer, blind purchases included
     * @param  float|null  $priceLimit  The USD total a rate it matches must not exceed, for a Don't buy automatically rule that sets one
     */
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ?PostageSourceKind $kind = null,
        public array $carrierServiceIds = [],
        public array $carrierIds = [],
        public bool $everything = false,
        public ?float $priceLimit = null,
    ) {}

    public function setsPriceLimit(): bool
    {
        return $this->priceLimit !== null;
    }

    public function matchesRate(RateResponse $rate): bool
    {
        return $this->matches($rate->sourceKind(), $rate->carrierId, $rate->carrierServiceId)
            && ($this->priceLimit === null || $this->isOverPriceLimit($rate));
    }

    /**
     * An Offer at purchase, by what the server recorded when it was issued.
     */
    public function matchesOffer(ShippingOffer $offer): bool
    {
        if ($this->priceLimit !== null) {
            throw new \LogicException('A price limit binds automation only, so no purchase of an Offer reads it.');
        }

        return $this->matches($offer->sourceKind(), $offer->carrier_id, $offer->carrier_service_id);
    }

    /**
     * A blind offer requesting a service matches as a rate for it would, and
     * under a price limit counts as over it. Shopify's own choice names no
     * carrier or service before it is bought, so only a rule naming neither
     * matches it, except a price rule, which does whatever it names, unless
     * its Sold through rules out Shopify.
     */
    public function matchesBlindOffer(BlindPurchaseOffer $offer): bool
    {
        if ($this->priceLimit !== null && $offer->isSourceChoice()) {
            return $this->kind === null || $this->kind === PostageSourceKind::Shopify;
        }

        return $this->matches(PostageSourceKind::Shopify, $offer->carrierId, $offer->carrierServiceId);
    }

    /**
     * Whether the quoted total is over the limit. An unknown price counts as
     * over it.
     *
     * Rates carry no currency and every quote today is USD, as the limit is.
     * A rate that comes to carry another currency must be refused here as
     * over the limit, never converted or compared as if it were USD.
     */
    private function isOverPriceLimit(RateResponse $rate): bool
    {
        return $rate->priceUnknown || round($rate->price, 2) > $this->priceLimit;
    }

    private function matches(PostageSourceKind $kind, ?int $carrierId, ?int $carrierServiceId): bool
    {
        if ($this->everything) {
            return true;
        }

        if ($this->kind !== null && $kind !== $this->kind) {
            return false;
        }

        if ($this->carrierServiceIds === [] && $this->carrierIds === []) {
            return true;
        }

        return ($carrierServiceId !== null && in_array($carrierServiceId, $this->carrierServiceIds, true))
            || ($carrierId !== null && in_array($carrierId, $this->carrierIds, true));
    }
}
