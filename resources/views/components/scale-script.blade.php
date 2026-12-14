<script>
    /**
     * Dual-backend scale utilities (WebHID + QZ Tray).
     *
     * USB HID scale report format:
     *   WebHID (5 bytes via DataView):
     *     Byte 0: Status, Byte 1: Unit, Byte 2: Scale factor, Bytes 3-4: Weight (LE uint16)
     *   QZ Tray (6-byte hex array):
     *     Byte 0: Report ID, Byte 1: Status, Byte 2: Unit, Byte 3: Scale factor, Bytes 4-5: Weight (LE uint16)
     *
     * Backend selection: localStorage 'scaleBackend' = 'webhid' | 'qztray' | 'auto' (default).
     * Auto: WebHID if navigator.hid exists, else QZ Tray.
     */
    window.ScaleUtils = {
        /** @type {'webhid'|'qztray'|'none'} Resolved backend */
        backend: 'none',

        /** @type {HIDDevice|null} Open WebHID device reference */
        _webHidDevice: null,

        /** @type {Function|null} Bound WebHID inputreport listener (for removal) */
        _webHidListener: null,

        /** @type {Function|null} Bound WebHID disconnect listener (for removal) */
        _webHidDisconnectListener: null,

        /** @type {Function|null} Bound WebHID connect listener for auto-reconnect */
        _webHidConnectListener: null,

        /** @type {Function|null} Bound QZ disconnect listener (for removal) */
        _qzDisconnectListener: null,

        /** @type {boolean} True while a claim/stream attempt is in flight */
        _connecting: false,

        /** @type {boolean} True while a live scale stream is active */
        _connected: false,

        /** @type {{weight: number, isStable: boolean, isUnderZero: boolean}|null} Last scale reading */
        _lastReading: null,

        /**
         * Detect and set the active backend.
         * Call this once at page load (after DOM ready).
         */
        initBackend() {
            this.backend = this.getBackend();
        },

        /**
         * Resolve which backend to use.
         * @returns {'webhid'|'qztray'|'none'}
         */
        getBackend() {
            const override = localStorage.getItem('scaleBackend');
            if (override === 'webhid') {
                return ('hid' in navigator) ? 'webhid' : 'none';
            }
            if (override === 'qztray') {
                return (typeof qz !== 'undefined') ? 'qztray' : 'none';
            }
            // auto
            if ('hid' in navigator) return 'webhid';
            if (typeof qz !== 'undefined') return 'qztray';
            return 'none';
        },

        /**
         * Read scale vendor/product IDs from localStorage as hex strings.
         */
        getScaleIds() {
            return {
                vendorId: localStorage.getItem('scaleVendorId') || null,
                productId: localStorage.getItem('scaleProductId') || null
            };
        },

        /**
         * Build device info object from stored IDs.
         */
        getScaleDeviceInfo() {
            const { vendorId, productId } = this.getScaleIds();
            if (!vendorId || !productId) return null;
            return { vendorId, productId };
        },

        /**
         * Parse a QZ Tray HID hex array into a scale reading.
         * QZ Tray returns arrays like ["03", "04", "0B", "FF", "2A", "01"].
         */
        parseHexScaleData(hexArray) {
            if (!hexArray || hexArray.length < 6) return null;

            // QZ Tray includes the report ID as byte 0; scale data starts at byte 1
            const status = parseInt(hexArray[1], 16);
            const unit = parseInt(hexArray[2], 16);
            const scaleFactor = parseInt(hexArray[3], 16);
            const signedScaleFactor = scaleFactor > 127 ? scaleFactor - 256 : scaleFactor;
            const weightLow = parseInt(hexArray[4], 16);
            const weightHigh = parseInt(hexArray[5], 16);
            const weightRaw = weightLow | (weightHigh << 8);

            return this._computeWeight(status, unit, signedScaleFactor, weightRaw);
        },

        /**
         * Parse a WebHID DataView (5 bytes, no report ID) into a scale reading.
         */
        parseWebHidData(dataView) {
            if (!dataView || dataView.byteLength < 5) return null;

            const status = dataView.getUint8(0);
            const unit = dataView.getUint8(1);
            const scaleFactor = dataView.getUint8(2);
            const signedScaleFactor = scaleFactor > 127 ? scaleFactor - 256 : scaleFactor;
            const weightRaw = dataView.getUint16(3, true); // little-endian

            return this._computeWeight(status, unit, signedScaleFactor, weightRaw);
        },

        /**
         * Shared weight computation from parsed bytes.
         * @private
         */
        _computeWeight(status, unit, signedScaleFactor, weightRaw) {
            // Status 5 is HID "Under Zero". The raw field is unsigned, so a
            // negative weight arrives as a wrapped 16-bit value or a magnitude;
            // either way it is below zero, never a positive weight.
            const isUnderZero = status === 5;
            if (isUnderZero && weightRaw > 0x7FFF) weightRaw = 0x10000 - weightRaw;

            let grossWeight = weightRaw * Math.pow(10, signedScaleFactor);

            // Convert to pounds (HID Point of Sale Usage Tables:
            // 2 = gram, 3 = kilogram, 11 = ounce, 12 = pound)
            if (unit === 2) grossWeight = grossWeight / 453.59237;       // grams
            else if (unit === 3) grossWeight = grossWeight * 2.20462262; // kilograms
            else if (unit === 11) grossWeight = grossWeight / 16;        // ounces

            if (isUnderZero) grossWeight = -Math.abs(grossWeight);

            let statusText = 'Unknown';
            let isStable = false;
            switch (status) {
                case 2: statusText = 'Zero'; isStable = true; break;
                case 3: statusText = 'In motion...'; break;
                case 4: statusText = 'Stable'; isStable = true; break;
                case 1: statusText = 'Fault'; break;
                case 5: statusText = 'Under zero'; break;
            }

            this._lastReading = { weight: grossWeight, isStable, isUnderZero };

            return { weight: grossWeight, status: statusText, isStable, isUnderZero };
        },

        /**
         * Ask a Mettler Toledo PS60/BC60 to re-zero through its HID POS Scale
         * Control feature report. Report 2, value 2 sets the Zero Scale bit.
         */
        async zero() {
            if (!this._lastReading) {
                throw new Error('No scale reading is available yet.');
            }

            if (!this._lastReading.isStable && !this._lastReading.isUnderZero) {
                throw new Error('Wait for the scale to stop moving before zeroing.');
            }

            // Like the zero button on the scale, this zeroes whatever is on the
            // platform. The scale itself refuses a zero outside its zero range.

            const deviceInfo = this.getScaleDeviceInfo();
            if (!deviceInfo) {
                throw new Error('No scale configured.');
            }

            const vendorId = Number.parseInt(deviceInfo.vendorId, 16);
            const productId = Number.parseInt(deviceInfo.productId, 16);
            if (vendorId !== 0x0EB8 || productId !== 0xF000) {
                throw new Error('PolyBag cannot zero this scale. Use the zero button on the scale.');
            }

            if (this.backend === 'webhid') {
                if (!this._webHidDevice) {
                    throw new Error('The scale is not connected. Reconnect it and try again.');
                }

                await this._webHidDevice.sendFeatureReport(0x02, new Uint8Array([0x02]));
            } else if (this.backend === 'qztray') {
                await qz.hid.sendFeatureReport({
                    vendorId: '0x0EB8',
                    productId: '0xF000',
                    reportId: '0x02',
                    data: '02',
                    type: 'HEX'
                });
            } else {
                throw new Error('No scale is connected. Connect one in Workstation Settings.');
            }

            return true;
        },

        /**
         * Clear the last reading when starting or ending a device connection.
         */
        resetReading() {
            this._lastReading = null;
        },

        /**
         * Claim the scale device.
         * WebHID: finds previously authorized device and opens it.
         * QZ Tray: claims the device via qz.hid.claimDevice().
         */
        async claimScale() {
            const deviceInfo = this.getScaleDeviceInfo();
            if (!deviceInfo) throw new Error('No scale configured');

            this.resetReading();

            if (this.backend === 'webhid') {
                const vendorInt = parseInt(deviceInfo.vendorId, 16);
                const productInt = parseInt(deviceInfo.productId, 16);

                const devices = await navigator.hid.getDevices();
                const device = devices.find(d => d.vendorId === vendorInt && d.productId === productInt);

                if (!device) {
                    throw new Error('Scale not found. Re-pair the scale in Workstation Settings.');
                }

                if (!device.opened) {
                    await device.open();
                }

                this._webHidDevice = device;
            } else if (this.backend === 'qztray') {
                await qz.hid.claimDevice(deviceInfo);
            } else {
                throw new Error('No scale is connected. Connect one in Workstation Settings.');
            }
        },

        /**
         * Best-effort close and release of the QZ HID device so a subsequent
         * claimScale() after a disconnect or error is not rejected as still claimed.
         * @private
         */
        _releaseQzDevice(deviceInfo) {
            if (!deviceInfo || typeof qz === 'undefined' || !qz.websocket?.isActive()) return;

            Promise.resolve()
                .then(() => qz.hid.closeStream(deviceInfo))
                .catch(() => {})
                .then(() => qz.hid.releaseDevice(deviceInfo))
                .catch(() => {});
        },

        /**
         * Start streaming scale data.
         * Calls callback with { weight, status, isStable, isUnderZero } on each reading,
         * and optional onDisconnect if the USB scale or QZ connection drops.
         */
        async startScaleStream(callback, onDisconnect = null) {
            const deviceInfo = this.getScaleDeviceInfo();
            if (!deviceInfo) throw new Error('No scale configured');

            let disconnected = false;
            const notifyDisconnect = () => {
                if (disconnected) return;
                disconnected = true;
                this._connected = false;
                this.resetReading();
                if (typeof onDisconnect === 'function') {
                    onDisconnect();
                }
            };

            if (this.backend === 'webhid') {
                if (!this._webHidDevice) throw new Error('The scale is not connected. Reconnect it and try again.');

                if (this._webHidDisconnectListener && 'hid' in navigator) {
                    navigator.hid.removeEventListener('disconnect', this._webHidDisconnectListener);
                    this._webHidDisconnectListener = null;
                }

                this._webHidListener = (event) => {
                    const result = ScaleUtils.parseWebHidData(event.data);
                    if (result) callback(result);
                };

                this._webHidDevice.addEventListener('inputreport', this._webHidListener);

                if ('hid' in navigator) {
                    const trackedDevice = this._webHidDevice;
                    this._webHidDisconnectListener = (event) => {
                        if (event.device !== trackedDevice) return;
                        if (this._webHidListener) {
                            trackedDevice.removeEventListener('inputreport', this._webHidListener);
                            this._webHidListener = null;
                        }
                        navigator.hid.removeEventListener('disconnect', this._webHidDisconnectListener);
                        this._webHidDisconnectListener = null;
                        this._webHidDevice = null;
                        notifyDisconnect();
                    };
                    navigator.hid.addEventListener('disconnect', this._webHidDisconnectListener);
                }

                this._connected = true;
            } else if (this.backend === 'qztray') {
                if (this._qzDisconnectListener) {
                    document.removeEventListener('qz-tray:disconnected', this._qzDisconnectListener);
                    this._qzDisconnectListener = null;
                }

                this._qzDisconnectListener = () => {
                    document.removeEventListener('qz-tray:disconnected', this._qzDisconnectListener);
                    this._qzDisconnectListener = null;
                    notifyDisconnect();
                };
                document.addEventListener('qz-tray:disconnected', this._qzDisconnectListener);

                qz.hid.setHidCallbacks((streamEvent) => {
                    if (streamEvent.type === 'RECEIVE') {
                        const result = ScaleUtils.parseHexScaleData(streamEvent.output);
                        if (result) callback(result);
                    } else if (streamEvent.type === 'ERROR' || streamEvent.exception) {
                        // QZ Tray stops its HID polling stream on read errors, so release the
                        // claimed device best-effort before reporting disconnect so the next
                        // connect attempt can claim it again.
                        this._releaseQzDevice(deviceInfo);
                        notifyDisconnect();
                    } else if (streamEvent.type === 'ACTION' && /detach|disconnect|close/i.test(String(streamEvent.actionType || streamEvent.output || ''))) {
                        this._releaseQzDevice(deviceInfo);
                        notifyDisconnect();
                    }
                });

                await qz.hid.openStream({
                    vendorId: deviceInfo.vendorId,
                    productId: deviceInfo.productId,
                    responseSize: 6,
                    interval: 50
                });

                this._connected = true;
            } else {
                throw new Error('No scale is connected. Connect one in Workstation Settings.');
            }
        },

        /**
         * How long a configured scale may take to connect on page load before the
         * page stops saying it is connecting. QZ Tray has to start its own
         * connection first, which takes a few seconds; WebHID is near instant.
         */
        connectGraceMs: 10000,

        /**
         * Connect the configured scale and keep it connected across deferred QZ
         * loads, WebHID plug/unplug events, and QZ reconnects without double-claiming.
         *
         * onConnecting(true) fires on load when this browser has a scale set up,
         * and onConnecting(false) once it connects, fails, or the grace period
         * passes, so a page can say "Connecting to scale..." rather than "No scale
         * connected" while QZ Tray is still starting.
         */
        autoConnect({ onReading, onConnect = null, onDisconnect = null, onConnecting = null }) {
            const setConnecting = (connecting) => {
                if (typeof onConnecting === 'function') {
                    onConnecting(connecting);
                }
            };

            const connect = async () => {
                if (this._connected || this._connecting) return;

                this.initBackend();
                const deviceInfo = this.getScaleDeviceInfo();
                if (!deviceInfo) return;

                this._connecting = true;
                try {
                    await this.claimScale();
                    await this.startScaleStream(onReading, onDisconnect);
                    if (typeof onConnect === 'function') {
                        onConnect();
                    }
                } catch (error) {
                    this._connected = false;
                    console.error('Failed to auto-connect scale:', error);
                } finally {
                    this._connecting = false;
                    setConnecting(false);
                }
            };

            this.initBackend();
            if (this.getScaleDeviceInfo()) {
                setConnecting(true);
                setTimeout(() => {
                    if (!this._connected) {
                        setConnecting(false);
                    }
                }, this.connectGraceMs);
            }
            if (this.backend === 'webhid') {
                connect();

                if ('hid' in navigator) {
                    if (this._webHidConnectListener) {
                        navigator.hid.removeEventListener('connect', this._webHidConnectListener);
                    }
                    this._webHidConnectListener = (event) => {
                        const info = this.getScaleDeviceInfo();
                        if (!info) return;
                        const vendorInt = parseInt(info.vendorId, 16);
                        const productInt = parseInt(info.productId, 16);
                        if (event.device?.vendorId === vendorInt && event.device?.productId === productInt) {
                            connect();
                        }
                    };
                    navigator.hid.addEventListener('connect', this._webHidConnectListener);
                }
            } else {
                document.addEventListener('qz-tray:connected', connect);
                if (typeof qz !== 'undefined' && qz.websocket?.isActive()) {
                    connect();
                }
            }

            window.addEventListener('pagehide', () => this.stopScaleStream());
        },

        /**
         * Stop the scale stream and release the device.
         */
        async stopScaleStream() {
            this._connected = false;
            this._connecting = false;

            if (this._webHidDisconnectListener && 'hid' in navigator) {
                navigator.hid.removeEventListener('disconnect', this._webHidDisconnectListener);
                this._webHidDisconnectListener = null;
            }
            if (this._qzDisconnectListener) {
                document.removeEventListener('qz-tray:disconnected', this._qzDisconnectListener);
                this._qzDisconnectListener = null;
            }

            if (this.backend === 'webhid') {
                if (this._webHidDevice) {
                    if (this._webHidListener) {
                        this._webHidDevice.removeEventListener('inputreport', this._webHidListener);
                        this._webHidListener = null;
                    }
                    try {
                        await this._webHidDevice.close();
                    } catch (e) {
                        console.warn('Error closing WebHID device:', e);
                    }
                    this._webHidDevice = null;
                }
            } else if (this.backend === 'qztray') {
                const deviceInfo = this.getScaleDeviceInfo();
                if (!deviceInfo) return;

                try {
                    await qz.hid.closeStream(deviceInfo);
                } catch (e) {
                    console.warn('Error closing scale stream:', e);
                }
                try {
                    await qz.hid.releaseDevice(deviceInfo);
                } catch (e) {
                    console.warn('Error releasing scale device:', e);
                }
            }

            this.resetReading();
        }
    };

    // Auto-detect backend on load and again once deferred qz.js / QZ Tray finishes loading
    ScaleUtils.initBackend();
    document.addEventListener('DOMContentLoaded', () => ScaleUtils.initBackend());
    document.addEventListener('qz-tray:connected', () => ScaleUtils.initBackend());
</script>
