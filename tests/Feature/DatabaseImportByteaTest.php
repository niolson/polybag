<?php

use App\Enums\ShipmentStatus;
use App\Models\DataSource;
use App\Models\Shipment;
use App\Services\ShipmentImport\DataSourceFactory;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\Sources\DatabaseSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * `import-bad-record-ids/03`: PostgreSQL's driver returns a `bytea` value as a
 * stream, which became `0` in the temporary file and `Resource id #5` as text.
 * It imports as PostgreSQL's own text form instead. The suite has no
 * PostgreSQL, so a SQLite source hands {@see StreamingStatement::BYTEA} over
 * as streams.
 */
class StreamingStatement extends PDOStatement
{
    private const array BYTEA = ['id_bytes', 'name_bytes', 'line_bytes', 'external_tracking_number'];

    protected function __construct() {}

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->withStreams(parent::fetch($mode, $cursorOrientation, $cursorOffset));
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return array_map($this->withStreams(...), parent::fetchAll($mode, ...$args));
    }

    private function withStreams(mixed $row): mixed
    {
        if (! is_array($row) && ! is_object($row)) {
            return $row;
        }

        $values = (array) $row;

        foreach (self::BYTEA as $column) {
            if (isset($values[$column])) {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, $values[$column]);
                rewind($stream);

                $values[$column] = $stream;
            }
        }

        return is_array($row) ? $values : (object) $values;
    }
}

beforeEach(function (): void {
    Queue::fake();

    config(['database.connections.erp' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]]);
    DB::purge('erp');

    $erp = DB::connection('erp');
    $erp->statement('CREATE TABLE orders (id_bytes BLOB, order_no TEXT, name_bytes BLOB, address1 TEXT, city TEXT, state TEXT, zip TEXT)');
    $erp->statement('CREATE TABLE order_lines (shipment_id TEXT, line_bytes BLOB, sku TEXT, qty INTEGER)');
    $erp->statement('CREATE TABLE order_states (order_id TEXT, status TEXT, tracking BLOB)');
    $erp->getPdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [StreamingStatement::class]);

    $this->dataSource = DataSource::factory()->create(['settings' => ['on_existing' => 'update']]);
});

function byteaOrder(string $id, string $orderNumber, ?string $name = null): void
{
    DB::connection('erp')->table('orders')->insert([
        'id_bytes' => $id, 'order_no' => $orderNumber, 'name_bytes' => $name,
        'address1' => '123 Main St', 'city' => 'Seattle', 'state' => 'WA', 'zip' => '98101',
    ]);
}

/**
 * @param  array<string, mixed>  $settings
 */
function byteaSource(array $settings = []): DatabaseSource
{
    return new DatabaseSource(DataSourceFactory::databaseConfigFor([
        'shipments_query' => 'SELECT * FROM orders',
        'shipment_items_query' => 'SELECT * FROM order_lines WHERE shipment_id = :shipment_reference',
        'field_mapping' => [
            'shipment' => [
                'id_bytes' => 'source_record_id', 'order_no' => 'shipment_reference', 'name_bytes' => 'company',
                'address1' => 'address1', 'city' => 'city', 'state' => 'state_or_province', 'zip' => 'postal_code',
            ],
            'shipment_item' => ['line_bytes' => 'source_item_id', 'sku' => 'sku', 'qty' => 'quantity'],
        ],
        ...$settings,
    ], 'erp', test()->dataSource->id));
}

