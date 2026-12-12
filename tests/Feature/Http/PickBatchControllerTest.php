<?php

use App\Enums\PickingStatus;
use App\Models\PickBatch;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use Picqer\Barcode\BarcodeGeneratorSVG;

beforeEach(function (): void {
    $this->user = User::factory()->manager()->create();
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');
});

afterEach(function (): void {
    app(SettingsService::class)->clearCache();
});

it('requires authentication for the summary route', function (): void {
    $batch = PickBatch::factory()->create();

    $this->get(route('pick-batches.summary', $batch))
        ->assertRedirect('/login');
});

it('requires authentication for the pack-slips route', function (): void {
    $batch = PickBatch::factory()->create();

    $this->get(route('pick-batches.pack-slips', $batch))
        ->assertRedirect('/login');
});

it('returns the picking summary with aggregated rows', function (): void {
    $this->actingAs($this->user);

    $productA = Product::factory()->create(['sku' => 'SKU-A', 'bin_location' => 'A1']);
    $productB = Product::factory()->create(['sku' => 'SKU-B', 'bin_location' => null]);

    $shipments = Shipment::factory()->count(2)->create(['picking_status' => PickingStatus::Pending]);

    ShipmentItem::factory()->create(['shipment_id' => $shipments[0]->id, 'product_id' => $productA->id, 'quantity' => 2]);
    ShipmentItem::factory()->create(['shipment_id' => $shipments[1]->id, 'product_id' => $productA->id, 'quantity' => 1]);
    ShipmentItem::factory()->create(['shipment_id' => $shipments[1]->id, 'product_id' => $productB->id, 'quantity' => 3]);

    $batch = app(PickBatchService::class)->createFromShipments($shipments, $this->user);

    $response = $this->get(route('pick-batches.summary', $batch));

    $response->assertOk()
        ->assertViewIs('pick-batches.summary')
        ->assertViewHas('rows');

    $rows = $response->viewData('rows');
    $skus = array_column($rows, 'sku');

    expect($skus)->toContain('SKU-A')
        ->and($skus)->toContain('SKU-B');

    $rowA = collect($rows)->firstWhere('sku', 'SKU-A');
    expect($rowA['quantity'])->toBe(3);
});

it('sorts bin-location items before no-bin-location items in summary', function (): void {
    $this->actingAs($this->user);

    $located = Product::factory()->create(['sku' => 'LOC', 'bin_location' => 'B3']);
    $unlocated = Product::factory()->create(['sku' => 'UNL', 'bin_location' => null]);

    $shipment = Shipment::factory()->create(['picking_status' => PickingStatus::Pending]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $located->id, 'quantity' => 1]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $unlocated->id, 'quantity' => 1]);

    $batch = app(PickBatchService::class)->createFromShipments(collect([$shipment]), $this->user);

    $rows = $this->get(route('pick-batches.summary', $batch))->viewData('rows');

    expect($rows[0]['sku'])->toBe('LOC')
        ->and($rows[1]['sku'])->toBe('UNL');
});

it('returns the pack slips view', function (): void {
    $this->actingAs($this->user);

    $shipment = Shipment::factory()->create(['picking_status' => PickingStatus::Pending]);
    $batch = app(PickBatchService::class)->createFromShipments(collect([$shipment]), $this->user);

    $response = $this->get(route('pick-batches.pack-slips', $batch));

    $response->assertOk()
        ->assertViewIs('pack-slips.slips')
        ->assertViewHas('slips');
});

it('encodes each pack slip barcode as the shipment\'s PolyBag code', function (): void {
    $this->actingAs($this->user);

    $shipment = Shipment::factory()->create([
        'picking_status' => PickingStatus::Pending,
        'shipment_reference' => '#1247',
    ]);
    $batch = app(PickBatchService::class)->createFromShipments(collect([$shipment]), $this->user);
    $generator = new BarcodeGeneratorSVG;

    $this->get(route('pick-batches.pack-slips', $batch))
        ->assertOk()
        ->assertSee($generator->getBarcode("%S{$shipment->id}", BarcodeGeneratorSVG::TYPE_CODE_128, 2, 30), escape: false)
        ->assertDontSee($generator->getBarcode('#1247', BarcodeGeneratorSVG::TYPE_CODE_128, 2, 30), escape: false)
        ->assertSee('#1247')
        ->assertSee("%S{$shipment->id}");
});

it('shows tote codes on pack slips', function (): void {
    $this->actingAs($this->user);

    $shipments = Shipment::factory()->count(2)->create(['picking_status' => PickingStatus::Pending]);
    $batch = app(PickBatchService::class)->createFromShipments($shipments, $this->user);

    $response = $this->get(route('pick-batches.pack-slips', $batch));
    $response->assertOk()->assertSee('T01')->assertSee('T02');
});

it('forbids the summary and pack-slips routes when picking is disabled', function (): void {
    $this->actingAs($this->user);
    app(SettingsService::class)->set('picking_enabled', false, 'boolean');

    $batch = PickBatch::factory()->create();

    $this->get(route('pick-batches.summary', $batch))->assertForbidden();
    $this->get(route('pick-batches.pack-slips', $batch))->assertForbidden();
});
