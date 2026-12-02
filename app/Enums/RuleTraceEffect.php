<?php

namespace App\Enums;

/**
 * What a shipping rule that applies did to one Package, for the trace
 * (shipping-rules PRD decision 10).
 *
 * A Don't offer or Don't auto-buy rule's effect is a count of offers, known
 * only once rates are in. A price limit is a Don't auto-buy rule, so its
 * effect is the same count.
 */
enum RuleTraceEffect: string
{
    /** A Don't offer rule removed this many offers from packers and automation. */
    case RemovedOffers = 'removed_offers';

    /** A Don't auto-buy rule withheld this many offers from automation. */
    case WithheldOffers = 'withheld_offers';

    /** The Prefer rule that decided what automation buys. */
    case Preferred = 'preferred';

    /** The Prefer rule had nothing automation could buy, so it rate shops. */
    case FellBack = 'fell_back';

    /** The method's allowance permits nothing the Prefer rule names. */
    case DoesNothingOnMethod = 'does_nothing_on_method';

    /** A higher-priority Prefer rule matched too, and Prefer rules never merge. */
    case Outranked = 'outranked';
}
