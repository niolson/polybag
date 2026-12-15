<?php

namespace App\Filament\Support;

use App\Models\Location;
use Illuminate\Support\Facades\Cache;

/**
 * The sidebar's operational counts. Each is cached for a minute so the sidebar
 * doesn't recount on every page, which left a count wrong for up to that minute
 * after the action that changed it. An action forgets only the counts it
 * changes: Pack buys every few seconds at a busy station, and recounting every
 * badge after each purchase would undo the cache.
 */
class NavigationBadgeCache
{
    public const TTL = 60;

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
     * What a Label purchase changes: the order leaves Open and with it the pack
     * slip queue, the Label joins End of Day, and an unresolved purchase may
     * have been settled. Pick batches and label batches are left alone.
     */
    public const AFTER_PURCHASE = [self::OPEN_SHIPMENTS, self::PACK_SLIPS_NOT_PRINTED, self::END_OF_DAY, self::PACKAGES_UNRESOLVED_PURCHASE];

    /**
     * Per location when multi-location is on, so one location's count is never shown at another.
     */
    public static function endOfDayUnmanifested(?int $locationId): string
    {
        return self::END_OF_DAY.':'.($locationId ?? 'all');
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
