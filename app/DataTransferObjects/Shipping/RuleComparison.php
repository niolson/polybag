<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;

/**
 * What one matching Also compare rule lets compete in rate shopping
 * (`shipping-rules/09` decision 6): its services, through the sources its
 * Sold through allows, never Shopify.
 *
 * It acts only on services the method lists as *Only by rules*: those are
 * the only ones rate shopping skips, so they are the only ones it can let
 * back in. An exclusion still beats it, since what a Never use or Don't buy
 * automatically rule removes never reaches rate shopping.
 */
readonly class RuleComparison
{
    /**
     * @param  int  $ruleId  The rule, for the trace and the log
     * @param  string  $ruleName  The rule, as a person reads it
     * @param  PostageSourceKind|null  $kind  The source it must be sold through, or null for any priced source
     * @param  list<int>  $carrierServiceIds  The services it lets compete
     */
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ?PostageSourceKind $kind,
        public array $carrierServiceIds,
    ) {}

    /**
     * Whether this quoted rate is one it lets compete: a service it names,
     * sold through a source it allows.
     */
    public function matchesRate(RateResponse $rate): bool
    {
        return $rate->carrierServiceId !== null
            && in_array($rate->carrierServiceId, $this->carrierServiceIds, true)
            && ($this->kind === null || $rate->sourceKind() === $this->kind)
            && $rate->sourceKind() !== PostageSourceKind::Shopify;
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
