<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;

/**
 * One active, destination-capable catalog service that Phase 1 would ask
 * explicit service-accepting postage sources (Direct or Shopify) to quote
 * (`shipping-rules-redesign/06`).
 *
 * Amazon Buy Shipping is never listed per catalog service here: `getRates`
 * takes no service list and Amazon discovers available services at quote time.
 */
final readonly class SimulatedCandidateService
{
    /**
     * @param  list<string>  $addedByRuleNames  Matching Service Routing rule names that introduced this service (empty when it is a method default)
     * @param  list<PostageSourceKind>  $sourceKinds  Explicit service-accepting postage-source kinds on the method that can quote/sell this service
     * @param  bool  $shopifyConditional  True in hypothetical mode, where Shopify is only asked for orders from a postage-selling Shopify connection
     * @param  bool  $amazonShippingConditional  True in hypothetical mode for an Amazon Shipping service, which is sold directly only to orders that did not come from Amazon
     */
    public function __construct(
        public int $carrierServiceId,
        public string $carrierName,
        public string $serviceName,
        public bool $isMethodDefault,
        public array $addedByRuleNames = [],
        public array $sourceKinds = [],
        public bool $shopifyConditional = false,
        public bool $amazonShippingConditional = false,
    ) {}

    public function label(): string
    {
        return "{$this->carrierName} {$this->serviceName}";
    }

    /**
     * @return list<string>
     */
    public function sourceLabels(): array
    {
        return array_map(
            fn (PostageSourceKind $kind): string => match (true) {
                $kind === PostageSourceKind::Shopify && $this->shopifyConditional => 'Shopify Shipping (Shopify orders only)',
                $kind === PostageSourceKind::Direct && $this->amazonShippingConditional => 'Direct (non-Amazon orders only)',
                default => $kind->label(),
            },
            $this->sourceKinds,
        );
    }
}
