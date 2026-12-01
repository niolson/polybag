<?php

use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\Models\ShippingOffer;

/**
 * Don't auto-buy *rates over a price* (shipping-rules PRD decision 4).
 */
function priceLimitRate(float $price, bool $priceUnknown = false, ?int $carrierServiceId = 3): RateResponse
{
    return new RateResponse(
        carrier: 'USPS',
        serviceCode: 'PRIORITY',
        serviceName: 'Priority Mail',
        price: $price,
        priceUnknown: $priceUnknown,
        carrierServiceId: $carrierServiceId,
        carrierId: 1,
    );
}

it('matches only a rate over the limit, never every rate as a rule with no targets would', function (): void {
    $limit = new RuleExclusion(ruleId: 1, ruleName: 'Over $40', priceLimit: 40.0);

    expect($limit->matchesRate(priceLimitRate(12.00)))->toBeFalse()
        ->and($limit->matchesRate(priceLimitRate(40.00)))->toBeFalse()
        ->and($limit->matchesRate(priceLimitRate(40.01)))->toBeTrue()
        ->and($limit->matchesRate(priceLimitRate(40.004)))->toBeFalse()
        ->and($limit->matchesRate(priceLimitRate(12.00, carrierServiceId: null)))->toBeFalse();
});

it('counts a rate with no price as over the limit', function (): void {
    $limit = new RuleExclusion(ruleId: 1, ruleName: 'Over $40', priceLimit: 40.0);

    expect($limit->matchesRate(priceLimitRate(0.0, priceUnknown: true)))->toBeTrue();
});

it('matches every blind purchase, which has no price to compare', function (): void {
    $limit = new RuleExclusion(ruleId: 1, ruleName: 'Over $40', priceLimit: 40.0);

    expect($limit->matchesBlindOffer(new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice")))->toBeTrue()
        ->and($limit->matchesBlindOffer(new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'usps:Priority', 'USPS Priority Mail', carrierServiceId: 3, carrierId: 1)))->toBeTrue();
});

/**
 * The limit is USD, and so is every quote today: a rate carries no currency
 * field, so the bare number is compared. When rates come to carry a currency,
 * a rate in another one must be refused as over the limit, never converted or
 * compared as if it were USD. This test is here to fail when that field
 * arrives, so the comparison is revisited rather than silently mixed.
 */
it('compares the quoted total as USD, since a rate carries no currency', function (): void {
    expect(property_exists(RateResponse::class, 'currency'))->toBeFalse()
        ->and(array_keys(priceLimitRate(41.00)->toArray()))->not->toContain('currency')
        ->and((new RuleExclusion(ruleId: 1, ruleName: 'Over $40', priceLimit: 40.0))->matchesRate(priceLimitRate(41.00)))->toBeTrue();
});

it('is never read at an Offer\'s purchase, which a price limit does not bind', function (): void {
    $limit = new RuleExclusion(ruleId: 1, ruleName: 'Over $40', priceLimit: 40.0);

    expect(fn (): bool => $limit->matchesOffer(new ShippingOffer))->toThrow(LogicException::class);
});
