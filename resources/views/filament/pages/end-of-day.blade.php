<x-filament-panels::page>
    <x-qz-tray />

    <div class="space-y-6">
        {{-- Location selector (multi-location mode only) --}}
        @if(app(\App\Services\SettingsService::class)->get('multi_location_enabled', false))
            <x-filament::section>
                <x-slot name="heading">Location</x-slot>
                <div class="max-w-xs">
                    <select wire:model.live="locationId" class="fi-select-input block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                        @foreach($this->locations as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
            </x-filament::section>
        @endif

        {{-- Carrier Summary --}}
        <x-filament::section>
            <x-slot name="heading">Carriers</x-slot>
            <x-slot name="description">Generate a manifest for today's labels before pickup, then end the shipping day so new labels are dated for the next pickup.</x-slot>

            @if(empty($carrierSummary))
                <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-4">No carrier has an account or a label today.</p>
            @else
                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                    <table class="w-full text-sm text-left">
                        <thead class="text-xs text-gray-500 uppercase tracking-wider bg-gray-50 dark:bg-white/5 dark:text-gray-400">
                            <tr>
                                <th class="px-4 py-3">Carrier</th>
                                <th class="px-4 py-3">Ship Date</th>
                                <th class="px-4 py-3">Packages</th>
                                <th class="px-4 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach($carrierSummary as $summary)
                                <tr class="hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                                    <td class="px-4 py-3 font-medium">{{ $summary['label'] }}</td>
                                    <td class="px-4 py-3">
                                        <span class="font-medium">{{ $summary['ship_date'] }}</span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span @class(['font-medium' => $summary['package_count'] > 0, 'text-gray-400 dark:text-gray-500' => $summary['package_count'] === 0])>{{ $summary['package_count'] }}</span>
                                        @if($summary['supports_manifest'] && $summary['unmanifested_count'] > 0)
                                            <span class="inline-flex items-center rounded-full bg-warning-50 dark:bg-warning-950 px-2 py-0.5 text-xs font-medium text-warning-700 dark:text-warning-300 ml-2">
                                                {{ $summary['unmanifested_count'] }} unmanifested
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right space-x-2">
                                        @if($summary['supports_manifest'] && $summary['unmanifested_count'] > 0)
                                            <x-filament::button
                                                wire:click="generateManifest({{ $summary['carrier_id'] }}, false)"
                                                icon="heroicon-o-document-arrow-down"
                                                size="sm"
                                                color="gray"
                                            >
                                                Generate Manifest
                                            </x-filament::button>
                                            @unless($this->printingSuppressed())
                                                <x-filament::button
                                                    wire:click="generateManifest({{ $summary['carrier_id'] }}, true)"
                                                    icon="heroicon-o-printer"
                                                    size="sm"
                                                >
                                                    Generate &amp; Print
                                                </x-filament::button>
                                            @endunless
                                        @endif
                                        @if($summary['can_end_day'])
                                            {{ ($this->endShippingDayAction)(['carrier' => $summary['carrier_id']]) }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        {{-- Manifests --}}
        <x-filament::section>
            <x-slot name="heading">Manifests</x-slot>

            @if($this->manifests->isEmpty())
                <div class="text-center py-8">
                    <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 dark:bg-gray-800">
                        <x-filament::icon
                            icon="heroicon-o-clipboard-document"
                            class="w-7 h-7 text-gray-400"
                        />
                    </div>
                    <h4 class="text-sm font-semibold text-gray-900 dark:text-white">No Manifests</h4>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">No manifests have been generated yet.</p>
                </div>
            @else
                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                    <table class="w-full text-sm text-left">
                        <thead class="text-xs text-gray-500 uppercase tracking-wider bg-gray-50 dark:bg-white/5 dark:text-gray-400">
                            <tr>
                                <th class="px-4 py-3">Carrier</th>
                                <th class="px-4 py-3">Mailing Date</th>
                                <th class="px-4 py-3">Manifest Number</th>
                                <th class="px-4 py-3">Packages</th>
                                <th class="px-4 py-3">Generated</th>
                                <th class="px-4 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach($this->manifests as $manifest)
                                <tr class="hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                                    <td class="px-4 py-3 font-medium">{{ \App\Models\Carrier::labelForName($manifest->carrier) }}</td>
                                    <td class="px-4 py-3">{{ \Carbon\Carbon::parse($manifest->manifest_date)->format('M j') }}</td>
                                    <td class="px-4 py-3 font-mono text-xs">{{ $manifest->manifest_number }}</td>
                                    <td class="px-4 py-3">{{ $manifest->package_count }}</td>
                                    <td class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ $manifest->created_at->tz($manifest->location?->timezone ?? \App\Models\Location::timezone())->format('M j, g:i A') }}</td>
                                    <td class="px-4 py-3 text-right">
                                        @if(!empty($manifest->image))
                                            <x-filament::button
                                                wire:click="printManifest({{ $manifest->id }})"
                                                icon="heroicon-o-printer"
                                                size="xs"
                                                color="gray"
                                            >
                                                Print Manifest
                                            </x-filament::button>
                                        @else
                                            <span class="text-xs text-gray-400 dark:text-gray-500">No image</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-4">
                    {{ $this->manifests->links() }}
                </div>
            @endif
        </x-filament::section>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
