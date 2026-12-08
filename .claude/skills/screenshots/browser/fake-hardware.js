/*
 * Runs before every page script (Playwright `addInitScript`), so a screenshot
 * shows a workstation with its hardware attached:
 *
 * - a WebHID scale: `navigator.hid` answers with one Mettler Toledo PS60 that
 *   reports `window.__fakeScale.weight` pounds, stable, every 200 ms. Pages
 *   read it through `<x-scale-script>` exactly as they read a real one.
 *   Set the weight from a recipe with `page.evaluate(() => __fakeScale.set(2.35))`,
 *   or show a settling parcel with `__fakeScale.motion()`.
 * - printers chosen: a label printer and a document printer are named in
 *   Workstation Settings' keys, so no page says none is selected. Nothing
 *   prints: the print bridge is not running.
 * - no QZ Tray banner: the print bridge is not running, and its "cannot
 *   connect" banner is not part of any picture.
 * - the panel's default layout: Filament keeps the sidebar's open/collapsed
 *   state in localStorage, so a recipe's `sidebar('collapsed')` would
 *   otherwise carry into the next run. It is reset once per run (per tab),
 *   not on every navigation, so a recipe's own choice survives its `go()`s.
 *
 * It changes nothing on the server and nothing in the app's code.
 */
(() => {
    const VENDOR_ID = 0x0eb8;
    const PRODUCT_ID = 0xf000;

    localStorage.setItem('scaleBackend', 'webhid');
    localStorage.setItem('scaleVendorId', '0x0EB8');
    localStorage.setItem('scaleProductId', '0xF000');
    localStorage.setItem('imageLabelPrinter', 'Label Printer 4x6');
    localStorage.setItem('reportPrinter', 'Office Printer');

    if (!sessionStorage.getItem('shots:fresh')) {
        sessionStorage.setItem('shots:fresh', '1');
        for (const key of ['filament:sidebar:desktop_open', 'filament:sidebar:open', 'filament:sidebar:collapsed_groups']) {
            localStorage.removeItem(`_x_${key}`);
            localStorage.removeItem(key);
        }
    }

    const scale = {
        weight: 0,
        status: 4, // HID POS: 2 zero, 3 in motion, 4 stable
        set(pounds) {
            this.weight = pounds;
            this.status = pounds === 0 ? 2 : 4;
        },
        motion() {
            this.status = 3;
        },
    };

    window.__fakeScale = scale;

    const listeners = new Set();
    let timer = null;

    function report() {
        // Status, unit (12 = pounds), scale factor (-2 = hundredths), weight LE.
        const raw = Math.round(Math.abs(scale.weight) * 100);
        const bytes = new Uint8Array([scale.status, 12, 0xfe, raw & 0xff, (raw >> 8) & 0xff]);
        const event = { data: new DataView(bytes.buffer), reportId: 3 };
        listeners.forEach((listener) => listener(event));
    }

    const device = {
        vendorId: VENDOR_ID,
        productId: PRODUCT_ID,
        productName: 'PS60 Shipping Scale',
        opened: false,
        collections: [],
        async open() {
            this.opened = true;
            timer ??= setInterval(report, 200);
        },
        async close() {
            this.opened = false;
            clearInterval(timer);
            timer = null;
        },
        async sendFeatureReport() {
            scale.set(0);
        },
        addEventListener(type, listener) {
            if (type === 'inputreport') listeners.add(listener);
        },
        removeEventListener(type, listener) {
            if (type === 'inputreport') listeners.delete(listener);
        },
    };

    const hid = {
        async getDevices() {
            return [device];
        },
        async requestDevice() {
            return [device];
        },
        addEventListener() {},
        removeEventListener() {},
    };

    Object.defineProperty(Navigator.prototype, 'hid', { configurable: true, get: () => hid });

    const style = document.createElement('style');
    style.textContent = '#qz-status { display: none !important; }';
    document.addEventListener('DOMContentLoaded', () => document.head.appendChild(style));
})();
