<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PreferFallback;
use App\Enums\RuleConditionOutcome;
use App\Enums\RuleTraceEffect;
use App\Services\InactiveCatalog;
use App\Services\RuleEvaluator;
use Illuminate\Support\Collection;

/**
 * Why the shipping rules did what they did to one Package
 * (shipping-rules-redesign PRD decision 3): every rule in scope with whether
 * it matched and its effect.
 *
 * {@see RuleEvaluator} records the initial outcomes; offer counts and routing
 * effects are filled in where rates are known. Nothing here costs a query.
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
     * Mark every matching Hold for a person rule as holding the shipment
     * (used on unattended paths where holds decline before quoting).
     */
    public function markingHolds(ShippingRulePlan $plan): self
    {
        $holdingRuleIds = array_fill_keys(
            array_map(fn (RuleExclusion $hold): int => $hold->ruleId, $plan->holds),
            true,
        );

        if ($holdingRuleIds === []) {
            return $this;
        }

        return $this->mapping(fn (RuleTraceEntry $entry): RuleTraceEntry => isset($holdingRuleIds[$entry->ruleId]) && $entry->outcome === RuleConditionOutcome::Matched
            ? $entry->withEffect(RuleTraceEffect::HeldForPerson)
            : $entry);
    }

    /**
     * Each matching Guardrail rule's count of the offers it removed or
     * withheld. Supports multi-action rules (e.g., a single rule combining
     * Price limit + Block + Hold).
     *
     * @param  Collection<int, RateResponse>  $quoted  Every rate quoted, before hard blocks
     * @param  Collection<int, BlindPurchaseOffer>  $blindOffers  Every blind purchase advertised, before hard blocks
     */
    public function countingOffers(ShippingRulePlan $plan, Collection $quoted, Collection $blindOffers, InactiveCatalog $inactive): self
    {
        $holdsByRule = collect($plan->holds)->groupBy('ruleId');
        $hardBlocksByRule = collect($plan->hardBlocks)->groupBy('ruleId');
        $autoBlocksByRule = collect($plan->automationBlocks)->groupBy('ruleId');
        $priceLimitsByRule = collect($plan->priceLimits)->groupBy('ruleId');

        $offeredRates = $quoted->reject(fn (RateResponse $rate): bool => $plan->excludes($rate) || $inactive->includes($rate));
        $offeredBlindOffers = $blindOffers->reject(fn (BlindPurchaseOffer $offer): bool => $plan->excludesBlindOffer($offer));

        /**
         * Count distinct offers matched by any exclusion in a rule's action list.
         *
         * @param  Collection<int, RuleExclusion>  $exclusions
         */
        $countMatching = fn (Collection $exclusions, Collection $rates, Collection $blind): int => $rates
            ->filter(fn (RateResponse $rate): bool => $exclusions->contains(fn (RuleExclusion $ex): bool => $ex->matchesRate($rate)))
            ->count()
            + $blind
                ->filter(fn (BlindPurchaseOffer $offer): bool => $exclusions->contains(fn (RuleExclusion $ex): bool => $ex->matchesBlindOffer($offer)))
                ->count();

        return $this->mapping(function (RuleTraceEntry $entry) use ($holdsByRule, $hardBlocksByRule, $autoBlocksByRule, $priceLimitsByRule, $quoted, $blindOffers, $offeredRates, $offeredBlindOffers, $countMatching): RuleTraceEntry {
            if ($entry->outcome !== RuleConditionOutcome::Matched) {
                return $entry;
            }

            $held = $holdsByRule->has($entry->ruleId);
            $hardBlocks = $hardBlocksByRule->get($entry->ruleId);
            $autoBlocks = $autoBlocksByRule->get($entry->ruleId);
            $priceLimits = $priceLimitsByRule->get($entry->ruleId);

            if (! $held && $hardBlocks === null && $autoBlocks === null && $priceLimits === null) {
                return $entry;
            }

            $removedCount = $hardBlocks === null ? null : $countMatching($hardBlocks, $quoted, $blindOffers);
            $autoBlockedCount = $autoBlocks === null ? null : $countMatching($autoBlocks, $offeredRates, $offeredBlindOffers);
            // Price limits count quoted rates here; blind purchases that automation
            // would actually have bought are added via withholdingBlindOffers().
            $priceLimitCount = $priceLimits === null ? null : $countMatching($priceLimits, $offeredRates, collect());
            $priceLimitAmount = $priceLimits?->first()?->priceLimit;

            return $entry->withGuardrailCounts(
                heldForPerson: $held,
                removedOffers: $removedCount,
                automationBlockedOffers: $autoBlockedCount,
                priceLimitOffers: $priceLimitCount,
                priceLimit: $priceLimitAmount,
            );
        });
    }

    /**
     * Record the effect of one Prefer or Require Service Routing rule.
     */
    public function routing(int $ruleId, RuleTraceEffect $effect, ?PreferFallback $fallback = null): self
    {
        return $this->mapping(fn (RuleTraceEntry $entry): RuleTraceEntry => $entry->ruleId === $ruleId && $entry->outcome === RuleConditionOutcome::Matched
            ? $entry->withEffect($effect, fallback: $fallback)
            : $entry);
    }

    /**
     * Record the effect of one Also rate-shop Service Routing rule.
     */
    public function comparing(int $ruleId, RuleTraceEffect $effect): self
    {
        return $this->mapping(fn (RuleTraceEntry $entry): RuleTraceEntry => $entry->ruleId === $ruleId && $entry->outcome === RuleConditionOutcome::Matched
            ? $entry->withEffect($effect)
            : $entry);
    }

    /**
     * Adds to a price limit rule's count the blind purchases it withheld that
     * automation would otherwise have bought.
     *
     * @param  array<int, int>  $countsByRuleId
     */
    public function withholdingBlindOffers(array $countsByRuleId): self
    {
        if ($countsByRuleId === []) {
            return $this;
        }

        return $this->mapping(fn (RuleTraceEntry $entry): RuleTraceEntry => isset($countsByRuleId[$entry->ruleId])
            ? $entry->addingPriceLimitedBlindOffers($countsByRuleId[$entry->ruleId])
            : $entry);
    }

    /**
     * One sentence naming each rule that matched or couldn't be checked, for a
     * decline reason, leaving out an exclusion that matched no offer. Null
     * when there is none to name.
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
     * @return list<array{ruleId: int, ruleName: string, group: string, action: string, outcome: string, conditionLabel: ?string, summary: string}>
     */
    public function toArray(): array
    {
        return array_map(fn (RuleTraceEntry $entry): array => $entry->toArray(), $this->entries);
    }

    /**
     * @return list<array{shipping_rule_id: int, name: string, group: string, actions: list<string>, outcome: string, condition_type: ?string, action_type: ?string, effect: ?string, offer_count: ?int, fallback: ?string}>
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
