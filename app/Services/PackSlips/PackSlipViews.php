<?php

namespace App\Services\PackSlips;

use App\DataTransferObjects\PackSlips\PackSlipRun;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Holds a chosen run briefly so a new browser tab can show it. The run travels as
 * a random key rather than as Shipment IDs in the URL, which a large selection
 * would make too long for the web server, and is bound to the user who staged it.
 */
class PackSlipViews
{
    public const int LIFETIME_SECONDS = 3600;

    public function put(PackSlipRun $run, User $user): string
    {
        $key = Str::random(40);

        Cache::put($this->cacheKey($key), [
            'user' => $user->id,
            'shipmentIds' => $run->shipmentIds,
        ], self::LIFETIME_SECONDS);

        return $key;
    }

    /**
     * The run stored under the key, or null once it has expired or belongs to another user.
     */
    public function get(string $key, User $user): ?PackSlipRun
    {
        $stored = Cache::get($this->cacheKey($key));

        if (! is_array($stored) || ($stored['user'] ?? null) !== $user->id || ! is_array($stored['shipmentIds'] ?? null)) {
            return null;
        }

        return new PackSlipRun(array_values($stored['shipmentIds']));
    }

    private function cacheKey(string $key): string
    {
        return 'pack-slip-view:'.$key;
    }
}
