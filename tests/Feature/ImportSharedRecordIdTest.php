<?php

use App\Models\Client;
use App\Models\DataSource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentImport\DataSourceFactory;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\Sources\DatabaseSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * `import-bad-record-ids/06`: different orders that share a record ID, and
 * different lines that share a line ID, are refused rather than merged.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->dataSource = DataSource::factory()->create(['settings' => ['on_existing' => 'update', 'client_column' => 'brand']]);

    // No column types, so SQLite returns each value with the type it was given.
    // A float is given as raw SQL, since Laravel binds one as text.
    DB::statement('CREATE TABLE erp_orders (id, order_no, brand, address1, exported DEFAULT 0)');
    DB::statement('CREATE TABLE erp_lines (order_id, line_id, sku, qty, price, barcode)');
});

function sharedIdOrder(mixed $id, mixed $reference, ?string $brand = null, string $address = '123 Main St'): void
{
    DB::table('erp_orders')->insert(['id' => $id, 'order_no' => $reference, 'brand' => $brand, 'address1' => $address]);
}

function sharedIdLine(mixed $id, ?string $sku, int $quantity = 1, float $price = 5.5, ?string $barcode = null): void
{
    DB::table('erp_lines')->insert(['order_id' => 'ord-1', 'line_id' => $id, 'sku' => $sku, 'qty' => $quantity, 'price' => $price, 'barcode' => $barcode]);
}

function importSharedIdOrders(): ImportResult
{
    $source = new DatabaseSource(DataSourceFactory::databaseConfigFor([
        'client_column' => 'brand',
        'shipments_query' => "SELECT *, 'Seattle' AS city, 'WA' AS state, '98101' AS zip FROM erp_orders ORDER BY rowid",
        'shipment_items_query' => 'SELECT * FROM erp_lines WHERE order_id = :shipment_reference ORDER BY rowid',
        'mark_exported_enabled' => true,
        'mark_exported_query' => 'UPDATE erp_orders SET exported = 1 WHERE id = :shipment_reference',
        'max_affected_rows' => 10,
        'field_mapping' => [
            'shipment' => [
                'id' => 'source_record_id', 'order_no' => 'shipment_reference', 'address1' => 'address1',
                'city' => 'city', 'state' => 'state_or_province', 'zip' => 'postal_code',
            ],
            'shipment_item' => ['line_id' => 'source_item_id', 'sku' => 'sku', 'qty' => 'quantity', 'price' => 'value', 'barcode' => 'barcode'],
        ],
    ], config('database.default'), test()->dataSource->id));

    return ShipmentImportService::forSource($source, test()->dataSource->fresh())->import();
}

it('refuses every order that shares an ID with a different order, and imports the rest', function (int $batchSize): void {
    config(['shipment-import.behavior.batch_size' => $batchSize]);
    sharedIdOrder('1001', 'Order 1');
    sharedIdOrder('1002', 'Order 2');
    sharedIdOrder('1001', 'Order 3', address: '500 Pine St');

    $result = importSharedIdOrders();

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->shipmentsCreated)->toBe(1)
        ->and($result->errors)->toBe([
            "Different orders share the record ID '1001', so none of them were imported: Order 1, Order 3. Map source_record_id to an ID that is different for every order, across all clients.",
        ])
        ->and(DB::table('erp_orders')->where('exported', 1)->pluck('order_no')->all())->toBe(['Order 2']);
})->with(['in one batch' => 100, 'across batches' => 1]);

it('finds a shared ID however far apart the orders are read', function (): void {
    foreach (range(1, DatabaseSource::PAGE_SIZE + 1) as $n) {
        sharedIdOrder("id-{$n}", "Order {$n}");
    }
    sharedIdOrder('id-1', 'Order last');

    $result = importSharedIdOrders();

    expect(Shipment::count())->toBe(DatabaseSource::PAGE_SIZE)
        ->and(Shipment::where('source_record_id', 'id-1')->exists())->toBeFalse()
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toContain('Order 1, Order last')->toContain("'id-1'");
});

it('refuses one ID and reference used by two clients, naming the clients', function (): void {
    Client::factory()->create(['name' => 'Acme']);
    Client::factory()->create(['name' => 'Globex']);
    sharedIdOrder('1001', '1001', 'Acme');
    sharedIdOrder('1001', '1001', 'Globex');
    sharedIdOrder('1002', '1002', 'Globex');

    $result = importSharedIdOrders();

    expect(Shipment::pluck('source_record_id')->all())->toBe(['1002'])
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toContain('1001 (Acme), 1001 (Globex)');
});

