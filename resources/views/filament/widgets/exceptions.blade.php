@php
    $items = $this->getItems();
    $active = $items['active'];
    $clear = $items['clear'];
    $pollingInterval = $this->getPollingInterval();
@endphp

<x-filament-widgets::widget>
    <div
        @if ($pollingInterval)
            wire:poll.{{ $pollingInterval }}
        @endif
        class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
    >
        @if (count($active) === 0)
            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                <div class="flex items-center gap-2.5">
                    <x-filament::icon
                        icon="heroicon-m-check-circle"
                        class="h-5 w-5 shrink-0 text-emerald-500 dark:text-emerald-400"
                    />
                    <span class="text-sm font-medium text-gray-900 dark:text-white">
                        All clear
                    </span>
                    <span class="text-sm text-gray-500 dark:text-gray-400">
                        No open shipping exceptions across {{ count($clear) }} {{ str('check')->plural(count($clear)) }}.
                    </span>
                </div>

                @if (count($clear) > 0)
                    <button
                        type="button"
                        wire:click="toggleClear"
                        class="text-xs font-medium text-gray-500 transition hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                    >
                        {{ $showClear ? 'Hide checks' : 'Show checks' }}
                    </button>
                @endif
            </div>
        @else
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-2.5 dark:border-white/5">
                <div class="flex items-center gap-2">
                    <h2 class="text-sm font-semibold text-gray-900 dark:text-white">
                        Needs Attention
                    </h2>
                    <x-filament::badge color="danger" size="sm">
                        {{ count($active) }}
                    </x-filament::badge>
                </div>

                @if (count($clear) > 0)
                    <button
                        type="button"
                        wire:click="toggleClear"
                        class="text-xs font-medium text-gray-500 transition hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                    >
                        @if ($showClear)
                            Hide {{ count($clear) }} clear
                        @else
                            {{ count($clear) }} other {{ str('check')->plural(count($clear)) }} clear
                        @endif
                    </button>
                @endif
            </div>

            <div class="grid grid-cols-1 gap-2.5 p-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($active as $item)
                    @php
                        $isDanger = $item['severity'] === 'danger';
                    @endphp
                    {{-- A div, not a link, so a card's secondary line can link elsewhere. --}}
                    <div
                        class="flex flex-col rounded-lg border transition {{ $isDanger
                            ? 'border-rose-200/80 bg-rose-50/50 hover:border-rose-300 hover:bg-rose-50 dark:border-rose-500/20 dark:bg-rose-500/5 dark:hover:border-rose-500/40 dark:hover:bg-rose-500/10'
                            : 'border-amber-200/80 bg-amber-50/50 hover:border-amber-300 hover:bg-amber-50 dark:border-amber-500/20 dark:bg-amber-500/5 dark:hover:border-amber-500/40 dark:hover:bg-amber-500/10' }}"
                    >
                        <a
                            href="{{ $item['url'] }}"
                            class="group flex flex-1 items-center justify-between gap-3 px-3.5 py-2.5"
                        >
                            <div class="flex min-w-0 items-center gap-2.5">
                                <x-filament::icon
                                    :icon="$item['icon']"
                                    class="h-4 w-4 shrink-0 {{ $isDanger ? 'text-rose-600 dark:text-rose-400' : 'text-amber-600 dark:text-amber-400' }}"
                                />
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-medium text-gray-900 dark:text-white">
                                        {{ $item['label'] }}
                                    </div>
                                    <div class="truncate text-xs text-gray-500 dark:text-gray-400">
                                        {{ $item['description'] }}
                                    </div>
                                </div>
                            </div>

                            <div class="flex shrink-0 items-center gap-1.5">
                                <span class="rounded-md px-2 py-0.5 text-sm font-semibold tabular-nums {{ $isDanger
                                    ? 'bg-rose-100 text-rose-700 dark:bg-rose-500/20 dark:text-rose-300'
                                    : 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-300' }}">
                                    {{ $item['value'] }}
                                </span>
                                <x-filament::icon
                                    icon="heroicon-m-chevron-right"
                                    class="h-4 w-4 text-gray-400 transition group-hover:translate-x-0.5 group-hover:text-gray-600 dark:text-gray-500 dark:group-hover:text-gray-300"
                                />
                            </div>
                        </a>

                        @if (filled($item['secondary'] ?? null))
                            <a
                                href="{{ $item['secondary']['url'] }}"
                                class="border-t px-3.5 py-1.5 text-xs font-medium transition {{ $isDanger
                                    ? 'border-rose-200/80 text-rose-700 hover:text-rose-900 dark:border-rose-500/20 dark:text-rose-300 dark:hover:text-rose-100'
                                    : 'border-amber-200/80 text-amber-800 hover:text-amber-950 dark:border-amber-500/20 dark:text-amber-300 dark:hover:text-amber-100' }}"
                            >
                                {{ $item['secondary']['text'] }} &rarr;
                            </a>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        @if ($showClear && count($clear) > 0)
            <div class="border-t border-gray-100 px-3 py-2.5 dark:border-white/5">
                <div class="flex flex-wrap gap-2">
                    @foreach ($clear as $item)
                        <a
                            href="{{ $item['url'] }}"
                            class="inline-flex items-center gap-1.5 rounded-md bg-gray-50 px-2.5 py-1 text-xs font-medium text-gray-600 ring-1 ring-gray-200/80 transition hover:bg-gray-100 hover:text-gray-900 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/10 dark:hover:text-white"
                            title="{{ $item['description'] }}"
                        >
                            <x-filament::icon
                                icon="heroicon-m-check-circle"
                                class="h-3.5 w-3.5 text-emerald-500 dark:text-emerald-400"
                            />
                            <span>{{ $item['label'] }}</span>
                            <span class="tabular-nums text-gray-400 dark:text-gray-500">0</span>
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</x-filament-widgets::widget>
