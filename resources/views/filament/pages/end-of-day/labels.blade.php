{{-- Labels on, or bound for, a manifest. Each row is a Label, so a Package
     re-shipped after a void shows each manifest the tracking number it carried. --}}
@if($labels->isEmpty())
    <p class="py-4 text-center text-sm text-gray-500 dark:text-gray-400">No labels.</p>
@else
    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
        <table class="w-full text-left text-sm">
            <thead class="bg-gray-50 text-xs uppercase tracking-wider text-gray-500 dark:bg-white/5 dark:text-gray-400">
                <tr>
                    <th class="px-4 py-3">Tracking Number</th>
                    <th class="px-4 py-3">Service</th>
                    <th class="px-4 py-3">Shipment</th>
                    <th class="px-4 py-3">Ship Date</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach($labels as $label)
                    <tr @class(['text-gray-400 dark:text-gray-500' => $label->isVoided()])>
                        <td class="px-4 py-3 font-mono text-xs">
                            <a href="{{ \App\Filament\Resources\PackageResource::getUrl('view', ['record' => $label->package_id]) }}" class="hover:underline">{{ $label->tracking_number }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $label->serviceDisplayName() ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $label->package?->shipment?->shipment_reference ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $label->ship_date?->format('M j') ?? '—' }}</td>
                        <td class="px-4 py-3 text-right">
                            @if($label->isVoided())
                                <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                    Voided {{ $label->voided_at->tz(\App\Models\Location::timezone())->format('M j') }}
                                </span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
