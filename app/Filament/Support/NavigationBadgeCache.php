<?php

namespace App\Filament\Support;

use App\Models\Location;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * The sidebar's operational counts, refreshed on a clock rather than by the
 * actions that change them. At peak a warehouse runs twenty or more packers,
 * about a purchase a second; counting again after each one would recount every
 * badge that often. Instead a count is at most FRESH_SECONDS old before the
 * next sidebar to render recounts it, once, after its response is sent, while
 * every sidebar meanwhile reads the cached number. The cost stays the same
 * however many people are working.
 *
 * A few deliberate, rare actions (End Shipping Day, Generate Manifest, a pack
 * slip run, a batch finishing) forget the counts they change, so the person
 * who did it sees the result at once.
 */
class NavigationBadgeCache
{
    public const FRESH_SECONDS = 15;

    /**
     * After this a count is recounted before it is shown, so a count can never
     * be older than this, even if a background recount failed.
     */
    public const STALE_SECONDS = 60;

    public const OPEN_SHIPMENTS = 'shipments_open_count';

    public const PACK_SLIPS_NOT_PRINTED = 'nav:pack_slips_not_printed';

    public const LABEL_BATCHES_ATTENTION = 'nav:label_batches_attention';

    public const PACKAGES_UNRESOLVED_PURCHASE = 'nav:packages_unresolved_purchase';

    public const PICK_BATCHES_IN_PROGRESS = 'nav:pick_batches_in_progress';

    /**
     * Stands for the End of Day count at every location in `forget()`.
     */
    public const END_OF_DAY = 'nav:end_of_day_unmanifested';

    /**
     * What a run of purchases changes: orders leave Open and with them the pack
     * slip queue, Labels join End of Day, and an unresolved purchase may have
     * been settled. Forgotten when a batch finishes, never per purchase.
     */
    public const AFTER_PURCHASES = [self::OPEN_SHIPMENTS, self::PACK_SLIPS_NOT_PRINTED, self::END_OF_DAY, self::PACKAGES_UNRESOLVED_PURCHASE];

    /**
     * Per location when multi-location is on, so one location's count is never shown at another.
     */
    public static function endOfDayUnmanifested(?int $locationId): string
    {
        return self::END_OF_DAY.':'.($locationId ?? 'all');
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $count
     * @return TValue
     */
    public static function remember(string $key, Closure $count): mixed
    {
        // TEMPORARY (PR #746 CI crash bisect): plain remember, no deferred recount.
        return Cache::remember($key, self::FRESH_SECONDS, $count);
    }

    public static function forget(string ...$keys): void
    {
        if (in_array(self::END_OF_DAY, $keys, true)) {
            $keys = [
                ...array_diff($keys, [self::END_OF_DAY]),
                self::endOfDayUnmanifested(null),
                ...Location::query()->pluck('id')->map(fn (int $id): string => self::endOfDayUnmanifested($id)),
            ];
        }

        Cache::deleteMultiple($keys);
    }
}
