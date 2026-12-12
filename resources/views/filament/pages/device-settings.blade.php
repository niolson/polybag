<x-filament-panels::page>
    <!-- QZ Tray Setup -->
    <x-filament::section>
        <x-slot name="heading">QZ Tray Setup</x-slot>
        <x-slot name="description">QZ Tray must be installed and running on each workstation to print labels and read USB scales. After installing, either run the workstation trust script below (recommended — auto-trusts this site so no Allow/Block prompt appears), or download the certificate and add it manually via QZ Tray's site manager.</x-slot>

        <div class="flex flex-wrap gap-3">
            <x-filament::button
                tag="a"
                color="gray"
                icon="heroicon-o-arrow-down-tray"
                href="https://qz.io/download/"
                target="_blank"
            >
                Download QZ Tray
            </x-filament::button>

            <x-filament::button
                tag="a"
                color="gray"
                icon="heroicon-o-bolt"
                href="{{ route('qz.provision-script', 'windows-cmd') }}"
            >
                Trust Installer (Windows)
            </x-filament::button>

            <x-filament::button
                tag="a"
                color="gray"
                icon="heroicon-o-command-line"
                href="{{ route('qz.provision-script', 'unix') }}"
            >
                Trust Script (Mac/Linux)
            </x-filament::button>

            <x-filament::button
                tag="a"
                color="gray"
                icon="heroicon-o-document-arrow-down"
                href="/qz-certificate.pem"
                download="qz-certificate.pem"
            >
                Download Certificate
            </x-filament::button>
        </div>

        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            The trust installer adds the PolyBag certificate to your system. On Windows, just double-click it and approve the admin prompt; on Mac/Linux, run the script with <code>sudo</code>. QZ Tray must already be installed. After running, restart your browser to apply the trust. If Windows shows a security warning, right-click the file &rarr; Properties &rarr; Unblock first.
        </p>
    </x-filament::section>

    <!-- QZ Tray Status -->
    <div id="qz-status" class="mb-6 px-4 py-3 rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800/50">
        <div class="flex items-center gap-3">
            <div id="qz-indicator" class="w-2.5 h-2.5 rounded-full bg-gray-400 ring-4 ring-gray-400/20"></div>
            <span id="qz-status-text" class="text-sm font-medium text-gray-600 dark:text-gray-300">Checking QZ Tray connection...</span>
        </div>
    </div>

    <!-- Label Printers Section -->
    <x-filament::section>
        <x-slot name="heading">Label Printers</x-slot>
        <x-slot name="description">4x6 shipping labels. Printers are discovered via QZ Tray. The two label printers can be the same printer if it accepts both PDF and raw ZPL; set only one to buy every label in that format.</x-slot>
        <x-slot name="afterHeader">
            <x-filament::button
                type="button"
                id="refresh-printers"
                color="gray"
                size="sm"
            >
                Refresh Printers
            </x-filament::button>
        </x-slot>

        <div class="space-y-4">
            <x-filament::fieldset>
                <x-slot name="label">
                    PDF / Image Printer
                </x-slot>

                <x-filament::input.wrapper>
                    <x-filament::input.select id="image-label-printer" label="PDF / Image Label Printer">
                        <option value="">Loading printers...</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>

                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    Prints PDF, PNG and GIF labels through the printer driver. Any 4x6 printer QZ Tray can see works here.
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset>
                <x-slot name="label">
                    Raw ZPL Printer
                </x-slot>

                <x-filament::input.wrapper>
                    <x-filament::input.select id="raw-label-printer" label="Raw ZPL Label Printer">
                        <option value="">Loading printers...</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>

                <div id="label-dpi-fieldset" class="mt-3">
                    <label for="label-dpi" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Printer DPI</label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select id="label-dpi">
                            <option value="203">203 DPI</option>
                            <option value="300">300 DPI</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>

                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    Sends ZPL straight to a thermal printer, bypassing the driver. On Windows this can be a "Generic / Text Only" queue pointed at the printer's port. Labels that only come back as PDF or PNG (Shopify Shipping, Amazon Buy Shipping, older reprints) need the PDF / Image printer.
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset>
                <x-slot name="label">
                    Preferred Label Format
                </x-slot>

                <x-filament::input.wrapper>
                    <x-filament::input.select id="label-format">
                        <option value="pdf">PDF (PDF / Image printer)</option>
                        <option value="zpl">ZPL (Raw ZPL printer)</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>

                <p id="label-format-info" class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    The format requested from carriers when this workstation buys a label. Only formats with a printer above are available.
                </p>
            </x-filament::fieldset>
        </div>
    </x-filament::section>

    <!-- Document Printer Section -->
    <x-filament::section>
        <x-slot name="heading">Document Printer</x-slot>
        <x-slot name="description">8.5x11 paper for customs forms, manifests and pick lists. Without one, international shipments whose carrier returns the customs form as a separate document cannot be bought from this workstation.</x-slot>

        <x-filament::fieldset>
            <x-slot name="label">
                Document Printer
            </x-slot>

            <x-filament::input.wrapper>
                <x-filament::input.select id="report-printer" label="Document Printer">
                    <option value="">Loading printers...</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </x-filament::fieldset>
    </x-filament::section>

    <!-- Scale Section -->
    <x-filament::section>
        <x-slot name="heading">Scale</x-slot>
        <x-slot name="description">Configure USB scale for weighing packages.</x-slot>

        <div class="space-y-4">
            <x-filament::fieldset>
                <x-slot name="label">Scale Backend</x-slot>

                <x-filament::input.wrapper>
                    <x-filament::input.select id="scale-backend-select">
                        <option value="auto">Auto (recommended)</option>
                        <option value="webhid">WebHID (Chrome/Edge only)</option>
                        <option value="qztray">QZ Tray (all browsers)</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>

                <p id="scale-backend-info" class="mt-1 text-xs text-gray-500 dark:text-gray-400"></p>
            </x-filament::fieldset>

            <!-- WebHID pairing UI -->
            <div id="webhid-pairing" style="display: none">
                <x-filament::fieldset>
                    <x-slot name="label">Scale Device</x-slot>
                    <p class="text-sm text-gray-500 dark:text-gray-400 mb-2">Click "Pair Scale" to select your USB scale from the browser device picker.</p>
                </x-filament::fieldset>
            </div>

            <!-- QZ Tray pairing UI -->
            <div id="qztray-pairing" style="display: none">
                <x-filament::fieldset>
                    <x-slot name="label">Scale Device</x-slot>

                    <x-filament::input.wrapper>
                        <x-filament::input.select id="scale-device-select">
                            <option value="">-- Click "Detect Scales" to find devices --</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </x-filament::fieldset>
            </div>

