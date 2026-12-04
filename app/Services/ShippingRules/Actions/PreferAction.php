<?php

namespace App\Services\ShippingRules\Actions;

class PreferAction extends RoutingChoiceAction
{
    public const KEY = 'prefer';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Prefer';
    }

    public function description(): string
    {
        return "Buy the cheapest on-time offer among these services (or Shopify's automatic choice). Falls through to the next matching routing rule or rate shopping when none qualifies.";
    }

    protected function phraseVerb(): string
    {
        return 'prefer';
    }
}
