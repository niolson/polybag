<?php

namespace App\Enums;

/**
 * Why a Prefer routing rule's targets left automation nothing to buy, so it
 * fell back (shipping-rules-redesign PRD decision 2; wired in slice 02).
 */
enum PreferFallback: string
{
    case NotOffered = 'not_offered';
    case ExcludedByRules = 'excluded_by_rules';
    case NoneOnTime = 'none_on_time';
    case NoneProtected = 'none_protected';
    case NotAllowed = 'not_allowed';
    case HeldForDutiesTerms = 'held_for_duties_terms';
    case NotBuyable = 'not_buyable';

    /**
     * The reason as it follows "fell back to rate shopping" or "held for a person".
     */
    public function reason(): string
    {
        return match ($this) {
            self::NotOffered => 'none of its targets was offered',
            self::ExcludedByRules => 'another rule removed or withheld its targets',
            self::NoneOnTime => "none of its targets meets the method's on-time requirement",
            self::NoneProtected => 'none of its targets is OTDR-protected',
            self::NotAllowed => "its targets are outside the method's allowance",
            self::HeldForDutiesTerms => 'its source decides the duties terms for this destination, which PolyBag has not verified',
            self::NotBuyable => 'its targets are inactive or content-restricted',
        };
    }
}
