<?php

use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RuleEvaluationResult;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\Enums\PostageSourceKind;

it('keeps Don\'t buy automatically apart from Never use for a blind purchase', function (): void {
    $offer = new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice");
    $holdEverything = new RuleExclusion(ruleId: 1, ruleName: 'Hold', everything: true);

    $withheld = new RuleEvaluationResult(automationExclusions: [$holdEverything]);
    $removed = new RuleEvaluationResult(exclusions: [$holdEverything]);

    expect($withheld->excludesBlindOffer($offer))->toBeFalse()
        ->and($withheld->excludesBlindOfferFromAutomation($offer))->toBeTrue()
        ->and($withheld->withholdingRuleForBlindOffer($offer)?->ruleName)->toBe('Hold')
        ->and($removed->excludesBlindOffer($offer))->toBeTrue()
        // Nobody can buy what Never use removed, so nothing withheld it.
        ->and($removed->withholdingRuleForBlindOffer($offer))->toBeNull();
});

it('matches Shopify\'s own choice only by a rule naming no service or carrier', function (): void {
    $auto = new BlindPurchaseOffer('Shopify', 'Shopify Shipping', 'auto', "Shopify's choice");

    expect((new RuleExclusion(1, 'Any UPS', carrierIds: [7]))->matchesBlindOffer($auto))->toBeFalse()
        ->and((new RuleExclusion(1, 'Shopify', kind: PostageSourceKind::Shopify))->matchesBlindOffer($auto))->toBeTrue()
        ->and((new RuleExclusion(1, 'Amazon', kind: PostageSourceKind::Amazon))->matchesBlindOffer($auto))->toBeFalse();
});
