<x-filament-panels::page>
    <x-qz-tray />

    @if($package)
        @if(! $this->isShipped())
            @include('filament.components.shipment-floor-banner', ['shipment' => $package->shipment])
        @endif

        <div
            x-data="{
                _scanBuffer: '',
                _scanTimeout: null,

                init() {
                    $wire.set('labelFormat', PrinterSettings.labelFormat());
                    $wire.set('labelDpi', PrinterSettings.labelDpi());
                    $wire.set('hasReportPrinter', PrinterSettings.hasDocumentPrinter());

                    window.QzPrinterStatus.bindLabelPrinter($wire);
                },

                // Press the Buy button, as F12 does, so a scan shows its
                // spinner and cannot buy twice while the first is working.
                clickShipButton() {
                    const button = document.querySelector('[data-scan-command=ship]');
                    if (!button || button.getAttribute('aria-disabled') === 'true') return;

                    if (button.disabled) {
                        new FilamentNotification()
                            .title('No Rate Selected')
                            .body('Choose a rate, then scan Ship again.')
                            .warning()
                            .send();
                        return;
                    }

                    button.click();
                },

                handleGlobalKey(e) {
                    if (e.ctrlKey || e.altKey || e.metaKey) return;

                    const el = document.activeElement;
                    const tag = el?.tagName ?? '';
                    const type = (el?.type ?? '').toLowerCase();
                    const isTextInput = (tag === 'INPUT' && !['radio', 'checkbox', 'button', 'submit', 'reset'].includes(type))
                        || tag === 'TEXTAREA' || tag === 'SELECT';
                    if (isTextInput) return;

                    if (e.key === 'Enter') {
                        const trimmed = this._scanBuffer.trim();
                        this._scanBuffer = '';
                        clearTimeout(this._scanTimeout);
                        // The one command sheet barcode that applies here (ADR-0007).
                        if (trimmed.toUpperCase() === @js(\App\Services\Scanning\ScanCode::forCommand(\App\Enums\ScanCommand::Ship))) {
                            e.preventDefault();
                            this.clickShipButton();
                        }
                        return;
                    }

                    if (e.key.length === 1) {
                        this._scanBuffer += e.key;
                        clearTimeout(this._scanTimeout);
                        this._scanTimeout = setTimeout(() => { this._scanBuffer = ''; }, 1000);
                    }
                },
            }"
            @keydown.window="handleGlobalKey($event)"
            class="grid grid-cols-1 lg:grid-cols-2 gap-6"
        >
            <!-- Package Info -->
            <div class="space-y-6">
                <x-filament::section>
                    <x-slot name="heading">Package Details</x-slot>
                    @php
                        $amazonPrograms = \App\Enums\AmazonOrderProgram::forShipment($package->shipment);
                    @endphp
                    @if($amazonPrograms !== [])
                        <x-slot name="afterHeader">
                            @foreach($amazonPrograms as $amazonProgram)
                                <x-filament::badge :color="$amazonProgram->getColor()">{{ $amazonProgram->getLabel() }}</x-filament::badge>
                            @endforeach
                        </x-slot>
                    @endif

                    <dl class="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt class="font-medium text-gray-500 dark:text-gray-400">Weight</dt>
                            <dd class="mt-1">{{ $package->weight }} lbs</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-500 dark:text-gray-400">Dimensions</dt>
                            <dd class="mt-1">{{ $package->length }}" x {{ $package->width }}" x {{ $package->height }}"</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-500 dark:text-gray-400">Items</dt>
                            @php
                                $lineCount = $package->packageItems->count();
                                $unitCount = (int) $package->packageItems->sum('quantity');
                            @endphp
                            <dd class="mt-1" data-testid="package-item-count">
                                @if($lineCount === $unitCount)
                                    {{ $unitCount }} {{ str('item')->plural($unitCount) }}
                                @else
                                    {{ $lineCount }} {{ str('line')->plural($lineCount) }}, {{ $unitCount }} {{ str('item')->plural($unitCount) }}
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-500 dark:text-gray-400">Box</dt>
                            <dd class="mt-1">{{ $package->boxSize?->label ?? 'Custom' }}</dd>
                        </div>
                        @if($package->shipment->location && app(\App\Services\SettingsService::class)->get('multi_location_enabled', false))
                            <div>
                                <dt class="font-medium text-gray-500 dark:text-gray-400">Ship from</dt>
                                <dd class="mt-1">{{ $package->shipment->location->name }}</dd>
                            </div>
                        @endif
                        @if($deliverByDate)
                            <div>
                                <dt class="font-medium text-gray-500 dark:text-gray-400">Deliver by</dt>
                                <dd class="mt-1 font-semibold text-primary-600 dark:text-primary-400">{{ $deliverByDate }}</dd>
                            </div>
                        @endif
                        @if(!empty($specialServices))
                            <div class="col-span-2" data-testid="package-special-services">
                                <dt class="font-medium text-gray-500 dark:text-gray-400">Special services</dt>
                                <dd class="mt-1 flex flex-wrap gap-1.5">
                                    @foreach($specialServices as $specialService)
                                        @if(!empty($specialService['ruleName']))
                                            <span title="Added by shipping rule “{{ $specialService['ruleName'] }}” — cannot be removed on this page">
                                                <x-filament::badge color="success" size="sm" icon="heroicon-m-lock-closed">{{ $specialService['name'] }} — via {{ $specialService['ruleName'] }}</x-filament::badge>
                                            </span>
                                        @else
                                            <x-filament::badge color="gray" size="sm">{{ $specialService['name'] }}</x-filament::badge>
                                        @endif
                                    @endforeach
                                </dd>
                                @if(collect($specialServices)->contains(fn (array $service): bool => !empty($service['ruleName'])))
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        Rule-added special services apply automatically and cannot be removed here.
                                    </p>
                                @endif
                            </div>
                        @endif
                    </dl>
                </x-filament::section>

                <x-filament::section>
                    <x-slot name="heading">Ship To</x-slot>

                    <address class="not-italic text-sm">
                        <div class="font-medium">{{ $package->shipment->first_name }} {{ $package->shipment->last_name }}</div>
                        @if($package->shipment->company)
                            <div>{{ $package->shipment->company }}</div>
                        @endif
                        <div>{{ $package->shipment->address1 }}</div>
                        @if($package->shipment->address2)
                            <div>{{ $package->shipment->address2 }}</div>
                        @endif
                        <div>{{ $package->shipment->city }}, {{ $package->shipment->state_or_province }} {{ $package->shipment->postal_code }}</div>
                    </address>
                </x-filament::section>

                <x-filament::section>
                    <x-slot name="heading">Items in Package</x-slot>

                    @if($package->packageItems->isEmpty())
                        <p class="text-sm text-gray-500 dark:text-gray-400">No items: manual shipment.</p>
                    @endif
                    <ul class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach($package->packageItems as $item)
                            <li class="py-2 flex justify-between">
                                @if($item->product && \App\Filament\Resources\ProductResource::canEdit($item->product))
                                    <a href="{{ \App\Filament\Resources\ProductResource::getUrl('edit', ['record' => $item->product]) }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $item->product->name }}</a>
                                @else
                                    <span>{{ $item->product?->name ?? $item->shipmentItem?->description ?? $item->barcode }}</span>
                                @endif
                                <span class="text-gray-500">x{{ $item->quantity }}</span>
                            </li>
                        @endforeach
                    </ul>
                </x-filament::section>
            </div>

            <!-- Rate Selection -->
            <div>
                @if($this->isShipped())
                    {{-- Reached only when the label was bought but could not be
                         printed: the print handler keeps the page open so the
                         error banner is seen. Nothing here may buy again. --}}
                    <x-filament::section>
                        <x-slot name="heading">Label Purchased</x-slot>
                        <div class="flex items-start gap-3">
                            <x-filament::icon icon="heroicon-o-check-circle" class="w-6 h-6 text-success-500 flex-shrink-0" />
                            <div class="text-sm text-gray-700 dark:text-gray-300 space-y-1">
                                <p class="font-medium text-gray-900 dark:text-white">
                                    {{ $package->carrier }} {{ $package->serviceDisplayName() }}
                                    @if($package->cost !== null) — ${{ number_format((float) $package->cost, 2) }} @endif
                                </p>
                                @if($package->tracking_number)
                                    <p>Tracking <span class="font-mono">{{ $package->tracking_number }}</span></p>
                                @endif
                                <p class="text-gray-500 dark:text-gray-400">
                                    The label is bought and stored on the package. If it did not print, fix the printer in Workstation Settings and use <strong>Reprint Label</strong>, or reprint it later from the Packages page. Buying another label for this package is not possible here.
                                </p>
                            </div>
                        </div>
                    </x-filament::section>
                @elseif($this->floorBlockReason() !== null)
                    {{-- The purchase refuses a held or gated shipment, so no
                         carrier is asked (`shipment-holds/03`). The banner
                         above says why, and offers the release. --}}
                    <x-filament::section data-testid="rates-held">
                        <x-slot name="heading">Not Rated</x-slot>
                        <div class="flex items-start gap-3">
                            <x-filament::icon icon="heroicon-o-pause-circle" class="w-6 h-6 text-danger-500 flex-shrink-0" />
                            <p class="text-sm text-gray-700 dark:text-gray-300">
                                No rates are fetched and no label can be bought while this shipment is
                                {{ $package->shipment->isOnHold() ? 'on hold' : 'awaiting address validation' }}.
                                Rates appear here once it is released.
                            </p>
                        </div>
                    </x-filament::section>
                @elseif($this->needsShippingMethod())
                    {{-- Nothing is rated or bought without a method
                         (`carrier-catalog-reset/16`). --}}
                    <x-filament::section>
                        <x-slot name="heading">Shipping Method Required</x-slot>
                        <div class="flex items-start gap-3">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" class="w-6 h-6 text-warning-500 flex-shrink-0" />
                            <div class="text-sm text-gray-700 dark:text-gray-300 space-y-3 flex-1">
                                <p>
                                    This shipment has no shipping method, so no rates can be shown and no label can be bought.
                                    @if(filled($package->shipment->shipping_method_reference))
                                        It was imported as <span class="font-mono">{{ $package->shipment->shipping_method_reference }}</span>, which is not mapped to a method.
                                    @endif
                                </p>
                                @if($this->canAssignShippingMethod())
                                    <form wire:submit="assignShippingMethod" class="flex flex-wrap items-start gap-2">
                                        <div class="flex-1 min-w-48">
                                            <x-filament::input.wrapper :valid="! $errors->has('shippingMethodId')">
                                                <x-filament::input.select wire:model="shippingMethodId" aria-label="Shipping method">
                                                    <option value="">Choose a shipping method…</option>
                                                    @foreach($this->getShippingMethodOptions() as $id => $name)
                                                        <option value="{{ $id }}">{{ $name }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                            @error('shippingMethodId')
                                                <p class="mt-1 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                                            @enderror
                                        </div>
                                        <x-filament::button type="submit">Use this method</x-filament::button>
                                    </form>
                                @else
                                    <p class="text-gray-500 dark:text-gray-400">Ask a manager to choose a shipping method for this shipment.</p>
                                @endif
                            </div>
                        </div>
                    </x-filament::section>
                @else
                <x-filament::section>
                    <x-slot name="heading">Select Shipping Rate</x-slot>

                    {{-- The last purchase attempt's refusal, where it happened:
                         the toast fades, and a label sold but not saved must
                         not look like nothing happened. --}}
                    @if($purchaseError)
                        <div class="rounded-lg bg-danger-50 dark:bg-danger-950 p-3 mb-4 border border-danger-300 dark:border-danger-700" data-testid="purchase-error" role="alert">
                            <div class="flex items-start gap-2">
                                <x-filament::icon icon="heroicon-o-x-circle" class="w-5 h-5 flex-shrink-0 text-danger-600 dark:text-danger-400" />
                                <div class="text-sm text-danger-800 dark:text-danger-200">
                                    <p class="font-medium">{{ $purchaseError['title'] }}</p>
                                    <p>{{ $purchaseError['message'] }}</p>
                                </div>
                            </div>
                        </div>
                    @elseif($unfinishedPurchase = $this->unfinishedPurchaseNotice())
                        <div class="rounded-lg bg-warning-50 dark:bg-warning-950 p-3 mb-4 border border-warning-300 dark:border-warning-700" data-testid="unfinished-purchase">
                            <div class="flex items-start gap-2">
                                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="w-5 h-5 flex-shrink-0 text-warning-600 dark:text-warning-400" />
                                <div class="text-sm text-warning-800 dark:text-warning-200">
                                    <p class="font-medium">An earlier label purchase is unfinished</p>
                                    <p>{{ $unfinishedPurchase }}</p>
                                </div>
                            </div>
                        </div>
                    @endif

                    {{-- What customs will hold or refuse, shown before the rates
                         because the purchase runs the same check and refuses
                         on its blocks (ADR-0008 decision 7). --}}
                    @if(!empty($customsFindings))
                        <div class="space-y-2 mb-4" data-testid="customs-findings">
                            @foreach($customsFindings as $finding)
                                @php
                                    $isBlock = $finding['severity'] === 'block';
                                    $directRatesOnly = (bool) ($finding['directRatesOnly'] ?? false);
                                    $blocksLabel = $isBlock && ! $directRatesOnly;
                                @endphp
                                <div class="rounded-lg p-3 border {{ $blocksLabel ? 'bg-danger-50 dark:bg-danger-950 border-danger-300 dark:border-danger-700' : 'bg-warning-50 dark:bg-warning-950 border-warning-300 dark:border-warning-700' }}" data-testid="customs-finding-{{ $finding['code'] }}">
                                    <div class="flex items-start gap-2">
                                        <x-filament::icon icon="{{ $blocksLabel ? 'heroicon-o-x-circle' : 'heroicon-o-exclamation-triangle' }}" class="w-5 h-5 flex-shrink-0 {{ $blocksLabel ? 'text-danger-600 dark:text-danger-400' : 'text-warning-600 dark:text-warning-400' }}" />
                                        <div class="text-sm {{ $blocksLabel ? 'text-danger-800 dark:text-danger-200' : 'text-warning-800 dark:text-warning-200' }}">
                                            <p class="font-medium">{{ $finding['title'] }}{{ $isBlock ? ($directRatesOnly ? ' (blocks direct rates only)' : ' (blocks the label)') : '' }}</p>
                                            <p>
                                                {{ $finding['message'] }}
                                                @if(!empty($finding['fixUrl']))
                                                    <x-filament::link :href="$finding['fixUrl']" size="sm" :color="$blocksLabel ? 'danger' : 'warning'">{{ $finding['fixLabel'] ?? 'Fix this' }}</x-filament::link>
                                                @endif
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    {{-- Rates the carriers quoted but the Shipment's customs terms
                         rule out, named so an empty or short list is never a
                         mystery (ADR-0008 decision 4). --}}
                    @if(!empty($droppedRates))
                        <div class="rounded-lg bg-warning-50 dark:bg-warning-950 p-3 mb-4 border border-warning-300 dark:border-warning-700" data-testid="dropped-rates">
                            <div class="flex items-start gap-2">
                                <x-filament::icon icon="heroicon-o-globe-europe-africa" class="w-5 h-5 flex-shrink-0 text-warning-600 dark:text-warning-400" />
                                <div class="text-sm text-warning-800 dark:text-warning-200 space-y-1">
                                    @if($allRatesDroppedForCustomsTerms)
                                        <p class="font-medium">No rate fits the customs terms of this shipment</p>
                                    @endif
                                    <ul class="space-y-1">
                                        @foreach($droppedRates as $dropped)
                                            <li>
                                                {{ $dropped['reason'] }}
                                                @if(!empty($dropped['fixUrl']))
                                                    <x-filament::link :href="$dropped['fixUrl']" size="sm" color="warning">{{ $dropped['fixLabel'] ?? 'Fix this' }}</x-filament::link>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            </div>
                        </div>
                    @endif

                    {{-- Automation would buy nothing, so nothing is highlighted and
                         this says why, in the words batch ship and Pack use
                         (shipping-rules PRD decision 5). Only beside something to
                         choose: with nothing quoted, the empty state says it. --}}
                    @if($automationDecline && (!empty($rateOptions) || !empty($blindPurchaseOffers)))
                        <div class="rounded-lg bg-warning-50 dark:bg-warning-950 p-3 mb-4 border border-warning-300 dark:border-warning-700" data-testid="automation-decline">
                            <div class="flex items-start gap-2">
                                <x-filament::icon icon="heroicon-o-hand-raised" class="w-5 h-5 flex-shrink-0 text-warning-600 dark:text-warning-400" />
                                <div class="text-sm text-warning-800 dark:text-warning-200 space-y-1">
                                    <p class="font-medium">Automation wouldn't buy a label for this package</p>
                                    <p class="font-medium">{{ $automationDecline['title'] }}</p>
                                    <p>{{ $automationDecline['message'] }}</p>
                                </div>
                            </div>
                        </div>
                    @endif

                    @if(!empty($unratedSources))
                        <p class="text-sm text-gray-500 dark:text-gray-400 mb-4" data-testid="unrated-sources">
                            No rate from {{ \Illuminate\Support\Arr::join($unratedSources, ', ', ' or ') }} for this package.
                        </p>
                    @endif

                    @if(empty($rateOptions) && ! $allRatesDroppedForCustomsTerms)
                        <div class="text-center py-8">
                            <x-filament::icon
                                icon="heroicon-o-exclamation-triangle"
                                class="w-12 h-12 mx-auto text-warning-500"
                            />
                            <p class="mt-2 text-gray-500 dark:text-gray-400">No shipping rates available for this package.</p>
                            <p class="text-sm text-gray-400 dark:text-gray-500">Check the warnings above, or ask a manager to check this shipment's shipping method.</p>
                        </div>
                    @endif
                    @if(!empty($rateOptions))
                        @if($allRatesLate && $deliverByDate)
                            <div class="rounded-lg bg-warning-50 dark:bg-warning-950 p-4 mb-4 border border-warning-300 dark:border-warning-700">
                                <div class="flex items-center gap-2">
                                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="w-5 h-5 text-warning-600 dark:text-warning-400" />
                                    <p class="text-sm font-medium text-warning-800 dark:text-warning-200">
                                        No options meet the deliver-by date of {{ $deliverByDate }}
                                    </p>
                                </div>
                            </div>
                        @endif
                        {{-- Selection is read from the server state rather than mirrored
                             in Alpine: a blind purchase below can take the selection away
                             from this list, and two copies of "what is selected" would
                             disagree the moment it does. --}}
                        <div class="space-y-2" x-data="{ get selected() { return $wire.selectedRateIndex === null ? null : Number($wire.selectedRateIndex) } }">
                            @foreach($rateOptions as $index => $rate)
                                @php
                                    // Shown so the packer sees why, never selectable: nothing
                                    // buys a deactivated service or carrier.
                                    $inactiveReason = $rate['inactive'] ?? null;
                                    $logoFile = match(strtolower($rate['carrier'] ?? '')) {
                                        'usps' => 'usps-logo.svg',
                                        'fedex' => 'fedex-logo.svg',
                                        'ups' => 'ups-logo.svg',
                                        default => null,
                                    };
                                @endphp
                                @if($inactiveReason)
                                <label
                                    wire:key="rate-{{ $index }}"
                                    title="{{ $inactiveReason }}"
                                    class="flex items-center gap-3 p-3 rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900 opacity-60 cursor-not-allowed"
                                >
                                    <input
                                        type="radio"
                                        value="{{ $index }}"
                                        disabled
                                        class="text-gray-400"
                                    >
                                @else
                                <label
                                    wire:key="rate-{{ $index }}"
                                    x-bind:class="selected === {{ $index }}
                                        ? 'border-primary-500 bg-primary-50 dark:bg-primary-950 dark:border-primary-500'
                                        : 'border-gray-200 dark:border-gray-700 hover:border-gray-300 dark:hover:border-gray-600'"
                                    class="flex items-center gap-3 p-3 rounded-lg border cursor-pointer transition-colors"
                                >
                                    <input
                                        type="radio"
                                        wire:model.live="selectedRateIndex"
                                        value="{{ $index }}"
                                        class="text-primary-600 focus:ring-primary-500"
                                    >
                                @endif
                                    <div class="flex-1 min-w-0">
                                        {{-- Badges wrap to a second line rather than squeeze the
                                             names: a carrier with no logo is spelled out, and its
                                             badges were being cut to "via Am…". --}}
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium text-sm text-gray-900 dark:text-white">
                                            @if($logoFile)
                                                <img src="{{ asset('images/' . $logoFile) }}" class="h-5 w-auto flex-shrink-0" alt="{{ $rate['carrier'] }}">
                                            @else
                                                <span class="whitespace-nowrap">{{ $rate['carrier'] }}</span>
                                            @endif
                                            {{-- Wraps: a name like "Ground Advantage Machinable Cubic Non-Soft Pack Tier 2" otherwise runs under the price. --}}
                                            <span class="min-w-0 break-words">{{ $rate['serviceName'] }}</span>
                                            @php
                                                $resoldVia = match($rate['observedService']['source'] ?? null) {
                                                    'amazon' => 'via Amazon',
                                                    'shopify' => 'via Shopify',
                                                    default => null,
                                                };
                                                $ruleAnnotations = $rate['ruleAnnotations'] ?? [];
                                            @endphp
                                            @if($resoldVia)
                                                {{-- The carrier shown is the one carrying the parcel; the
                                                     postage is bought from the channel, not on our account. --}}
                                                <x-filament::badge color="gray" size="sm">{{ $resoldVia }}</x-filament::badge>
                                            @endif
                                            @if(!empty($ruleAnnotations['selected']['label']))
                                                <x-filament::badge color="primary" size="sm" data-testid="rate-selected-badge">{{ $ruleAnnotations['selected']['label'] }}</x-filament::badge>
                                            @endif
                                            @if(!empty($ruleAnnotations['addedBy']))
                                                <x-filament::badge color="info" size="sm" data-testid="rate-added-badge">Added by: {{ implode(', ', array_column($ruleAnnotations['addedBy'], 'ruleName')) }}</x-filament::badge>
                                            @endif
                                            @if(!empty($ruleAnnotations['skippedByAutomation']))
                                                <span title="Automation will not buy this rate, but you can still select and buy it here">
                                                    <x-filament::badge color="warning" size="sm" data-testid="rate-skipped-badge">Skipped by automation: {{ implode(', ', array_column($ruleAnnotations['skippedByAutomation'], 'ruleName')) }}</x-filament::badge>
                                                </span>
                                            @endif
                                            @if($inactiveReason)
                                                <x-filament::badge color="gray" size="sm">Inactive</x-filament::badge>
                                            @endif
                                            @if(!empty($rate['dutiesDecidedBy']))
                                                <x-filament::badge color="info" size="sm">Duties: decided by {{ $rate['dutiesDecidedBy'] }}</x-filament::badge>
                                            @endif
                                            @if(!empty($rate['dutiesCharge']))
                                                <x-filament::badge color="warning" size="sm">{{ $rate['dutiesCharge'] }}</x-filament::badge>
                                            @endif
                                            @isset($rate['otdrProtection'])
                                                @if($rate['otdrProtection']['protected'])
                                                    <x-filament::badge color="success" size="sm" title="OTDR protected: a late arrival does not count against your on-time delivery rate">Protected if late</x-filament::badge>
                                                @else
                                                    <x-filament::badge color="warning" size="sm" title="Not OTDR protected: a late arrival counts against your on-time delivery rate">Not protected if late</x-filament::badge>
                                                @endif
                                            @endisset
                                        </div>
                                        @if($inactiveReason)
                                            <div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                                {{ $inactiveReason }} It cannot be bought until it is reactivated.
                                            </div>
                                        @endif
                                        @if(!empty($rate['otdrProtection']['reasons']))
                                            <div class="text-xs text-warning-700 dark:text-warning-400 mt-0.5">
                                                Not protected: {{ implode('; ', $rate['otdrProtection']['reasons']) }}
                                            </div>
                                        @endif
                                        @if(!empty($formRateOptionDescriptions[$index]) || isset($rate['delivery']))
                                            <div class="flex flex-wrap items-center gap-2 text-sm text-gray-600 dark:text-gray-300 mt-0.5">
                                                @if(!empty($formRateOptionDescriptions[$index]))
                                                    <span>{{ $formRateOptionDescriptions[$index] }}</span>
                                                @endif
                                                {{-- Against the due-by date; on time needs no badge. --}}
                                                @if(($rate['delivery'] ?? null) === \App\Enums\DeliveryEstimate::Late->value)
                                                    <x-filament::badge color="danger" size="sm">Late</x-filament::badge>
                                                @elseif(($rate['delivery'] ?? null) === \App\Enums\DeliveryEstimate::Unknown->value)
                                                    <x-filament::badge color="gray" size="sm">No delivery estimate</x-filament::badge>
                                                @endif
                                            </div>
                                        @endif
                                        @if(!empty($rate['billableWeightNotice']))
                                            <div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5" data-testid="rate-billable-weight">
                                                {{ $rate['billableWeightNotice'] }}
                                            </div>
                                        @endif
                                        @if(!empty($rate['specialServices']['applied']) || !empty($rate['specialServices']['stripped']))
                                            <div class="flex flex-wrap gap-1 mt-1">
                                                @foreach($rate['specialServices']['applied'] ?? [] as $serviceName)
                                                    @php
                                                        $serviceRule = $rate['specialServices']['ruleAttribution'][$serviceName] ?? null;
                                                    @endphp
                                                    @if($serviceRule)
                                                        <span title="Added by shipping rule “{{ $serviceRule['ruleName'] }}” — cannot be removed on this page">
                                                            <x-filament::badge color="success" size="sm" icon="heroicon-m-lock-closed">{{ $serviceName }} — via {{ $serviceRule['ruleName'] }}</x-filament::badge>
                                                        </span>
                                                    @else
                                                        <x-filament::badge color="success" size="sm">{{ $serviceName }}</x-filament::badge>
                                                    @endif
                                                @endforeach
                                                @foreach($rate['specialServices']['stripped'] ?? [] as $serviceName)
                                                    @php
                                                        $serviceRule = $rate['specialServices']['ruleAttribution'][$serviceName] ?? null;
                                                    @endphp
                                                    <span title="{{ $serviceRule ? "Requested by shipping rule “{$serviceRule['ruleName']}”, but not available for this carrier service — the label will be purchased without it" : 'Not available for this carrier service — the label will be purchased without it' }}">
                                                        <x-filament::badge color="gray" size="sm"><s>{{ $serviceName }}@if($serviceRule) — via {{ $serviceRule['ruleName'] }}@endif</s></x-filament::badge>
                                                    </span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                    {{-- What the packer is choosing on, so it is the most prominent thing in the row. --}}
                                    <div class="flex-shrink-0 text-right text-base font-semibold tabular-nums text-gray-950 dark:text-white" data-testid="rate-price">
                                        {{ empty($rate['priceUnknown']) ? '$'.number_format((float) $rate['price'], 2) : 'Price set at purchase' }}
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    @endif

                    @if(!empty($hiddenOffers) && ($hiddenOffers['count'] ?? 0) > 0)
                        @php
                            $hiddenCount = (int) $hiddenOffers['count'];
                            $hiddenQuoted = (int) ($hiddenOffers['quotedCount'] ?? $hiddenCount);
                            $hiddenBlind = (int) ($hiddenOffers['blindCount'] ?? 0);
                            $hiddenNoun = match (true) {
                                $hiddenBlind === 0 => str('rate')->plural($hiddenCount),
                                $hiddenQuoted === 0 => str('option')->plural($hiddenCount),
                                default => str('offer')->plural($hiddenCount),
                            };
                            $hiddenRuleWord = str('rule')->plural(count($hiddenOffers['ruleNames'] ?? []));
                        @endphp
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" data-testid="hidden-rates-notice">
                            <div class="flex items-center gap-1.5">
                                <x-filament::icon icon="heroicon-o-eye-slash" class="h-4 w-4 flex-shrink-0 text-gray-400 dark:text-gray-500" />
                                <span>
                                    {{ $hiddenCount }} {{ $hiddenNoun }} hidden by {{ $hiddenRuleWord }}:
                                    <span class="font-medium text-gray-900 dark:text-white">{{ implode(', ', $hiddenOffers['ruleNames'] ?? []) }}</span>
                                </span>
                            </div>
                            @if(!empty($ruleTrace))
                                <button
                                    type="button"
                                    x-on:click="$dispatch('open-section', { id: 'shipping-rules-panel' }); document.getElementById('shipping-rules-panel')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })"
                                    class="font-medium text-primary-600 hover:underline dark:text-primary-400"
                                >
                                    View shipping rules
                                </button>
                            @endif
                        </div>
                    @endif

                    {{-- Priced rates end here. What follows is not one, and is
                         separated deliberately: Shopify Shipping reports no
                         price and no service, before or after the purchase, so
                         it is never sorted, ranked or compared against the list
                         above (ADR-0003 decisions 5 and 6). --}}
                    @if(!empty($blindPurchaseOffers))
                        <div class="mt-6 border-t border-gray-200 dark:border-gray-700 pt-4 space-y-2">
                            <div class="rounded-lg bg-warning-50 dark:bg-warning-950 p-3 border border-warning-300 dark:border-warning-700">
                                <div class="flex items-start gap-2">
                                    <x-filament::icon icon="heroicon-o-eye-slash" class="w-5 h-5 flex-shrink-0 text-warning-600 dark:text-warning-400" />
                                    <div class="text-sm text-warning-800 dark:text-warning-200">
                                        <p class="font-medium">Bought without a price or a service</p>
                                        <p class="mt-0.5 text-xs">
                                            These options are not quotes. The carrier, the service and the cost are
                                            chosen by the seller and are not reported back — not before the purchase,
                                            and not after it. Nothing here can be compared with the rates above.
                                        </p>
                                    </div>
                                </div>
                            </div>

                            @foreach($blindPurchaseOffers as $offer)
                                <label
                                    wire:key="blind-{{ $offer['id'] }}"
                                    x-bind:class="$wire.selectedBlindOfferId === @js($offer['id'])
                                        ? 'border-warning-500 bg-warning-50 dark:bg-warning-950 dark:border-warning-500'
                                        : 'border-dashed border-gray-300 dark:border-gray-600 hover:border-gray-400 dark:hover:border-gray-500'"
                                    class="flex items-center gap-3 p-3 rounded-lg border cursor-pointer transition-colors"
                                >
                                    <input
                                        type="radio"
                                        wire:model.live="selectedBlindOfferId"
                                        value="{{ $offer['id'] }}"
                                        class="text-warning-600 focus:ring-warning-500"
                                    >
                                    <div class="flex-1 min-w-0">
                                        @php
                                            $blindAnnotations = $offer['ruleAnnotations'] ?? [];
                                        @endphp
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium text-sm text-gray-900 dark:text-white">
                                            <span>{{ $offer['sourceLabel'] }}</span>
                                            <span>{{ $offer['selectionLabel'] }}</span>
                                            @if(!empty($blindAnnotations['selected']['label']))
                                                <x-filament::badge color="primary" size="sm" data-testid="blind-selected-badge">{{ $blindAnnotations['selected']['label'] }}</x-filament::badge>
                                            @endif
                                            @if(!empty($blindAnnotations['addedBy']))
                                                <x-filament::badge color="info" size="sm" data-testid="blind-added-badge">Added by: {{ implode(', ', array_column($blindAnnotations['addedBy'], 'ruleName')) }}</x-filament::badge>
                                            @endif
                                            @if(!empty($blindAnnotations['skippedByAutomation']))
                                                <span title="Automation will not buy this option, but you can still select and buy it here">
                                                    <x-filament::badge color="warning" size="sm" data-testid="blind-skipped-badge">Skipped by automation: {{ implode(', ', array_column($blindAnnotations['skippedByAutomation'], 'ruleName')) }}</x-filament::badge>
                                                </span>
                                            @endif
                                            @if(!empty($offer['dutiesDecidedBy']))
                                                <x-filament::badge color="info" size="sm">Duties: decided by {{ $offer['dutiesDecidedBy'] }}</x-filament::badge>
                                            @endif
                                        </div>
                                        <div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                            Price and service unknown until purchase — you will be asked to confirm
                                        </div>
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    @endif
                </x-filament::section>

                {{-- Why the default is what it is: matched (and unreadable) rules
                     shown first, with non-matching rules tucked behind a toggle
                     (shipping-rules-redesign PRD decision 5). Read-only. --}}
                @if(!empty($ruleTrace))
                    @php
                        $activeRuleTrace = array_values(array_filter(
                            $ruleTrace,
                            fn (array $entry): bool => ($entry['outcome'] ?? 'not_matched') !== 'not_matched',
                        ));
                        $nonMatchingRuleTrace = array_values(array_filter(
                            $ruleTrace,
                            fn (array $entry): bool => ($entry['outcome'] ?? 'not_matched') === 'not_matched',
                        ));
                        $hasActiveRules = $activeRuleTrace !== [];
                        $nonMatchingCount = count($nonMatchingRuleTrace);
                        $totalRuleCount = count($ruleTrace);
                    @endphp
                    <x-filament::section
                        collapsible
                        :collapsed="! $hasActiveRules"
                        id="shipping-rules-panel"
                        collapse-id="shipping-rules-panel"
                        class="mt-6"
                        data-testid="shipping-rules-panel"
                    >
                        <x-slot name="heading">Shipping rules</x-slot>
                        <x-slot name="description">
                            @if($hasActiveRules)
                                What shipping rules applied to this package.
                            @else
                                No shipping rules matched this package — {{ $totalRuleCount }} {{ str('rule')->plural($totalRuleCount) }} checked
                            @endif
                        </x-slot>

                        @if($hasActiveRules)
                            <ul class="divide-y divide-gray-200 dark:divide-gray-700 text-sm" data-testid="matched-rules-list">
                                @foreach($activeRuleTrace as $entry)
                                    @include('filament.pages.partials.ship-rule-trace-item', ['entry' => $entry, 'keyPrefix' => 'rule-trace'])
                                @endforeach
                            </ul>

                            @if($nonMatchingCount > 0)
                                <div class="mt-3 pt-3 border-t border-gray-200 dark:border-gray-700">
                                    <button
                                        type="button"
                                        wire:click="toggleNonMatchingRules"
                                        data-testid="toggle-non-matching-rules"
                                        class="text-xs font-medium text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-200"
                                    >
                                        @if($showNonMatchingRules)
                                            Hide {{ $nonMatchingCount }} non-matching {{ str('rule')->plural($nonMatchingCount) }}
                                        @else
                                            Show {{ $nonMatchingCount }} non-matching {{ str('rule')->plural($nonMatchingCount) }}
                                        @endif
                                    </button>

                                    @if($showNonMatchingRules)
                                        <ul class="mt-2 divide-y divide-gray-200 dark:divide-gray-700 text-sm" data-testid="non-matching-rules-list">
                                            @foreach($nonMatchingRuleTrace as $entry)
                                                @include('filament.pages.partials.ship-rule-trace-item', ['entry' => $entry, 'keyPrefix' => 'rule-trace-nomatch'])
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                            @endif
                        @else
                            <ul class="divide-y divide-gray-200 dark:divide-gray-700 text-sm" data-testid="non-matching-rules-list">
                                @foreach($nonMatchingRuleTrace as $entry)
                                    @include('filament.pages.partials.ship-rule-trace-item', ['entry' => $entry, 'keyPrefix' => 'rule-trace-nomatch'])
                                @endforeach
                            </ul>
                        @endif

                        @if($rulesUrl = $this->shippingRulesUrl())
                            <p class="mt-3 text-sm">
                                <x-filament::link :href="$rulesUrl">Open Shipping Rules</x-filament::link>
                            </p>
                        @endif
                    </x-filament::section>
                @endif
                @endif
            </div>
        </div>
    @else
        <div class="text-center py-16">
            <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-full bg-primary-50 dark:bg-primary-950">
                <x-filament::icon icon="heroicon-o-cube" class="w-8 h-8 text-primary-500" />
            </div>
            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">No Package Selected</h3>
            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Open a package from Scan & Pack to ship it.</p>
            <x-filament::button
                href="{{ $returnUrl }}"
                tag="a"
                class="mt-4"
            >
                Go Back
            </x-filament::button>
        </div>
    @endif

    <x-filament::modal id="customs-weight-override" width="md">
        <x-slot name="heading">Customs Weight Mismatch</x-slot>
        <x-slot name="description">
            {{ $customsWeightMessage }}
        </x-slot>
        <x-slot name="footerActions">
            @if($package?->shipment)
                <x-filament::button
                    tag="a"
                    href="{{ \App\Filament\Pages\Pack::getUrl(['shipment_id' => $package->shipment->id]) }}"
                    icon="heroicon-o-scale"
                >
                    Back to Pack to Reweigh
                </x-filament::button>
            @endif
            <x-filament::button color="gray" wire:click="confirmCustomsWeightOverride">
                Override & Ship
            </x-filament::button>
        </x-slot>
    </x-filament::modal>

    <x-filament::modal id="declared-weight-override" width="md">
        <x-slot name="heading">Declared Weight Exceeds Package Weight</x-slot>
        <x-slot name="description">
            {{ $declaredWeightMessage }}
        </x-slot>
        <x-slot name="footerActions">
            <x-filament::button color="warning" wire:click="confirmDeclaredWeightOverride">
                Try anyway at the scale weight
            </x-filament::button>
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'declared-weight-override' })">
                Cancel
            </x-filament::button>
        </x-slot>
    </x-filament::modal>

    <x-filament::modal id="blind-purchase-confirm" width="md">
        <x-slot name="heading">Buy without a price or a service?</x-slot>
        <x-slot name="description">
            This label is bought on the seller's account. They choose the carrier and the service
            themselves, and report neither back — so the cost will not appear against this package,
            the service will stay unknown, and the label cannot be voided from PolyBag.
        </x-slot>
        <x-slot name="footerActions">
            <x-filament::button color="warning" wire:click="confirmBlindPurchase">
                I understand — buy the label
            </x-filament::button>
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'blind-purchase-confirm' })">
                Cancel
            </x-filament::button>
        </x-slot>
    </x-filament::modal>

    <x-filament-actions::modals />

    <x-legal-disclaimers :show="['fedex']" />
</x-filament-panels::page>
