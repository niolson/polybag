<?php

use App\Models\DataSource;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\ShipmentImport\ImportReferenceResolver;
use App\Services\ShipmentImport\ShipmentItemImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('an empty authoritative source result does not delete existing shipment items', function (): void {
    [$shipment, $source] = authoritativeShipmentWithItems(3);

    shipmentItemImporter()->import($shipment, collect(), $source);

    expect($shipment->shipmentItems()->count())->toBe(3);
});

test('unresolvable authoritative source rows do not delete existing shipment items', function (): void {
    [$shipment, $source] = authoritativeShipmentWithItems(2);

    shipmentItemImporter()->import($shipment, collect([
        ['name' => 'Missing identity', 'quantity' => 1],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(2);
});

test('a line the source no longer sends is removed, from every kind of connection', function (Closure $connection): void {
    [$shipment, $source] = authoritativeShipmentWithItems(2, $connection());
    $retained = $shipment->shipmentItems()->with('product')->firstOrFail();

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $retained->product->sku, 'name' => $retained->product->name, 'quantity' => 4],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(1)
        ->and($retained->refresh()->quantity)->toBe(4);
})->with([
    'Database' => [fn (): DataSource => DataSource::factory()->create()],
    'Shopify' => [fn (): DataSource => DataSource::factory()->shopify()->create()],
    'Amazon' => [fn (): DataSource => DataSource::factory()->amazon()->create()],
]);

test('a comment line does not keep a line the source no longer sends', function (array $comment): void {
    [$shipment, $source] = authoritativeShipmentWithItems(2);
    $retained = $shipment->shipmentItems()->with('product')->firstOrFail();

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $retained->product->sku, 'quantity' => 4],
        $comment,
    ]), $source);

    expect($shipment->shipmentItems()->pluck('id')->all())->toBe([$retained->id]);
})->with([
    'no quantity' => [['sku' => '', 'name' => 'Leave at the dock', 'quantity' => null]],
    'a quantity of zero' => [['sku' => null, 'name' => 'Leave at the dock', 'quantity' => '0.0000']],
]);

test('a line the source no longer sends stays once the shipment has a package', function (): void {
    [$shipment, $source] = authoritativeShipmentWithItems(2);
    $retained = $shipment->shipmentItems()->with('product')->firstOrFail();
    Package::factory()->create(['shipment_id' => $shipment]);

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $retained->product->sku, 'quantity' => 4],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(2);
});

test('a partially unresolvable authoritative snapshot preserves potentially unmatched items', function (): void {
    [$shipment, $source] = authoritativeShipmentWithItems(2);
    $retained = $shipment->shipmentItems()->with('product')->firstOrFail();

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $retained->product->sku, 'name' => $retained->product->name, 'quantity' => 4],
        ['name' => 'Missing identity', 'quantity' => 1],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(2)
        ->and($retained->refresh()->quantity)->toBe(4);
});

test('source item identifiers keep two order lines for the same product distinct', function (): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);
    $product = Product::factory()->create(['sku' => 'SHARED-SKU']);

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $product->sku, 'source_item_id' => 'LINE-1', 'quantity' => 1],
        ['sku' => $product->sku, 'source_item_id' => 'LINE-2', 'quantity' => 2],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(2)
        ->and($shipment->shipmentItems()->orderBy('source_item_id')->pluck('source_item_id')->all())
        ->toBe(['LINE-1', 'LINE-2']);
});

test('an import without a source item identifier preserves an existing identifier', function (): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);
    $product = Product::factory()->create(['sku' => 'PRESERVE-SKU']);
    $item = ShipmentItem::factory()->create([
        'shipment_id' => $shipment,
        'product_id' => $product,
        'source_item_id' => 'EXTERNAL-LINE-1',
    ]);

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $product->sku, 'quantity' => 3],
    ]), $source);

    expect($item->refresh()->source_item_id)->toBe('EXTERNAL-LINE-1')
        ->and($item->quantity)->toBe(3);
});

test('source-less duplicate product rows retain per-product merge semantics', function (): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);
    $product = Product::factory()->create(['sku' => 'DUPLICATE-SKU']);

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $product->sku, 'quantity' => 3],
        ['sku' => $product->sku, 'quantity' => 7],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(1)
        ->and($shipment->shipmentItems()->firstOrFail()->quantity)->toBe(7);
});

test('a source item identifier is backfilled onto a matching legacy line', function (): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);
    $product = Product::factory()->create(['sku' => 'LEGACY-SKU']);
    $item = ShipmentItem::factory()->create([
        'shipment_id' => $shipment,
        'product_id' => $product,
        'source_item_id' => null,
    ]);

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $product->sku, 'source_item_id' => 'BACKFILLED-LINE', 'quantity' => 2],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(1)
        ->and($item->refresh()->source_item_id)->toBe('BACKFILLED-LINE');
});

