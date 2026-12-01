<?php

namespace App\Enums;

/**
 * What one shipping-rule condition says about a shipment.
 *
 * Unreadable is not a non-match: an unregistered type, data the condition
 * needs and does not have, or a channel that no longer exists. Reading it as
 * "no match" would let an *Exclude* rule silently lapse, and reading it as a
 * match would apply a rule nobody can check (shipping-rules PRD decision 8).
 */
enum RuleConditionOutcome
{
    case Matched;
    case NotMatched;
    case Unreadable;

    public static function fromMatch(bool $matched): self
    {
        return $matched ? self::Matched : self::NotMatched;
    }
}
