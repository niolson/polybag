<?php

namespace App\Services\ShippingRules;

use App\Contracts\ShippingRuleCondition;
use App\Models\ShippingRule;
use App\Services\ShippingRules\Conditions\AddressTypeCondition;
use App\Services\ShippingRules\Conditions\AmazonProgramCondition;
use App\Services\ShippingRules\Conditions\ChannelCondition;
use App\Services\ShippingRules\Conditions\DestinationCondition;
use App\Services\ShippingRules\Conditions\DimExcessCondition;
use App\Services\ShippingRules\Conditions\EffectiveWeightCondition;
use App\Services\ShippingRules\Conditions\ItemCountCondition;
use App\Services\ShippingRules\Conditions\OrderValueCondition;
use App\Services\ShippingRules\Conditions\PostalCodeCondition;
use App\Services\ShippingRules\Conditions\WeightCondition;

/**
 * Every shipping-rule condition, in the order the form offers them
 * (shipping-rules PRD decision 8). A stored condition whose type is not
 * listed here is unreadable.
 */
class ShippingRuleConditions
{
    /**
     * @var list<class-string<ShippingRuleCondition>>
     */
    private const CONDITIONS = [
        WeightCondition::class,
        EffectiveWeightCondition::class,
        DimExcessCondition::class,
        OrderValueCondition::class,
        ItemCountCondition::class,
        DestinationCondition::class,
        PostalCodeCondition::class,
        ChannelCondition::class,
        AddressTypeCondition::class,
        AmazonProgramCondition::class,
    ];

    /**
     * @var array<string, ShippingRuleCondition>|null
     */
    private ?array $byKey = null;

    /**
     * @return list<ShippingRuleCondition>
     */
    public function all(): array
    {
        return array_values($this->byKey());
    }

    public function find(string $key): ?ShippingRuleCondition
    {
        return $this->byKey()[$key] ?? null;
    }

    /**
     * What a sentence says of a condition that can't be read.
     */
    public const UNREADABLE_CLAUSE = 'an unreadable condition applies';

    /**
     * Each condition as a clause of the rule's sentence, "an unreadable
     * condition applies" for one that can't be read. Null conditions are a
     * stored value that can't be read at all ({@see ShippingRule::conditionList()}).
     *
     * @param  list<mixed>|null  $conditions
     * @return list<string>
     */
    public function clauses(?array $conditions): array
    {
        if ($conditions === null) {
            return [self::UNREADABLE_CLAUSE];
        }

        return array_map(function (mixed $condition): string {
            $type = is_array($condition) && is_string($condition['type'] ?? null) ? $condition['type'] : null;
            $data = is_array($condition) && is_array($condition['data'] ?? []) ? ($condition['data'] ?? []) : null;

            return ($type !== null && $data !== null ? $this->find($type)?->clause($data) : null) ?? self::UNREADABLE_CLAUSE;
        }, $conditions);
    }

    /**
     * How a rule's conditions read in a list: "Weight >= 16lbs, Residential".
     * Null when there is nothing to say, including no conditions at all.
     *
     * @param  list<mixed>  $conditions
     */
    public function summarize(array $conditions): ?string
    {
        $parts = [];

        foreach ($conditions as $condition) {
            $type = is_array($condition) && is_string($condition['type'] ?? null) ? $condition['type'] : null;
            $data = is_array($condition) && is_array($condition['data'] ?? null) ? $condition['data'] : [];
            $summary = $type !== null ? $this->find($type)?->summarize($data) : null;

            if (filled($summary)) {
                $parts[] = $summary;
            }
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * @return array<string, ShippingRuleCondition>
     */
    private function byKey(): array
    {
        if ($this->byKey !== null) {
            return $this->byKey;
        }

        $this->byKey = [];

        foreach (self::CONDITIONS as $class) {
            $condition = app($class);
            $this->byKey[$condition->key()] = $condition;
        }

        return $this->byKey;
    }
}
