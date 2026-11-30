<?php

use App\Models\DataSource;
use App\Models\Location;
use App\Models\Shipment;
use App\Services\ShipmentImport\DataSourceFactory;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\Sources\DatabaseSource;
use Illuminate\Support\Facades\DB;

/**
 * A Database source can map when the order was placed; a value without an
 * offset is the default location's local time.
 */
beforeEach(function (): void {
    Location::factory()->create(['is_default' => true, 'timezone' => 'America/Los_Angeles']);
    Location::clearDefaultCache();

    $this->dataSource = DataSource::factory()->create();

    DB::statement('CREATE TABLE erp_dated_orders (id TEXT, address1 TEXT, city TEXT, zip TEXT, placed TEXT)');
    DB::statement('CREATE TABLE erp_dated_order_lines (order_id TEXT, sku TEXT, qty INTEGER)');
});

function importDatedErpOrder(DataSource $dataSource, ?string $placed): ImportResult
{
    DB::table('erp_dated_orders')->insert(['id' => 'ERP-1', 'address1' => '1 Example Street', 'city' => 'Seattle', 'zip' => '98101', 'placed' => $placed]);

    $config = DataSourceFactory::databaseConfigFor([
        'shipments_query' => 'SELECT * FROM erp_dated_orders',
        'shipment_items_query' => 'SELECT * FROM erp_dated_order_lines WHERE order_id = :shipment_reference',
    ], config('database.default'), $dataSource->id);
    $config['field_mapping']['shipment']['placed'] = 'ordered_at';

    return ShipmentImportService::forSource(new DatabaseSource($config), $dataSource)->import();
}

it('stores a mapped order date in UTC', function (?string $placed, ?string $stored): void {
    expect(importDatedErpOrder($this->dataSource, $placed)->hasErrors())->toBeFalse()
        ->and(Shipment::sole()->getRawOriginal('ordered_at'))->toBe($stored);
})->with([
    'local DATETIME' => ['2026-11-27 18:30:00', '2026-11-28 02:30:00'],
    'with an offset' => ['2026-11-27T18:30:00-05:00', '2026-11-27 23:30:00'],
    'NULL' => [null, null],
]);

it('imports the order with a warning when its date cannot be read or is out of range', function (string $placed): void {
    expect(importDatedErpOrder($this->dataSource, $placed)->hasErrors())->toBeFalse();

    $shipment = Shipment::sole();

    expect($shipment->ordered_at)->toBeNull()
        ->and($shipment->validation_message)->toContain('Order date could not be read and was left blank');
})->with([
    'gibberish' => ['last tuesday-ish'],
    'a relative word' => ['now'],
    'a zero date' => ['0000-00-00 00:00:00'],
    'before 2000' => ['1900-01-01'],
    'in the future' => ['2040-01-01'],
    'mentions an email' => ['see email'],
]);

it('keeps the recipient email when the order date warning is raised', function (): void {
    DB::statement('ALTER TABLE erp_dated_orders ADD COLUMN email TEXT');
    DB::table('erp_dated_orders')->insert(['id' => 'ERP-2', 'address1' => '1 Example Street', 'city' => 'Seattle', 'zip' => '98101', 'placed' => 'see email', 'email' => 'buyer@example.com']);

    importDatedErpOrder($this->dataSource, null);

    expect(Shipment::where('shipment_reference', 'ERP-2')->sole()->email)->toBe('buyer@example.com');
});
