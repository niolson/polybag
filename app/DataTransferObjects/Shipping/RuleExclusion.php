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
     */
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ?PostageSourceKind $kind = null,
        public array $carrierServiceIds = [],
        public array $carrierIds = [],
        public bool $everything = false,
    ) {}

    public function matchesRate(RateResponse $rate): bool
    {
        return $this->matches($rate->sourceKind(), $rate->carrierId, $rate->carrierServiceId);
    }

    /**
     * An Offer at purchase, by what the server recorded when it was issued.
     */
    public function matchesOffer(ShippingOffer $offer): bool
    {
        return $this->matches($offer->sourceKind(), $offer->carrier_id, $offer->carrier_service_id);
    }

    /**
     * A blind offer requesting a service matches as a rate for it would.
     * Shopify's own choice names no carrier or service before it is bought, so
     * only a rule naming neither matches it.
     */
    public function matchesBlindOffer(BlindPurchaseOffer $offer): bool
    {
        return $this->matches(PostageSourceKind::Shopify, $offer->carrierId, $offer->carrierServiceId);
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
