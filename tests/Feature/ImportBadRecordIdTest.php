<?php

use App\Contracts\DataSourceInterface;
use App\Models\DataSource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\Sources\DatabaseSource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * `import-bad-record-ids/01`: a record ID that is blank, or that its column
 * cannot store, refuses its own row and nothing else. In the `mysql` group
 * because SQLite enforces neither the length nor the encoding.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->dataSource = DataSource::factory()->create(['settings' => ['on_existing' => 'update']]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function badRecordIdRow(string $reference, array $overrides = []): array
{
    return [
        'shipment_reference' => $reference,
        'first_name' => 'Pat',
        'last_name' => 'Example',
        'address1' => '123 Main St',
        'city' => 'Seattle',
        'state_or_province' => 'WA',
        'postal_code' => '98101',
        'country' => 'US',
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @param  array<string, list<array<string, mixed>>>  $items  by source record ID
 */
function importBadRecordIdRows(array $rows, array $items = []): ImportResult
{
    $source = new class(collect($rows), $items) implements DataSourceInterface
    {
        public function __construct(private Collection $rows, private array $items) {}

        public function fetchShipments(): Collection
        {
            return $this->rows;
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            return collect($this->items[$sourceRecordId] ?? []);
        }

        public function validateConfiguration(): void {}

        public function getFieldMapping(): array
        {
            return [];
        }

        public function markExported(string $sourceRecordId): bool
        {
            return false;
        }
    };

    return ShipmentImportService::forSource($source, test()->dataSource->fresh())->import();
}

dataset('blank IDs', [
    'NULL' => [null],
    'empty' => [''],
    'spaces' => ['   '],
    'a non-breaking space' => ["\u{00A0}"],
    'a zero-width space' => ["\u{200B}"],
    'a lone combining accent' => ["\u{0301}"],
]);

it('refuses orders whose mapped ID is blank, and imports the rest', function (?string $blank): void {
    $result = importBadRecordIdRows([
        badRecordIdRow('Order 1', ['source_record_id' => $blank]),
        badRecordIdRow('Order 2', ['source_record_id' => $blank]),
        badRecordIdRow('Order 3', ['source_record_id' => 'ord-3']),
    ]);

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 3'])
        ->and($result->shipmentsCreated)->toBe(1)
        ->and($result->errors)->toBe([
            'Validation errors for shipment Order 1: Source record ID is blank',
            'Validation errors for shipment Order 2: Source record ID is blank',
        ]);
})->with('blank IDs')->group('mysql');

it('does not match a blank ID to a Shipment already known by that reference', function (): void {
    importBadRecordIdRows([badRecordIdRow('Order 1')]);

    $result = importBadRecordIdRows([
        badRecordIdRow('Order 1', ['source_record_id' => null, 'address1' => '500 Pine St']),
    ]);

    expect(Shipment::sole()->address1)->toBe('123 Main St')
        ->and($result->errors)->toHaveCount(1);
})->group('mysql');

it('knows an order by its reference when no ID is mapped', function (): void {
    $result = importBadRecordIdRows([badRecordIdRow('Order 1'), badRecordIdRow('Order 2')]);

    expect($result->errors)->toBe([])
        ->and(Shipment::pluck('source_record_id')->all())->toBe(['Order 1', 'Order 2']);
})->group('mysql');

it('refuses a blank reference that would be the ID', function (string $blank): void {
    $result = importBadRecordIdRows([badRecordIdRow($blank), badRecordIdRow('Order 2')]);

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->errors)->toBe(['Validation errors for shipment unknown: Missing shipment reference']);
})->with(['empty' => '', 'spaces' => '   '])->group('mysql');

it('reports a row with no reference column at all', function (): void {
    $row = badRecordIdRow('Order 1', ['source_record_id' => 'ord-1']);
    unset($row['shipment_reference']);

    $result = importBadRecordIdRows([$row, badRecordIdRow('Order 2')]);

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->errors)->toBe(['Validation errors for shipment unknown: Missing shipment reference']);
})->group('mysql');

it('refuses an ID its column cannot store, naming the order, and imports the rest', function (string $id, string $problem): void {
    $result = importBadRecordIdRows([
        badRecordIdRow('Order 1', ['source_record_id' => $id]),
        badRecordIdRow('Order 2', ['source_record_id' => 'ord-2']),
    ]);

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->errors)->toBe(["Validation errors for shipment Order 1: Source record ID {$problem}"]);
})->with([
    'too long' => [str_repeat('x', 256), 'is longer than 255 characters'],
    'not UTF-8' => ["ord-\xFF1", 'is not valid UTF-8 text'],
])->group('mysql');