<div id="scale-reading" class="p-5 bg-gray-50 dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 hidden">
                <div class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-2">Current Reading</div>
                <div class="text-4xl font-mono font-bold text-gray-950 dark:text-white tabular-nums">
                    <span id="scale-weight">0.00</span> <span class="text-lg font-medium text-gray-400">lbs</span>
                </div>
                <div id="scale-status" class="text-xs text-gray-500 dark:text-gray-400 mt-2">Waiting for stable reading...</div>
            </div>

            <div class="flex gap-2">
                <!-- WebHID: Pair Scale button -->
                <x-filament::button
                    type="button"
                    id="pair-scale-webhid"
                    color="gray"
                    style="display: none"
                >
                    Pair Scale
                </x-filament::button>

                <!-- QZ Tray: Detect Scales button -->
                <x-filament::button
                    type="button"
                    id="detect-scales"
                    color="gray"
                    style="display: none"
                >
                    Detect Scales
                </x-filament::button>

                <x-filament::button
                    type="button"
                    id="disconnect-scale"
                    color="danger"
                    style="display: none"
                >
                    Disconnect
                </x-filament::button>
            </div>
        </div>
    </x-filament::section>

    <!-- Save Button -->
    <div class="flex items-center gap-4">
        <x-filament::button
            type="button"
            id="save-settings"
        >
            Save Settings
        </x-filament::button>

        <span id="save-status" class="text-sm text-gray-500 hidden"></span>
    </div>

    <x-qz-tray-script />
    <x-scale-script />

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const imageLabelPrinterSelect = document.getElementById('image-label-printer');
            const rawLabelPrinterSelect = document.getElementById('raw-label-printer');
            const reportPrinterSelect = document.getElementById('report-printer');
            const printerSelects = [imageLabelPrinterSelect, rawLabelPrinterSelect, reportPrinterSelect];
            const refreshPrintersBtn = document.getElementById('refresh-printers');
            const labelFormatSelect = document.getElementById('label-format');
            const labelFormatInfo = document.getElementById('label-format-info');
            const labelDpiSelect = document.getElementById('label-dpi');
            const labelDpiFieldset = document.getElementById('label-dpi-fieldset');
            const detectScalesBtn = document.getElementById('detect-scales');
            const scaleDeviceSelect = document.getElementById('scale-device-select');
            const saveSettingsBtn = document.getElementById('save-settings');
            const qzIndicator = document.getElementById('qz-indicator');
            const qzStatusText = document.getElementById('qz-status-text');
            const saveStatus = document.getElementById('save-status');

            const scaleBackendSelect = document.getElementById('scale-backend-select');
            const scaleBackendInfo = document.getElementById('scale-backend-info');
            const webhidPairing = document.getElementById('webhid-pairing');
            const qztrayPairing = document.getElementById('qztray-pairing');
            const pairScaleWebhidBtn = document.getElementById('pair-scale-webhid');
            let printersLoaded = false;

            // Load saved settings from localStorage
            function loadSettings() {
                const scaleBackend = localStorage.getItem('scaleBackend') || 'auto';

                labelFormatSelect.value = PrinterSettings.labelFormat();
                labelDpiSelect.value = String(PrinterSettings.labelDpi());
                scaleBackendSelect.value = scaleBackend;
                updateScaleBackendUI();
            }

            // Saved printer names, for re-selecting after the list is (re)loaded.
            function savedPrinters() {
                return {
                    [imageLabelPrinterSelect.id]: PrinterSettings.imageLabelPrinter() || '',
                    [rawLabelPrinterSelect.id]: PrinterSettings.rawLabelPrinter() || '',
                    [reportPrinterSelect.id]: PrinterSettings.documentPrinter() || '',
                };
            }

            // The format to buy in can only be one this workstation can print. Keep
            // the select honest as printers are chosen or cleared, and show DPI only
            // while a raw printer is picked, since it only applies to ZPL.
            function updateLabelFormatChoices() {
                const hasImage = imageLabelPrinterSelect.value !== '';
                const hasRaw = rawLabelPrinterSelect.value !== '';

                labelFormatSelect.querySelector('option[value="pdf"]').disabled = !hasImage;
                labelFormatSelect.querySelector('option[value="zpl"]').disabled = !hasRaw;
                labelDpiFieldset.style.display = hasRaw ? '' : 'none';

                if (labelFormatSelect.value === 'pdf' && !hasImage && hasRaw) {
                    labelFormatSelect.value = 'zpl';
                } else if (labelFormatSelect.value === 'zpl' && !hasRaw && hasImage) {
                    labelFormatSelect.value = 'pdf';
                }

                if (!hasImage && !hasRaw) {
                    labelFormatInfo.textContent = 'Choose at least one label printer to buy labels from this workstation.';
                } else if (hasImage && hasRaw) {
                    labelFormatInfo.textContent = 'The format requested from carriers when this workstation buys a label. Labels bought either way can be reprinted here.';
                } else {
                    const only = hasRaw ? 'ZPL' : 'PDF';
                    labelFormatInfo.textContent = `Only ${only} is available — add the other label printer to choose.`;
                }
            }

            // Show/hide scale pairing UI based on resolved backend
            function updateScaleBackendUI() {
                // Re-init ScaleUtils backend based on current selection
                const setting = scaleBackendSelect.value;
                localStorage.setItem('scaleBackend', setting);
                ScaleUtils.initBackend();
                const resolved = ScaleUtils.backend;

                // Show backend info
                const labels = { webhid: 'WebHID (low latency)', qztray: 'QZ Tray (cross-browser)', none: 'No backend available' };
                scaleBackendInfo.textContent = `Active: ${labels[resolved] || resolved}`;

                // Toggle pairing UIs
                const isWebHid = resolved === 'webhid';
                const isQzTray = resolved === 'qztray';

                webhidPairing.style.display = isWebHid ? '' : 'none';
                pairScaleWebhidBtn.style.display = isWebHid ? '' : 'none';
                qztrayPairing.style.display = isQzTray ? '' : 'none';
                detectScalesBtn.style.display = isQzTray ? '' : 'none';
            }

            // WebHID pairing via browser device picker
            async function pairScaleWebhid() {
                try {
                    pairScaleWebhidBtn.setAttribute('aria-disabled', 'true');
                    pairScaleWebhidBtn.classList.add('fi-disabled');

                    const [device] = await navigator.hid.requestDevice({
                        filters: [] // show all HID devices
                    });

                    if (!device) return;

                    // Convert integer IDs to hex strings for storage compatibility
                    const vendorId = '0x' + device.vendorId.toString(16).padStart(4, '0');
                    const productId = '0x' + device.productId.toString(16).padStart(4, '0');

                    localStorage.setItem('scaleVendorId', vendorId);
                    localStorage.setItem('scaleProductId', productId);

                    new FilamentNotification()
                        .title('Scale Paired')
                        .body(`${device.productName || 'HID Device'} (${vendorId}:${productId})`)
                        .success()
                        .send();

                    // Auto-connect to show live reading
                    await connectScale();

                } catch (error) {
                    if (error.name !== 'NotAllowedError') {
                        console.error('WebHID pairing failed:', error);
                        new FilamentNotification()
                            .title('Pairing Failed')
                            .body(error.message || 'Could not pair scale.')
                            .danger()
                            .send();
                    }
                } finally {
                    pairScaleWebhidBtn.removeAttribute('aria-disabled');
                    pairScaleWebhidBtn.classList.remove('fi-disabled');
                }
            }

            // Save settings to localStorage. A printer left blank is removed rather
            // than stored as '', so the "is one configured" checks stay simple.
            //
            // Saving with no label printer is allowed, only warned about: a printer
            // that was renamed or deleted vanishes from QZ Tray's list, and refusing
            // the save here would leave its stale key in place with no way to clear it.
            function saveSettings() {
                localStorage.setItem('scaleBackend', scaleBackendSelect.value);

                if (printersLoaded) {
                    updateLabelFormatChoices();

                    const keys = PrinterSettings.keys;
                    const storePrinter = (key, value) => value ? localStorage.setItem(key, value) : localStorage.removeItem(key);

                    storePrinter(keys.image, imageLabelPrinterSelect.value);
                    storePrinter(keys.raw, rawLabelPrinterSelect.value);
                    storePrinter(keys.document, reportPrinterSelect.value);
                    localStorage.setItem(keys.format, labelFormatSelect.value);
                    localStorage.setItem(keys.dpi, labelDpiSelect.value);
                }

                saveStatus.textContent = 'Saved.';
                saveStatus.classList.remove('hidden');
                setTimeout(() => saveStatus.classList.add('hidden'), 3000);

                if (!printersLoaded) {
                    new FilamentNotification()
                        .title('Settings Saved')
                        .body('Saved scale settings. Existing printer selections were kept unchanged because QZ Tray is not connected.')
                        .success()
                        .send();
                } else if (!PrinterSettings.hasLabelPrinter()) {
                    new FilamentNotification()
                        .title('Settings Saved — No Label Printer')
                        .body('This workstation cannot print labels until a PDF / Image or Raw ZPL printer is chosen.')
                        .warning()
                        .send();
                } else {
                    new FilamentNotification()
                        .title('Settings Saved')
                        .body('Device settings have been saved to this browser.')
                        .success()
                        .send();
                }
            }

            // Update QZ Tray status indicator
            function updateQzStatus(connected, message) {
                qzIndicator.classList.remove('bg-gray-400', 'bg-green-500', 'bg-red-500', 'ring-gray-400/20', 'ring-green-500/20', 'ring-red-500/20');
                qzIndicator.classList.add(connected ? 'bg-green-500' : 'bg-red-500');
                qzIndicator.classList.add(connected ? 'ring-green-500/20' : 'ring-red-500/20');
                qzStatusText.textContent = message;
            }

            // Populate printer dropdowns
            function populatePrinters(printers, saved) {
                printersLoaded = true;
                printerSelects.forEach((select) => {
                    const savedValue = saved[select.id];
                    select.innerHTML = '<option value="">-- None --</option>';

                    printers.forEach(printer => {
                        const option = document.createElement('option');
                        option.value = printer;
                        option.textContent = printer;
                        if (printer === savedValue) {
                            option.selected = true;
                        }
                        select.appendChild(option);
                    });

                    select.removeAttribute('disabled');
                });

                refreshPrintersBtn.removeAttribute('aria-disabled');
                refreshPrintersBtn.classList.remove('fi-disabled');
                updateLabelFormatChoices();
            }

            // Initialize QZ Tray connection
            async function initQZTray() {
                loadSettings();

                if (!hasQzSecureContext()) {
                    updateQzStatus(false, QZ_HTTPS_REQUIRED_MESSAGE);
                    printerSelects.forEach((select) => {
                        select.innerHTML = '<option value="">HTTPS required</option>';
                    });
                    return;
                }

                if (typeof qz === 'undefined') {
                    updateQzStatus(false, 'QZ Tray library failed to load');
                    return;
                }

                // Set up certificate authentication
                setupQzSecurity();

                try {
                    updateQzStatus(false, 'Connecting to QZ Tray...');

                    if (!qz.websocket.isActive()) {
                        await qz.websocket.connect();
                    }

                    updateQzStatus(true, 'Connected to QZ Tray');
                    document.dispatchEvent(new CustomEvent('qz-tray:connected'));

                    // Get available printers
                    const printers = await qz.printers.find();
                    populatePrinters(printers, savedPrinters());

                } catch (error) {
                    console.error('QZ Tray error:', error);

                    if (error.message && error.message.includes('Unable to connect')) {
                        updateQzStatus(false, 'QZ Tray not running. Please install and start QZ Tray.');
                    } else {
                        console.error('QZ connection error:', error);
                        updateQzStatus(false, 'Could not reach the label printing app. Check that it is running, then try again.');
                    }

                    // Disable printer selects
                    printersLoaded = false;
                    printerSelects.forEach((select) => {
                        select.innerHTML = '<option value="">QZ Tray not available</option>';
                    });
                }
            }

            // Refresh printers list
            async function refreshPrinters() {
                if (!hasQzSecureContext()) {
                    updateQzStatus(false, QZ_HTTPS_REQUIRED_MESSAGE);
                    return;
                }

                try {
                    refreshPrintersBtn.setAttribute('aria-disabled', 'true');
                    refreshPrintersBtn.classList.add('fi-disabled');
                    refreshPrintersBtn.textContent = 'Refreshing...';

                    setupQzSecurity();

                    if (!qz.websocket.isActive()) {
                        await qz.websocket.connect();
                    }

                    updateQzStatus(true, 'Connected to QZ Tray');
                    document.dispatchEvent(new CustomEvent('qz-tray:connected'));

                    const printers = await qz.printers.find();
                    populatePrinters(printers, savedPrinters());

                    new FilamentNotification()
                        .title('Printers Refreshed')
                        .body(`Found ${printers.length} printer(s)`)
                        .success()
                        .send();

                } catch (error) {
                    console.error('Failed to refresh printers:', error);
                    updateQzStatus(false, 'Could not reach the label printing app. Check that it is running, then try again.');
                    new FilamentNotification()
                        .title('Refresh Failed')
                        .body('Could not refresh printer list')
                        .danger()
                        .send();
                } finally {
                    refreshPrintersBtn.removeAttribute('aria-disabled');
                    refreshPrintersBtn.classList.remove('fi-disabled');
                    refreshPrintersBtn.textContent = 'Refresh Printers';
                }
            }

            // Detect USB scales via QZ Tray HID
            let scaleStreamActive = false;
            const scaleReadingDiv = document.getElementById('scale-reading');
            const scaleWeightSpan = document.getElementById('scale-weight');
            const scaleStatusDiv = document.getElementById('scale-status');
            const disconnectScaleBtn = document.getElementById('disconnect-scale');
            function updateScaleDisplay(result) {
                if (result) {
                    scaleWeightSpan.textContent = result.weight.toFixed(2);
                    scaleStatusDiv.textContent = result.status;
                    scaleStatusDiv.classList.toggle('text-success-500', result.isStable);
                    scaleStatusDiv.classList.toggle('text-warning-500', !result.isStable);
                }
            }

            async function detectScales() {
                try {
                    detectScalesBtn.setAttribute('aria-disabled', 'true');
                    detectScalesBtn.classList.add('fi-disabled');
                    detectScalesBtn.textContent = 'Scanning...';

                    const devices = await qz.hid.listDevices();

                    scaleDeviceSelect.innerHTML = '<option value="">-- Select a scale --</option>';

                    if (devices.length === 0) {
                        scaleDeviceSelect.innerHTML = '<option value="">No HID devices found</option>';
                        new FilamentNotification()
                            .title('No Devices Found')
                            .body('No USB HID devices detected. Make sure your scale is connected.')
                            .warning()
                            .send();
                        return;
                    }

                    const { vendorId: savedVendorId, productId: savedProductId } = ScaleUtils.getScaleIds();

                    // Deduplicate by vendor:product (devices can appear multiple times for different usage pages)
                    const seen = new Set();
                    const uniqueDevices = devices.filter(device => {
                        const key = device.vendorId + ':' + device.productId;
                        if (seen.has(key)) return false;
                        seen.add(key);
                        return true;
                    });

                    uniqueDevices.forEach(device => {
                        const option = document.createElement('option');
                        const vendorId = device.vendorId;
                        const productId = device.productId;
                        option.value = vendorId + ':' + productId;
                        option.textContent = (device.product || 'Unknown Device') + ' (' + vendorId + ':' + productId + ')';

                        if (vendorId === savedVendorId && productId === savedProductId) {
                            option.selected = true;
                        }

                        scaleDeviceSelect.appendChild(option);
                    });

                    new FilamentNotification()
                        .title('Devices Found')
                        .body(`Found ${uniqueDevices.length} HID device(s). Select your scale from the dropdown.`)
                        .success()
                        .send();

                } catch (error) {
                    console.error('Failed to detect scales:', error);
                    new FilamentNotification()
                        .title('Detection Failed')
                        .body('Could not scan for HID devices. Make sure QZ Tray is running.')
                        .danger()
                        .send();
                } finally {
                    detectScalesBtn.removeAttribute('aria-disabled');
                    detectScalesBtn.classList.remove('fi-disabled');
                    detectScalesBtn.textContent = 'Detect Scales';
                }
            }

            // When a scale is selected from the dropdown, save and connect
            scaleDeviceSelect.addEventListener('change', async function() {
                const value = this.value;
                if (!value) return;

                const [vendorId, productId] = value.split(':');
                localStorage.setItem('scaleVendorId', vendorId);
                localStorage.setItem('scaleProductId', productId);

                await connectScale();
            });

            async function connectScale() {
                const { vendorId, productId } = ScaleUtils.getScaleIds();
                if (!vendorId || !productId) return;

                try {
                    await ScaleUtils.claimScale();
                    await ScaleUtils.startScaleStream(updateScaleDisplay, () => {
                        scaleStreamActive = false;
                        scaleStatusDiv.textContent = 'Scale disconnected';
                        scaleStatusDiv.classList.remove('text-success-500');
                        scaleStatusDiv.classList.add('text-warning-500');
                    });
                    scaleStreamActive = true;

                    scaleReadingDiv.classList.remove('hidden');
                    disconnectScaleBtn.style.display = '';

                    new FilamentNotification()
                        .title('Scale Connected')
                        .body('Reading live weight data from scale.')
                        .success()
                        .send();

                } catch (error) {
                    console.error('Failed to connect to scale:', error);
                    new FilamentNotification()
                        .title('Scale Not Connected')
                        .body('Could not connect to the scale. Check that it is plugged in and selected above, then try again.')
                        .danger()
                        .send();
                }
            }

            async function disconnectScale() {
                if (scaleStreamActive) {
                    try {
                        await ScaleUtils.stopScaleStream();
                    } catch (e) {
                        console.error('Error disconnecting scale:', e);
                    }
                    scaleStreamActive = false;
                }

                // Clear saved scale settings
                localStorage.removeItem('scaleVendorId');
                localStorage.removeItem('scaleProductId');
                scaleDeviceSelect.value = '';

                scaleReadingDiv.classList.add('hidden');
                disconnectScaleBtn.style.display = 'none';
                scaleWeightSpan.textContent = '0.00';
                scaleStatusDiv.textContent = 'Waiting for stable reading...';

                new FilamentNotification()
                    .title('Scale Disconnected')
                    .body('Scale has been unpaired from this workstation.')
                    .success()
                    .send();
            }

            // Auto-connect to scale if configured (after QZ Tray is ready)
            async function autoConnectScale() {
                const { vendorId, productId } = ScaleUtils.getScaleIds();
                if (!vendorId || !productId) return;

                try {
                    await connectScale();
                } catch (error) {
                    console.error('Failed to auto-connect scale:', error);
                }
            }

            // Unsaved changes alert
            let hasUnsavedChanges = false;
            const markDirty = () => { hasUnsavedChanges = true; };
            [...printerSelects, labelFormatSelect, labelDpiSelect, scaleBackendSelect].forEach(el => {
                el.addEventListener('change', markDirty);
            });
            window.addEventListener('beforeunload', (event) => {
                if (!hasUnsavedChanges) return;
                event.preventDefault();
                event.returnValue = true;
            });
            document.addEventListener('livewire:navigate', (event) => {
                if (!hasUnsavedChanges) return;
                if (!confirm('{{ __('filament-panels::unsaved-changes-alert.body') }}')) {
                    event.preventDefault();
                }
            });

            // Event listeners
            refreshPrintersBtn.addEventListener('click', refreshPrinters);
            imageLabelPrinterSelect.addEventListener('change', updateLabelFormatChoices);
            rawLabelPrinterSelect.addEventListener('change', updateLabelFormatChoices);
            detectScalesBtn.addEventListener('click', detectScales);
            disconnectScaleBtn.addEventListener('click', disconnectScale);
            saveSettingsBtn.addEventListener('click', () => { hasUnsavedChanges = false; saveSettings(); });
            scaleBackendSelect.addEventListener('change', updateScaleBackendUI);
            pairScaleWebhidBtn.addEventListener('click', pairScaleWebhid);

            // Auto-connect scale based on backend
            if (ScaleUtils.backend === 'webhid') {
                autoConnectScale();
            } else {
                document.addEventListener('qz-tray:connected', function() {
                    autoConnectScale();
                });
            }

            // Initialize
            initQZTray();
        });
    </script>
</x-filament-panels::page>
