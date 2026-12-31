<?php

use App\DataTransferObjects\PackSlips\PackSlipRun;
use App\Models\Client;
use App\Models\Location;
use App\Models\PickBatch;
use App\Models\PickBatchShipment;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\PackSlips\PackSlipRenderer;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');
    app(SettingsService::class)->clearCache();
});

afterEach(function (): void {
    app(SettingsService::class)->clearCache();
});

function renderPackSlips(PackSlipRun $run): string
{
    return app(PackSlipRenderer::class)->view($run, User::factory()->create())->render();
}

it('brands each slip from its own Shipment\'s Client', function (): void {
    Storage::disk('public')->put('logos/acme.png', 'acme-logo');
    Storage::disk('public')->put('logos/globex.png', 'globex-logo');

    $acme = Client::factory()->create(['name' => 'Acme', 'logo' => 'logos/acme.png', 'custom_message' => 'Thanks from Acme']);
    $globex = Client::factory()->create(['name' => 'Globex', 'logo' => 'logos/globex.png', 'custom_message' => 'Thanks from Globex']);

    $a = Shipment::factory()->create(['client_id' => $acme->id]);
    $b = Shipment::factory()->create(['client_id' => $globex->id]);

    $slips = app(PackSlipRenderer::class)->view(new PackSlipRun([$a->id, $b->id]), User::factory()->create())->getData()['slips'];

    expect($slips[0]->logoDataUri)->toBe('data:image/png;base64,'.base64_encode('acme-logo'))
        ->and($slips[1]->logoDataUri)->toBe('data:image/png;base64,'.base64_encode('globex-logo'));

    expect(renderPackSlips(new PackSlipRun([$a->id, $b->id])))
        ->toContain('Thanks from Acme')
        ->toContain('Thanks from Globex');
});

it('declares each logo once however many slips use it', function (): void {
    Storage::disk('public')->put('logos/acme.png', str_repeat('acme-logo', 50));
    $client = Client::factory()->create(['logo' => 'logos/acme.png']);
    $shipments = Shipment::factory()->count(5)->create(['client_id' => $client->id]);
    $uri = 'data:image/png;base64,'.base64_encode(str_repeat('acme-logo', 50));

    $html = renderPackSlips(new PackSlipRun($shipments->pluck('id')->all()));

    expect(substr_count($html, $uri))->toBe(1)
        ->and(substr_count($html, 'class="logo logo-0"'))->toBe(5);
});

it('falls back to the tenant pack slip logo when the Client has none', function (): void {
    Storage::disk('public')->put('logos/tenant.png', 'tenant-logo');
    app(SettingsService::class)->set('pack_slip_logo', 'logos/tenant.png');

    $client = Client::factory()->create(['logo' => null]);
    $shipment = Shipment::factory()->create(['client_id' => $client->id]);

    $slips = app(PackSlipRenderer::class)->view(PackSlipRun::forShipment($shipment->id), User::factory()->create())->getData()['slips'];

    expect($slips[0]->logoDataUri)->toBe('data:image/png;base64,'.base64_encode('tenant-logo'));
});

it('prints the tote row only for a Shipment given a tote code', function (): void {
    $toted = Shipment::factory()->create();
    $loose = Shipment::factory()->create();

    $html = renderPackSlips(new PackSlipRun([$toted->id, $loose->id], [$toted->id => 'T07']));

    expect(substr_count($html, 'class="tote-cell"'))->toBe(1)
        ->and($html)->toContain('T07');

    expect(renderPackSlips(PackSlipRun::forShipment($loose->id)))->not->toContain('class="tote-cell"');
});

it('puts the scan code, reference and items on every slip', function (): void {

    $shipment = Shipment::factory()->create(['shipment_reference' => '#1247']);
    $product = Product::factory()->create(['sku' => 'SKU-RED', 'name' => 'Red Widget']);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id, 'quantity' => 3]);

    expect(renderPackSlips(PackSlipRun::forShipment($shipment->id)))
        ->toContain('#1247')
        ->toContain("%S{$shipment->id}")
        ->toContain('SKU-RED')
        ->toContain('Red Widget');
});

