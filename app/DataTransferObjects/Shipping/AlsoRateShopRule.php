<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
use App\Models\ShippingMethod;

/**
 * One matching Also rate-shop Service Routing rule inside a
 * {@see ShippingRulePlan} (shipping-rules-redesign PRD decision 2).
 *
 * Additive and order-independent: every matching rule stacks to widen the
 * method's rate-shopping pool (and the fallback pool when Prefer rules fall
 * through). Priced sources only (Direct, Amazon Buy Shipping, or Any priced).
 */
readonly class AlsoRateShopRule
{
    /**
     * @param  list<int>  $carrierServiceIds
     */
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ?PostageSourceKind $kind = null,
        public array $carrierServiceIds = [],
    ) {}

    /**
     * Whether this rule introduces `$rate` into rate shopping.
     */
    public function matchesRate(RateResponse $rate): bool
    {
        if ($rate->carrierServiceId === null) {
            return false;
        }

        if ($rate->sourceKind() === PostageSourceKind::Shopify) {
            return false;
        }

        if ($this->kind !== null && $rate->sourceKind() !== $this->kind) {
            return false;
        }

        return in_array($rate->carrierServiceId, $this->carrierServiceIds, true);
    }

    /**
     * Whether the shipping method's postage-source rows permit the source this
     * rule targets.
     */
    public function allowsForMethod(ShippingMethod $method): bool
    {
        $method->loadMissing('postageSources');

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
        if ($sourceKind === PostageSourceKind::Shopify || ! in_array($carrierServiceId, $this->carrierServiceIds, true)) {
            return false;
        }

        return $this->kind === null || $this->kind === $sourceKind;
    }
}
