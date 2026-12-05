<?php

namespace App\Services\ShippingRules;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\ShippingRuleGroup;
use App\Services\ShippingRules\Actions\AddSpecialServiceAction;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\BlockAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RequireAction;

/**
 * Registry of every shipping-rule action handler (shipping-rules-redesign PRD
 * decision 3). A stored `shipping_rule_actions.type` not registered here is
 * treated as unreadable and fails safe.
 */
class ShippingRuleActions
{
    public const UNREADABLE_PHRASE = 'perform an unreadable action';

    /**
     * @var list<class-string<ShippingRuleActionHandler>>
     */
    private const ACTIONS = [
        HoldForPersonAction::class,
        PriceLimitAction::class,
        BlockAction::class,
        AddSpecialServiceAction::class,
        PreferAction::class,
        RequireAction::class,
        AlsoRateShopAction::class,
    ];

    /**
     * @var array<string, ShippingRuleActionHandler>|null
     */
    private ?array $byKey = null;

    /**
     * @return list<ShippingRuleActionHandler>
     */
    public function all(): array
    {
        return array_values($this->byKey());
    }

    /**
     * @return list<ShippingRuleActionHandler>
     */
    public function forGroup(ShippingRuleGroup $group): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (ShippingRuleActionHandler $handler): bool => $handler->group() === $group,
        ));
    }

    /**
     * @return array<string, string>
     */
    public function optionsForGroup(ShippingRuleGroup $group): array
    {
        $options = [];

        foreach ($this->forGroup($group) as $handler) {
            $options[$handler->key()] = $handler->label();
        }

        return $options;
    }

    public function find(string $key): ?ShippingRuleActionHandler
    {
        return $this->byKey()[$key] ?? null;
    }

    /**
     * @return array<string, ShippingRuleActionHandler>
     */
    private function byKey(): array
    {
        if ($this->byKey !== null) {
            return $this->byKey;
        }

        $this->byKey = [];

        foreach (self::ACTIONS as $class) {
            $handler = app($class);
            $this->byKey[$handler->key()] = $handler;
        }

        return $this->byKey;
    }
}
