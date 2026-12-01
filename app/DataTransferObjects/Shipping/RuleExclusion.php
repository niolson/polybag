<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
use App\Models\ShippingOffer;

/**
 * What one Don't offer or Don't auto-buy rule matches (shipping-rules PRD
 * decision 7).
 *
 * An offer matches when its service is listed or its carrier is. The carrier
 * is the one expected to carry the parcel, so a rule naming OnTrac matches an
 * Amazon offer for an OnTrac service nobody has mapped. A source narrows that:
 * the offer must also be sold through it. With no services or carriers, the
 * source alone is the match. *Everything* matches every offer.
 *
 * A price limit (shipping-rules PRD decision 4) has its own matching, never
 * the "no targets" branch, which would match every rate: a rate matches when
 * its quoted total is over the limit or unknown, and every blind purchase
 * matches, since it has no price to compare.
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
     * @param  float|null  $priceLimit  The USD total a rate must not exceed, for a *rates over a price* rule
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
        if ($this->priceLimit !== null) {
            return $this->isOverPriceLimit($rate);
        }

        return $this->matches($rate->sourceKind(), $rate->carrierId, $rate->carrierServiceId);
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
     * A blind offer requesting a service matches as a rate for it would.
     * Shopify's own choice names no carrier or service before it is bought, so
     * only a rule naming neither matches it.
     */
    public function matchesBlindOffer(BlindPurchaseOffer $offer): bool
    {
        if ($this->priceLimit !== null) {
            return true;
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
