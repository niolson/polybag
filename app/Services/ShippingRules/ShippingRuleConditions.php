<?php

namespace App\Services\ShippingRules;

use App\Contracts\ShippingRuleCondition;
use App\Services\ShippingRules\Conditions\AddressTypeCondition;
use App\Services\ShippingRules\Conditions\AmazonProgramCondition;
use App\Services\ShippingRules\Conditions\ChannelCondition;
use App\Services\ShippingRules\Conditions\DestinationStateCondition;
use App\Services\ShippingRules\Conditions\DestinationZoneCondition;
use App\Services\ShippingRules\Conditions\ItemCountCondition;
use App\Services\ShippingRules\Conditions\OrderValueCondition;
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
        OrderValueCondition::class,
        ItemCountCondition::class,
        DestinationZoneCondition::class,
        DestinationStateCondition::class,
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
