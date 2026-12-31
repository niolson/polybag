<?php

use App\Enums\Role;
use App\Enums\ScanCommand;
use App\Models\BoxSize;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\Scanning\ScanCode;
use App\Services\SettingsService;

/**
 * Scan & Pack stops the packer on a held Shipment: no item, box or Ship
 * until a Manager releases it, inline (`shipment-holds/03`).
 */
function heldPackScan(mixed $page, string $code): mixed
{
    $input = 'input[x-ref="scanInput"]';
    $page->fill($input, $code)->keys($input, 'Enter');

    // Pack empties the input for every scan it takes, refused ones included.
    // The banner already shows the refusal's words, so they prove nothing.
    return heldPackAssertState($page, 'input', '');
}

/**
 * Assert the Pack page's Alpine state, retried until it holds: a release
 * updates it from a Livewire response the toast and banner can beat.
 */
function heldPackAssertState(mixed $page, string $expression, mixed $expected): mixed
{
    return $page->assertScript('Alpine.$data(document.querySelector(\'input[x-ref="scanInput"]\')).'.$expression, $expected);
}

/**
 * Release from the banner's inline modal, then wait until no modal is
 * displayed: a modal still closing covers the page and takes the next click.
 *
 * Then wait for the page to take focus back. A few frames after the modal
 * closes, Filament focuses the button that opened it, if it is still there.
 * Landing between a scan's focus and its Enter, that made Enter press the
 * button and open the modal again.
 */
function heldPackRelease(mixed $page, string $label): mixed
{
    return $page->click($label)
        ->click('.fi-modal-open .fi-modal-footer-actions button[type="submit"]')
        ->assertScript('[...document.querySelectorAll(".fi-modal")].every((modal) => ! modal.checkVisibility())', true)
        ->assertScript('document.activeElement !== document.body && ! document.activeElement.closest(".fi-modal")', true);
}

/**
 * @return array{0: Shipment, 1: Product}
 */
function heldPackShipment(): array
{
    $product = Product::factory()->create(['barcode' => '012345678905']);
    $shipment = Shipment::factory()->held('Fraud review')->create();
    ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'transparency' => false,
    ]);

    return [$shipment, $product];
}

it('refuses item, box and Ship scans on a held Shipment and saves nothing', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Packer]));
    $box = BoxSize::factory()->create(['label' => '8x6x4']);
    [$shipment, $product] = heldPackShipment();

    $page = visit('/pack/'.$shipment->id);

    $page->assertSee('On hold')
        ->assertSee('Fraud review')
        ->assertSee('Ask a manager to review and release it');

    heldPackScan($page, $product->barcode);
    $page->assertSee('Shipment On Hold');

    heldPackScan($page, ScanCode::forBoxSize($box));
    heldPackScan($page, ScanCode::forCommand(ScanCommand::Ship));

    heldPackAssertState($page, 'packingItems[0].packed', 0);
    heldPackAssertState($page, 'boxSizeId', null);
    heldPackAssertState($page, 'isReadyToShip()', false);

    $page->assertNoJavaScriptErrors();

    expect(Package::where('shipment_id', $shipment->id)->exists())->toBeFalse();
});

it('lets a Manager release the hold inline and pack straight away', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    [$shipment, $product] = heldPackShipment();

    $page = visit('/pack/'.$shipment->id);

    heldPackRelease($page, 'Release Hold')
        ->assertDontSee('Fraud review')
        ->assertSee('Released');

    heldPackAssertState($page, 'blocked', false);

    heldPackScan($page, $product->barcode);

    heldPackAssertState($page, 'packingItems[0].packed', 1);
    $page->assertNoJavaScriptErrors();

    expect($shipment->fresh()->isOnHold())->toBeFalse();
});

it('updates the browser block reason between releasing the hold and releasing the validation gate', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    app(SettingsService::class)->set('address_validation_gate_enabled', true, 'boolean');
    [$shipment, $product] = heldPackShipment();
    $shipment->forceFill(['awaiting_validation' => true])->save();

    $page = visit('/pack/'.$shipment->id);

    heldPackRelease($page, 'Release Hold')
        ->assertSee('Release Validation Gate');

    heldPackAssertState($page, 'blocked', true);
    heldPackAssertState($page, 'blockedTitle', 'Awaiting Address Validation');

    heldPackScan($page, $product->barcode);
    $page->assertSee('Awaiting Address Validation');
    heldPackAssertState($page, 'packingItems[0].packed', 0);

    heldPackRelease($page, 'Release Validation Gate')
        ->assertDontSee('Release Validation Gate');

    heldPackAssertState($page, 'blocked', false);

    heldPackScan($page, $product->barcode);
    heldPackAssertState($page, 'packingItems[0].packed', 1);
    $page->assertNoJavaScriptErrors();
});
