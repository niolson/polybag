<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PreferFallback;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Enums\ShippingRuleAction;
use App\Services\InactiveCatalog;
use App\Services\RuleEvaluator;
use Illuminate\Support\Collection;

/**
 * Why the shipping rules did what they did to one Package
 * (shipping-rules PRD decision 10): every rule in scope, in priority order,
 * with whether it matched and its effect.
 *
 * {@see RuleEvaluator} records the outcomes; the effects are
 * filled in by the selection, which is where rates are known. Nothing here
 * costs a query.
 */
readonly class RuleTrace
{
    /**
     * @param  list<RuleTraceEntry>  $entries
     */
    public function __construct(
        public array $entries = [],
    ) {}

    /**
     * Each matching Never use, Don't buy automatically and Hold for a person
     * rule's count of the offers it matched. Never use counts every quoted
     * offer it matches. The others count only what Never use left and is not
     * deactivated, as the selection withholds it. All count blind purchases,
     * except a price limit: it matches blind purchases, having no price to
     * compare, so it counts only those automation would have bought
     * ({@see withholdingBlindOffers()}), never one it merely could have.
     *
     * @param  Collection<int, RateResponse>  $quoted  Every rate quoted, before Never use
     * @param  Collection<int, BlindPurchaseOffer>  $blindOffers  Every blind purchase advertised, before Never use
     */
    public function countingOffers(RuleEvaluationResult $rules, Collection $quoted, Collection $blindOffers, InactiveCatalog $inactive): self
    {
        $exclusions = collect($rules->exclusions)->keyBy('ruleId');
        $automationExclusions = collect($rules->automationExclusions)->keyBy('ruleId');
        $offeredRates = $quoted->reject(fn (RateResponse $rate): bool => $rules->excludes($rate) || $inactive->includes($rate));
        $offeredBlindOffers = $blindOffers->reject(fn (BlindPurchaseOffer $offer): bool => $rules->excludesBlindOffer($offer));

        $count = fn (RuleExclusion $rule, Collection $rates, Collection $blind): int => $rates->filter(fn (RateResponse $rate): bool => $rule->matchesRate($rate))->count()
            + $blind->filter(fn (BlindPurchaseOffer $offer): bool => $rule->matchesBlindOffer($offer))->count();

        return $this->mapping(function (RuleTraceEntry $entry) use ($exclusions, $automationExclusions, $quoted, $blindOffers, $offeredRates, $offeredBlindOffers, $count): RuleTraceEntry {
            if ($entry->outcome !== RuleConditionOutcome::Matched) {
                return $entry;
            }

            if ($entry->action === ShippingRuleAction::NeverUse && ($rule = $exclusions->get($entry->ruleId)) !== null) {
                return $entry->withEffect(RuleTraceEffect::RemovedOffers, $count($rule, $quoted, $blindOffers));
            }

            if ($entry->action !== ShippingRuleAction::NeverUse && ($rule = $automationExclusions->get($entry->ruleId)) !== null) {
                return $entry->withEffect(RuleTraceEffect::WithheldOffers, $count($rule, $offeredRates, $rule->setsPriceLimit() ? collect() : $offeredBlindOffers));
            }

            return $entry;
        });
    }

    /**
     * Adds to a price limit's count the blind purchases it withheld that
     * automation would otherwise have bought.
     *
     * @param  array<int, int>  $countsByRuleId
     */
    public function withholdingBlindOffers(array $countsByRuleId): self
    {
        if ($countsByRuleId === []) {
            return $this;
        }

        return $this->mapping(fn (RuleTraceEntry $entry): RuleTraceEntry => isset($countsByRuleId[$entry->ruleId]) && $entry->action === ShippingRuleAction::DontBuyAutomatically
            ? $entry->withEffect(RuleTraceEffect::WithheldOffers, ($entry->offerCount ?? 0) + $countsByRuleId[$entry->ruleId])
            : $entry);
    }

    /**
     * The deciding Try first rule's effect, once the selection knows it.
     */
    public function preferring(int $ruleId, RuleTraceEffect $effect, ?PreferFallback $fallback = null): self
    {
        return $this->mapping(fn (RuleTraceEntry $entry): RuleTraceEntry => $entry->ruleId === $ruleId && $entry->action === ShippingRuleAction::TryFirst
            ? $entry->withEffect($effect, fallback: $fallback)
            : $entry);
    }

    /**
     * An Also compare rule's effect, once rate shopping has run
     * (`shipping-rules/09` decision 6).
     */
    public function comparing(int $ruleId, RuleTraceEffect $effect): self
    {
        return $this->mapping(fn (RuleTraceEntry $entry): RuleTraceEntry => $entry->ruleId === $ruleId && $entry->action === ShippingRuleAction::AlsoCompare
            ? $entry->withEffect($effect)
            : $entry);
    }

    /**
     * One sentence naming each rule that matched or couldn't be checked, for a
     * decline reason, leaving out an exclusion that matched no offer. Null
     * when there is none to name.
     *
     * "Rules: “Over $40” kept 2 offers over $40.00 from automatic purchase;
     * “Hawaii Priority” fell back to rate shopping: none of its targets was offered."
     */
    public function shortForm(): ?string
    {
        $applying = array_values(array_filter($this->entries, fn (RuleTraceEntry $entry): bool => $entry->isWorthNaming()));

        if ($applying === []) {
            return null;
        }

        return 'Rules: '.implode('; ', array_map(
            fn (RuleTraceEntry $entry): string => "“{$entry->ruleName}” {$entry->summary()}",
            $applying,
        )).'.';
    }

    /**
     * @return list<array{ruleId: int, ruleName: string, action: string, outcome: string, conditionLabel: ?string, summary: string}>
     */
    public function toArray(): array
    {
        return array_map(fn (RuleTraceEntry $entry): array => $entry->toArray(), $this->entries);
    }

    /**
     * @return list<array{shipping_rule_id: int, name: string, action: string, outcome: string, condition_type: ?string, effect: ?string, offer_count: ?int, fallback: ?string}>
     */
    public function toLogContext(): array
    {
        return array_map(fn (RuleTraceEntry $entry): array => $entry->toLogContext(), $this->entries);
    }

    /**
     * @param  \Closure(RuleTraceEntry): RuleTraceEntry  $map
     */
    private function mapping(\Closure $map): self
    {
        return new self(array_map($map, $this->entries));
    }
}
