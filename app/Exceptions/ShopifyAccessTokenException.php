<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Shopify did not issue an access token. Carries the HTTP status so a caller
 * can tell a refusal, such as an uninstalled app, from an outage.
 */
class ShopifyAccessTokenException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message);
    }
}
