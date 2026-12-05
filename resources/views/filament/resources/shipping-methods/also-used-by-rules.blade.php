@if ($services !== [])
    <div class="mt-6">
        <x-filament::section compact>
            <x-slot name="heading">
                Also used by rules
            </x-slot>

            <x-slot name="description">
                Active services quoted for matching packages via enabled Service Routing rules targeting this method.
            </x-slot>

            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                @foreach ($services as $entry)
                    <li
                        wire:key="also-used-service-{{ $entry['service_id'] }}"
                        class="flex flex-wrap items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                    >
                        <div class="flex flex-wrap items-baseline gap-2">
                            <span class="font-medium text-gray-950 dark:text-white">
                                {{ $entry['carrier_label'] }} {{ $entry['service_name'] }}
                            </span>
                            <span class="font-mono text-xs text-gray-500 dark:text-gray-400">
                                {{ $entry['service_code'] }}
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            @foreach ($entry['rules'] as $rule)
                                <a
                                    href="{{ $rule['url'] }}"
                                    class="inline-flex items-center gap-1 rounded-md bg-primary-50 px-2 py-0.5 text-xs font-medium text-primary-700 ring-1 ring-inset ring-primary-600/20 hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-400/30 dark:hover:bg-primary-500/20"
                                >
                                    <span>{{ $rule['name'] }}</span>
                                    @if ($rule['clients'] !== [])
                                        <span class="text-primary-600/80 dark:text-primary-300/80">
                                            ({{ implode(', ', $rule['clients']) }})
                                        </span>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    </div>
@endif
