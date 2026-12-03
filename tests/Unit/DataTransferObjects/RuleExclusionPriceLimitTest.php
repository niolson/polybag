<?php

use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\Enums\PostageSourceKind;
use App\Models\ShippingOffer;

/**
 * Don't buy automatically with a price (shipping-rules PRD decision 4,
 * `shipping-rules/09` decision 1).
 */
function priceLimitRate(float $price, bool $priceUnknown = false, ?int $carrierServiceId = 3, int $carrierId = 1): RateResponse
{
    return new RateResponse(
        carrier: 'USPS',
        serviceCode: 'PRIORITY',
        serviceName: 'Priority Mail',
        price: $price,
        priceUnknown: $priceUnknown,
        carrierServiceId: $carrierServiceId,
        carrierId: $carrierId,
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

/*
| "Don't buy automatically UPS over $30": the price applies within the
| rule's targets. Carrier 2 is UPS, carrier 1 USPS.
*/

it('withholds only UPS rates over $30', function (): void {
    $upsOver30 = new RuleExclusion(ruleId: 1, ruleName: 'Expensive UPS', carrierIds: [2], priceLimit: 30.0);

    expect($upsOver30->matchesRate(priceLimitRate(31.00, carrierServiceId: 7, carrierId: 2)))->toBeTrue()
        ->and($upsOver30->matchesRate(priceLimitRate(29.00, carrierServiceId: 7, carrierId: 2)))->toBeFalse()
        ->and($upsOver30->matchesRate(priceLimitRate(0.0, priceUnknown: true, carrierServiceId: 7, carrierId: 2)))->toBeTrue()
        // USPS, however expensive, is not UPS.
        ->and($upsOver30->matchesRate(priceLimitRate(99.00)))->toBeFalse();
});

it('stops Shopify\'s own choice under any price rule, but a blind purchase for a known service only within its targets', function (): void {
    $upsOver30 = new RuleExclusion(ruleId: 1, ruleName: 'Expensive UPS', carrierIds: [2], priceLimit: 30.0);

    expect($upsOver30->matchesBlindOffer(new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice")))->toBeTrue()
        ->and($upsOver30->matchesBlindOffer(new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'usps:Priority', 'USPS Priority Mail', carrierServiceId: 3, carrierId: 1)))->toBeFalse()
        ->and($upsOver30->matchesBlindOffer(new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'ups:Ground', 'UPS Ground', carrierServiceId: 7, carrierId: 2)))->toBeTrue();
});

it('narrows a price by its source too, Shopify\'s own choice included', function (): void {
    $ownChoice = new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice");
    $amazonOver30 = new RuleExclusion(ruleId: 1, ruleName: 'Expensive Amazon', kind: PostageSourceKind::Amazon, priceLimit: 30.0);
    $shopifyOver30 = new RuleExclusion(ruleId: 2, ruleName: 'Expensive Shopify', kind: PostageSourceKind::Shopify, priceLimit: 30.0);

    // A direct rate is not sold through Amazon.
    expect($amazonOver30->matchesRate(priceLimitRate(99.00)))->toBeFalse()
        // Its source is known, so a rule for another source never reaches it.
        ->and($amazonOver30->matchesBlindOffer($ownChoice))->toBeFalse()
        ->and($shopifyOver30->matchesBlindOffer($ownChoice))->toBeTrue();
});
