<x-filament::section compact>
    <x-slot name="heading">
        3. Baseline Policy
    </x-slot>

    <x-slot name="description">
        Read-only recap of this method's rate-shopping defaults when no guardrail holds the package and no Prefer or Require rule buys a label first.
    </x-slot>

    <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-3">
        <div>
            <dt class="font-medium text-gray-950 dark:text-white">
                Default rate-shopped services ({{ count($defaultServices) }})
            </dt>
            <dd class="mt-1 text-gray-600 dark:text-gray-400">
                @if ($defaultServices === [])
                    <span>None configured</span>
                @else
                    <ul class="space-y-1">
                        @foreach ($defaultServices as $service)
                            <li class="flex flex-wrap items-center gap-1.5">
                                <span>{{ $service['label'] }}</span>
                                @if (! $service['active'])
                                    <span class="rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">
                                        Inactive
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </dd>
        </div>

        <div>
            <dt class="font-medium text-gray-950 dark:text-white">
                Allowed Postage Sources
            </dt>
            <dd class="mt-1 text-gray-600 dark:text-gray-400">
                @if ($postageSources === [])
                    <span>None — automation cannot buy labels for this method.</span>
                @else
                    <ul class="space-y-1.5">
                        @foreach ($postageSources as $source)
                            <li>
                                <div class="font-medium text-gray-900 dark:text-gray-200">
                                    {{ $source['label'] }}
                                </div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $source['scope'] }}
                                </div>
                                @if ($source['otdr'] !== null)
                                    <div class="text-xs text-amber-700 dark:text-amber-400">
                                        OTDR protection required for: {{ $source['otdr'] }}
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </dd>
        </div>

        <div>
            <dt class="font-medium text-gray-950 dark:text-white">
                Delivery Commitment &amp; Late-Rate Fallback
            </dt>
            <dd class="mt-1 space-y-1.5 text-gray-600 dark:text-gray-400">
                <div>
                    <span class="font-medium text-gray-900 dark:text-gray-200">Commitment:</span>
                    {{ $commitmentLabel }}
                </div>
                <div>
                    <span class="font-medium text-gray-900 dark:text-gray-200">When no rate arrives on time:</span>
                    {{ $lateRateLabel }}
                </div>
                @if ($methodSpecialServices !== [])
                    <div>
                        <span class="font-medium text-gray-900 dark:text-gray-200">Method special services:</span>
                        {{ implode(', ', $methodSpecialServices) }}
                    </div>
                @endif
            </dd>
        </div>
    </dl>
</x-filament::section>
