<?php

use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\Enums\PostageSourceKind;

it('keeps automation guardrails apart from hard blocks for a blind purchase', function (): void {
    $offer = new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice");
    $holdEverything = new RuleExclusion(ruleId: 1, ruleName: 'Hold', everything: true);

    $held = new ShippingRulePlan(holds: [$holdEverything]);
    $hardBlocked = new ShippingRulePlan(hardBlocks: [$holdEverything]);

    expect($held->excludesBlindOffer($offer))->toBeFalse()
        ->and($held->excludesBlindOfferFromAutomation($offer))->toBeTrue()
        ->and($held->withholdingRuleForBlindOffer($offer)?->ruleName)->toBe('Hold')
        ->and($hardBlocked->excludesBlindOffer($offer))->toBeTrue()
        // Nobody can buy what Block (Everyone) removed, so nothing withheld it.
        ->and($hardBlocked->withholdingRuleForBlindOffer($offer))->toBeNull();
});

it('matches Shopify\'s own choice only by a rule naming no service or carrier (unless it is a price limit)', function (): void {
    $auto = new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice");

    expect((new RuleExclusion(1, 'Any UPS', carrierIds: [7]))->matchesBlindOffer($auto))->toBeFalse()
        ->and((new RuleExclusion(1, 'Shopify', kind: PostageSourceKind::Shopify))->matchesBlindOffer($auto))->toBeTrue()
        ->and((new RuleExclusion(1, 'Amazon', kind: PostageSourceKind::Amazon))->matchesBlindOffer($auto))->toBeFalse()
        // Price limit always matches Shopify's own choice unless sold_through rules out Shopify.
        ->and((new RuleExclusion(2, 'UPS over $30', carrierIds: [7], priceLimit: 30.0))->matchesBlindOffer($auto))->toBeTrue()
        ->and((new RuleExclusion(2, 'Amazon over $30', kind: PostageSourceKind::Amazon, priceLimit: 30.0))->matchesBlindOffer($auto))->toBeFalse();
});

it('credits holds before automation blocks before price limits', function (): void {
    $rate = new RateResponse('UPS', '03', 'Ground', 50.00, carrierServiceId: 5, carrierId: 2);

    $plan = new ShippingRulePlan(
        holds: [new RuleExclusion(1, 'Hold', everything: true)],
        automationBlocks: [new RuleExclusion(2, 'No UPS', carrierIds: [2])],
        priceLimits: [new RuleExclusion(3, 'Over $40', priceLimit: 40.0)],
    );

    expect($plan->withholdingRuleFor($rate)?->ruleName)->toBe('Hold');

    $withoutHold = new ShippingRulePlan(
        automationBlocks: [new RuleExclusion(2, 'No UPS', carrierIds: [2])],
        priceLimits: [new RuleExclusion(3, 'Over $40', priceLimit: 40.0)],
    );

    expect($withoutHold->withholdingRuleFor($rate)?->ruleName)->toBe('No UPS');
});
