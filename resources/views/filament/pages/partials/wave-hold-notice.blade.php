{{-- How many orders the wave left off because they are kept off the floor. Each
     count links to every open order in that state: the Shipments list cannot
     narrow to the wave's channels, methods or order shape. --}}
@php
    /** @var \App\DataTransferObjects\WaveHoldCounts $counts */
    $lines = array_filter([
        [
            'count' => $counts->held,
            'text' => $counts->held === 1 ? 'order in this wave is on hold' : 'orders in this wave are on hold',
            'link' => 'View held orders',
            'url' => \App\Filament\Resources\ShipmentResource::openShipmentsUrl(holdStatus: \App\Filament\Resources\ShipmentResource::HOLD_STATUS_HELD),
        ],
        [
            'count' => $counts->awaitingValidation,
            'text' => $counts->awaitingValidation === 1 ? 'order in this wave is awaiting address validation' : 'orders in this wave are awaiting address validation',
            'link' => 'View orders awaiting validation',
            'url' => \App\Filament\Resources\ShipmentResource::openShipmentsUrl(holdStatus: \App\Filament\Resources\ShipmentResource::HOLD_STATUS_AWAITING_VALIDATION),
        ],
    ], fn (array $line): bool => $line['count'] > 0);
@endphp

@if ($lines !== [])
    <div class="text-sm text-gray-600 dark:text-gray-400" data-testid="wave-hold-notice">
        @foreach ($lines as $line)
            <p>
                {{ number_format($line['count']) }} {{ $line['text'] }}, so {{ $line['count'] === 1 ? 'it was' : 'they were' }} left off.
                <x-filament::link :href="$line['url']">{{ $line['link'] }}</x-filament::link>
            </p>
        @endforeach
    </div>
@endif