it('imports orders and lines whose IDs are bytea separately, as hex text', function (): void {
    byteaOrder("\x00\xFF", 'Order 1', 'Acme');
    byteaOrder("\x01\xFF", 'Order 2');
    DB::connection('erp')->table('order_lines')->insert([
        ['shipment_id' => '\x00ff', 'line_bytes' => "\x0A", 'sku' => 'WIDGET', 'qty' => 1],
        ['shipment_id' => '\x00ff', 'line_bytes' => "\x0B", 'sku' => 'WIDGET', 'qty' => 2],
        ['shipment_id' => '\x01ff', 'line_bytes' => "\x0A", 'sku' => 'WIDGET', 'qty' => 3],
    ]);

    foreach ([2, 0] as $created) {
        $result = ShipmentImportService::forSource(byteaSource(), $this->dataSource)->import();

        expect($result->errors)->toBe([])
            ->and($result->shipmentsCreated)->toBe($created);
    }

    [$first, $second] = Shipment::orderBy('id')->get()->pad(2, null)->all();

    expect($first->only(['source_record_id', 'shipment_reference', 'company']))
        ->toBe(['source_record_id' => '\x00ff', 'shipment_reference' => 'Order 1', 'company' => '\x41636d65'])
        ->and($second->only(['source_record_id', 'shipment_reference', 'company']))
        ->toBe(['source_record_id' => '\x01ff', 'shipment_reference' => 'Order 2', 'company' => null])
        ->and($first->shipmentItems()->orderBy('id')->pluck('quantity', 'source_item_id')->all())->toBe(['\x0a' => 1, '\x0b' => 2])
        ->and($second->shipmentItems()->pluck('quantity', 'source_item_id')->all())->toBe(['\x0a' => 3]);
});

it('reads bytea columns from the default items table', function (): void {
    byteaOrder("\x00\xFF", 'Order 1');
    DB::connection('erp')->table('order_lines')->insert(['shipment_id' => '\x00ff', 'line_bytes' => "\x0A", 'sku' => 'WIDGET', 'qty' => 1]);

    $source = byteaSource(['shipment_items_query' => null, 'shipment_items_table' => 'order_lines']);

    expect($source->fetchShipmentItems('\x00ff')->sole()['source_item_id'])->toBe('\x0a');
});

it('refuses an order whose bytea ID is empty, as it does any other blank ID', function (): void {
    byteaOrder('', 'Order 1');
    byteaOrder("\x01", 'Order 2');

    $result = ShipmentImportService::forSource(byteaSource(), $this->dataSource)->import();

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->errors)->toBe(['Validation errors for shipment Order 1: Source record ID is blank']);
});

it('reads bytea columns from the status query', function (): void {
    Shipment::factory()->create([
        'data_source_id' => $this->dataSource->id,
        'source_record_id' => '\x00ff',
        'status' => ShipmentStatus::Open,
        'status_origin' => null,
    ]);
    DB::connection('erp')->table('order_states')->insert(['order_id' => '\x00ff', 'status' => 'shipped', 'tracking' => "\xAB\xCD"]);

    $result = ShipmentImportService::forSource(byteaSource([
        'status_query' => 'SELECT status, tracking AS external_tracking_number FROM order_states WHERE order_id = :shipment_reference',
    ]), $this->dataSource)->import();

    expect($result->errors)->toBe([])
        ->and($result->shipmentsClosed)->toBe(1)
        ->and(Shipment::sole()->external_tracking_number)->toBe('\xabcd');
});

it('previews the text an import would use', function (array $settings): void {
    byteaOrder("\x00\xFF", 'Order 1');
    DB::connection('erp')->table('order_lines')->insert(['shipment_id' => '\x00ff', 'line_bytes' => "\x0A", 'sku' => 'WIDGET', 'qty' => 1]);

    $preview = byteaSource($settings)->preview();

    expect($preview->errors)->toBe([])
        ->and($preview->shipments[0]['raw']['id_bytes'])->toBe('\x00ff')
        ->and($preview->shipments[0]['mapped']['source_record_id'])->toBe('\x00ff')
        ->and($preview->itemsReference)->toBe('\x00ff')
        ->and($preview->items[0]['raw']['line_bytes'])->toBe('\x0a')
        ->and($preview->items[0]['mapped']['source_item_id'])->toBe('\x0a');
})->with([
    'custom queries' => [[]],
    'default tables' => [['shipments_query' => null, 'shipments_table' => 'orders', 'shipment_items_query' => null, 'shipment_items_table' => 'order_lines']],
]);
