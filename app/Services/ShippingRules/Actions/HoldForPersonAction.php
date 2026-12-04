<?php

namespace App\Services\ShippingRules\Actions;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\ShippingRuleGroup;
use App\Models\ShippingRuleAction;

class HoldForPersonAction implements ShippingRuleActionHandler
{
    public const KEY = 'hold_for_person';

    public function key(): string
    {
        return self::KEY;
    }

    public function group(): ShippingRuleGroup
    {
        return ShippingRuleGroup::Guardrail;
    }

    public function label(): string
    {
        return 'Hold for a person';
    }

    public function description(): string
    {
        return 'Automation buys nothing for matching packages. A person ships them from the Ship page.';
    }

    public function formSchema(): array
    {
        return [];
    }

    public function validate(array $config, array $targets): ?string
    {
        $hasTargets = ! empty($targets['carrier_service_ids'])
            || ! empty($targets['carrier_ids'])
            || ! empty($targets['special_service_ids']);

        if ($hasTargets) {
            return 'Hold for a person does not take any targets.';
        }

        return null;
    }

    public function phrase(ShippingRuleAction $action): string
    {
        return 'hold for a person';
    }
}
