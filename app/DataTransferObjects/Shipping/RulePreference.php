<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
use App\Services\Carriers\ShopifyAdapter;

/**
 * What the highest-priority matching Try first rule chooses among
 * (shipping-rules PRD decisions 2 and 7).
 *
 * Sold through Any or Direct or Amazon, it is a scope of quoted offers that
 * automation selects the cheapest on-time one of. With no services, that is
 * every offer the source quotes. Sold through Shopify it is one blind
 * purchase: the service it names, or Shopify's own choice.
 */
readonly class RulePreference
{
    /**
     * @param  int  $ruleId  The rule, for the log
     * @param  string  $ruleName  The rule, as a person reads it
     * @param  PostageSourceKind|null  $kind  The source it must be sold through, or null for any priced source
     * @param  list<int>  $carrierServiceIds  The services it prefers, or none for any the source sells
     */
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ?PostageSourceKind $kind,
        public array $carrierServiceIds,
    ) {}

    /**
     * Whether it names a blind purchase rather than quoted offers.
     */
    public function isBlind(): bool
    {
        return $this->kind === PostageSourceKind::Shopify;
    }

    /**
     * The blind offer it names, or null when it names quoted offers, or a
     * service Shopify has no mapping for and so can't be asked for.
     */
    public function blindPurchaseId(): ?string
    {
        if (! $this->isBlind()) {
            return null;
        }

        $code = $this->carrierServiceIds === []
            ? ShopifyAdapter::AUTO_SERVICE_CODE
            : ShopifyAdapter::serviceCodeFor($this->carrierServiceIds[0]);

        return $code === null ? null : BlindPurchaseOffer::identifier(ShopifyAdapter::CARRIER_NAME, (string) $code);
    }

    /**
     * Whether this quoted rate is among its targets. A rate is never a
     * blind purchase, so one sold through Shopify has none.
     */
    public function matchesRate(RateResponse $rate): bool
    {
        if ($this->isBlind()) {
            return false;
        }

        return ($this->kind === null || $rate->sourceKind() === $this->kind)
            && ($this->carrierServiceIds === [] || in_array($rate->carrierServiceId, $this->carrierServiceIds, true));
    }

    /**
     * @return array{shipping_rule_id: int, kind: ?string, carrier_service_ids: list<int>}
     */
    public function toLogContext(): array
    {
        return [
            'shipping_rule_id' => $this->ruleId,
            'kind' => $this->kind?->value,
            'carrier_service_ids' => $this->carrierServiceIds,
        ];
    }
}
