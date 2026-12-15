<li class="py-2 flex items-start gap-2" wire:key="{{ $keyPrefix }}-{{ $entry['ruleId'] }}">
    {{-- shrink-0: a long rule beside it squeezed "No match" down to "No…". --}}
    <x-filament::badge
        size="sm"
        class="shrink-0"
        :color="match ($entry['outcome']) { 'matched' => 'success', 'unreadable' => 'warning', default => 'gray' }"
    >
        {{ match ($entry['outcome']) { 'matched' => 'Matched', 'unreadable' => "Can't check", default => 'No match' } }}
    </x-filament::badge>
    <div class="min-w-0">
        <p class="font-medium text-gray-900 dark:text-white">{{ $entry['ruleName'] }}</p>
        <p class="text-gray-500 dark:text-gray-400">{{ $entry['sentence'] ?? $entry['action'] }}</p>
        <p class="text-gray-600 dark:text-gray-300">{{ ucfirst($entry['summary']) }}.</p>
    </div>
</li>
