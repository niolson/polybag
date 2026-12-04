<?php

namespace App\Enums;

/**
 * Who automation is choosing for when it picks a rate (shipping-rules PRD
 * decision 2).
 *
 * Rate shopping is the method's own choice, which skips a service the method
 * excludes from rate shopping unless a matching Also compare rule lets it
 * compete. A Try first rule's choice among its targets is what that flag
 * reserves such a service for, so it may buy one.
 */
enum AutomationSelectionMode: string
{
    case RateShopping = 'rate_shopping';
    case Preferring = 'preferring';

    public function skipsServicesExcludedFromRateShopping(): bool
    {
        return $this === self::RateShopping;
    }
}
