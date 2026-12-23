<?php

use App\Contracts\DataSourceInterface;
use App\Enums\AuditAction;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * `import-bad-record-ids/05`: a record ID names one Shipment, compared exactly.
 * In the `mysql` group because MySQL's default collation ignores case, accents,
 * trailing spaces and control characters; SQLite never does.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->dataSource = DataSource::factory()->create(['settings' => ['on_existing' => 'update']]);
    Product::factory()->create(['client_id' => $this->dataSource->client_id, 'sku' => 'WIDGET']);
    $this->itemsAskedFor = new ArrayObject;
    $this->exported = new ArrayObject;
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function recordIdRow(string $sourceRecordId, array $overrides = []): array
{
    return [
        'source_record_id' => $sourceRecordId,
        'shipment_reference' => 'Order 1',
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
 */
function importRecordIdRows(array $rows, int $quantity = 1): ImportResult
{
    $source = new class(collect($rows), $quantity, test()->itemsAskedFor, test()->exported) implements DataSourceInterface
    {
        public function __construct(
            private Collection $rows,
            private int $quantity,
            private ArrayObject $itemsAskedFor,
            private ArrayObject $exported,
        ) {}

        public function fetchShipments(): Collection
        {
            return $this->rows;
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            $this->itemsAskedFor->append($sourceRecordId);

            return collect([['sku' => 'WIDGET', 'name' => 'Widget', 'source_item_id' => 'LINE-1', 'quantity' => $this->quantity]]);
        }

        public function validateConfiguration(): void {}

        public function getFieldMapping(): array
        {
            return [];
        }

        public function markExported(string $sourceRecordId): bool
        {
            $this->exported->append($sourceRecordId);

            return true;
        }
    };

    return ShipmentImportService::forSource($source, test()->dataSource->fresh())->import();
}

dataset('similar IDs', [
    'case' => ['ord-1', 'ORD-1'],
    'accents' => ['ord-1', 'órd-1'],
    'trailing spaces' => ['ord-1', 'ord-1  '],
    'a trailing non-breaking space' => ['ord-1', "ord-1\u{00A0}"],
    'a control character' => ['ord-1', "ord-\x011"],
    'two emoji' => ["ord-\u{1F600}", "ord-\u{1F680}"],
]);

it('imports orders whose IDs are only similar as separate Shipments, in one batch', function (string $first, string $second): void {
    $result = importRecordIdRows([
        recordIdRow($first, ['shipment_reference' => 'Order 1']),
        recordIdRow($second, ['shipment_reference' => 'Order 2', 'address1' => '500 Pine St']),
    ]);

    expect($result->errors)->toBe([])
        ->and($result->shipmentsCreated)->toBe(2)
        ->and(Shipment::orderBy('id')->pluck('source_record_id')->all())->toBe([$first, $second])
        ->and(Shipment::orderBy('id')->pluck('address1')->all())->toBe(['123 Main St', '500 Pine St'])
        ->and($this->itemsAskedFor->getArrayCopy())->toBe([$first, $second])
        ->and($this->exported->getArrayCopy())->toBe([$first, $second]);
})->with('similar IDs')->group('mysql');

it('imports orders whose IDs are only similar as separate Shipments, in two runs', function (string $first, string $second): void {
    importRecordIdRows([recordIdRow($first, ['shipment_reference' => 'Order 1'])]);
    Shipment::sole()->update(['status' => ShipmentStatus::Shipped, 'status_origin' => ShipmentStatusOrigin::PolyBag]);

    $result = importRecordIdRows([recordIdRow($second, ['shipment_reference' => 'Order 2', 'address1' => '500 Pine St'])], quantity: 3);

    [$shipped, $new] = Shipment::orderBy('id')->get()->pad(2, null)->all();

    expect($result->errors)->toBe([])
        ->and($result->shipmentsCreated)->toBe(1)
        ->and($shipped->status)->toBe(ShipmentStatus::Shipped)
        ->and($shipped->address1)->toBe('123 Main St')
        ->and($shipped->shipmentItems()->sole()->quantity)->toBe(1)
        ->and($new->source_record_id)->toBe($second)
        ->and($new->shipmentItems()->sole()->quantity)->toBe(3);
})->with('similar IDs')->group('mysql');

it('updates only its own Shipment when an ID comes back unchanged', function (string $first, string $second): void {
    $rows = [recordIdRow($first, ['shipment_reference' => 'Order 1']), recordIdRow($second, ['shipment_reference' => 'Order 2'])];
    importRecordIdRows($rows);

    $result = importRecordIdRows([[...$rows[1], 'address1' => '500 Pine St']], quantity: 3);

    [$untouched, $updated] = Shipment::orderBy('id')->get()->pad(2, null)->all();

    expect($result->errors)->toBe([])
        ->and($result->shipmentsCreated)->toBe(0)
        ->and($result->shipmentsUpdated)->toBe(1)
        ->and($untouched->address1)->toBe('123 Main St')
        ->and($untouched->shipmentItems()->sole()->quantity)->toBe(1)
        ->and($updated->address1)->toBe('500 Pine St')
        ->and($updated->shipmentItems()->sole()->quantity)->toBe(3)
        ->and(AuditLog::where('action', AuditAction::ShipmentImported)->count())->toBe(2)
        ->and(AuditLog::where('action', AuditAction::ShipmentUpdated)->sole()->auditable_id)->toBe((string) $updated->id);
})->with('similar IDs')->group('mysql');

it('stores both source IDs in a collation that compares exactly, and leaves them optional', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('SQLite compares text exactly and has no such collation.');
    }

    $columns = collect([['shipments', 'source_record_id'], ['shipment_items', 'source_item_id']])
        ->map(fn (array $column): array => collect(Schema::getColumns($column[0]))->firstWhere('name', $column[1]));

    expect($columns->pluck('collation')->unique()->all())->toBe(['utf8mb4_0900_bin'])
        ->and($columns->pluck('type')->unique()->all())->toBe(['varchar(255)'])
        ->and($columns->pluck('nullable')->unique()->all())->toBe([true]);
})->group('mysql');

it('imports numeric record IDs and matches them again', function (): void {
    importRecordIdRows([recordIdRow('1001'), recordIdRow('1002')]);
    $result = importRecordIdRows([recordIdRow('1001', ['address1' => '500 Pine St']), recordIdRow('1002')]);

    expect($result->errors)->toBe([])
        ->and($result->shipmentsUpdated)->toBe(2)
        ->and(Shipment::where('source_record_id', '1001')->sole()->address1)->toBe('500 Pine St');
})->group('mysql');

it('keeps record IDs that are equal only as numbers apart', function (): void {
    $rows = [recordIdRow('7'), recordIdRow('007'), recordIdRow('1e1'), recordIdRow('10')];
    importRecordIdRows($rows);
    Shipment::query()->update(['status' => ShipmentStatus::Shipped]);

    $result = importRecordIdRows($rows);

    expect(Shipment::count())->toBe(4)
        ->and($result->errors)->toBe([])
        ->and($result->shipmentsSkipped)->toBe(4);
})->group('mysql');

it('leaves a shipped Shipment alone when its record ID is 0', function (): void {
    importRecordIdRows([recordIdRow('0')]);
    Shipment::sole()->update(['status' => ShipmentStatus::Shipped]);

    $result = importRecordIdRows([recordIdRow('0', ['address1' => '500 Pine St'])]);

    $shipment = Shipment::sole();

    expect($shipment->status)->toBe(ShipmentStatus::Shipped)
        ->and($shipment->address1)->toBe('123 Main St')
        ->and($result->shipmentsSkipped)->toBe(1);
})->group('mysql');
