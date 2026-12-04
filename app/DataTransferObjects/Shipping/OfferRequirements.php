<?php

namespace App\DataTransferObjects\Shipping;

use App\Models\Shipment;

/**
 * What automation insists on before buying a Label, as set on the Shipment's
 * shipping method (`amazon-buy-shipping/17`).
 *
 * Both requirements apply to every rate quoted for the order, direct carriers
 * included: the due-by date is the method's speed guarantee whoever sells the
 * Label, and only a Buy Shipping offer can be OTDR-protected. Protection is
 * only ever required of Amazon's own orders, since nothing else counts toward
 * the account's OTDR, and only by a method that lets Amazon Buy Shipping sell,
 * whose Amazon row carries the requirement. A Shipment with no method is never rated or bought for
 * (`carrier-catalog-reset/16`), so it has no requirements to read. {@see none()}
 * is what a caller with no requirements to apply passes: on-time rates first,
 * the cheapest late one when nothing is on time.
 *
 * Only automation reads this. The Ship page lists every rate for a person to
 * choose, marked, whatever the method requires.
 */
readonly class OfferRequirements
{
    /**
     * @param  bool  $onTime  Refuse a rate that arrives after the due-by date or gives no delivery date
     * @param  bool  $otdrProtection  Refuse a rate Amazon does not mark OTDR-protected
     * @param  bool  $deadlineRequired  With no due-by date, refuse every rate rather than none: an Amazon order has a deadline the order simply failed to tell us
     * @param  string|null  $shippingMethodName  The method that set these, for refusal messages
     */
    public function __construct(
        public bool $onTime = false,
        public bool $otdrProtection = false,
        public bool $deadlineRequired = false,
        public ?string $shippingMethodName = null,
    ) {}

    public static function none(): self
    {
        return new self;
    }

    /**
     * @throws \LogicException for a shipment with no shipping method, which nothing buys for
     */
    public static function forShipment(Shipment $shipment, bool $isAmazonOrder): self
    {
        $method = $shipment->shippingMethod
            ?? throw new \LogicException('A shipment with no shipping method has no offer requirements: nothing is bought for it.');

        $onTime = $method->excludes_late_rates ?? true;

        return new self(
            onTime: $onTime,
            otdrProtection: $isAmazonOrder && $method->requiresOtdrProtectionFor($shipment),
            deadlineRequired: $onTime && $isAmazonOrder,
            shippingMethodName: $method->name,
        );
    }

    /**
     * The same requirements, with on-time delivery required: what a Prefer or
     * Require Service Routing rule holds its targets to (shipping-rules-redesign
     * PRD decision 2). It never buys a late target over an on-time alternative;
     * when Prefer falls through, rate shopping applies the method's own
     * late-rate policy. With no due-by date nothing is late, so every target
     * qualifies, except for an order that must have one.
     */
    public function requiringOnTime(): self
    {
        return new self(
            onTime: true,
            otdrProtection: $this->otdrProtection,
            deadlineRequired: $this->deadlineRequired,
            shippingMethodName: $this->shippingMethodName,
        );
    }

    public function requiresAnything(): bool
    {
        return $this->onTime || $this->otdrProtection;
    }

    /**
     * Whether this rate fails the on-time requirement. Checked against the
     * shipment's due-by date by the same rule the rate list is sorted by.
     * With no due-by date nothing can be shown late, so only an order that
     * must have one refuses.
     */
    public function refusesAsLate(bool $isOnTime, bool $hasDeadline): bool
    {
        if (! $this->onTime) {
            return false;
        }

        return $hasDeadline ? ! $isOnTime : $this->deadlineRequired;
    }

    public function refusesAsUnprotected(RateResponse $rate): bool
    {
        return $this->otdrProtection && ! (BuyShippingBenefits::fromRateMetadata($rate->metadata)?->isOtdrProtected() ?? false);
    }
}
