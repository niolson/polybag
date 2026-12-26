<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A by-hand resolution of an unaccounted purchase that cannot be recorded as
 * asked — `postage-source-split/16`. The message is shown to the operator.
 */
class PurchaseNotResolvableException extends RuntimeException
{
    public static function alreadyResolved(): self
    {
        return new self('This purchase has already been resolved. Reload the page to see where it stands.');
    }

    public static function missingTrackingNumber(): self
    {
        return new self('Enter the tracking number of the label that was bought.');
    }

    public static function sourceConfirmedSale(): self
    {
        return new self('The carrier or channel confirmed it sold this label, or said the label exists, so it cannot be recorded as nothing bought. Void or keep the label instead.');
    }

    public static function connectionGone(): self
    {
        return new self('The connection this label was bought through no longer exists, so the label could not be voided or tracked from here. Restore the connection before recording the label.');
    }

    public static function shopifyShowsALabel(?string $trackingNumber): self
    {
        return new self(
            'Shopify shows this order fulfilled'
            .(filled($trackingNumber) ? " with tracking number {$trackingNumber}" : '')
            .', which PolyBag did not record, so a label was bought. Print or void it in the Shopify admin.'
        );
    }

    public static function shopifyStillBuying(): self
    {
        return new self('Shopify is still buying this label. Wait a few minutes, then ask Shopify again.');
    }

    public static function shopifyFinishedPurchase(?string $trackingNumber): self
    {
        return new self(
            'Shopify finished buying this label'
            .(filled($trackingNumber) ? " (tracking number {$trackingNumber})" : '')
            .'. Ask Shopify again to save it here, or void it in the Shopify admin if it should not be used.'
        );
    }

    public static function shopifyCannotBeAsked(): self
    {
        return new self('Shopify accepted this purchase but cannot say right now whether it finished, so a label may exist. Try again in a few minutes.');
    }

    public static function purchaseInProgress(): self
    {
        return new self('Postage for this package is being bought or checked right now. Wait for that to finish, then try again.');
    }

    public static function packageAlreadyShipped(): self
    {
        return new self('This package already has an active label. Void it first, or record this purchase as nothing bought.');
    }

    public static function blindPurchaseCannotBeRecordedByHand(): self
    {
        return new self('Shopify labels cannot be recorded or voided by hand from PolyBag. Print or void the label in the Shopify admin, or record that no active label exists.');
    }
}
