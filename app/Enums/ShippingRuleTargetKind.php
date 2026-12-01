<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a Don't auto-buy rule withholds from automation. Every other action
 * names services and carriers.
 */
enum ShippingRuleTargetKind: string implements HasLabel
{
    case Services = 'services';

    /**
     * Rates over the rule's `price_limit`, in USD, and every blind purchase,
     * which has no price to compare (shipping-rules PRD decision 4).
     */
    case Price = 'price';

    /** Every offer: how "hold for a person" is written. */
    case Everything = 'everything';

    public function getLabel(): string
    {
        return match ($this) {
            self::Services => 'Services or carriers',
            self::Price => 'Rates over a price',
            self::Everything => 'Everything',
        };
    }
}
