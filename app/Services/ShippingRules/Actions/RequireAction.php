<?php

namespace App\Services\ShippingRules\Actions;

class RequireAction extends RoutingChoiceAction
{
    public const KEY = 'require';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Require';
    }

    public function description(): string
    {
        return "Buy the cheapest on-time offer among these services (or Shopify's automatic choice). Holds the package for a person if none qualifies — never falls through.";
    }

    protected function phraseVerb(): string
    {
        return 'require';
    }
}
