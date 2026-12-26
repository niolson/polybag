<?php

namespace App\DataTransferObjects\Shipping;

/**
 * What one read of a Shopify fulfillment order found for an unaccounted
 * purchase attempt.
 *
 * Keeps the three answers apart: the fulfillment order itself was not returned
 * by Shopify (deleted order), a live unrecorded fulfillment exists for this
 * attempt, or only a voided unrecorded fulfillment exists (meaning the label
 * was bought and voided in the Shopify admin, so the shipment should be
 * re-pointed onto the replacement fulfillment order).
 */
readonly class ShopifyFulfillmentInspection
{
    /**
     * @param  array<string, mixed>|null  $liveFulfillment
     * @param  array<string, mixed>|null  $voidedFulfillment
     */
    public function __construct(
        public bool $fulfillmentOrderMissing = false,
        public ?array $liveFulfillment = null,
        public ?array $voidedFulfillment = null,
    ) {}

    public function liveTrackingNumber(): ?string
    {
        $number = $this->liveFulfillment['trackingInfo'][0]['number'] ?? null;

        return filled($number) ? trim((string) $number) : null;
    }

    public function liveTrackingCompany(): ?string
    {
        $company = $this->liveFulfillment['trackingInfo'][0]['company'] ?? null;

        return filled($company) ? (string) $company : null;
    }

    public function hasVoidedFulfillment(): bool
    {
        return $this->voidedFulfillment !== null;
    }
}
