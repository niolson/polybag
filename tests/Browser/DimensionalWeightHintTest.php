<?php

use App\Enums\CarrierPackaging;
use App\Enums\Role;
use App\Models\BoxSize;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\Scanning\ScanCode;

/**
 * The passive DIM hint on Pack and Manual Ship follows the scale and the
 * dimensions in the browser, through `<x-dimensional-weight-script>`.
 */
beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin, 'auto_ship_enabled' => false]));
});

/**
 * Assert the hint's text, or that it is hidden when `$expected` is null. Alpine
 * applies x-show and x-text from its own effect queue, so poll the DOM until the
 * hint has shown the expected state for a few consecutive reads, and fail with
 * the last state seen if it never settles there.
 */
function expectDimHint(mixed $page, string $testId, ?string $expected): void
{
    $expectedJson = json_encode($expected);

    $observed = $page->script(<<<JS
        (async () => {
            const expected = {$expectedJson};
            const read = () => {
                const hint = document.querySelector('[data-testid="{$testId}"]');
                return hint && hint.offsetParent !== null ? hint.innerText.trim() : null;
            };
            const deadline = performance.now() + 5000;
            let observed = read();
            let settledReads = 0;
            while (settledReads < 3 && performance.now() < deadline) {
                await new Promise((resolve) => setTimeout(resolve, 25));
                observed = read();
                settledReads = observed === expected ? settledReads + 1 : 0;
            }
            return observed;
        })()
    JS);

    expect($observed)->toBe($expected);
}

function setPackMeasurements(mixed $page, string $weight, string $length, string $width, string $height): void
{
    $page->script(<<<JS
        (() => {
            const pack = Alpine.\$data(document.querySelector('input[x-ref="scanInput"]'));
            pack.weight = '{$weight}';
            pack.length = '{$length}';
            pack.width = '{$width}';
            pack.height = '{$height}';
        })()
    JS);
}

function setManualShipData(mixed $page, string $field, mixed $value): void
{
    $encoded = json_encode($value);

    $page->script(<<<JS
        (() => {
            const id = document.getElementById('manual-ship-form').closest('[wire\\\\:id]').getAttribute('wire:id');
            Livewire.find(id).data.{$field} = {$encoded};
        })()
    JS);
}

it('updates the Pack hint as weight and dimensions change, and hides it for a flat-rate box', function (): void {
    $box = BoxSize::factory()->create(['label' => '10x8x6', 'length' => 10, 'width' => 8, 'height' => 6, 'carrier_packaging' => null]);
    $flatRate = BoxSize::factory()->carrierPackaging(CarrierPackaging::UspsMediumFlatRateBox)->create([
        'label' => 'USPS Medium Flat Rate Box',
        'length' => 11.25,
        'width' => 8.75,
        'height' => 6,
    ]);
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => Product::factory()->create()->id,
        'quantity' => 1,
        'transparency' => false,
    ]);

    $page = visit('/pack/'.$shipment->id);
    $scanInput = 'input[x-ref="scanInput"]';

    $page->fill($scanInput, ScanCode::forBoxSize($box))->keys($scanInput, 'Enter');
    $page->assertSeeIn('[data-testid="box-name"]', '10x8x6');

    setPackMeasurements($page, '2.55', '10', '8', '6');
    expectDimHint($page, 'pack-dim-hint', 'DIM 4 lb (÷139, not USPS)');

    setPackMeasurements($page, '3.50', '10', '8', '6');
    expectDimHint($page, 'pack-dim-hint', null);

    setPackMeasurements($page, '5', '14', '12', '12');
    expectDimHint($page, 'pack-dim-hint', 'DIM 15 lb (÷139)');

    $page->fill($scanInput, ScanCode::forBoxSize($flatRate))->keys($scanInput, 'Enter');
    $page->assertSeeIn('[data-testid="box-name"]', 'USPS Medium Flat Rate Box');
    setPackMeasurements($page, '1', '11.25', '8.75', '6');
    expectDimHint($page, 'pack-dim-hint', null);

    $page->assertNoJavaScriptErrors();
});

it('updates the Manual Ship hint as the form changes, and hides it for a flat-rate box', function (): void {
    $flatRate = BoxSize::factory()->carrierPackaging(CarrierPackaging::UspsMediumFlatRateBox)->create([
        'label' => 'USPS Medium Flat Rate Box',
        'length' => 11.25,
        'width' => 8.75,
        'height' => 6,
    ]);

    $page = visit('/manual-ship');
    $page->assertSee('Manual Ship');

    expectDimHint($page, 'manual-ship-dim-hint', null);

    setManualShipData($page, 'length', '10');
    setManualShipData($page, 'width', '8');
    setManualShipData($page, 'height', '6');
    setManualShipData($page, 'weight', '2.55');
    expectDimHint($page, 'manual-ship-dim-hint', 'DIM 4 lb (÷139, not USPS)');

    setManualShipData($page, 'length', '14');
    setManualShipData($page, 'width', '12');
    setManualShipData($page, 'height', '12');
    setManualShipData($page, 'weight', '5');
    expectDimHint($page, 'manual-ship-dim-hint', 'DIM 15 lb (÷139)');

    setManualShipData($page, 'box_size_id', (string) $flatRate->id);
    expectDimHint($page, 'manual-ship-dim-hint', null);

    $page->assertNoJavaScriptErrors();
});
