<x-filament-panels::page>
    <x-qz-tray />
    <x-scale-script />
    <x-dimensional-weight-script />

    @if($shipment?->location && app(\App\Services\SettingsService::class)->get('multi_location_enabled', false))
        <div class="rounded-lg border border-primary-300 bg-primary-50 px-4 py-3 text-sm font-medium text-primary-800 dark:border-primary-700 dark:bg-primary-950 dark:text-primary-200">
            Packing from {{ $shipment->location->name }}
        </div>
    @endif

    @if($shipment)
        @include('filament.components.shipment-floor-banner', ['shipment' => $shipment])
    @endif

    <div
        x-data="{
            scaleConnected: false,
            scaleConnecting: false,
            scaleStable: true,
            scaleUnderZero: false,
            scaleReadingIsZero: false,
            minimumWeight: @js(\App\DataTransferObjects\PackageDrafts\Measurements::MINIMUM_SCALE_WEIGHT),
            autoShipEnabled: @js((bool) auth()->user()->auto_ship_enabled),
            labelFormat: PrinterSettings.labelFormat(),
            labelDpi: PrinterSettings.labelDpi(),
            hasReportPrinter: PrinterSettings.hasDocumentPrinter(),
            packingItems: @js($packingItems),
            transparencyEnabled: @js($transparencyEnabled),
            scanToAddMode: @js($scanToAddMode),
            packingValidationEnabled: @js($packingValidationEnabled),
            boxSizes: @js($boxSizes),
            boxSizeId: @js($boxSizeId),
            weight: @js($weight),
            height: @js($height),
            width: @js($width),
            length: @js($length),
            hasDraft: @js($hasDraft),
            draftSavedAt: @js($draftSavedAt),
            saveTimer: null,
            lastScaleWeight: null,
            input: '',
            hasShipment: {{ $shipment ? 'true' : 'false' }},
            // On hold or behind the validation gate: nothing is packed, saved
            // or shipped until it is released (`shipment-holds/03`).
            blocked: @js($this->floorBlockReason() !== null),
            blockedTitle: @js($this->floorBlockTitle()),
            blockedMessage: @js($this->floorBlockReason() !== null ? $this->floorBlockMessage() : null),
            scanCodePrefix: @js(\App\Services\Scanning\ScanCode::PREFIX),
            commandCodes: @js($this->scanCommandCodes()),
            pendingTransparencyKey: null,
            transparencyInput: '',
            showTransparencyModal: false,
            isShipping: false,
            misScan: null,
            misScanRefused: 0,
            misScanPulse: false,
            lastScanAt: 0,

            init() {
                // Save packing progress as it changes, so a package can be set
                // aside and resumed. Debounced: a scan changes several fields at
                // once, and a scale settling changes the weight many times.
                for (const field of ['packingItems', 'boxSizeId', 'weight', 'height', 'width', 'length']) {
                    this.$watch(field, () => this.queueSave());
                }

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
                        const formatted = result.weight.toFixed(2);
                        if (formatted !== this.lastScaleWeight) {
                            this.lastScaleWeight = formatted;
                            this.weight = formatted;
                        }
                    },
                    onDisconnect: () => {
                        if (this.lastScaleWeight !== null && String(this.weight) === this.lastScaleWeight) {
                            this.weight = '';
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

            resetForNextShipment() {
                clearTimeout(this.saveTimer);
                // Clear hasShipment first so the watchers below never queue a stale saveDraft().
                this.hasShipment = false;
                this.packingItems = [];
                this.boxSizeId = null;
                this.weight = '';
                this.lastScaleWeight = null;
                this.height = '';
                this.width = '';
                this.length = '';
                this.hasDraft = false;
                this.draftSavedAt = null;
                this.pendingTransparencyKey = null;
                this.transparencyInput = '';
                this.showTransparencyModal = false;
                this.misScan = null;
                this.misScanRefused = 0;
                this.input = '';

                const packPath = new URL(@js(\App\Filament\Pages\Pack::getUrl()), window.location.origin).pathname;
                if (window.location.pathname !== packPath) {
                    window.history.replaceState(window.history.state, '', packPath);
                }

                this.$nextTick(() => this.$refs.scanInput?.focus());
            },

            handleScan() {
                if (this.isShipping) return;
                const trimmed = this.input.trim();

                if (this.misScan) {
                    this.input = '';
                    this.handleScanWhileStopped(trimmed);
                    return;
                }

                if (!trimmed) return;

                // A PolyBag code comes first and is never a product or
                // reference (ADR-0007): commands and active boxes apply here,
                // the rest on the server.
                const upper = trimmed.toUpperCase();
                if (upper.startsWith(this.scanCodePrefix)) {
                    const command = this.commandCodes[upper];
                    const boxSizeId = this.hasShipment ? this.activeBoxSizeIdForScanCode(upper) : undefined;

                    if (command) {
                        this.executeCommand(command);
                    } else if (boxSizeId !== undefined) {
                        if (!this.refuseWhileBlocked()) this.scanBox(boxSizeId);
                    } else {
                        $wire.openScanCode(trimmed);
                    }

                    this.input = '';
                    return;
                }

                if (!this.hasShipment) {
                    $wire.navigateToShipment(trimmed);
                    this.input = '';
                    return;
                }

                if (this.refuseWhileBlocked()) {
                    this.input = '';
                    return;
                }

                if (this.scanToAddMode) {
                    $wire.addItemByScan(trimmed);
                } else {
                    this.scanProduct(trimmed);
                }

                this.input = '';
            },

            // A blocked Shipment takes no items, box or Ship: say why. Returns
            // whether it refused.
            refuseWhileBlocked() {
                if (!this.hasShipment || !this.blocked) return false;

                new FilamentNotification()
                    .title(this.blockedTitle)
                    .body(this.blockedMessage)
                    .danger()
                    .send();
                this.playErrorTone();

                return true;
            },

            // The ID of the active box a Box Size code names, read as a number so
            // leading zeros read as the server's parser reads them. An inactive
            // or deleted box is left to the server to report.
            activeBoxSizeIdForScanCode(upper) {
                const match = upper.match(new RegExp(`^${this.scanCodePrefix}B(\\d{1,18})$`));
                const id = match ? Number(match[1]) : 0;

                return id > 0 && this.boxSizes[id] ? id : undefined;
            },

            executeCommand(name) {
                const commands = {
                    SHIP: () => this.shipPackage(),
                    REPRINT: () => $wire.reprintLastLabel(),
                    VOID: () => $wire.cancelLastLabel(),
                    ZERO: () => this.zeroScale(),
                    CLEAR: () => this.clearShipment(),
                    NEXT: () => this.packNextItem(),
                    OK: () => new FilamentNotification()
                        .title('Nothing to Confirm')
                        .body('OK acknowledges an alert on screen, and none is open.')
                        .warning()
                        .send(),
                };

                return commands[name]?.();
            },

            async zeroScale() {
                if (!this.scaleConnected) {
                    new FilamentNotification()
                        .title('Scale Not Connected')
                        .body('Connect the scale before using the zero command.')
                        .danger()
                        .send();
                    return;
                }

                try {
                    await ScaleUtils.zero();
                    this.weight = '0.00';
                    this.lastScaleWeight = '0.00';

                    new FilamentNotification()
                        .title('Scale Zero Command Sent')
                        .body('The scale should now read 0.00 lbs.')
                        .success()
                        .send();
                } catch (error) {
                    new FilamentNotification()
                        .title('Could Not Zero Scale')
                        .body(error.message || 'Wait for a stable reading and try again.')
                        .warning()
                        .send();
                }
            },

            clearShipment() {
                if (this.hasShipment) {
                    window.location.href = '/pack';
                }
            },

            // The chosen box as the packer reads it.
            boxName() {
                return this.boxSizes[this.boxSizeId]?.label ?? '';
            },

            scanBox(id) {
                const box = this.boxSizes[id];
                this.boxSizeId = box.id;
                this.height = box.height;
                this.width = box.width;
                this.length = box.length;
            },

            scanProduct(barcode) {
                // An order can list one product on several lines.
                const matches = item => item.barcode === barcode || item.sku === barcode;
                const item = this.packingItems.find(matches);
                if (!item) {
                    this.stopPacking('Wrong item', `${barcode} is not on this order.`, 'Take it out of the box.');
                    return;
                }

                const idx = this.packingItems.findIndex(item => matches(item) && item.packed < item.quantity);
                if (idx === -1) {
                    this.stopPacking(
                        'Extra unit',
                        `Every ${item.name || barcode} on this order is already packed.`,
                        'Take the extra unit out of the box.'
                    );
                    return;
                }

                this.packItem(idx);
            },

            // Demo installs only (the server sends NEXT nowhere else): pack the
            // first line still short, exactly as scanning its barcode would.
            packNextItem() {
                if (!this.hasShipment) {
                    new FilamentNotification()
                        .title('No Shipment Loaded')
                        .body('Scan a pack slip before packing items.')
                        .warning()
                        .send();
                    return;
                }

                if (this.refuseWhileBlocked()) return;

                const idx = this.packingItems.findIndex(item => item.packed < item.quantity);
                if (idx === -1) {
                    new FilamentNotification()
                        .title('Nothing Left to Pack')
                        .body('Every item on this order is packed.')
                        .warning()
                        .send();
                    return;
                }

                this.packItem(idx);
            },

            packItem(idx) {
                if (this.transparencyEnabled && this.packingItems[idx].transparency) {
                    this.pendingTransparencyKey = idx;
                    this.showTransparencyModal = true;
                    this.$nextTick(() => {
                        const input = this.$refs.transparencyInput;
                        if (input) input.focus();
                    });
                } else {
                    this.packingItems[idx].packed++;
                }
            },

            addScannedProduct(product) {
                const existingIdx = this.packingItems.findIndex(item => item.product_id === product.product_id);
                if (existingIdx !== -1) {
                    this.packingItems[existingIdx].packed++;
                    this.packingItems[existingIdx].quantity++;
                } else {
                    this.packingItems.push({
                        product_id: product.product_id,
                        sku: product.sku,
                        barcode: product.barcode,
                        name: product.name,
                        quantity: 1,
                        packed: 1,
                        value: product.value ?? null,
                        transparency_codes: [],
                    });
                }
            },

            incrementItem(idx) {
                this.packingItems[idx].packed++;
                this.packingItems[idx].quantity++;
            },

            decrementItem(idx) {
                if (this.packingItems[idx].packed <= 1) {
                    this.packingItems.splice(idx, 1);
                } else {
                    this.packingItems[idx].packed--;
                    this.packingItems[idx].quantity--;
                }
            },

            // Take one unit back out of the box. A Transparency code belongs to
            // one unit, so the line gives up its last-scanned code with it.
            unpackItem(idx) {
                const item = this.packingItems[idx];
                if (!item || item.packed <= 0) return;

                item.packed--;
                const codes = item.transparency_codes || [];
                if (codes.length > item.packed) {
                    item.transparency_codes = codes.slice(0, item.packed);
                }
                this.$refs.scanInput?.focus();
            },

            hasPackedItems() {
                return this.packingItems.some(item => item.packed > 0);
            },

            // Start the box over: every item back out, with its Transparency
            // codes. The box and measurements stay, since they describe the
            // carton, not what is in it. Confirmed in the unpack-all modal.
            unpackAll() {
                if (!this.hasPackedItems()) return;

                if (this.scanToAddMode) {
                    this.packingItems = [];
                } else {
                    this.packingItems = this.packingItems.map(item => ({ ...item, packed: 0, transparency_codes: [] }));
                }
                this.$refs.scanInput?.focus();
            },

            // A scan that may have put the wrong thing in the box stops packing
            // until the packer acknowledges it. The overlay is the signal; the
            // tone is extra, since many stations have no speakers.
            stopPacking(title, detail, instruction) {
                this.misScan = { title, detail, instruction };
                this.misScanRefused = 0;
                this.lastScanAt = Date.now();
                this.playErrorTone();
                this.$nextTick(() => this.$refs.scanInput?.focus());
            },

            // While stopped, only OK or an Enter with nothing typed continues.
            // A scanner ends every scan with Enter, so any other scan is
            // refused rather than processed, or the packer would carry on
            // without looking up.
            handleScanWhileStopped(trimmed) {
                // A scanner set to end with CR+LF sends a second Enter right
                // behind each scan: the one that raised the alert, and every
                // one refused since. That Enter must not answer the alert.
                if (trimmed === '' && Date.now() - this.lastScanAt < 500) return;

                if (trimmed === '' || this.commandCodes[trimmed.toUpperCase()] === 'OK') {
                    this.acknowledgeMisScan();
                    return;
                }

                this.misScanRefused++;
                this.lastScanAt = Date.now();
                this.misScanPulse = true;
                setTimeout(() => { this.misScanPulse = false; }, 200);
                this.playErrorTone();
            },

            acknowledgeMisScan() {
                this.misScan = null;
                this.misScanRefused = 0;
                this.input = '';
                this.$nextTick(() => this.$refs.scanInput?.focus());
            },

            playErrorTone() {
                try {
                    const context = new AudioContext();
                    const oscillator = context.createOscillator();
                    const gain = context.createGain();
                    oscillator.type = 'square';
                    oscillator.frequency.value = 220;
                    gain.gain.value = 0.15;
                    oscillator.connect(gain).connect(context.destination);
                    oscillator.onended = () => context.close();
                    oscillator.start();
                    oscillator.stop(context.currentTime + 0.4);
                } catch {
                    // No audio device, or the browser refused: the overlay is enough.
                }
            },

            submitTransparency() {
                if (this.pendingTransparencyKey === null) {
                    this.closeTransparencyModal();
                    return;
                }

                const code = this.transparencyInput.trim();
                if (code.length < 29 || code.length > 38) {
                    new FilamentNotification()
                        .title('Invalid Code')
                        .body('Transparency code must be 29-38 characters')
                        .danger()
                        .send();
                    return;
                }

                const key = this.pendingTransparencyKey;
                this.packingItems[key].packed++;
                if (!this.packingItems[key].transparency_codes) {
                    this.packingItems[key].transparency_codes = [];
                }
                this.packingItems[key].transparency_codes.push(code);

                this.closeTransparencyModal();
            },

            closeTransparencyModal() {
                this.showTransparencyModal = false;
                this.pendingTransparencyKey = null;
                this.transparencyInput = '';
                this.$nextTick(() => {
                    this.$refs.scanInput?.focus();
                });
            },

            hasPackingProgress() {
                return !!this.boxSizeId
                    || !!(this.height && this.width && this.length)
                    || this.packingItems.some(item => item.packed > 0);
            },

            // A weight alone is not progress: it is often the last box still on
            // the scale, and would create a Package Draft for a shipment nobody
            // has started packing. Once a draft exists, every change is saved,
            // or removing the last item would come back on the next visit.
            queueSave() {
                clearTimeout(this.saveTimer);
                if (!this.hasShipment || this.isShipping || this.blocked) return;
                if (!this.hasDraft && !this.hasPackingProgress()) return;

                this.saveTimer = setTimeout(async () => {
                    this.hasDraft = true;
                    const savedAt = await $wire.saveDraft(
                        this.packingItems,
                        this.boxSizeId,
                        String(this.weight ?? ''),
                        String(this.height ?? ''),
                        String(this.width ?? ''),
                        String(this.length ?? '')
                    );
                    if (savedAt) this.draftSavedAt = savedAt;
                }, 500);
            },

            // A parcel lighter than the scale can resolve settles at a stable
            // 0.00. A scale that has reported a steady zero, with that reading
            // still in the field untouched, is saying it is too light to read, so
            // ship it at the minimum weight. Typed or cleared weights never
            // qualify.
            usesMinimumWeight() {
                return this.scaleConnected
                    && this.scaleReadingIsZero
                    && String(this.weight) === this.lastScaleWeight;
            },

            effectiveWeight() {
                return this.usesMinimumWeight() ? this.minimumWeight : this.weight;
            },

            dimWeightHint() {
                if (this.boxSizeId !== null && this.boxSizes[this.boxSizeId]?.is_flat_rate) {
                    return null;
                }

                return DimensionalWeightHint.hint(this.length, this.width, this.height, this.effectiveWeight());
            },

            isReadyToShip() {
                if (!this.hasShipment || this.misScan || this.blocked) return false;

                const w = parseFloat(this.effectiveWeight());
                const h = parseFloat(this.height);
                const wi = parseFloat(this.width);
                const d = parseFloat(this.length);

                if (!w || w <= 0 || !h || h <= 0 || !wi || wi <= 0 || !d || d <= 0) {
                    return false;
                }

                if (this.scanToAddMode) {
                    if (this.packingItems.length === 0) return false;
                } else if (this.packingValidationEnabled) {
                    if (this.packingItems.some(item => item.packed < item.quantity)) return false;
                }

                return true;
            },

            async shipPackage() {
                // A value still being typed (F12 from the field) is committed on blur.
                if (document.activeElement?.dataset.testid === 'scan-to-add-value') {
                    document.activeElement.blur();
                }

                if (this.isShipping || this.refuseWhileBlocked() || !this.isReadyToShip()) return;

                // Auto Ship buys and prints in one go. A label printer the OS
                // already reports offline would leave a bought label unprinted.
                const printerProblem = this.autoShipEnabled && !@js((bool) app(\App\Services\SettingsService::class)->get('suppress_printing', false))
                    ? window.QzPrinterStatus?.problem(PrinterSettings.labelPrinterFor(this.labelFormat))
                    : null;

                if (printerProblem) {
                    new FilamentNotification()
                        .title('Label printer is offline')
                        .body(`${printerProblem}. Reconnect it before shipping; no label was bought.`)
                        .danger()
                        .send();

                    return;
                }

                // Ship saves the same state itself; a save landing after it could
                // only reach a package that has since been bought.
                clearTimeout(this.saveTimer);
                const shouldKeepLoadingOnSuccess = !this.autoShipEnabled;
                let completed = false;
                this.isShipping = true;

                try {
                    await $wire.ship(
                        this.packingItems,
                        this.boxSizeId,
                        String(this.effectiveWeight()),
                        this.height,
                        this.width,
                        this.length,
                        this.autoShipEnabled,
                        this.labelFormat,
                        this.labelDpi,
                        this.hasReportPrinter
                    );
                    completed = true;
                } finally {
                    if (!completed || !shouldKeepLoadingOnSuccess) {
                        this.isShipping = false;
                    }
                }
            },

            handleGlobalKey(e) {
                // Enter with focus off the scan input (after a click on the
                // overlay, say) still answers the mis-scan alert.
                if (this.misScan && e.key === 'Enter' && document.activeElement !== this.$refs.scanInput) {
                    e.preventDefault();
                    this.handleScanWhileStopped(this.input.trim());
                    this.input = '';
                    this.$refs.scanInput?.focus();
                    return;
                }

                if (this.showTransparencyModal) return;
                if (document.activeElement === this.$refs.scanInput) return;

                const el = document.activeElement;
                const tag = el?.tagName ?? '';
                const type = (el?.type ?? '').toLowerCase();
                const isTextInput = (tag === 'INPUT' && !['radio', 'checkbox', 'button', 'submit', 'reset'].includes(type))
                    || tag === 'TEXTAREA' || tag === 'SELECT';
                if (isTextInput) return;

                if (e.ctrlKey || e.altKey || e.metaKey) return;
                if (e.key.length !== 1) return;

                e.preventDefault();
                this.input += e.key;
                this.$refs.scanInput?.focus();
            },
        }"
        @pack-shipment-reset.window="resetForNextShipment()"
        @focus-scan-input.window="$nextTick(() => { input = ''; $refs.scanInput.focus(); })"
        @keydown.window="handleGlobalKey($event)"
        @keydown.f12.window.prevent="shipPackage()"
        @scan-to-add-found.window="addScannedProduct($event.detail.product)"
        @scan-to-add-not-found.window="stopPacking('Unknown product', `No product matches ${$event.detail.barcode}.`, 'Take it out of the box and check its barcode.')"
        @shipping-error.window="isShipping = false"
        @pack-unpack-all.window="unpackAll()"
        @pack-floor-block-updated.window="blocked = $event.detail.blocked; blockedTitle = $event.detail.title; blockedMessage = $event.detail.message; if (!blocked) $nextTick(() => $refs.scanInput?.focus())"
    >
        {{-- Header buttons --}}
        <div class="flex items-center justify-between gap-3 mb-4">
            <a href="/print-command-barcodes" target="_blank" class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                <x-filament::icon icon="heroicon-o-printer" class="w-4 h-4 inline-block mr-1" />
                Print Command Barcodes
            </a>
            <div class="flex items-center gap-3">
            @if($this->canToggleAutoShip())
            <x-shipping-auto-ship-toggle
                title="Buy and print the cheapest on-time label as soon as a package is packed."
                x-on:click="autoShipEnabled = await $wire.toggleAutoShip()"
                ::disabled="isShipping"
            />
            @endif

            <x-shipping-submit-button
                type="button"
                x-on:click="shipPackage()"
                ::disabled="isShipping || !isReadyToShip()"
                loading-type="alpine"
                loading-variable="isShipping"
            />
            </div>
        </div>

        <form @submit.prevent="handleScan()">
            <div class="flex gap-4 mb-4">
                <div class="flex-1">
                    <x-filament::input.wrapper>
                        <x-filament::input
                            x-ref="scanInput"
                            type="text"
                            x-model="input"
                            x-bind:placeholder="hasShipment ? 'Scan product barcode or box' : 'Scan pack slip or enter shipment reference'"
                            x-bind:disabled="isShipping"
                            autofocus
                        />
                    </x-filament::input.wrapper>
                </div>
            </div>

            <x-filament::fieldset class="pb-3" x-bind:inert="blocked">
                <x-slot name="label">
                    Package Measurements
                </x-slot>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4 -mt-2.5">
                    <div>
                        <label class="fi-fo-field-wrp-label text-sm font-medium text-gray-950 dark:text-white">
                            Weight (lbs)
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                type="number"
                                step="0.01"
                                x-model="weight"
                                x-bind:disabled="isShipping"
                                x-bind:style="scaleConnected && scaleUnderZero ? 'color: var(--danger-600)' : (scaleConnected && !scaleStable ? 'color: var(--warning-500)' : '')"
                            />
                        </x-filament::input.wrapper>
                    </div>
                    <div>
                        <label class="fi-fo-field-wrp-label text-sm font-medium text-gray-950 dark:text-white">
                            Height (in)
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                type="number"
                                step="0.01"
                                x-model="height"
                                x-bind:disabled="isShipping"
                            />
                        </x-filament::input.wrapper>
                    </div>
                    <div>
                        <label class="fi-fo-field-wrp-label text-sm font-medium text-gray-950 dark:text-white">
                            Width (in)
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                type="number"
                                step="0.01"
                                x-model="width"
                                x-bind:disabled="isShipping"
                            />
                        </x-filament::input.wrapper>
                    </div>
                    <div>
                        <label class="fi-fo-field-wrp-label text-sm font-medium text-gray-950 dark:text-white">
                            Length (in)
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                type="number"
                                step="0.01"
                                x-model="length"
                                x-bind:disabled="isShipping"
                            />
                        </x-filament::input.wrapper>
                    </div>
                </div>

                {{--
                    Each half always reserves its line, so a scale status or box name coming or
                    going never moves the page. The halves line up with the columns above:
                    the status under Weight, the box under the dimensions it sets.
                --}}
                <div class="mt-2 grid grid-cols-1 gap-x-4 text-sm sm:grid-cols-2">
                    <x-scale-status />

                    {{-- Named, so a wrong box is seen before the label is bought. --}}
                    <div class="min-h-5 flex flex-wrap items-center gap-x-3">
                        <p x-show="boxName()" @if(! $this->boxName()) x-cloak @endif class="text-gray-600 dark:text-gray-300" data-testid="box-name">
                            Box: <span class="font-medium text-gray-950 dark:text-white" x-text="boxName()">{{ $this->boxName() }}</span>
                        </p>
                        <p x-show="dimWeightHint()" @if(! $this->dimensionalWeightHint()) x-cloak @endif class="text-gray-500 dark:text-gray-400" data-testid="pack-dim-hint" x-text="dimWeightHint()">{{ $this->dimensionalWeightHint() }}</p>
                    </div>
                </div>
            </x-filament::fieldset>

            <div x-show="isShipping" x-cloak class="flex items-center gap-2 mt-3 text-sm text-primary-600 dark:text-primary-400">
                <x-filament::loading-indicator class="h-4 w-4" />
                <span>Contacting carrier, please wait...</span>
            </div>

            <button type="submit" hidden>Submit</button>
        </form>

    {{-- A scan that could mean several Shipments: the packer chooses (ADR-0007). --}}
    @if(! $shipment && $shipmentCandidates)
    <x-filament::section class="mt-6 col-span-full" icon="heroicon-o-exclamation-triangle" icon-color="warning">
        <x-slot name="heading">
            {{ count($shipmentCandidates) }} shipments match “{{ $candidateScan }}”
        </x-slot>
        <x-slot name="description">
            Choose the one you are packing. A pack slip barcode that names a single shipment opens it directly.
        </x-slot>

        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach($shipmentCandidates as $candidate)
                <li wire:key="shipment-candidate-{{ $candidate['id'] }}" class="flex items-center gap-4 py-3">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium text-gray-950 dark:text-white">{{ $candidate['reference'] ?? 'No reference' }}</span>
                            @if($candidate['client'])
                                <x-filament::badge color="primary">{{ $candidate['client'] }}</x-filament::badge>
                            @endif
                            @if($candidate['status'])
                                <x-filament::badge :color="$candidate['statusColor']">{{ $candidate['status'] }}</x-filament::badge>
                            @endif
                        </div>
                        <div class="text-sm text-gray-500 dark:text-gray-400">
                            {{ $candidate['recipient'] }}@if($candidate['place']) · {{ $candidate['place'] }}@endif @if($candidate['connection']) · {{ $candidate['connection'] }}@endif · {{ $candidate['code'] }}
                        </div>
                    </div>
                    <x-filament::button color="gray" wire:click="chooseShipment({{ $candidate['id'] }})">
                        Pack this one
                    </x-filament::button>
                </li>
            @endforeach
        </ul>
    </x-filament::section>
    @endif

    @if($shipment)
    <x-filament::section class="mt-6 col-span-full" :has-content-el="false" x-bind:inert="blocked">
        <x-slot name="heading">
            Shipment: {{ $shipment->shipment_reference }}
        </x-slot>
        <x-slot name="afterHeader">
            <x-filament::button
                color="gray"
                size="sm"
                icon="heroicon-o-arrow-uturn-left"
                x-on:click="$dispatch('open-modal', { id: 'unpack-all-confirm' })"
                x-bind:disabled="isShipping || !hasPackedItems()"
            >
                Unpack All Items
            </x-filament::button>
        </x-slot>
        <x-slot name="description">
            @if($multiClientEnabled && $clientName)
                <x-filament::badge color="primary" class="mr-2">{{ $clientName }}</x-filament::badge>
            @endif
            @foreach(\App\Enums\AmazonOrderProgram::forShipment($shipment) as $amazonProgram)
                <x-filament::badge :color="$amazonProgram->getColor()" class="mr-2">{{ $amazonProgram->getLabel() }}</x-filament::badge>
            @endforeach
            @if($scanToAddMode)
                <x-filament::badge color="warning" class="mr-2">Scan-to-Add</x-filament::badge>
            @endif
            @if($shipment->needsShippingMethod())
                <x-filament::badge color="danger" icon="heroicon-m-exclamation-triangle" class="mr-2">No shipping method</x-filament::badge>
            @endif
            @if($shipment->ship_by)
                <x-filament::badge :color="$shipment->shipByColor() ?? 'gray'" icon="heroicon-m-calendar" class="mr-2" data-testid="ship-by">Ship by {{ $shipment->ship_by->format('D, M j') }}</x-filament::badge>
            @endif
            {{ $shipment->first_name }} {{ $shipment->last_name }} · {{ $shipment->city }}, {{ $shipment->state_or_province }}
            {{-- Packing is saved as it goes; say so, so set-aside work is not a surprise. --}}
            <span x-show="draftSavedAt" @if(! $draftSavedAt) x-cloak @endif class="ml-2 inline-flex items-center gap-1 text-xs text-gray-500 dark:text-gray-400" data-testid="draft-saved">
                <x-filament::icon icon="heroicon-m-cloud-arrow-up" class="h-4 w-4" />
                <span x-text="'Draft saved ' + draftSavedAt">@if($draftSavedAt)Draft saved {{ $draftSavedAt }}@endif</span>
            </span>
        </x-slot>

        <div class="w-full overflow-x-auto">
            {{-- Scan-to-add table: accumulated count with ± controls --}}
            <template x-if="scanToAddMode">
                <table class="fi-ta-table w-full">
                    <thead>
                        <tr class="bg-gray-50 dark:bg-white/5">
                            <th class="px-3 py-3.5 text-center text-sm font-semibold text-gray-950 dark:text-white w-32">Qty Packed</th>
                            <th class="px-3 py-3.5 text-left text-sm font-semibold text-gray-950 dark:text-white">SKU</th>
                            <th class="px-3 py-3.5 text-left text-sm font-semibold text-gray-950 dark:text-white">Barcode</th>
                            <th class="px-3 py-3.5 text-left text-sm font-semibold text-gray-950 dark:text-white">Name</th>
                            <th class="px-3 py-3.5 text-left text-sm font-semibold text-gray-950 dark:text-white w-40">Unit Value</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                        <template x-if="packingItems.length === 0">
                            <tr>
                                <td colspan="5" class="px-3 py-10 text-center text-sm text-gray-500 dark:text-gray-400">
                                    Scan a product barcode to begin recording what's packed
                                </td>
                            </tr>
                        </template>
                        <template x-for="(packingItem, index) in packingItems" :key="packingItem.product_id">
                            <tr>
                                <td class="px-3 py-3 text-center">
                                    <div class="flex items-center justify-center gap-2">
                                        <button
                                            type="button"
                                            @click="decrementItem(index)"
                                            class="flex h-7 w-7 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/20 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                        >
                                            <svg class="h-3 w-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14" />
                                            </svg>
                                        </button>
                                        <span class="min-w-[1.5rem] text-center text-sm font-semibold text-gray-950 dark:text-white" x-text="packingItem.packed"></span>
                                        <button
                                            type="button"
                                            @click="incrementItem(index)"
                                            class="flex h-7 w-7 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/20 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                        >
                                            <svg class="h-3 w-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                                <td class="px-3 py-4 text-sm text-gray-950 dark:text-white" x-text="packingItem.sku"></td>
                                <td class="px-3 py-4 text-sm text-gray-950 dark:text-white" x-text="packingItem.barcode"></td>
                                <td class="px-3 py-4 text-sm text-gray-950 dark:text-white max-w-xs truncate" x-text="packingItem.name" x-bind:title="packingItem.name"></td>
                                {{-- What a customs form declares for one; from the Product, and needed for an international label. Bound on blur, not each keystroke: every change saves the draft. --}}
                                <td class="px-3 py-3">
                                    <x-filament::input.wrapper :suffix="$shipment?->currency">
                                        <x-filament::input
                                            type="number"
                                            inputmode="decimal"
                                            min="0"
                                            step="0.01"
                                            x-model.lazy="packingItem.value"
                                            x-bind:aria-label="'Unit value of ' + packingItem.name"
                                            data-testid="scan-to-add-value"
                                        />
                                    </x-filament::input.wrapper>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </template>

            {{-- Validate-mode table: expected vs packed with status badges --}}
            <template x-if="!scanToAddMode">
                <table class="fi-ta-table w-full">
                    <thead>
                        <tr class="bg-gray-50 dark:bg-white/5">
                            <th class="px-3 py-3.5 text-center text-sm font-semibold text-gray-950 dark:text-white">Qty</th>
                            <th class="px-3 py-3.5 text-center text-sm font-semibold text-gray-950 dark:text-white">Packed</th>
                            <th class="px-3 py-3.5 text-left text-sm font-semibold text-gray-950 dark:text-white">SKU</th>
                            <th class="px-3 py-3.5 text-left text-sm font-semibold text-gray-950 dark:text-white">Barcode</th>
                            <th class="px-3 py-3.5 text-left text-sm font-semibold text-gray-950 dark:text-white">Name</th>
                            @if($transparencyEnabled)
                            <th class="px-3 py-3.5 text-center text-sm font-semibold text-gray-950 dark:text-white">Transparency</th>
                            @endif
                            <th class="px-3 py-3.5 text-center text-sm font-semibold text-gray-950 dark:text-white">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                        <template x-for="(packingItem, index) in packingItems" :key="packingItem.id">
                            <tr>
                                <td class="px-3 py-4 text-center text-sm text-gray-950 dark:text-white" x-text="packingItem.quantity"></td>
                                <td class="px-3 py-4 text-center text-sm text-gray-950 dark:text-white">
                                    <div class="flex items-center justify-center gap-2">
                                        <button
                                            type="button"
                                            x-bind:class="packingItem.packed > 0 ? '' : 'invisible'"
                                            @click="unpackItem(index)"
                                            x-bind:disabled="isShipping || packingItem.packed === 0"
                                            x-bind:title="packingItem.transparency && (packingItem.transparency_codes || []).length ? 'Unpack one (removes its last Transparency code)' : 'Unpack one'"
                                            aria-label="Unpack one"
                                            class="flex h-7 w-7 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/20 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                        >
                                            <svg class="h-3 w-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14" />
                                            </svg>
                                        </button>
                                        <span class="min-w-[1.5rem] text-center" x-text="packingItem.packed"></span>
                                    </div>
                                </td>
                                <td class="px-3 py-4 text-sm text-gray-950 dark:text-white" x-text="packingItem.sku"></td>
                                <td class="px-3 py-4 text-sm text-gray-950 dark:text-white" x-text="packingItem.barcode"></td>
                                <td class="px-3 py-4 text-sm text-gray-950 dark:text-white max-w-xs truncate" x-text="packingItem.name" x-bind:title="packingItem.name"></td>
                                @if($transparencyEnabled)
                                <td class="px-3 py-4 text-center">
                                    <template x-if="packingItem.transparency">
                                        <template x-if="(packingItem.transparency_codes || []).length >= packingItem.quantity">
                                            <svg class="h-5 w-5 text-success-500 mx-auto" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                        </template>
                                    </template>
                                    <template x-if="packingItem.transparency && (packingItem.transparency_codes || []).length < packingItem.quantity">
                                        <svg class="h-5 w-5 text-warning-500 mx-auto" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 12H9m12 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                    </template>
                                </td>
                                @endif
                                <td class="px-3 py-4 text-center">
                                    <template x-if="packingItem.packed < packingItem.quantity">
                                        <span class="fi-badge flex items-center justify-center gap-x-1 rounded-md text-xs font-medium ring-1 ring-inset px-2 min-w-[theme(spacing.6)] py-1 fi-color-custom bg-custom-50 text-custom-600 ring-custom-600/10 dark:bg-custom-400/10 dark:text-custom-400 dark:ring-custom-400/30 fi-color-warning" style="--c-50:var(--warning-50);--c-400:var(--warning-400);--c-600:var(--warning-600);">
                                            <svg class="fi-badge-icon h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12H9m12 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <span x-text="packingItem.packed > 0 ? `${packingItem.packed} of ${packingItem.quantity} packed` : 'Not Packed'">Not Packed</span>
                                        </span>
                                    </template>
                                    <template x-if="packingItem.packed == packingItem.quantity">
                                        <span class="fi-badge flex items-center justify-center gap-x-1 rounded-md text-xs font-medium ring-1 ring-inset px-2 min-w-[theme(spacing.6)] py-1 fi-color-custom bg-custom-50 text-custom-600 ring-custom-600/10 dark:bg-custom-400/10 dark:text-custom-400 dark:ring-custom-400/30 fi-color-success" style="--c-50:var(--success-50);--c-400:var(--success-400);--c-600:var(--success-600);">
                                            <svg class="fi-badge-icon h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <span>Packed</span>
                                        </span>
                                    </template>
                                    <template x-if="packingItem.packed > packingItem.quantity">
                                        <span class="fi-badge flex items-center justify-center gap-x-1 rounded-md text-xs font-medium ring-1 ring-inset px-2 min-w-[theme(spacing.6)] py-1 fi-color-custom bg-custom-50 text-custom-600 ring-custom-600/10 dark:bg-custom-400/10 dark:text-custom-400 dark:ring-custom-400/30 fi-color-danger" style="--c-50:var(--danger-50);--c-400:var(--danger-400);--c-600:var(--danger-600);">
                                            <svg class="fi-badge-icon h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.75 9.75l4.5 4.5m0-4.5l-4.5 4.5M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <span>Overpacked</span>
                                        </span>
                                    </template>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </template>
        </div>
    </x-filament::section>
    @elseif(! $shipmentCandidates)
    <div class="flex items-center justify-center p-16">
        <div class="text-center max-w-sm">
            <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-full bg-primary-50 dark:bg-primary-950">
                <x-filament::icon
                    icon="heroicon-o-archive-box-arrow-down"
                    class="h-8 w-8 text-primary-500"
                />
            </div>
            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Ready to pack?</h3>
            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                Scan a pack slip or enter a shipment reference above to get started.
            </p>
        </div>
    </div>
    @endif

    <x-filament::modal id="unpack-all-confirm" width="md">
        <x-slot name="heading">Unpack all items?</x-slot>
        <x-slot name="description">
            Every item comes back out of this package, with its Transparency codes. The box and measurements stay.
            To leave this shipment instead, scan the Clear Shipment command barcode.
        </x-slot>
        <x-slot name="footerActions">
            <x-filament::button color="danger" x-on:click="$dispatch('pack-unpack-all'); $dispatch('close-modal', { id: 'unpack-all-confirm' })">
                Unpack All Items
            </x-filament::button>
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'unpack-all-confirm' })">
                Cancel
            </x-filament::button>
        </x-slot>
    </x-filament::modal>

    @if($transparencyEnabled)
    {{-- Transparency modal - pure Alpine, no server requests --}}
    <div
        x-show="showTransparencyModal"
        x-cloak
        x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        class="fixed inset-0 z-40 flex items-center justify-center bg-gray-950/50 dark:bg-gray-950/75"
        @keydown.escape.window="if (showTransparencyModal) closeTransparencyModal()"
    >
        <div
            x-show="showTransparencyModal"
            x-transition:enter="transition ease-out duration-300"
            x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
            x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
            x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
            class="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
            @click.away="closeTransparencyModal()"
        >
            <h2 class="text-base font-semibold leading-6 text-gray-950 dark:text-white">
                Scan Transparency Code
            </h2>

            <form @submit.prevent="submitTransparency()" class="mt-4">
                <x-filament::input.wrapper class="mb-4">
                    <x-filament::input
                        x-ref="transparencyInput"
                        type="text"
                        x-model="transparencyInput"
                        placeholder="Scan transparency code..."
                    />
                </x-filament::input.wrapper>
                <x-filament::button type="submit">
                    Submit
                </x-filament::button>
            </form>
        </div>
    </div>
    @endif

    {{-- A scan that may have put the wrong thing in the box: packing stops until it is acknowledged. --}}
    <div
        x-show="misScan"
        x-cloak
        data-testid="mis-scan-alert"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="mis-scan-title"
        class="fixed inset-0 z-50 flex items-center justify-center bg-danger-700 p-8 text-white"
        x-on:click="$refs.scanInput?.focus()"
    >
        <div class="max-w-4xl text-center transition-transform duration-100" x-bind:class="misScanPulse && 'scale-105'">
            <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mx-auto h-24 w-24" />
            <h2 id="mis-scan-title" class="mt-4 text-6xl font-black uppercase tracking-tight" x-text="misScan?.title"></h2>
            <p class="mt-6 break-words text-3xl font-semibold" x-text="misScan?.detail"></p>
            <p class="mt-4 text-3xl" x-text="misScan?.instruction"></p>
            <p
                x-show="misScanRefused > 0"
                class="mt-8 text-xl font-medium"
                x-text="`${misScanRefused} ${misScanRefused === 1 ? 'scan' : 'scans'} ignored. Nothing is packed until you continue.`"
            ></p>
            <p class="mt-10 text-xl">Scan <strong>OK</strong> on the command sheet, or press Enter, to continue.</p>
            <button
                type="button"
                class="mt-6 rounded-lg bg-white px-12 py-4 text-2xl font-bold text-danger-700 shadow-lg hover:bg-danger-50"
                x-on:click.stop="acknowledgeMisScan()"
            >
                OK
            </button>
        </div>
    </div>
    </div>
</x-filament-panels::page>