test('re-importing a source item updates the uniquely identified row', function (): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);
    $product = Product::factory()->create(['sku' => 'REIMPORT-SKU']);

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $product->sku, 'source_item_id' => 'REIMPORT-LINE', 'quantity' => 1],
    ]), $source);
    shipmentItemImporter()->import($shipment, collect([
        ['sku' => $product->sku, 'source_item_id' => 'REIMPORT-LINE', 'quantity' => 4],
    ]), $source);

    expect($shipment->shipmentItems()->count())->toBe(1)
        ->and($shipment->shipmentItems()->firstOrFail()->quantity)->toBe(4);
});

/** @return array{Shipment, DataSource} */
function authoritativeShipmentWithItems(int $count, ?DataSource $source = null): array
{
    $source ??= DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);

    Product::factory()->count($count)->create()->each(function (Product $product) use ($shipment): void {
        ShipmentItem::factory()->create([
            'shipment_id' => $shipment,
            'product_id' => $product,
        ]);
    });

    return [$shipment, $source];
}

function shipmentItemImporter(): ShipmentItemImporter
{
    return new ShipmentItemImporter(app(ImportReferenceResolver::class));
}

test('an order import never sets a Product\'s customs value', function (): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);
    $product = Product::factory()->withCustomsValue(12.0)->create(['client_id' => $shipment->client_id, 'sku' => 'VALUED-SKU']);

    shipmentItemImporter()->import($shipment, collect([
        ['sku' => 'VALUED-SKU', 'quantity' => 1, 'value' => 30, 'customs_value' => 30],
        ['sku' => 'NEW-SKU', 'quantity' => 1, 'value' => 30, 'customs_value' => 30],
    ]), $source);

    expect((float) $product->refresh()->customs_value)->toBe(12.0)
        ->and(Product::where('sku', 'NEW-SKU')->sole()->customs_value)->toBeNull();
});

test('reads the shipment\'s existing items once, not once per line', function (): void {
    [$shipment, $source] = authoritativeShipmentWithItems(3);
    $lines = $shipment->shipmentItems()->with('product')->get()->map(fn (ShipmentItem $item): array => [
        'sku' => $item->product->sku,
        'name' => $item->product->name,
        'quantity' => 2,
    ]);
    $itemReads = 0;
    DB::listen(function ($query) use (&$itemReads): void {
        $itemReads += str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'from "shipment_items"') ? 1 : 0;
    });

    shipmentItemImporter()->import($shipment, $lines, $source);

    expect($itemReads)->toBe(1)
        ->and($shipment->shipmentItems()->pluck('quantity')->all())->toBe([2, 2, 2]);
});

test('lines whose identifiers are only similar stay separate, and each still finds its own', function (string $first, string $second): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);

    foreach ([1, 5] as $quantity) {
        shipmentItemImporter()->import($shipment, collect([
            ['sku' => 'WIDGET', 'source_item_id' => $first, 'quantity' => $quantity],
            ['sku' => 'GADGET', 'source_item_id' => $second, 'quantity' => $quantity + 1],
        ]), $source);
    }

    expect($shipment->shipmentItems()->with('product')->orderBy('id')->get()
        ->map(fn (ShipmentItem $item): array => [$item->source_item_id, $item->product->sku, $item->quantity])->all())
        ->toBe([[$first, 'WIDGET', 5], [$second, 'GADGET', 6]]);
})->with([
    'case' => ['802A1x', '802A1X'],
    'accents' => ['line-1', 'liné-1'],
    'trailing spaces' => ['line-1', 'line-1  '],
    'a control character' => ['line-1', "line-\x011"],
])->group('mysql');

test('a numeric source item identifier matches its line as text, not as a number', function (): void {
    $source = DataSource::factory()->create();
    $shipment = Shipment::factory()->create(['data_source_id' => $source]);
    $other = ShipmentItem::factory()->create(['shipment_id' => $shipment, 'source_item_id' => '12-A', 'quantity' => 1]);
    // With a package, the line this import leaves out is not removed.
    Package::factory()->create(['shipment_id' => $shipment]);

    foreach ([5, 6] as $quantity) {
        shipmentItemImporter()->import($shipment, collect([
            ['sku' => 'LINE-SKU', 'source_item_id' => 12, 'quantity' => $quantity],
        ]), $source);
    }

    expect($other->refresh()->only(['source_item_id', 'quantity']))->toBe(['source_item_id' => '12-A', 'quantity' => 1])
        ->and($shipment->shipmentItems()->where('source_item_id', '12')->sole()->quantity)->toBe(6);
})->group('mysql');
