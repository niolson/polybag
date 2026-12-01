<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What a matching shipping rule does, applied in a fixed order: every Don't
 * offer, then every Don't auto-buy, then the highest-priority Prefer, then
 * rate shopping (shipping-rules PRD decision 2).
 */
enum ShippingRuleAction: string implements HasDescription, HasLabel
{
    /** Removes offers from packers and automation, at display and at purchase. */
    case DontOffer = 'dont_offer';

    /** Removes offers from automation only. A packer can still buy them. */
    case DontAutoBuy = 'dont_auto_buy';

    /** Buys the cheapest on-time offer among its targets, else rate shops. */
    case Prefer = 'prefer';

    public function getLabel(): string
    {
        return match ($this) {
            self::DontOffer => "Don't offer",
            self::DontAutoBuy => "Don't auto-buy",
            self::Prefer => 'Prefer',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::DontOffer => 'Packers and automation never see what it matches, and a purchase of it is refused.',
            self::DontAutoBuy => 'Automation never buys what it matches. A packer can still buy it from the Ship page.',
            self::Prefer => 'Automation buys the cheapest on-time offer among its services. When none is on time, quoted or allowed, it rate shops.',
        };
    }

    public function isExclusion(): bool
    {
        return $this !== self::Prefer;
    }
}
