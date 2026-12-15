<x-filament-panels::page>
    @php
        $summary = $this->getSummary();
        $report = \App\Filament\Pages\Reports\DimensionalWeightReport::class;
    @endphp

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-filament::section>
            <div class="text-sm text-gray-500 dark:text-gray-400">Rated Labels</div>
            <div class="text-2xl font-bold">{{ number_format($summary['total_labels']) }}</div>
            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if ($summary['excluded_labels'] > 0)
                    {{ number_format($summary['excluded_labels']) }} without billed weight excluded
                @else
                    Active labels with carrier billed weight
                @endif
            </div>
        </x-filament::section>
        <x-filament::section>
            <div class="text-sm text-gray-500 dark:text-gray-400">DIM-Billed Labels</div>
            <div class="text-2xl font-bold">{{ $report::percent($summary['dim_rate']) }}</div>
            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ number_format($summary['dim_labels']) }} of {{ number_format($summary['total_labels']) }} rated labels
            </div>
        </x-filament::section>
        <x-filament::section>
            <div class="text-sm text-gray-500 dark:text-gray-400">Excess Billed Weight</div>
            <div class="text-2xl font-bold">{{ $report::excessWeight($summary['excess_lbs']) }}</div>
            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if ($summary['dim_labels'] > 0)
                    Avg {{ $report::excessWeight($summary['excess_lbs'] / $summary['dim_labels']) }} per DIM label
                @else
                    No excess dimensional weight
                @endif
            </div>
        </x-filament::section>
        <x-filament::section>
            <div class="text-sm text-gray-500 dark:text-gray-400">DIM-Billed Postage</div>
            <div class="text-2xl font-bold">${{ number_format($summary['dim_spend'], 2) }}</div>
            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if ($summary['unpriced_dim_labels'] > 0)
                    {{ number_format($summary['unpriced_dim_labels']) }} DIM {{ str('label')->plural($summary['unpriced_dim_labels']) }} without reported cost
                @else
                    Postage on DIM-billed labels
                @endif
            </div>
        </x-filament::section>
    </div>

    <p class="text-sm text-gray-600 dark:text-gray-400">
        Active (unvoided) labels where carrier-reported billable weight exceeds the whole-pound rounded actual weight
        (billed &gt; ceil(actual)). Labels without a reported billable weight (such as Shopify blind purchases, FedEx
        One Rate, or non-DIM USPS rates) are excluded from the DIM % denominator so percentages are not skewed.
        <strong>User</strong> reflects who bought the label (for Batch Ship, the user who ran the batch), not
        separately who physically packed the parcel.
    </p>

    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="flex gap-2">
            <x-filament::button
                :color="$viewMode === $report::VIEW_BREAKDOWN ? 'primary' : 'gray'"
                wire:click="$set('viewMode', '{{ $report::VIEW_BREAKDOWN }}')"
                size="sm"
            >
                Breakdown
            </x-filament::button>
            <x-filament::button
                :color="$viewMode === $report::VIEW_PACKAGES ? 'primary' : 'gray'"
                wire:click="$set('viewMode', '{{ $report::VIEW_PACKAGES }}')"
                size="sm"
            >
                DIM-Billed Packages
            </x-filament::button>
        </div>

        @if ($viewMode === $report::VIEW_BREAKDOWN)
            <div class="flex items-center gap-3">
                <label for="dim-group-by" class="text-sm font-medium text-gray-700 dark:text-gray-200">Group by</label>
                <x-filament::input.wrapper class="w-56">
                    <x-filament::input.select id="dim-group-by" wire:model.live="groupBy">
                        @foreach ($this->groupings() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif
    </div>

    {{ $this->table }}
</x-filament-panels::page>
