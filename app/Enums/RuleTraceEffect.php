<?php

namespace App\Enums;

/**
 * What a shipping rule that applies did to one Package, for the trace
 * (shipping-rules PRD decision 10).
 *
 * A Never use, Don't buy automatically or Hold for a person rule's effect is
 * a count of offers, known only once rates are in. A price limit is a Don't
 * buy automatically rule, so its effect is the same count. An Also compare
 * rule's is known once rate shopping runs (`shipping-rules/09` decision 6).
 */
enum RuleTraceEffect: string
{
    /** A Never use rule removed this many offers from packers and automation. */
    case RemovedOffers = 'removed_offers';

    /**
     * A Don't buy automatically rule withheld this many offers from
     * automation, or a Hold for a person rule held the shipment.
     */
    case WithheldOffers = 'withheld_offers';

    /** The Try first rule that decided what automation buys. */
    case Preferred = 'preferred';

    /** The Try first rule had nothing automation could buy, so it rate shops. */
    case FellBack = 'fell_back';

    /**
     * The method's allowance permits nothing the Try first rule names, or
     * the method lists none of an Also compare rule's services as *Only by
     * rules*.
     */
    case DoesNothingOnMethod = 'does_nothing_on_method';

    /** A higher-priority Try first rule matched too, and Try first rules never merge. */
    case Outranked = 'outranked';

    /** An Also compare rule let its services compete in rate shopping. */
    case Compared = 'compared';

    /** Rate shopping bought a rate an Also compare rule let compete. */
    case ComparedBought = 'compared_bought';
}
