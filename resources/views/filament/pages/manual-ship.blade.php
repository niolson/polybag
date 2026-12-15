<x-filament-panels::page>
    <x-qz-tray />
    <x-scale-script />
    <x-dimensional-weight-script />

    <div
        x-data="{
            scaleConnected: false,
            scaleConnecting: false,
            scaleStable: true,
            scaleUnderZero: false,
            scaleReadingIsZero: false,
            lastScaleWeight: null,
            minimumWeight: @js(\App\DataTransferObjects\PackageDrafts\Measurements::MINIMUM_SCALE_WEIGHT),
            flatRateBoxSizeIds: @js($this->flatRateBoxSizeIds()),
            autoShipEnabled: @js($autoShipEnabled),

            // A steady 0.00 from the scale, still in Weight untouched, means the
            // package is too light to read: it ships at the minimum weight, as on
            // Pack. A typed or cleared weight never qualifies.
            usesMinimumWeight() {
                return this.scaleConnected
                    && this.scaleReadingIsZero
                    && String($wire.data.weight) === this.lastScaleWeight;
            },

            effectiveWeight() {
                return this.usesMinimumWeight() ? this.minimumWeight : $wire.data?.weight;
            },

            dimWeightHint() {
                const boxId = $wire.data?.box_size_id;
                if (boxId !== null && boxId !== '' && this.flatRateBoxSizeIds.includes(Number(boxId))) {
                    return null;
                }

                return DimensionalWeightHint.hint($wire.data?.length, $wire.data?.width, $wire.data?.height, this.effectiveWeight());
            },

            init() {
                $wire.set('labelFormat', PrinterSettings.labelFormat());
                $wire.set('labelDpi', PrinterSettings.labelDpi());
                $wire.set('hasReportPrinter', PrinterSettings.hasDocumentPrinter());
                window.QzPrinterStatus.bindLabelPrinter($wire);

                ScaleUtils.autoConnect({
                    onConnecting: (connecting) => {
                        this.scaleConnecting = connecting;
                    },
                    onConnect: () => {
                        this.scaleConnected = true;
                    },
                    onReading: (result) => {
                        this.scaleStable = result.isStable;
                        this.scaleUnderZero = result.weight < 0;
                        this.scaleReadingIsZero = result.isStable && result.weight >= 0 && result.weight.toFixed(2) === '0.00';

                        // Write every reading, zero and negative included, as Pack
                        // does, but only when it changes, so a weight typed over a
                        // steady reading stays.
                        const formatted = result.weight.toFixed(2);
                        if (formatted !== this.lastScaleWeight) {
                            this.lastScaleWeight = formatted;
                            $wire.data.weight = formatted;
                        }
                    },
                    onDisconnect: () => {
                        if (this.lastScaleWeight !== null && String($wire.data.weight) === this.lastScaleWeight) {
                            $wire.data.weight = '';
                        }
                        this.scaleConnected = false;
                        this.scaleStable = true;
                        this.scaleUnderZero = false;
                        this.scaleReadingIsZero = false;
                        this.lastScaleWeight = null;
                        new FilamentNotification()
                            .title('Scale Disconnected')
                            .body('The USB scale disconnected. Reconnect it or type the package weight.')
                            .warning()
                            .send();
                    },
                });
            },
        }"
        x-effect="$wire.scaleReadsTooLight = usesMinimumWeight()"
    >
        <div class="sticky top-0 z-10 mb-4">
            <div class="flex flex-wrap items-center justify-end gap-3">
            @php($lastLabel = $this->lastLabelTarget())
            {{-- Names what it prints: the last label this browser bought, which can be
                 one from Scan & Pack rather than from this page. --}}
            <button
                type="button"
                wire:click="reprintLastLabel"
                {{-- Only one source of `disabled`: Livewire's loading toggle removes the
                     attribute when any request ends, re-enabling a button the server disabled. --}}
                @if (is_string($lastLabel))
                    disabled
                    title="{{ $lastLabel }}"
                @else
                    wire:loading.attr="disabled"
                    title="Reprints {{ $lastLabel['reference'] }}{{ $lastLabel['tracking'] ? ', tracking '.$lastLabel['tracking'] : '' }}, the last label bought in this session."
                @endif
                class="fi-btn fi-color-custom fi-btn-color-gray fi-color-gray fi-size-md fi-btn-size-md gap-1.5 px-3 py-2 text-sm inline-grid grid-flow-col items-center justify-center font-semibold outline-none transition duration-75 focus-visible:ring-2 rounded-lg fi-ac-action fi-ac-btn-action shadow-sm bg-white text-gray-950 hover:bg-gray-50 focus-visible:ring-primary-600/20 dark:bg-white/5 dark:text-white dark:hover:bg-white/10 ring-1 ring-gray-950/10 dark:ring-white/20 disabled:opacity-50 disabled:pointer-events-none"
            >
                <x-filament::icon icon="heroicon-o-printer" class="fi-btn-icon h-5 w-5" />
                <span>Reprint Last Label</span>
                @if (is_array($lastLabel))
                    <span class="font-normal text-gray-500 dark:text-gray-400">({{ $lastLabel['reference'] }})</span>
                @endif
            </button>

            <x-shipping-submit-button
                type="submit"
                form="manual-ship-form"
                wire:loading.attr="disabled"
                wire:target="ship"
                loading-type="wire"
                loading-target="ship"
                :label="$scanToAddEnabled ? 'Pack' : null"
            />
            </div>
        </div>

        {{-- novalidate: every missing field is reported the same way, beside it, by
             the form's own validation, rather than browser bubbles for some and
             inline messages for the rest. --}}
        <form id="manual-ship-form" wire:submit="ship" novalidate class="space-y-6">
            {{ $this->form }}

            </form>
    </div>

    @script
        <script>
            // Filament's unsaved-changes alert compares the whole form, so every
            // scale reading would count as a change. This compares it without
            // the weight, which is what ManualShip::rememberData() hashed.
            const warnOfUnsavedChanges = (event) => {
                const { weight, ...data } = $wire.data;

                if (
                    window.jsMd5(JSON.stringify(data).replace(/\\/g, '')) === $wire.savedDataHash
                    || $wire?.__instance?.effects?.redirect
                ) {
                    return;
                }

                event.preventDefault();
                event.returnValue = true;
            };

            window.addEventListener('beforeunload', warnOfUnsavedChanges);
            $wire.__instance.addCleanup(() => window.removeEventListener('beforeunload', warnOfUnsavedChanges));
        </script>
    @endscript
</x-filament-panels::page>
