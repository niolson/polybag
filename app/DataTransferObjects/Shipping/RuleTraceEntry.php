<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PreferFallback;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Enums\ShippingRuleGroup;

/**
 * One shipping rule in scope, and what it did to one Package
 * (shipping-rules-redesign PRD decision 3).
 *
 * The deciding condition is the first that didn't match (under `all`), or the
 * first that couldn't be checked. A rule with an unreadable action records
 * `unreadableAction: true` and `unreadableActionType`. A Guardrail rule with
 * multiple actions can record multiple effects (`heldForPerson`, removed
 * offers, automation-blocked offers, price-capped offers).
 */
readonly class RuleTraceEntry
{
    /**
     * @param  list<string>  $actionTypes  Handler keys on the rule (for decision logs)
     * @param  list<string>  $actionLabels  Human labels of actions on the rule
     * @param  list<string>  $addedSpecialServices  Special service names added by this rule
     */
    public function __construct(
        public int $ruleId,
        public string $ruleName,
        public ShippingRuleGroup $group,
        public RuleConditionOutcome $outcome,
        public array $actionTypes = [],
        public array $actionLabels = [],
        public ?string $conditionType = null,
        public ?string $conditionLabel = null,
        public ?string $unreadableActionType = null,
        public bool $unreadableAction = false,
        public ?RuleTraceEffect $effect = null,
        public ?int $offerCount = null,
        public ?PreferFallback $fallback = null,
        public ?float $priceLimit = null,
        public bool $heldForPerson = false,
        public ?int $removedOfferCount = null,
        public ?int $automationBlockedOfferCount = null,
        public ?int $priceLimitOfferCount = null,
        public array $addedSpecialServices = [],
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
     * be checked, and isn't an exclusion/price-limit guardrail that matched 0
     * offers.
     */
    public function isWorthNaming(): bool
    {
        if (! $this->applies()) {
            return false;
        }

        if ($this->outcome === RuleConditionOutcome::Unreadable || $this->heldForPerson || $this->addedSpecialServices !== []) {
            return true;
        }

        if (in_array($this->effect, [RuleTraceEffect::RemovedOffers, RuleTraceEffect::WithheldOffers], true)) {
            $totalOffers = ($this->removedOfferCount ?? 0)
                + ($this->automationBlockedOfferCount ?? 0)
                + ($this->priceLimitOfferCount ?? 0);

            if ($this->removedOfferCount !== null || $this->automationBlockedOfferCount !== null || $this->priceLimitOfferCount !== null) {
                return $totalOffers > 0;
            }

            return ($this->offerCount ?? 0) > 0;
        }

        return true;
    }

    public function withEffect(RuleTraceEffect $effect, ?int $offerCount = null, ?PreferFallback $fallback = null): self
    {
        return $this->copy([
            'effect' => $effect,
            'offerCount' => $offerCount,
            'fallback' => $fallback,
            'heldForPerson' => $this->heldForPerson || $effect === RuleTraceEffect::HeldForPerson,
        ]);
    }

    /**
     * Record guardrail offer counts for a matched Guardrail rule (supporting
     * single-action and multi-action rules).
     */
    public function withGuardrailCounts(
        bool $heldForPerson,
        ?int $removedOffers,
        ?int $automationBlockedOffers,
        ?int $priceLimitOffers,
        ?float $priceLimit = null,
    ): self {
        $totalWithheld = ($automationBlockedOffers ?? 0) + ($priceLimitOffers ?? 0);

        $effect = match (true) {
            $heldForPerson => RuleTraceEffect::HeldForPerson,
            $removedOffers !== null && $removedOffers > 0 => RuleTraceEffect::RemovedOffers,
            $automationBlockedOffers !== null || $priceLimitOffers !== null => RuleTraceEffect::WithheldOffers,
            $removedOffers !== null => RuleTraceEffect::RemovedOffers,
            default => $this->effect,
        };

        $offerCount = match ($effect) {
            RuleTraceEffect::RemovedOffers => $removedOffers ?? 0,
            RuleTraceEffect::WithheldOffers => $totalWithheld,
            default => $this->offerCount,
        };

        return $this->copy([
            'effect' => $effect,
            'offerCount' => $offerCount,
            'heldForPerson' => $heldForPerson,
            'removedOfferCount' => $removedOffers,
            'automationBlockedOfferCount' => $automationBlockedOffers,
            'priceLimitOfferCount' => $priceLimitOffers,
            'priceLimit' => $priceLimit ?? $this->priceLimit,
        ]);
    }

    public function addingPriceLimitedBlindOffers(int $count): self
    {
        if ($count <= 0) {
            return $this;
        }

        $nextPriceLimitCount = ($this->priceLimitOfferCount ?? 0) + $count;
        $nextOfferCount = ($this->offerCount ?? 0) + $count;

        return $this->copy([
            'effect' => $this->heldForPerson ? RuleTraceEffect::HeldForPerson : ($this->effect ?? RuleTraceEffect::WithheldOffers),
            'offerCount' => $this->effect === RuleTraceEffect::RemovedOffers ? $this->offerCount : $nextOfferCount,
            'priceLimitOfferCount' => $nextPriceLimitCount,
        ]);
    }

    /**
     * What happened, as it follows the rule's name: "hid 2 offers from
     * packers and automation", "held the shipment for a person", "kept 1 offer
     * over $40.00 from automatic purchase".
     */
    public function summary(): string
    {
        if ($this->outcome === RuleConditionOutcome::Unreadable) {
            if ($this->unreadableAction) {
                return "has an action that can't be checked";
            }

            return $this->conditionLabel === null
                ? "has a condition that can't be checked"
                : "has a condition that can't be checked ({$this->conditionLabel})";
        }

        if ($this->outcome === RuleConditionOutcome::NotMatched) {
            return $this->conditionLabel === null
                ? "didn't match"
                : "didn't match ({$this->conditionLabel})";
        }

        $guardrailParts = $this->guardrailSummaryParts();

        if ($guardrailParts !== []) {
            return implode('; ', $guardrailParts);
        }

        return match ($this->effect) {
            null => 'matched',
            RuleTraceEffect::HeldForPerson => $this->fallback === null
                ? 'held the shipment for a person'
                : 'held for a person: '.$this->fallback->reason(),
            RuleTraceEffect::RemovedOffers => 'hid '.$this->offers($this->offerCount ?? 0).' from packers and automation',
            RuleTraceEffect::WithheldOffers => $this->priceLimit === null
                ? 'kept '.$this->offers($this->offerCount ?? 0).' from automatic purchase'
                : 'kept '.$this->offers($this->offerCount ?? 0).' over $'.number_format($this->priceLimit, 2).' from automatic purchase',
            RuleTraceEffect::Preferred => 'picked its target',
            RuleTraceEffect::Passed => 'passed to the next routing rule: '.($this->fallback?->reason() ?? 'nothing it names could be bought'),
            RuleTraceEffect::FellBack => 'fell back to rate shopping: '.($this->fallback?->reason() ?? 'nothing it names could be bought'),
            RuleTraceEffect::DoesNothingOnMethod => 'does nothing on this method',
            RuleTraceEffect::Outranked => 'outranked by a routing rule earlier in the order',
            RuleTraceEffect::Compared => 'let its services compete in rate shopping',
            RuleTraceEffect::ComparedBought => 'let the service automation bought compete in rate shopping',
        };
    }

    /**
     * @return list<string>
     */
    private function guardrailSummaryParts(): array
    {
        $hasDetailedCounts = $this->heldForPerson
            || $this->removedOfferCount !== null
            || $this->automationBlockedOfferCount !== null
            || $this->priceLimitOfferCount !== null
            || $this->addedSpecialServices !== [];

        if (! $hasDetailedCounts) {
            return [];
        }

        $parts = [];

        if ($this->heldForPerson) {
            $parts[] = $this->fallback === null
                ? 'held the shipment for a person'
                : 'held for a person: '.$this->fallback->reason();
        }

        if ($this->removedOfferCount !== null && ($this->removedOfferCount > 0 || (! $this->heldForPerson && $this->addedSpecialServices === [] && ($this->automationBlockedOfferCount ?? 0) === 0 && ($this->priceLimitOfferCount ?? 0) === 0))) {
            $parts[] = 'hid '.$this->offers($this->removedOfferCount).' from packers and automation';
        }

        if ($this->automationBlockedOfferCount !== null && ($this->automationBlockedOfferCount > 0 || ($parts === [] && $this->addedSpecialServices === [] && ($this->priceLimitOfferCount ?? 0) === 0))) {
            $parts[] = 'kept '.$this->offers($this->automationBlockedOfferCount).' from automatic purchase';
        }

        if ($this->priceLimitOfferCount !== null && ($this->priceLimitOfferCount > 0 || ($parts === [] && $this->addedSpecialServices === []))) {
            $over = $this->priceLimit !== null ? ' over $'.number_format($this->priceLimit, 2) : '';
            $parts[] = 'kept '.$this->offers($this->priceLimitOfferCount)."{$over} from automatic purchase";
        }

        if ($this->addedSpecialServices !== []) {
            $parts[] = 'added '.implode(', ', $this->addedSpecialServices);
        }

        return $parts;
    }

    private function offers(int $count): string
    {
        return $count === 1 ? '1 offer' : "{$count} offers";
    }

    /**
     * For the Ship page's panel.
     *
     * @return array{ruleId: int, ruleName: string, group: string, action: string, outcome: string, conditionLabel: ?string, summary: string}
     */
    public function toArray(): array
    {
        return [
            'ruleId' => $this->ruleId,
            'ruleName' => $this->ruleName,
            'group' => $this->group->value,
            'action' => $this->actionLabels === [] ? $this->group->getLabel() : implode(', ', $this->actionLabels),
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
     * @return array{shipping_rule_id: int, name: string, group: string, actions: list<string>, outcome: string, condition_type: ?string, action_type: ?string, effect: ?string, offer_count: ?int, fallback: ?string}
     */
    public function toLogContext(): array
    {
        return [
            'shipping_rule_id' => $this->ruleId,
            'name' => $this->ruleName,
            'group' => $this->group->value,
            'actions' => $this->actionTypes,
            'outcome' => $this->toArray()['outcome'],
            'condition_type' => $this->conditionType,
            'action_type' => $this->unreadableActionType,
            'effect' => $this->effect?->value,
            'offer_count' => $this->offerCount,
            'fallback' => $this->fallback?->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function copy(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
