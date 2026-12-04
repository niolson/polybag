<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
use App\Models\ShippingMethod;

/**
 * One matching Prefer or Require Service Routing rule inside a
 * {@see ShippingRulePlan} (shipping-rules-redesign PRD decision 2).
 *
 * `Prefer` (`required = false`) buys the cheapest on-time surviving offer among
 * its targets (or Shopify blind offer) and falls through to the next matching
 * routing rule when none qualifies. `Require` (`required = true`) stops and
 * holds the package for a person when none qualifies.
 *
 * Targets are catalog services only (`carrierServiceIds`), or an explicit
 * Shopify automatic choice (`shopifyAuto = true`). Unmapped Amazon Buy Shipping
 * offers (`carrierServiceId === null`) are never matched.
 */
readonly class RoutingRule
{
    /**
     * @param  list<int>  $carrierServiceIds
     */
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public bool $required,
        public ?PostageSourceKind $kind = null,
        public array $carrierServiceIds = [],
        public bool $shopifyAuto = false,
    ) {}

    /**
     * Whether this routing rule targets a Shopify blind purchase (either
     * Shopify's automatic choice or one specific Shopify-mapped service).
     */
    public function isBlindChoice(): bool
    {
        return $this->shopifyAuto || $this->kind === PostageSourceKind::Shopify;
    }

    /**
     * Whether this rule matches a quoted (priced) rate.
     *
     * `Any` (`kind === null`) ranks priced offers only; Shopify blind rules
     * never match priced rates; unmapped Amazon offers are never routable.
     */
    public function matchesRate(RateResponse $rate): bool
    {
        if ($this->isBlindChoice() || $rate->carrierServiceId === null) {
            return false;
        }

        if ($this->kind !== null && $rate->sourceKind() !== $this->kind) {
            return false;
        }

        return in_array($rate->carrierServiceId, $this->carrierServiceIds, true);
    }

    /**
     * Whether this rule matches a Shopify blind purchase offer.
     */
    public function matchesBlindOffer(BlindPurchaseOffer $offer): bool
    {
        if ($this->shopifyAuto) {
            return $offer->isSourceChoice();
        }

        if ($this->kind !== PostageSourceKind::Shopify) {
            return false;
        }

        return $offer->carrierServiceId !== null
            && in_array($offer->carrierServiceId, $this->carrierServiceIds, true);
    }

    /**
     * Whether the shipping method's postage-source rows permit the source this
     * rule targets.
     */
    public function allowsForMethod(ShippingMethod $method): bool
    {
        $method->loadMissing('postageSources');

        if ($this->shopifyAuto) {
            return $method->allowsUnlistedServices(PostageSourceKind::Shopify);
        }

        if ($this->kind !== null) {
            return $method->allowsSource($this->kind);
        }

        return $method->allowsSource(PostageSourceKind::Direct)
            || $method->allowsSource(PostageSourceKind::Amazon);
    }

    /**
     * Whether this rule introduces `$carrierServiceId` for `$sourceKind`.
     */
    public function introducesServiceFor(PostageSourceKind $sourceKind, int $carrierServiceId): bool
    {
        if ($this->shopifyAuto || ! in_array($carrierServiceId, $this->carrierServiceIds, true)) {
            return false;
        }

        if ($this->kind !== null) {
            return $this->kind === $sourceKind;
        }

        // Any ranks priced sources only, never Shopify blind offers.
        return $sourceKind !== PostageSourceKind::Shopify;
    }

    /**
     * Rule identity for structured decision/fallback logs (no PII).
     *
     * @return array{shipping_rule_id: int, rule_name: string, required: bool, sold_through: string, shopify_auto: bool, service_ids: list<int>}
     */
    public function toLogContext(): array
    {
        return [
            'shipping_rule_id' => $this->ruleId,
            'rule_name' => $this->ruleName,
            'required' => $this->required,
            'sold_through' => $this->kind !== null ? $this->kind->value : 'any',
            'shopify_auto' => $this->shopifyAuto,
            'service_ids' => $this->carrierServiceIds,
        ];
    }
}
