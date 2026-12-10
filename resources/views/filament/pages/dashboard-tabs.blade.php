@php
    $active = $this->resolvedTab();
    $spikeBadge = $this->costSpikeBadge();
@endphp

<div>
    <x-filament::tabs label="Dashboard views">
        <x-filament::tabs.item
            :active="$active === \App\Filament\Pages\Dashboard::TAB_OPERATIONS"
            icon="heroicon-m-squares-2x2"
            wire:click="setTab('{{ \App\Filament\Pages\Dashboard::TAB_OPERATIONS }}')"
        >
            Operations
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="$active === \App\Filament\Pages\Dashboard::TAB_ANALYTICS"
            icon="heroicon-m-chart-bar"
            :badge="$spikeBadge"
            badge-color="danger"
            wire:click="setTab('{{ \App\Filament\Pages\Dashboard::TAB_ANALYTICS }}')"
        >
            Analytics
        </x-filament::tabs.item>
    </x-filament::tabs>
</div>
