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
                                            <span class="ml-2 inline-block align-middle">{{ ($this->viewUnmanifestedAction)(['carrier' => $summary['carrier_id']]) }}</span>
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
                                        @else
                                            {{-- Past the cutoff, on a non-pickup day, or once the day is ended: labels are already dated for the next pickup. --}}
                                            <span class="text-xs text-gray-500 dark:text-gray-400">Next pickup {{ $summary['next_ship_date'] }}</span>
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
        {{ $this->table }}
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
