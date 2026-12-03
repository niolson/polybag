@php
    /** @var \App\DataTransferObjects\ShipmentContents\ContentsSummary|null $summary */
    $summary = $this->contentsSummary();
@endphp

<x-filament::section compact class="fi-shipment-contents-summary">
    <x-slot name="heading">
        Contents
    </x-slot>

    <x-slot name="description">
        The most common order make-ups among the open orders listed. Click one to show only those orders.
    </x-slot>

    <x-slot name="afterHeader">
        <x-filament::link
            tag="button"
            color="gray"
            size="sm"
            :icon="$this->contentsSummaryOpen ? 'heroicon-m-chevron-up' : 'heroicon-m-chevron-down'"
            wire:click="toggleContentsSummary"
        >
            {{ $this->contentsSummaryOpen ? 'Hide' : 'Show' }}
        </x-filament::link>
    </x-slot>

    @if ($summary !== null)
        @if ($summary->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No listed orders have items.</p>
        @else
            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                @foreach ($summary->makeups as $makeup)
                    <li wire:key="contents-makeup-{{ $makeup->key }}">
                        <button
                            type="button"
                            wire:click="filterByContents(@js($makeup->key))"
                            class="flex w-full items-center justify-between gap-4 rounded-md px-2 py-1.5 text-start hover:bg-gray-50 dark:hover:bg-white/5"
                        >
                            <span class="font-mono text-gray-950 dark:text-white">{{ $makeup->label }}</span>
                            <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ number_format($makeup->orders) }} {{ \Illuminate\Support\Str::plural('order', $makeup->orders) }}</span>
                        </button>
                    </li>
                @endforeach

                @if ($summary->otherOrders > 0)
                    <li class="flex items-center justify-between gap-4 px-2 py-1.5">
                        <span class="text-gray-500 dark:text-gray-400">Other</span>
                        <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ number_format($summary->otherOrders) }} {{ \Illuminate\Support\Str::plural('order', $summary->otherOrders) }}</span>
                    </li>
                @endif
            </ul>
        @endif
    @endif
</x-filament::section>
