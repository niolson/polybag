<?php

use App\DataTransferObjects\Shipping\RuleTrace;
use App\DataTransferObjects\Shipping\RuleTraceEntry;
use App\Enums\PreferFallback;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Enums\ShippingRuleAction;

/**
 * The trace's short form, which decline reasons carry (shipping-rules PRD
 * decision 10).
 */
function traceEntry(string $name, ShippingRuleAction $action, RuleConditionOutcome $outcome = RuleConditionOutcome::Matched, ?string $conditionLabel = null): RuleTraceEntry
{
    return new RuleTraceEntry(
        ruleId: crc32($name),
        ruleName: $name,
        action: $action,
        outcome: $outcome,
        conditionLabel: $conditionLabel,
    );
}

it('names every rule that matched or could not be checked, in order, and leaves out the rest', function (): void {
    $trace = new RuleTrace([
        traceEntry('Heavy', ShippingRuleAction::DontBuyAutomatically, RuleConditionOutcome::NotMatched, 'Package Weight'),
        traceEntry('No OnTrac', ShippingRuleAction::NeverUse)->withEffect(RuleTraceEffect::RemovedOffers, 1),
        traceEntry('Hawaii Priority', ShippingRuleAction::TryFirst)->withEffect(RuleTraceEffect::FellBack, fallback: PreferFallback::NotOffered),
        traceEntry('Hold oversize', ShippingRuleAction::HoldForPerson, RuleConditionOutcome::Unreadable),
    ]);

    expect($trace->shortForm())->toBe(
        'Rules: “No OnTrac” hid 1 offer from packers and automation; “Hawaii Priority” fell back to rate shopping: none of its targets was offered; '
        ."“Hold oversize” has a condition that can't be checked.",
    );
});

it('leaves out an exclusion that matched no offer, since it stood in nobody\'s way', function (): void {
    $trace = new RuleTrace([
        traceEntry('Over $40', ShippingRuleAction::DontBuyAutomatically)->withEffect(RuleTraceEffect::WithheldOffers, 0),
    ]);

    expect($trace->shortForm())->toBeNull()
        // The panel still shows it.
        ->and($trace->toArray()[0]['summary'])->toBe('kept 0 offers from automatic purchase');
});

it('has no short form when no rule applied', function (): void {
    expect((new RuleTrace)->shortForm())->toBeNull()
        ->and((new RuleTrace([traceEntry('Heavy', ShippingRuleAction::TryFirst, RuleConditionOutcome::NotMatched)]))->shortForm())->toBeNull();
});