it('prints the order number large and leaves the scan code to the barcode', function (): void {
    $shipment = Shipment::factory()->create(['shipment_reference' => '#1247']);

    $html = renderPackSlips(PackSlipRun::forShipment($shipment->id));

    $outsideBarcodes = preg_replace('#<svg\b.*?</svg>#s', '', $html);

    expect($html)->toContain('<div class="order-number size-lg">#1247</div>')
        ->and(substr_count($html, '<svg'))->toBe(1)
        ->and($outsideBarcodes)->not->toContain("%S{$shipment->id}");
});

it('dates the order in the warehouse timezone beside its number', function (): void {
    Location::factory()->create(['is_default' => true, 'timezone' => 'America/Los_Angeles']);
    $shipment = Shipment::factory()->create(['created_at' => '2026-11-28 03:00:00']);

    expect(renderPackSlips(PackSlipRun::forShipment($shipment->id)))
        ->toContain('<div class="order-date">Nov 27, 2026</div>');
});

it('dates the order by when it was placed, when the source said', function (): void {
    Location::factory()->create(['is_default' => true, 'timezone' => 'America/Los_Angeles']);
    $shipment = Shipment::factory()->create(['ordered_at' => '2026-11-20 20:00:00', 'created_at' => '2026-11-28 03:00:00']);

    expect(renderPackSlips(PackSlipRun::forShipment($shipment->id)))
        ->toContain('<div class="order-date">Nov 20, 2026</div>');
});

it('shrinks a long order number to fit the slip', function (): void {
    $shipment = Shipment::factory()->create(['shipment_reference' => '113-1234567-1234567']);

    expect(renderPackSlips(PackSlipRun::forShipment($shipment->id)))
        ->toContain('<div class="order-number size-sm">113-1234567-1234567</div>');
});

it('shows the destination country name only when it differs from the warehouse', function (): void {
    Location::factory()->create(['is_default' => true, 'country' => 'US']);
    $domestic = Shipment::factory()->create(['country' => 'US', 'postal_code' => '98101']);
    $abroad = Shipment::factory()->create(['country' => 'CA', 'city' => 'Toronto', 'state_or_province' => 'ON', 'postal_code' => 'M5V 2T6']);

    expect(renderPackSlips(PackSlipRun::forShipment($domestic->id)))->toContain('98101</div>')
        ->and(renderPackSlips(PackSlipRun::forShipment($abroad->id)))->toContain('Toronto, ON M5V 2T6, Canada</div>');
});

it('omits the comma when a ship-to address has no state and adds the country name when abroad', function (): void {
    Location::factory()->create(['is_default' => true, 'country' => 'US']);
    $polish = Shipment::factory()->create([
        'city' => 'Warsaw',
        'state_or_province' => null,
        'postal_code' => '00-001',
        'country' => 'PL',
    ]);

    $html = renderPackSlips(PackSlipRun::forShipment($polish->id));

    expect($html)->toContain('<div>Warsaw 00-001, Poland</div>')
        ->and($html)->not->toContain('Warsaw,');
});

it('omits the comma and country on a domestic address with no state for a non-US location', function (): void {
    Location::factory()->create([
        'is_default' => true,
        'city' => 'London',
        'state_or_province' => null,
        'postal_code' => 'E1 6AN',
        'country' => 'GB',
    ]);

    $client = Client::factory()->create([
        'name' => '',
        'company_name' => null,
        'return_address1' => null,
        'return_city' => null,
        'return_postal_code' => null,
    ]);

    $shipment = Shipment::factory()->create([
        'client_id' => $client->id,
        'city' => 'Manchester',
        'state_or_province' => null,
        'postal_code' => 'M1 1AE',
        'country' => 'GB',
    ]);

    $html = renderPackSlips(PackSlipRun::forShipment($shipment->id));

    expect($html)->toContain('London E1 6AN')
        ->and($html)->toContain('<div>Manchester M1 1AE</div>')
        ->and($html)->not->toContain('London,')
        ->and($html)->not->toContain('Manchester,')
        ->and($html)->not->toContain('United Kingdom');
});