it('still imports a row repeated exactly as one order', function (int $batchSize): void {
    config(['shipment-import.behavior.batch_size' => $batchSize]);
    sharedIdOrder('1001', 'Order 1', 'Acme');
    sharedIdOrder('1001', 'Order 1', 'Acme');

    $result = importSharedIdOrders();

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->shipment_reference)->toBe('Order 1');
})->with(['in one batch' => 100, 'across batches' => 1]);

it('leaves the Shipment an ID already has alone when two orders now share it', function (): void {
    sharedIdOrder('1001', 'Order 1');
    importSharedIdOrders();
    DB::table('erp_orders')->update(['address1' => '500 Pine St']);
    sharedIdOrder('1001', 'Order 2');

    $result = importSharedIdOrders();

    expect(Shipment::sole()->only(['shipment_reference', 'address1']))->toBe(['shipment_reference' => 'Order 1', 'address1' => '123 Main St'])
        ->and($result->errors)->toHaveCount(1);
});

it('refuses an order that shares its ID with one whose reference is missing', function (): void {
    sharedIdOrder('1001', null);
    sharedIdOrder('1001', 'Order 2');

    $result = importSharedIdOrders();

    expect(Shipment::count())->toBe(0)
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toContain('unknown, Order 2');
});

it('names a few of the orders when many share one ID', function (): void {
    foreach (range(1, 300) as $n) {
        sharedIdOrder('1001', "Order {$n}");
    }

    $result = importSharedIdOrders();

    expect(Shipment::count())->toBe(0)
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toContain('none of them were imported: Order 1, Order 2, Order 3, Order 4, Order 5 and 295 more.');
});

it('reports a shared ID in an error that can be stored, whatever bytes the orders hold', function (): void {
    $admin = User::factory()->admin()->create();
    sharedIdOrder('1001', "Order \xFF1", "Caf\xE9");
    sharedIdOrder('1001', 'Order 2');

    $result = importSharedIdOrders();

    expect($result->errors)->toHaveCount(1)
        ->and(json_encode($result->errors))->toBeString()
        ->and($result->errors[0])->toContain('Order ?1 (Caf?), Order 2')
        ->and($admin->notifications()->count())->toBe(1);
});

it('refuses a number whose digits are lost as text, even on its own', function (): void {
    sharedIdOrder(DB::raw('1000000000000011.0'), 'Order 1');
    sharedIdOrder(DB::raw('1001.0'), 'Order 2');

    $result = importSharedIdOrders();

    expect(Shipment::pluck('source_record_id', 'shipment_reference')->all())->toBe(['Order 2' => '1001'])
        ->and($result->errors)->toBe(['Validation errors for shipment Order 1: Source record ID is a floating-point number too long to read exactly']);

    // Before, the next run's order became the same Shipment.
    DB::table('erp_orders')->delete();
    sharedIdOrder(DB::raw('1000000000000012.0'), 'Order 3');

    expect(importSharedIdOrders()->errors)->toHaveCount(1)
        ->and(Shipment::count())->toBe(1);
});

it('refuses an order whose different lines share an ID, and imports the rest', function (Closure $lines, string $named): void {
    sharedIdOrder('ord-1', 'Order 1');
    sharedIdOrder('ord-2', 'Order 2');
    $lines();

    $result = importSharedIdOrders();

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->errors)->toBe([
            "Error importing shipment Order 1: Different lines share the source_item_id {$named}. Map source_item_id to an ID that is different for every line.",
        ]);
})->with([
    'different SKUs' => [function (): void {
        sharedIdLine('L1', 'WIDGET');
        sharedIdLine('L2', 'WIDGET');
        sharedIdLine('L1', 'GADGET');
    }, "'L1' (WIDGET, GADGET)"],
    'different quantities' => [function (): void {
        sharedIdLine('L1', 'WIDGET', 2);
        sharedIdLine('L1', 'WIDGET', 3);
    }, "'L1' (WIDGET, WIDGET)"],
    'different prices' => [function (): void {
        sharedIdLine('L1', 'WIDGET', price: 5.5);
        sharedIdLine('L1', 'WIDGET', price: 0);
    }, "'L1' (WIDGET, WIDGET)"],
    'numbers equal only once rounded' => [function (): void {
        sharedIdLine(DB::raw('1000000000000011.0'), 'WIDGET');
        sharedIdLine(DB::raw('1000000000000012.0'), 'WIDGET');
    }, "'1.0E+15' (WIDGET, WIDGET)"],
]);

it('still imports a line repeated for each of its barcodes as one line', function (): void {
    sharedIdOrder('ord-1', 'Order 1');
    sharedIdLine('L1', 'WIDGET', 2, barcode: '111');
    sharedIdLine('L1', 'WIDGET', 2, barcode: '222');
    sharedIdLine('L1', null, 0);

    $result = importSharedIdOrders();

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->shipmentItems()->sole()->quantity)->toBe(2);
});
