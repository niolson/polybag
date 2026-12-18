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
function heldPackState(mixed $page, string $expression): mixed
{
    return $page->script('Alpine.$data(document.querySelector(\'input[x-ref="scanInput"]\')).'.$expression);
}

function heldPackScan(mixed $page, string $code): mixed
{
    $input = 'input[x-ref="scanInput"]';

    return $page->fill($input, $code)->keys($input, 'Enter');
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

    expect(heldPackState($page, 'packingItems[0].packed'))->toBe(0)
        ->and(heldPackState($page, 'boxSizeId'))->toBeNull()
        ->and(heldPackState($page, 'isReadyToShip()'))->toBeFalse();

    $page->assertNoJavaScriptErrors();

    expect(Package::where('shipment_id', $shipment->id)->exists())->toBeFalse();
});

it('lets a Manager release the hold inline and pack straight away', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    [$shipment, $product] = heldPackShipment();

    $page = visit('/pack/'.$shipment->id);

    $page->click('Release Hold')
        ->click('.fi-modal-footer-actions button[type="submit"]')
        ->assertDontSee('Fraud review')
        ->assertSee('Released');

    expect(heldPackState($page, 'blocked'))->toBeFalse();

    heldPackScan($page, $product->barcode);

    expect(heldPackState($page, 'packingItems[0].packed'))->toBe(1);
    $page->assertNoJavaScriptErrors();

    expect($shipment->fresh()->isOnHold())->toBeFalse();
});

it('updates the browser block reason between releasing the hold and releasing the validation gate', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    app(SettingsService::class)->set('address_validation_gate_enabled', true, 'boolean');
    [$shipment, $product] = heldPackShipment();
    $shipment->forceFill(['awaiting_validation' => true])->save();

    $page = visit('/pack/'.$shipment->id);

    $page->click('Release Hold')
        ->click('.fi-modal-footer-actions button[type="submit"]')
        ->assertSee('Release Validation Gate');

    expect(heldPackState($page, 'blocked'))->toBeTrue()
        ->and(heldPackState($page, 'blockedTitle'))->toBe('Awaiting Address Validation');

    heldPackScan($page, $product->barcode);
    $page->assertSee('Awaiting Address Validation');
    expect(heldPackState($page, 'packingItems[0].packed'))->toBe(0);

    $page->click('Release Validation Gate')
        ->click('.fi-modal-footer-actions button[type="submit"]')
        ->assertDontSee('Release Validation Gate');

    expect(heldPackState($page, 'blocked'))->toBeFalse();

    heldPackScan($page, $product->barcode);
    expect(heldPackState($page, 'packingItems[0].packed'))->toBe(1);
    $page->assertNoJavaScriptErrors();
});
