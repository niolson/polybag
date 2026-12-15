<?php

namespace App\Support;

/**
 * Whether a percentage between two periods says anything. Against a previous
 * period of almost nothing, a new install's first month reads "+59,383%",
 * which is true and useless; the cards say "up from" the earlier figure instead.
 */
class PeriodChange
{
    /**
     * The current period may be at most this many times the previous one for a
     * percentage to be shown.
     */
    public const MAX_RATIO = 10;

    public static function hasMeaningfulPercent(float $current, float $previous): bool
    {
        return $previous > 0 && $current <= $previous * self::MAX_RATIO;
    }

    public static function percent(float $current, float $previous): float
    {
        return (($current - $previous) / $previous) * 100;
    }
}
