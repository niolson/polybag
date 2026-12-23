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

/**
 * `database-record-id-case/01`: an incoming record ID finds its Shipment by
 * MySQL's rules, which ignore case, accents and trailing spaces.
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

dataset('respellings', [
    'case' => ['ord-1', 'ORD-1'],
    'trailing spaces' => ['ord-1', 'ord-1  '],
    'accents' => ['ord-1', 'órd-1'],
    'a trailing non-breaking space' => ['ord-1', "ord-1\u{00A0}"],
    'a dropped non-breaking space' => ["ord-1\u{00A0}", 'ord-1'],
]);

describe('on MySQL', function (): void {
    beforeEach(function (): void {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Only MySQL matches record IDs ignoring case.');
        }
    });

    it('leaves a shipped Shipment alone when its ID is spelled differently', function (string $stored, string $offered): void {
        importRecordIdRows([recordIdRow($stored)]);
        $shipment = Shipment::sole();
        $shipment->update(['status' => ShipmentStatus::Shipped, 'status_origin' => ShipmentStatusOrigin::PolyBag]);

        $result = importRecordIdRows([recordIdRow($offered, ['address1' => '500 Pine St'])], quantity: 3);

        $shipment = Shipment::sole();

        expect($shipment->status)->toBe(ShipmentStatus::Shipped)
            ->and($shipment->address1)->toBe('123 Main St')
            ->and($shipment->source_record_id)->toBe($stored)
            ->and($shipment->shipmentItems()->sole()->quantity)->toBe(1)
            ->and($result->errors)->toBe([])
            ->and($result->shipmentsCreated)->toBe(0)
            ->and($result->shipmentsSkipped)->toBe(1)
            ->and(AuditLog::where('action', AuditAction::ShipmentUpdated)->count())->toBe(0)
            ->and($this->exported->getArrayCopy())->toBe([$stored, $offered]);
    })->with('respellings')->group('mysql');

    it('updates an open Shipment and its items, asking the source in its own spelling', function (string $stored, string $offered): void {
        importRecordIdRows([recordIdRow($stored)]);

        $result = importRecordIdRows([recordIdRow($offered, ['address1' => '500 Pine St'])], quantity: 3);

        $shipment = Shipment::sole();

        expect($shipment->address1)->toBe('500 Pine St')
            ->and($shipment->source_record_id)->toBe($stored)
            ->and($shipment->shipmentItems()->sole()->quantity)->toBe(3)
            ->and($result->shipmentsCreated)->toBe(0)
            ->and($result->shipmentsUpdated)->toBe(1)
            ->and(AuditLog::where('action', AuditAction::ShipmentImported)->count())->toBe(1)
            ->and(AuditLog::where('action', AuditAction::ShipmentUpdated)->sole()->metadata)->toMatchArray(['items_changed' => true])
            ->and($this->itemsAskedFor->getArrayCopy())->toBe([$stored, $offered])
            ->and($this->exported->getArrayCopy())->toBe([$stored, $offered]);
    })->with('respellings')->group('mysql');

    it('follows the existing-imports setting', function (string $behavior): void {
        $this->dataSource->update(['settings' => ['on_existing' => $behavior]]);
        importRecordIdRows([recordIdRow('ord-1')]);

        // Under `update_if_changed`, a new spelling alone is not a change.
        $overrides = $behavior === 'skip' ? ['address1' => '500 Pine St'] : [];
        $result = importRecordIdRows([recordIdRow('ORD-1', $overrides)]);

        expect($result->shipmentsSkipped)->toBe(1)
            ->and($result->shipmentsUpdated)->toBe(0)
            ->and(Shipment::sole()->address1)->toBe('123 Main St');
    })->with(['skip', 'update_if_changed'])->group('mysql');

    it('imports neither of two spellings in one batch, and the rest of it', function (): void {
        $result = importRecordIdRows([
            recordIdRow('ord-1'),
            recordIdRow('ord-2'),
            recordIdRow('ORD-1'),
        ]);

        expect(Shipment::pluck('source_record_id')->all())->toBe(['ord-2'])
            ->and($result->shipmentsCreated)->toBe(1)
            ->and($result->errors)->toHaveCount(1)
            ->and($result->errors[0])->toContain("'ord-1' and 'ORD-1'")
            ->and($this->exported->getArrayCopy())->toBe(['ord-2']);
    })->group('mysql');

    it('leaves the stored Shipment alone when a batch holds two spellings of its ID', function (): void {
        importRecordIdRows([recordIdRow('ord-1')]);

        $result = importRecordIdRows([
            recordIdRow('ord-1', ['address1' => '500 Pine St']),
            recordIdRow('ORD-1', ['address1' => '900 Oak St']),
        ]);

        expect(Shipment::sole()->address1)->toBe('123 Main St')
            ->and($result->errors)->toHaveCount(1);
    })->group('mysql');
});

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
