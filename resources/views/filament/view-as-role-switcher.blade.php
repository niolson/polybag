@php
    /**
     * @var \App\Enums\Role $current
     * @var \App\Enums\Role $actual
     * @var list<\App\Enums\Role> $choices
     */
    $icons = [
        \App\Enums\Role::Packer->value => \Filament\Support\Icons\Heroicon::OutlinedCube,
        \App\Enums\Role::Manager->value => \Filament\Support\Icons\Heroicon::OutlinedClipboardDocumentList,
        \App\Enums\Role::Admin->value => \Filament\Support\Icons\Heroicon::OutlinedShieldCheck,
    ];
    $isOverridden = $current !== $actual;
@endphp

<x-filament::dropdown placement="bottom-start" data-view-as-role-switcher>
    <x-slot name="trigger">
        <button
            type="button"
            @class([
                'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium',
                'bg-sky-50 text-sky-700 ring-1 ring-sky-200 dark:bg-sky-950 dark:text-sky-300 dark:ring-sky-800' => $isOverridden,
                'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300' => ! $isOverridden,
            ])
            title="Switch the role you view the app as"
        >
            <x-filament::icon :icon="$icons[$current->value]" class="h-3.5 w-3.5" />
            <span>{{ $isOverridden ? 'Viewing as '.$current->getLabel() : $current->getLabel() }}</span>
            <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::ChevronDown" class="h-3.5 w-3.5" />
        </button>
    </x-slot>

    <x-filament::dropdown.header>
        View as
    </x-filament::dropdown.header>

    <x-filament::dropdown.list>
        @foreach (array_reverse($choices) as $choice)
            <x-filament::dropdown.list.item
                tag="form"
                method="POST"
                :action="route('view-as', $choice)"
                :icon="$choice === $current ? \Filament\Support\Icons\Heroicon::Check : $icons[$choice->value]"
                :color="$choice === $current ? 'primary' : 'gray'"
                :badge="$choice === $actual ? 'You' : null"
                badge-color="gray"
            >
                {{ $choice->getLabel() }}
            </x-filament::dropdown.list.item>
        @endforeach
    </x-filament::dropdown.list>
</x-filament::dropdown>
