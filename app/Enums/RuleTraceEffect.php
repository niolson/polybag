<?php

namespace App\Enums;

/**
 * What a shipping rule that applies did to one Package, for the trace
 * (shipping-rules-redesign PRD decision 3).
 *
 * Guardrail rules record removed/withheld offer counts or a hold; routing
 * effects (`Preferred`, `FellBack`, `DoesNothingOnMethod`, `Outranked`,
 * `Compared`, `ComparedBought`) are retained for Service Routing in slice 02.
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

    /** A Hold for a person rule stopped automation from buying anything. */
    case HeldForPerson = 'held_for_person';

    /** The Service Routing rule that decided what automation buys (slice 02). */
    case Preferred = 'preferred';

    /** A Prefer rule had nothing automation could buy and fell through (slice 02). */
    case FellBack = 'fell_back';

    /** The method's allowed postage sources permit nothing the routing rule names (slice 02). */
    case DoesNothingOnMethod = 'does_nothing_on_method';

    /** A higher-priority Service Routing rule decided first (slice 02). */
    case Outranked = 'outranked';

    /** An Also rate-shop rule widened the rate-shopping pool (slice 02). */
    case Compared = 'compared';

    /** Rate shopping bought a rate an Also rate-shop rule introduced (slice 02). */
    case ComparedBought = 'compared_bought';
}
