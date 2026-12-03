<?php

namespace App\DataTransferObjects\Shipping;

use App\Models\CarrierService;
use App\Models\ShippingMethod;

/**
 * A service a rule that buys names, which a method in its scope doesn't list,
 * and where listing it as *Only by rules* would let the rule buy it
 * (`shipping-rules/08` decision 3). Saving the rule offers to list it.
 */
readonly class ServiceListingOffer
{
    /**
     * @param  bool  $ticked  Offered ticked: the rule names the method, and listing takes no Amazon offers out of rate shopping
     * @param  bool  $amazonRateShops  The method's Amazon row allows any service, so Amazon offers for it compete in rate shopping now, and listing it stops that
     */
    public function __construct(
        public ShippingMethod $method,
        public CarrierService $service,
        public bool $ticked,
        public bool $amazonRateShops,
    ) {}

    /**
     * How a confirmation names the choice: "12-7".
     */
    public function key(): string
    {
        return "{$this->method->getKey()}-{$this->service->getKey()}";
    }

    public function serviceName(): string
    {
        return "{$this->service->carrier->label()} {$this->service->name}";
    }
}
