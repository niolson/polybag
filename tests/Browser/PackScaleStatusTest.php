<?php

use App\Enums\Role;
use App\Models\BoxSize;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;

/**
 * Scale statuses share one reserved line under the measurements, so one
 * appearing or clearing never moves the page.
 */
beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
});

it('keeps the measurements in place as the too-light message comes and goes', function (): void {
    $page = visit('/pack');

    // Alpine has started once its own status shows.
    $page->assertSee('No scale connected');

    $layout = <<<'JS'
        (() => {
            const status = document.querySelector('[data-testid="scale-status"]');
            return [status.getBoundingClientRect().height, status.innerText.trim()];
        })()
    JS;

    $page->script(<<<'JS'
        (async () => {
            const pack = Alpine.$data(document.querySelector('[x-data*="scaleConnected"]'));
            pack.scaleConnected = true;
            pack.scaleStable = true;
            pack.scaleUnderZero = false;
            pack.scaleReadingIsZero = true;
            pack.lastScaleWeight = '0.00';
            pack.weight = '0.00';
            await Alpine.nextTick();
        })()
    JS);

    $page->assertSee('Too light for the scale to read. Ships as 0.05 lbs.');
    [$tooLightHeight, $tooLightText] = $page->script($layout);

    $page->script(<<<'JS'
        (async () => {
            const pack = Alpine.$data(document.querySelector('[x-data*="scaleConnected"]'));
            pack.scaleReadingIsZero = false;
            pack.lastScaleWeight = '1.25';
            pack.weight = '1.25';
            await Alpine.nextTick();
        })()
    JS);

    $page->assertDontSee('Too light for the scale to read.');
    [$weighedHeight, $weighedText] = $page->script($layout);

    expect($tooLightText)->toStartWith('Too light for the scale to read.')
        ->and($weighedText)->toBe('')
        ->and($weighedHeight)->toBe($tooLightHeight)
        ->and($weighedHeight)->toBeGreaterThan(0);

    $page->assertNoJavaScriptErrors();
});

it('re-initializes the QZ Tray scale backend when qz-tray:connected fires on Pack and clears stale weight on disconnect', function (): void {
    $page = visit('/pack');

    $page->script(<<<'JS'
        localStorage.setItem('scaleBackend', 'qztray');
        localStorage.setItem('scaleVendorId', '0x0EB8');
        localStorage.setItem('scaleProductId', '0xF000');
    JS);

    $page->navigate('/pack');

    $result = $page->script(<<<'JS'
        (async () => {
            // Simulate ScaleUtils.initBackend() having run before deferred qz.js loaded.
            ScaleUtils.backend = 'none';

            let hidCallback = null;
            let claims = 0;
            let closes = 0;
            let releases = 0;
            window.qz = {
                websocket: { isActive: () => true },
                hid: {
                    claimDevice: () => { claims++; return Promise.resolve(); },
                    setHidCallbacks: (cb) => { hidCallback = cb; },
                    openStream: () => Promise.resolve(),
                    closeStream: () => { closes++; return Promise.resolve(); },
                    releaseDevice: () => { releases++; return Promise.resolve(); },
                },
            };

            const pack = Alpine.$data(document.querySelector('[x-data*="scaleConnected"]'));
            const status = () => document.querySelector('[data-testid="scale-status"]').innerText.trim();

            // A scale is set up but QZ Tray has not connected yet.
            const whileWaiting = [pack.scaleConnecting, status()];

            document.dispatchEvent(new CustomEvent('qz-tray:connected'));
            await new Promise((resolve) => setTimeout(resolve, 50));

            // A second qz-tray:connected while already streaming must not double-claim.
            document.dispatchEvent(new CustomEvent('qz-tray:connected'));
            await new Promise((resolve) => setTimeout(resolve, 25));

            // Feed a stable 2.00 lb reading (unit 12 = 0x0C, scale -2 = 0xFE, 200 = 0x00C8)
            hidCallback({ type: 'RECEIVE', output: ['03', '04', '0C', 'FE', 'C8', '00'] });
            await Alpine.nextTick();

            const connectedState = [ScaleUtils.backend, pack.scaleConnected, pack.weight, claims];

            // Simulate unplugging the USB scale — must release the QZ HID device so a later reconnect works.
            hidCallback({ type: 'ERROR', exception: 'Device disconnected' });
            await new Promise((resolve) => setTimeout(resolve, 25));
            await Alpine.nextTick();

            const afterDisconnect = [pack.scaleConnected, pack.weight, closes, releases];

            // Reconnecting after disconnect should claim again cleanly.
            document.dispatchEvent(new CustomEvent('qz-tray:connected'));
            await new Promise((resolve) => setTimeout(resolve, 50));

            return {
                whileWaiting,
                connectedState,
                afterDisconnect,
                reconnected: [pack.scaleConnected, claims],
            };
        })()
    JS);

    expect($result['whileWaiting'])->toBe([true, 'Connecting to scale...'])
        ->and($result['connectedState'])->toBe(['qztray', true, '2.00', 1])
        ->and($result['afterDisconnect'])->toBe([false, '', 1, 1])
        ->and($result['reconnected'])->toBe([true, 2]);

    $page->assertNoJavaScriptErrors();
});

it('resets Alpine packing state and URL when Auto Ship resets Pack for the next shipment', function (): void {
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 1]);
    BoxSize::factory()->create(['active' => true]);

    $page = visit("/pack/{$shipment->id}");

    $state = $page->script(<<<'JS'
        (async () => {
            const pack = Alpine.$data(document.querySelector('[x-data*="scaleConnected"]'));
            pack.weight = '1.50';
            pack.height = '4';
            pack.width = '6';
            pack.length = '8';
            pack.hasDraft = true;
            pack.packingItems.forEach((item) => { item.packed = item.quantity; });
            await Alpine.nextTick();

            const readyBefore = pack.isReadyToShip();

            window.dispatchEvent(new CustomEvent('pack-shipment-reset'));
            await Alpine.nextTick();

            return {
                readyBefore,
                hasShipment: pack.hasShipment,
                packingItemsCount: pack.packingItems.length,
                boxSizeId: pack.boxSizeId,
                weight: pack.weight,
                hasDraft: pack.hasDraft,
                readyAfter: pack.isReadyToShip(),
                pathname: window.location.pathname,
            };
        })()
    JS);

    expect($state)->toBe([
        'readyBefore' => true,
        'hasShipment' => false,
        'packingItemsCount' => 0,
        'boxSizeId' => null,
        'weight' => '',
        'hasDraft' => false,
        'readyAfter' => false,
        'pathname' => '/pack',
    ]);

    $page->assertNoJavaScriptErrors();
});
