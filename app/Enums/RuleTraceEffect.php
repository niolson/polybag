<?php

namespace App\Enums;

/**
 * What a shipping rule that applies did to one Package, for the trace
 * (shipping-rules-redesign PRD decision 3).
 *
 * Guardrail rules record removed/withheld offer counts or a hold; Service
 * Routing rules record whether they picked a target, passed to the next
 * routing rule, fell back to rate shopping, were outranked, did nothing on
 * the method, or widened rate shopping.
 */
enum RuleTraceEffect: string
{
    /** A Block (Everyone) rule removed this many offers from packers and automation. */
    case RemovedOffers = 'removed_offers';

    /**
     * A Block (Automation only) or Price limit rule withheld this many offers
     * from automation.
     */
    case WithheldOffers = 'withheld_offers';

    /** A Hold for a person or unmatched Require rule stopped automation from buying anything. */
    case HeldForPerson = 'held_for_person';

    /** The Service Routing rule that decided what automation buys. */
    case Preferred = 'preferred';

    /** A Prefer rule had nothing automation could buy and passed to the next matching routing rule. */
    case Passed = 'passed';

    /** The final matching Prefer rule had nothing automation could buy and fell back to rate shopping. */
    case FellBack = 'fell_back';

    /** The method's allowed postage sources permit nothing the routing rule names. */
    case DoesNothingOnMethod = 'does_nothing_on_method';

    /** A higher-priority Service Routing rule decided or held first. */
    case Outranked = 'outranked';

    /** An Also rate-shop rule widened the rate-shopping pool. */
    case Compared = 'compared';

    /** Rate shopping bought a rate an Also rate-shop rule introduced. */
    case ComparedBought = 'compared_bought';
}