it('formats a client return address without a stray comma and appends a foreign country name', function (): void {
    Location::factory()->create(['is_default' => true, 'country' => 'US']);
    $client = Client::factory()->create([
        'return_address1' => '10 Downing St',
        'return_city' => 'London',
        'return_state_or_province' => null,
        'return_postal_code' => 'SW1A 2AA',
        'return_country' => 'GB',
    ]);
    $shipment = Shipment::factory()->create(['client_id' => $client->id]);

    $html = renderPackSlips(PackSlipRun::forShipment($shipment->id));

    expect($html)->toContain('London SW1A 2AA, United Kingdom')
        ->and($html)->not->toContain('London,');
});

it('totals units only when a slip has more than one line', function (): void {
    $single = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $single->id, 'quantity' => 2]);
    $multi = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $multi->id, 'quantity' => 2]);
    ShipmentItem::factory()->create(['shipment_id' => $multi->id, 'quantity' => 3]);

    expect(renderPackSlips(PackSlipRun::forShipment($single->id)))->not->toContain('units total')
        ->and(renderPackSlips(PackSlipRun::forShipment($multi->id)))->toContain('<td class="qty">5</td>');
});

it('draws slips in run order and skips Shipments that no longer exist', function (): void {
    $first = Shipment::factory()->create();
    $second = Shipment::factory()->create();

    $slips = app(PackSlipRenderer::class)
        ->view(new PackSlipRun([$second->id, 999999, $first->id]), User::factory()->create())
        ->getData()['slips'];

    expect(array_map(fn ($slip) => $slip->shipment->id, $slips))->toBe([$second->id, $first->id]);
});

it('orders a pick batch run by tote code, naturally', function (): void {
    $batch = PickBatch::factory()->create();
    $shipments = Shipment::factory()->count(3)->create();

    PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id, 'shipment_id' => $shipments[0]->id, 'tote_code' => 'T10']);
    PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id, 'shipment_id' => $shipments[1]->id, 'tote_code' => 'T2']);
    PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id, 'shipment_id' => $shipments[2]->id, 'tote_code' => 'T1']);

    $run = app(PickBatchService::class)->packSlipRun($batch);

    expect($run->shipmentIds)->toBe([$shipments[2]->id, $shipments[1]->id, $shipments[0]->id])
        ->and($run->toteCodes)->toBe([
            $shipments[2]->id => 'T1',
            $shipments[1]->id => 'T2',
            $shipments[0]->id => 'T10',
        ]);
});

it('splits a run into chunks that keep order and their own tote codes', function (): void {
    $run = new PackSlipRun([5, 3, 9], [5 => 'T1', 9 => 'T3']);

    [$first, $second] = $run->chunk(2);

    expect($first->shipmentIds)->toBe([5, 3])
        ->and($first->toteCodes)->toBe([5 => 'T1'])
        ->and($second->shipmentIds)->toBe([9])
        ->and($second->toteCodes)->toBe([9 => 'T3']);
});

it('downsizes an oversized raster logo for the slip', function (): void {
    $image = imagecreatetruecolor(3000, 500);
    ob_start();
    imagepng($image);
    Storage::disk('public')->put('logos/big.png', (string) ob_get_clean());
    $client = Client::factory()->create(['logo' => 'logos/big.png']);
    $shipment = Shipment::factory()->create(['client_id' => $client->id]);

    $slips = app(PackSlipRenderer::class)->view(new PackSlipRun([$shipment->id]), User::factory()->create())->getData()['slips'];
    $png = base64_decode(substr((string) $slips[0]->logoDataUri, strlen('data:image/png;base64,')));

    expect(getimagesizefromstring($png)[0])->toBe(600);
});

it('keeps the ship-by date off the slip, which goes in the box to the customer', function (): void {
    // A year no other date on the slip can be in.
    $shipment = Shipment::factory()->create(['ship_by' => '2031-03-14']);

    $html = renderPackSlips(new PackSlipRun([$shipment->id]));

    expect($html)->not->toContain('Ship by');
    expect($html)->not->toContain('SHIP BY');
    expect($html)->not->toContain('2031');
    expect($html)->not->toMatch('/Mar(ch)?\.? 14|3\/14\/|14\/0?3\//i');
});
