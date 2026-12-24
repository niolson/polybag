<?php

use App\Models\DataSource;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\ShipmentImport\DataSourceFactory;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\Sources\DatabaseSource;
use Illuminate\Support\Facades\DB;

/**
 * A fixed-width `CHAR` column pads what it returns: `SO-1` comes back as
 * `SO-1      `. The text is stored trimmed, while the source is still asked
 * about the order by the ID it sent (`import-item-and-code-matching/08`).
 */
beforeEach(function (): void {
    $this->dataSource = DataSource::factory()->create();

    DB::statement('CREATE TABLE erp_padded_orders (id TEXT, address1 TEXT, city TEXT, zip TEXT, country TEXT, exported INTEGER DEFAULT 0)');
    DB::statement('CREATE TABLE erp_padded_lines (order_id TEXT, source_item_id TEXT, sku TEXT, quantity INTEGER)');

    DB::table('erp_padded_orders')->insert(['id' => 'SO-1      ', 'address1' => '1 Main St   ', 'city' => 'Seattle   ', 'zip' => '98101     ', 'country' => 'US']);
    DB::table('erp_padded_lines')->insert([
        ['order_id' => 'SO-1      ', 'source_item_id' => '1', 'sku' => 'HNG-1     ', 'quantity' => 2],
        ['order_id' => 'SO-1      ', 'source_item_id' => '2', 'sku' => 'HNG-2     ', 'quantity' => 1],
    ]);
});

function importPaddedOrders(): ImportResult
{
    $config = DataSourceFactory::databaseConfigFor([
        'shipments_query' => 'SELECT id, address1, city, zip, country FROM erp_padded_orders',
        'shipment_items_query' => 'SELECT * FROM erp_padded_lines WHERE order_id = :shipment_reference',
        'mark_exported_enabled' => true,
        'mark_exported_query' => 'UPDATE erp_padded_orders SET exported = 1 WHERE id = :shipment_reference',
    ], config('database.default'), test()->dataSource->id);

    return ShipmentImportService::forSource(new DatabaseSource($config), test()->dataSource->fresh())->import();
}

it('stores padded text trimmed, and names the order to the source as it was sent', function (): void {
    $result = importPaddedOrders();
    $shipment = Shipment::sole();

    expect($result->errors)->toBe([])
        ->and($shipment->shipment_reference)->toBe('SO-1')
        ->and($shipment->source_record_id)->toBe('SO-1      ')
        ->and($shipment->city)->toBe('Seattle')
        ->and($shipment->postal_code)->toBe('98101')
        ->and($shipment->shipmentItems()->count())->toBe(2)
        ->and(Product::orderBy('sku')->pluck('sku')->all())->toBe(['HNG-1', 'HNG-2'])
        ->and(DB::table('erp_padded_orders')->value('exported'))->toBe(1);
});

it('updates a shipment that was stored with its padding instead of adding a second', function (): void {
    $stored = Shipment::factory()->create([
        'data_source_id' => $this->dataSource,
        'shipment_reference' => 'SO-1      ',
        'source_record_id' => 'SO-1      ',
    ]);

    importPaddedOrders();

    expect(Shipment::sole()->id)->toBe($stored->id)
        ->and($stored->refresh()->shipment_reference)->toBe('SO-1');
});

it('removes a line the database no longer returns', function (): void {
    importPaddedOrders();
    DB::table('erp_padded_lines')->where('source_item_id', '1')->delete();

    $result = importPaddedOrders();

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->shipmentItems()->pluck('source_item_id')->all())->toBe(['2']);
});