it('refuses a reference its column cannot store, with an error that can be stored', function (string $reference, array $overrides, string $expected): void {
    $admin = User::factory()->admin()->create();

    $result = importBadRecordIdRows([
        badRecordIdRow($reference, $overrides),
        badRecordIdRow('Order 2'),
    ]);

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->errors)->toBe([$expected])
        ->and(json_encode($result->errors))->toBeString()
        ->and($admin->notifications()->count())->toBe(1);
})->with([
    'too long' => [str_repeat('x', 256), [], 'Validation errors for shipment '.str_repeat('x', 60).'...: Shipment reference is longer than 255 characters'],
    'not UTF-8' => ["Order \xFF1", [], 'Validation errors for shipment Order ?1: Shipment reference is not valid UTF-8 text'],
    'not UTF-8, with a good ID' => ["Order \xFF1", ['source_record_id' => 'ord-1'], 'Validation errors for shipment Order ?1: Shipment reference is not valid UTF-8 text'],
])->group('mysql');

it('refuses an order with an item value it cannot read, and imports the rest', function (): void {
    $this->dataSource->update(['settings' => ['on_existing' => 'update_if_changed']]);
    $admin = User::factory()->admin()->create();
    // A comment line with no SKU: it is never written, so the database cannot refuse it.
    $lines = fn (string $comment): array => [
        'Order 1' => [['sku' => 'WIDGET', 'quantity' => 1], ['sku' => null, 'name' => $comment]],
        'Order 2' => [['sku' => 'WIDGET', 'quantity' => 1]],
    ];

    $result = importBadRecordIdRows([badRecordIdRow('Order 1'), badRecordIdRow('Order 2')], $lines("Fr\xE9d"));

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['Order 2'])
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toStartWith('Error importing shipment Order 1: ')
        ->and(json_encode($result->errors))->toBeString()
        ->and($admin->notifications()->count())->toBe(1);

    // Fixed at the source, it imports, and its next change is seen.
    importBadRecordIdRows([badRecordIdRow('Order 1')], $lines('Fred'));
    importBadRecordIdRows([badRecordIdRow('Order 1', ['address1' => '500 Pine St'])], $lines('Fred'));

    expect(Shipment::where('shipment_reference', 'Order 1')->sole()->address1)->toBe('500 Pine St');
})->group('mysql');

it('says so when a changed order has an item value it cannot read, instead of skipping it as unchanged', function (): void {
    $this->dataSource->update(['settings' => ['on_existing' => 'update_if_changed']]);
    $items = ['Order 1' => [['sku' => null, 'name' => "Fr\xE9d"]]];
    importBadRecordIdRows([badRecordIdRow('Order 1')], $items);

    $result = importBadRecordIdRows([badRecordIdRow('Order 1', ['address1' => '500 Pine St'])], $items);

    expect($result->shipmentsSkipped)->toBe(0)
        ->and($result->errors)->toHaveCount(1);
})->group('mysql');

it('refuses an order whose metadata it cannot read, and imports the rest', function (): void {
    $result = importBadRecordIdRows([
        badRecordIdRow('Order 1', ['metadata' => ['note' => "Fr\xE9d"]]),
        badRecordIdRow('Order 2', ['metadata' => ['note' => 'Fréd']]),
    ]);

    expect(Shipment::sole()->only(['shipment_reference', 'metadata']))
        ->toBe(['shipment_reference' => 'Order 2', 'metadata' => ['note' => 'Fréd']])
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toStartWith('Error importing shipment Order 1: ')
        ->and(json_encode($result->errors))->toBeString();
})->group('mysql');

it('accepts 0 as an ID, mapped or not', function (array $overrides): void {
    $result = importBadRecordIdRows([badRecordIdRow('0', $overrides)]);

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->source_record_id)->toBe('0');
})->with(['mapped' => [['source_record_id' => 0]], 'not mapped' => [[]]])->group('mysql');

it('counts characters, not bytes', function (): void {
    $id = str_repeat('é', 255);

    $result = importBadRecordIdRows([badRecordIdRow('Order 1', ['source_record_id' => $id])]);

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->source_record_id)->toBe($id);
})->group('mysql');

it('does not preview the items or status of an order the import would refuse', function (?string $id): void {
    DB::statement('CREATE TABLE source_orders (id TEXT, order_no TEXT)');
    DB::table('source_orders')->insert(['id' => $id, 'order_no' => 'A-1']);

    $preview = (new DatabaseSource([
        'connection' => config('database.default'),
        'field_mapping' => [
            'shipment' => ['id' => 'source_record_id', 'order_no' => 'shipment_reference'],
            'shipment_item' => ['id' => 'sku'],
        ],
        'shipments_query' => 'SELECT * FROM source_orders',
        'shipment_items_query' => 'SELECT * FROM source_orders WHERE order_no = :shipment_reference',
        'status_query' => 'SELECT * FROM source_orders WHERE order_no = :shipment_reference',
    ]))->preview();

    expect($preview->shipments)->toHaveCount(1)
        ->and($preview->itemsReference)->toBeNull()
        ->and($preview->statusReference)->toBeNull()
        ->and($preview->items)->toBe([])
        ->and($preview->errors)->toBe([]);
})->with(['NULL' => null, 'empty' => '', 'too long' => str_repeat('x', 256)]);
