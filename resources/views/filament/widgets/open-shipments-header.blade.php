<div class="fi-ta-header flex flex-col gap-3 px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
    <h3 class="fi-ta-header-heading text-base font-semibold leading-6 text-gray-950 dark:text-white">
        @if (count($groupings) > 1)
            Open Shipments
        @else
            Open Shipments by {{ $active->label() }}
        @endif
    </h3>

    @if (count($groupings) > 1)
        <div
            role="tablist"
            aria-label="Group open shipments by"
            class="inline-flex w-fit items-center gap-0.5 rounded-lg bg-gray-100 p-0.5 dark:bg-white/5"
        >
            @foreach ($groupings as $option)
                @php($isSelected = $option === $active)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $isSelected ? 'true' : 'false' }}"
                    wire:click="setGrouping('{{ $option->value }}')"
                    class="rounded-md px-2.5 py-1 text-xs font-medium transition {{ $isSelected
                        ? 'bg-white text-gray-900 shadow-xs dark:bg-gray-800 dark:text-white'
                        : 'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' }}"
                >
                    {{ $option->label() }}
                </button>
            @endforeach
        </div>
    @endif
</div>
