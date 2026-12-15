{{--
    Rendered by BoxSizeResource::renderDimensionalWeightSummary().

    @var \App\Support\DimensionalWeight|null $dim
    @var \App\Enums\CarrierPackaging|null $carrierPackaging
--}}

<div class="rounded-lg border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-300" data-testid="box-size-dim-summary">
    @if($carrierPackaging?->isFlatRate())
        @if($carrierPackaging === \App\Enums\CarrierPackaging::Fedex10kgBox)
            <p class="font-medium text-gray-950 dark:text-white">Fixed-rate packaging — not billed by dimensional weight</p>
            <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                FedEx 10kg Box uses fixed international zone pricing up to 10 kg (22 lb) regardless of volume.
            </p>
        @elseif($carrierPackaging === \App\Enums\CarrierPackaging::Fedex25kgBox)
            <p class="font-medium text-gray-950 dark:text-white">Fixed-rate packaging — not billed by dimensional weight</p>
            <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                FedEx 25kg Box uses fixed international zone pricing up to 25 kg (55 lb) regardless of volume.
            </p>
        @else
            <p class="font-medium text-gray-950 dark:text-white">Flat-rate packaging — not billed by dimensional weight</p>
            <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                USPS Flat Rate packaging is priced by container rather than cubic volume.
            </p>
        @endif
    @elseif($dim !== null)
        <p class="text-gray-700 dark:text-gray-300">
            @if($dim->hasFractionalDimensions())
                <span>{{ $dim->formattedRawDimensions() }} in</span>
                <span class="text-gray-500 dark:text-gray-400">→ rounds up to</span>
                <span class="font-medium text-gray-950 dark:text-white">{{ $dim->formattedRoundedDimensions() }}</span>
            @else
                <span class="font-medium text-gray-950 dark:text-white">{{ $dim->formattedRoundedDimensions() }}</span>
            @endif
            <span>= {{ $dim->formattedCubicInches() }} in³ ({{ $dim->formattedCubicFeet() }} ft³)</span>
        </p>

        @if($carrierPackaging === null)
            <p class="mt-1">
                <span class="font-medium text-gray-950 dark:text-white">{{ $dim->dimWeight }} lb DIM weight</span>
                for UPS, FedEx &amp; Amazon (÷{{ \App\Support\DimensionalWeight::STANDARD_DIVISOR }}).
                <span class="text-xs text-gray-500 dark:text-gray-400">Negotiated carrier contracts may use a higher divisor.</span>
            </p>
            <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                @if($dim->exceedsUspsThreshold)
                    USPS: over 1 ft³ (1,728 in³) — USPS dimensional weight applies (÷{{ \App\Support\DimensionalWeight::STANDARD_DIVISOR }}).
                @else
                    USPS: at or under 1 ft³ (1,728 in³) — billed by actual weight (or Cubic pricing where eligible).
                @endif
            </p>
        @else
            <p class="mt-1">
                <span class="font-medium text-gray-950 dark:text-white">{{ $dim->dimWeight }} lb reference DIM weight</span>
                (÷{{ \App\Support\DimensionalWeight::STANDARD_DIVISOR }}).
            </p>
            <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                Standard weight-based rates on carrier packaging may still apply dimensional weight unless flat-rate pricing (such as FedEx One Rate or UPS Simple Rate) is chosen. Negotiated contracts may use a higher divisor.
            </p>
        @endif
    @endif
</div>
