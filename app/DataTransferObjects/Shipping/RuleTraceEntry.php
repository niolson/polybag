<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PreferFallback;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Enums\ShippingRuleAction;

/**
 * One shipping rule in scope, and what it did to one Package
 * (shipping-rules PRD decision 10).
 *
 * The deciding condition is the first that didn't match, or the one that
 * couldn't be checked. A rule that matched has none: every condition decided
 * it. The effect of a rule that applies is filled in as the selection learns
 * it, so it is null until then, and stays null when automation declined
 * before quoting.
 */
readonly class RuleTraceEntry
{
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ShippingRuleAction $action,
        public RuleConditionOutcome $outcome,
        public ?string $conditionType = null,
        public ?string $conditionLabel = null,
        public ?RuleTraceEffect $effect = null,
        public ?int $offerCount = null,
        public ?PreferFallback $fallback = null,
        public ?float $priceLimit = null,
    ) {}

    /**
     * Whether the rule matched or couldn't be checked: either way, it is part
     * of the decision.
     */
    public function applies(): bool
    {
        return $this->outcome !== RuleConditionOutcome::NotMatched;
    }

    /**
     * Whether it is worth naming in a decline reason: it matched or couldn't
     * be checked, and it isn't an exclusion that matched no offer. Naming
     * one that removed nothing would send a reader to a rule that didn't
     * stand in the way. So would an Also compare rule that let nothing
     * compete, because an exclusion or a hold beat it.
     */
    public function isWorthNaming(): bool
    {
        return $this->applies()
            && ! (in_array($this->effect, [RuleTraceEffect::RemovedOffers, RuleTraceEffect::WithheldOffers], true) && $this->offerCount === 0)
            && ! ($this->action === ShippingRuleAction::AlsoCompare && $this->outcome === RuleConditionOutcome::Matched && $this->effect === null);
    }

    public function withEffect(RuleTraceEffect $effect, ?int $offerCount = null, ?PreferFallback $fallback = null): self
    {
        return new self(
            ruleId: $this->ruleId,
            ruleName: $this->ruleName,
            action: $this->action,
            outcome: $this->outcome,
            conditionType: $this->conditionType,
            conditionLabel: $this->conditionLabel,
            effect: $effect,
            offerCount: $offerCount,
            fallback: $fallback,
            priceLimit: $this->priceLimit,
        );
    }

    /**
     * What happened, as it follows the rule's name: "hid 2 offers from
     * packers and automation", "held the shipment for a person", "fell back
     * to rate shopping: none of its targets was offered", "let its services
     * compete in rate shopping".
     */
    public function summary(): string
    {
        if ($this->outcome === RuleConditionOutcome::Unreadable) {
            return $this->conditionLabel === null
                ? "has a condition that can't be checked"
                : "has a condition that can't be checked ({$this->conditionLabel})";
        }

        if ($this->outcome === RuleConditionOutcome::NotMatched) {
            return $this->conditionLabel === null
                ? "didn't match"
                : "didn't match ({$this->conditionLabel})";
        }

        return match ($this->effect) {
            null => 'matched',
            RuleTraceEffect::RemovedOffers => 'hid '.$this->offers().' from packers and automation',
            RuleTraceEffect::WithheldOffers => match (true) {
                $this->action === ShippingRuleAction::HoldForPerson => 'held the shipment for a person',
                $this->priceLimit === null => 'kept '.$this->offers().' from automatic purchase',
                default => 'kept '.$this->offers().' over $'.number_format($this->priceLimit, 2).' from automatic purchase',
            },
            RuleTraceEffect::Preferred => 'picked its target',
            RuleTraceEffect::FellBack => 'fell back to rate shopping: '.($this->fallback?->reason() ?? 'nothing it names could be bought'),
            RuleTraceEffect::DoesNothingOnMethod => 'does nothing on this method',
            RuleTraceEffect::Outranked => 'outranked by a Try first rule earlier in the order',
            RuleTraceEffect::Compared => 'let its services compete in rate shopping',
            RuleTraceEffect::ComparedBought => 'let the service automation bought compete in rate shopping',
        };
    }

    private function offers(): string
    {
        $count = $this->offerCount ?? 0;

        return $count === 1 ? '1 offer' : "{$count} offers";
    }

    /**
     * For the Ship page's panel.
     *
     * @return array{ruleId: int, ruleName: string, action: string, outcome: string, conditionLabel: ?string, summary: string}
     */
    public function toArray(): array
    {
        return [
            'ruleId' => $this->ruleId,
            'ruleName' => $this->ruleName,
            'action' => $this->action->getLabel(),
            'outcome' => match ($this->outcome) {
                RuleConditionOutcome::Matched => 'matched',
                RuleConditionOutcome::NotMatched => 'not_matched',
                RuleConditionOutcome::Unreadable => 'unreadable',
            },
            'conditionLabel' => $this->conditionLabel,
            'summary' => $this->summary(),
        ];
    }

    /**
     * Rule identity and outcome only: no address, postal code, order value or
     * item data reaches the log through a trace.
     *
     * @return array{shipping_rule_id: int, name: string, action: string, outcome: string, condition_type: ?string, effect: ?string, offer_count: ?int, fallback: ?string}
     */
    public function toLogContext(): array
    {
        return [
            'shipping_rule_id' => $this->ruleId,
            'name' => $this->ruleName,
            'action' => $this->action->value,
            'outcome' => $this->toArray()['outcome'],
            'condition_type' => $this->conditionType,
            'effect' => $this->effect?->value,
            'offer_count' => $this->offerCount,
            'fallback' => $this->fallback?->value,
        ];
    }
}
