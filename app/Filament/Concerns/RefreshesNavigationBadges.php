<?php

namespace App\Filament\Concerns;

use App\Filament\Support\NavigationBadgeCache;

/**
 * For a page that changes a sidebar count and stays open: recount, and have
 * Filament's sidebar component re-render with the new numbers.
 */
trait RefreshesNavigationBadges
{
    protected function refreshNavigationBadges(string ...$keys): void
    {
        NavigationBadgeCache::forget(...$keys);

        $this->dispatch('refresh-sidebar');
    }
}
