<?php

namespace App\Exceptions\Carriers;

use Throwable;

/**
 * A Shopify Shipping label purchase that failed with a reason worth showing the
 * packer. Shopify reports failures in three places — GraphQL errors, the
 * mutation's userErrors, and the async result's errors — and this carries
 * whichever one applies.
 */
class ShopifyLabelPurchaseException extends CarrierException
{
    /**
     * @param  bool  $purchaseMayExist  True when Shopify may have started or completed buying the label (timeout, internal error, polling gave up, or download failed), so the offer must stay unresolved rather than settling as declined.
     */
    public function __construct(
        string $message,
        ?Throwable $previous = null,
        public readonly bool $purchaseMayExist = false,
    ) {
        parent::__construct('Shopify', $message, $previous);
    }
}
