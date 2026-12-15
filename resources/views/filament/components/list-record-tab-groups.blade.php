@props([
    'groups' => [],
])

{{-- Groups sit side by side only while both fit, and wrap otherwise: centered in
     one row, two wide groups overflowed both edges at 1280px with the sidebar open.
     A group wider than the page on its own scrolls (`max-w-full`). --}}
<div class="fi-resource-list-tab-groups flex flex-wrap items-end justify-center gap-x-10 gap-y-4">
    @foreach ($groups as $group)
        @php
            $groupClasses = 'w-full max-w-full lg:w-auto';
            $tabsClasses = 'justify-start';
        @endphp

        <div @class([$groupClasses])>
            <div class="mb-2 text-center text-sm font-medium text-gray-500 dark:text-gray-400">
                {{ $group['label'] }}
            </div>

            <x-filament::tabs :class="$tabsClasses">
                @foreach ($group['tabs'] as $tabKey => $tabLabel)
                    <x-filament::tabs.item
                        :active="data_get($this, $group['property']) === $tabKey"
                        color="gray"
                        wire:click="{{ '$set(' . '\'' . $group['property'] . '\'' . ', ' . '\'' . $tabKey . '\'' . ')' }}"
                    >
                        {{ $tabLabel }}
                    </x-filament::tabs.item>
                @endforeach
            </x-filament::tabs>
        </div>
    @endforeach
</div>
