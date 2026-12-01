<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a Don't auto-buy rule withholds from automation. Every other action
 * names services and carriers. `shipping-rules/05` adds rates over a price.
 */
enum ShippingRuleTargetKind: string implements HasLabel
{
    case Services = 'services';

    /** Every offer: how "hold for a person" is written. */
    case Everything = 'everything';

    public function getLabel(): string
    {
        return match ($this) {
            self::Services => 'Services or carriers',
            self::Everything => 'Everything',
        };
    }
}
