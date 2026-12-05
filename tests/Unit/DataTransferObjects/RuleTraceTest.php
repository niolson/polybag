<?php

use App\DataTransferObjects\Shipping\RuleTrace;
use App\DataTransferObjects\Shipping\RuleTraceEntry;
use App\Enums\PreferFallback;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Enums\ShippingRuleGroup;

function traceEntry(
    string $name,
    ShippingRuleGroup $group = ShippingRuleGroup::Guardrail,
    RuleConditionOutcome $outcome = RuleConditionOutcome::Matched,
    ?string $conditionLabel = null,
    bool $unreadableAction = false,
): RuleTraceEntry {
    return new RuleTraceEntry(
        ruleId: crc32($name),
        ruleName: $name,
        group: $group,
        outcome: $outcome,
        conditionLabel: $conditionLabel,
        unreadableAction: $unreadableAction,
    );
}

it('names every rule that matched or could not be checked, in order, and leaves out the rest', function (): void {
    $trace = new RuleTrace([
        traceEntry('Heavy', ShippingRuleGroup::Guardrail, RuleConditionOutcome::NotMatched, 'Package Weight'),
        traceEntry('No OnTrac')->withEffect(RuleTraceEffect::RemovedOffers, 1),
        traceEntry('Hawaii Priority', ShippingRuleGroup::Routing)->withEffect(RuleTraceEffect::FellBack, fallback: PreferFallback::NotOffered),
        traceEntry('Hold oversize', ShippingRuleGroup::Guardrail, RuleConditionOutcome::Unreadable),
        traceEntry('Broken action', ShippingRuleGroup::Guardrail, RuleConditionOutcome::Unreadable, unreadableAction: true),
    ]);

    expect($trace->shortForm())->toBe(
        'Rules: “No OnTrac” hid 1 offer from packers and automation; “Hawaii Priority” fell back to rate shopping: none of its targets was offered; '
        ."“Hold oversize” has a condition that can't be checked; "
        ."“Broken action” has an action that can't be checked.",
    );
});

it('leaves out an exclusion that matched no offer, since it stood in nobody\'s way', function (): void {
    $trace = new RuleTrace([
        traceEntry('Over $40')->withEffect(RuleTraceEffect::WithheldOffers, 0),
    ]);

    expect($trace->shortForm())->toBeNull()
        // The panel still shows it.
        ->and($trace->toArray()[0]['summary'])->toBe('kept 0 offers from automatic purchase');
});

it('summarizes a multi-action guardrail rule cleanly', function (): void {
    $entry = traceEntry('High value')->withGuardrailCounts(
        heldForPerson: false,
        removedOffers: 1,
        automationBlockedOffers: null,
        priceLimitOffers: 2,
        priceLimit: 40.0,
    );

    expect($entry->summary())->toBe('hid 1 offer from packers and automation; kept 2 offers over $40.00 from automatic purchase')
        ->and($entry->isWorthNaming())->toBeTrue();
});

it('has no short form when no rule applied', function (): void {
    expect((new RuleTrace)->shortForm())->toBeNull()
        ->and((new RuleTrace([traceEntry('Heavy', ShippingRuleGroup::Guardrail, RuleConditionOutcome::NotMatched)]))->shortForm())->toBeNull();
});

it('distinguishes passing to the next routing rule from falling back to rate shopping', function (): void {
    $passed = traceEntry('Hawaii Priority', ShippingRuleGroup::Routing)
        ->withEffect(RuleTraceEffect::Passed, fallback: PreferFallback::NoneOnTime);
    $fellBack = traceEntry('Fallback Prefer', ShippingRuleGroup::Routing)
        ->withEffect(RuleTraceEffect::FellBack, fallback: PreferFallback::NotOffered);

    expect($passed->summary())->toBe("passed to the next routing rule: none of its targets meets the method's on-time requirement")
        ->and($fellBack->summary())->toBe('fell back to rate shopping: none of its targets was offered');
});

it('summarizes rule-added special services cleanly on single and multi-action rules', function (): void {
    $specialOnly = new RuleTraceEntry(
        ruleId: 10,
        ruleName: 'High-Value Orders',
        group: ShippingRuleGroup::Guardrail,
        outcome: RuleConditionOutcome::Matched,
        addedSpecialServices: ['Signature Required', 'Declared Value'],
    );

    $combined = (new RuleTraceEntry(
        ruleId: 11,
        ruleName: 'High-Value Guardrail',
        group: ShippingRuleGroup::Guardrail,
        outcome: RuleConditionOutcome::Matched,
        addedSpecialServices: ['Signature Required'],
    ))->withGuardrailCounts(
        heldForPerson: false,
        removedOffers: null,
        automationBlockedOffers: 1,
        priceLimitOffers: null,
    );

    expect($specialOnly->summary())->toBe('added Signature Required, Declared Value')
        ->and($specialOnly->isWorthNaming())->toBeTrue()
        ->and($combined->summary())->toBe('kept 1 offer from automatic purchase; added Signature Required');
});
