{{-- The pending Shipments the current filters match, before the operator submits. --}}
<div class="text-sm" data-testid="pick-batch-preview">
    @if ($preview === null)
        <p class="text-gray-600 dark:text-gray-400">Select a client to preview matching orders.</p>
    @elseif ($preview->matching === 0)
        <p class="font-medium text-warning-600 dark:text-warning-400">No pending orders match these filters.</p>
    @else
        <p class="font-medium text-gray-950 dark:text-white">
            {{ number_format($preview->matching) }} pending {{ str('order')->plural($preview->matching) }} {{ $preview->matching === 1 ? 'matches' : 'match' }}
        </p>

        @if ($preview->pastShipBy > 0 || $preview->dueToday > 0)
            <p class="mt-1">
                @if ($preview->pastShipBy > 0)
                    <span class="text-danger-600 dark:text-danger-400">{{ number_format($preview->pastShipBy) }} past ship-by date</span>
                @endif
                @if ($preview->pastShipBy > 0 && $preview->dueToday > 0)
                    <span class="text-gray-400">·</span>
                @endif
                @if ($preview->dueToday > 0)
                    <span class="text-warning-600 dark:text-warning-400">{{ number_format($preview->dueToday) }} due to ship today</span>
                @endif
            </p>
        @endif

        @if ($preview->oldestOrderedAt !== null)
            <p class="mt-1 text-gray-600 dark:text-gray-400">
                Oldest ordered {{ $preview->oldestOrderedAt->format('M j, Y g:i A T') }}
            </p>
        @endif
    @endif

    @if ($preview !== null && ! $preview->leftOff->isEmpty())
        <div class="mt-2">
            @include('filament.pages.partials.wave-hold-notice', ['counts' => $preview->leftOff])
        </div>
    @endif
</div>
