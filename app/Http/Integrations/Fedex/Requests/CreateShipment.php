<?php

namespace App\Http\Integrations\Fedex\Requests;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

class CreateShipment extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    /**
     * Never re-sent by the connector: a ship request that timed out or got a
     * 5xx may already have created a FedEx shipment, and retrying inside one
     * send() would generate phantom tracking numbers and burn extra timeouts.
     */
    public ?int $tries = 1;

    public function resolveEndpoint(): string
    {
        return '/ship/v1/shipments';
    }
}
