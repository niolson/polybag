<?php

namespace App\Http\Integrations\Gotenberg;

use RuntimeException;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\HasTimeout;

class GotenbergConnector extends Connector
{
    use HasTimeout;

    protected int $connectTimeout = 5;

    public function getRequestTimeout(): float
    {
        return (float) config('services.gotenberg.timeout', 15);
    }

    public function resolveBaseUrl(): string
    {
        $url = config('services.gotenberg.url');

        if (blank($url)) {
            throw new RuntimeException('Gotenberg is not configured. Set GOTENBERG_URL in your environment.');
        }

        return rtrim((string) $url, '/');
    }
}
