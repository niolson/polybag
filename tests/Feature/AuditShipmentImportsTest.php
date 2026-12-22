<?php

use App\Contracts\DataSourceInterface;
use App\Enums\AuditAction;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentImport\ShipmentImportService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * `audit-log-coverage/02`: what an import changes on a Shipment is recorded
 * once per batch, names the connection, and is nobody's action.
 */
beforeEach(function (): void {
    Queue::fake();

    // Signed in, so a row credited to a person would show it.
    $this->actingAs(User::factory()->create());
    $this->dataSource = DataSource::factory()->create([
        'name' => 'Warehouse ERP',
        'settings' => ['on_existing' => 'update'],
    ]);
    $this->product = Product::factory()->create(['client_id' => $this->dataSource->client_id, 'sku' => 'WIDGET']);
    $this->exported = new ArrayObject;
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function auditImportRow(array $overrides = []): array
{
    return [
        'shipment_reference' => 'ORD-1',
        'first_name' => 'Pat',
        'last_name' => 'Example',
        'address1' => '123 Main St',
        'city' => 'Seattle',
        'state_or_province' => 'WA',
        'postal_code' => '98101',
        'country' => 'US',
        'value' => 12.5,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function auditImportItem(array $overrides = []): array
{
    return ['sku' => 'WIDGET', 'name' => 'Widget', 'source_item_id' => 'LINE-1', 'quantity' => 2, 'value' => 5.5, 'transparency' => false, ...$overrides];
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @param  list<array<string, mixed>>  $items
 */
function runAuditImport(array $rows, array $items = []): void
{
    $source = new class(collect($rows), collect($items), test()->exported) implements DataSourceInterface
    {
        public function __construct(
            private Collection $rows,
            private Collection $items,
            private ArrayObject $exported,
        ) {}

        public function fetchShipments(): Collection
        {
            return $this->rows;
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            return $this->items;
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

    ShipmentImportService::forSource($source, test()->dataSource->fresh())->import();
}

/**
 * @return Illuminate\Database\Eloquent\Collection<int, AuditLog>
 */
function importChanges(): Illuminate\Database\Eloquent\Collection
{
    return AuditLog::where('action', AuditAction::ShipmentUpdated)->orderBy('id')->get();
}

it('records a new Shipment with its reference, the connection and no person', function (): void {
    runAuditImport([auditImportRow()], [auditImportItem()]);

    $shipment = Shipment::where('shipment_reference', 'ORD-1')->sole();
    $audit = AuditLog::where('action', AuditAction::ShipmentImported)->sole();

    expect($audit->auditable_type)->toBe($shipment->getMorphClass())
        ->and($audit->auditable_id)->toBe((string) $shipment->id)
        ->and($audit->old_values)->toBeNull()
        ->and($audit->new_values)->toBe(['shipment_reference' => 'ORD-1'])
        ->and($audit->metadata)->toEqual([
            'source' => 'import',
            'data_source_id' => $this->dataSource->id,
            'data_source_name' => 'Warehouse ERP',
            'reason' => 'Imported from Warehouse ERP',
        ])
        ->and($audit->user_id)->toBeNull()
        ->and($audit->ip_address)->toBeNull()
        ->and($audit->created_at)->not->toBeNull()
        ->and(importChanges())->toBeEmpty();
});

it('writes a batch\'s rows in one insert', function (): void {
    $inserts = 0;
    DB::listen(function ($query) use (&$inserts): void {
        $inserts += preg_match('/^insert into .audit_logs./', $query->sql);
    });

    runAuditImport([auditImportRow(), auditImportRow(['shipment_reference' => 'ORD-2']), auditImportRow(['shipment_reference' => 'ORD-3'])]);

    // The other is the run's own ImportCompleted.
    expect(AuditLog::where('action', AuditAction::ShipmentImported)->count())->toBe(3)
        ->and($inserts)->toBe(2);
});

it('names the address and contact fields an import changed, never their values', function (): void {
    runAuditImport([auditImportRow()]);
    Shipment::where('shipment_reference', 'ORD-1')->sole()->update(['address1' => '500 Pine St', 'last_name' => 'Fixed']);

    runAuditImport([auditImportRow()]);

    $audit = importChanges()->sole();

    expect($audit->metadata)->toEqual([
        'source' => 'import',
        'data_source_id' => $this->dataSource->id,
        'data_source_name' => 'Warehouse ERP',
        'reason' => 'Updated by import from Warehouse ERP',
        'pii_fields_changed' => ['address1', 'last_name'],
    ])
        ->and($audit->old_values)->toBeNull()
        ->and($audit->new_values)->toBeNull()
        ->and($audit->user_id)->toBeNull()
        ->and($audit->ip_address)->toBeNull();
});

it('records old and new values for the fields that are not personal', function (): void {
    runAuditImport([auditImportRow(['ship_by' => '2026-12-22'])]);
    runAuditImport([auditImportRow(['ship_by' => '2026-12-24', 'value' => '20'])]);

    $audit = importChanges()->sole();

    expect($audit->old_values)->toEqual(['ship_by' => '2026-12-22', 'value' => '12.50'])
        ->and($audit->new_values)->toEqual(['ship_by' => '2026-12-24', 'value' => '20.00'])
        ->and($audit->metadata)->not->toHaveKeys(['pii_fields_changed', 'items_changed']);
});

it('records nothing for a re-import with no real change', function (array $overrides): void {
    runAuditImport([auditImportRow()], [auditImportItem()]);
    runAuditImport([auditImportRow($overrides)], [auditImportItem(['quantity' => '2', 'value' => '5.50'])]);

    expect(importChanges())->toBeEmpty();
})->with([
    'the same row' => [[]],
    'address case and spacing' => [['address1' => '123  MAIN ST', 'city' => 'SEATTLE ']],
    'the same value written differently' => [['value' => '12.50']],
]);

it('records a preserved field as unchanged', function (): void {
    runAuditImport([auditImportRow()]);
    Shipment::where('shipment_reference', 'ORD-1')->sole()->update(['currency' => 'CAD', 'residential' => true]);

    runAuditImport([auditImportRow()]);

    expect(importChanges())->toBeEmpty();
});

it('records the status origin of a Shipment the import closes', function (): void {
    runAuditImport([auditImportRow()]);
    runAuditImport([auditImportRow(['_import_status' => ShipmentStatus::Cancelled->value])]);

    $audit = importChanges()->sole();

    expect($audit->old_values)->toEqual(['status' => 'open', 'status_origin' => null])
        ->and($audit->new_values)->toEqual(['status' => 'cancelled', 'status_origin' => ShipmentStatusOrigin::Source->value])
        ->and(Shipment::where('shipment_reference', 'ORD-1')->sole()->status_origin)->toBe(ShipmentStatusOrigin::Source);
});

it('records that items changed when nothing else did', function (array $items): void {
    runAuditImport([auditImportRow()], [auditImportItem()]);
    runAuditImport([auditImportRow()], $items);

    $audit = importChanges()->sole();

    expect($audit->metadata['items_changed'])->toBeTrue()
        ->and($audit->metadata)->not->toHaveKey('pii_fields_changed')
        ->and($audit->new_values)->toBeNull();
})->with([
    'a line added' => [fn (): array => [auditImportItem(), auditImportItem(['sku' => 'OTHER', 'name' => 'Other', 'source_item_id' => 'LINE-2'])]],
    'its product' => [fn (): array => [auditImportItem(['sku' => 'OTHER', 'name' => 'Other'])]],
    'its quantity' => [fn (): array => [auditImportItem(['quantity' => 3])]],
    'its value' => [fn (): array => [auditImportItem(['value' => 6])]],
    'its Transparency' => [fn (): array => [auditImportItem(['transparency' => true])]],
]);

it('records items changed when an authoritative source drops a line', function (): void {
    $this->dataSource = DataSource::factory()->shopify()->create(['settings' => ['on_existing' => 'update']]);
    $second = auditImportItem(['sku' => 'OTHER', 'name' => 'Other', 'source_item_id' => 'LINE-2']);

    runAuditImport([auditImportRow()], [auditImportItem(), $second]);
    runAuditImport([auditImportRow()], [auditImportItem()]);

    expect(importChanges()->sole()->metadata['items_changed'])->toBeTrue();
});

it('does not count a line that only gains its source ID', function (): void {
    runAuditImport([auditImportRow()], [auditImportItem(['source_item_id' => null])]);
    runAuditImport([auditImportRow()], [auditImportItem()]);

    expect(Shipment::where('shipment_reference', 'ORD-1')->sole()->shipmentItems()->sole()->source_item_id)->toBe('LINE-1')
        ->and(importChanges())->toBeEmpty();
});

it('records nothing for a skipped Shipment, and still marks it exported', function (): void {
    runAuditImport([auditImportRow()]);
    $this->dataSource->update(['settings' => ['on_existing' => 'skip']]);

    runAuditImport([auditImportRow(['address1' => '500 Pine St'])]);

    expect(importChanges())->toBeEmpty()
        ->and($this->exported->getArrayCopy())->toBe(['ORD-1', 'ORD-1']);
});

it('records the change when a batch holds two rows for one record and the second is skipped', function (): void {
    $this->dataSource->update(['settings' => ['on_existing' => 'update_if_changed']]);
    $rows = [auditImportRow(['value' => 1]), auditImportRow(['value' => 2])];

    // Stores the second row and its checksum, so the next run writes the first
    // and skips the second.
    runAuditImport($rows);
    runAuditImport($rows);

    $audit = importChanges()->sole();

    expect(Shipment::where('shipment_reference', 'ORD-1')->sole()->value)->toBe('1.00')
        ->and($audit->old_values)->toBe(['value' => '2.00'])
        ->and($audit->new_values)->toBe(['value' => '1.00']);
});

it('imports a padded or blank item value', function (string $value, ?string $stored): void {
    runAuditImport([auditImportRow()], [auditImportItem(['value' => $value])]);
    runAuditImport([auditImportRow()], [auditImportItem(['value' => $value])]);

    expect(Shipment::where('shipment_reference', 'ORD-1')->sole()->shipmentItems()->sole()->value)->toBe($stored)
        ->and(importChanges())->toBeEmpty();
})->with([
    'padded' => [' 5.50 ', '5.50'],
    'blank' => ['  ', null],
]);

it('never records an existing Shipment as imported when its record ID changes case', function (): void {
    runAuditImport([auditImportRow(['source_record_id' => 'ord-1'])]);
    runAuditImport([auditImportRow(['source_record_id' => 'ORD-1'])]);

    expect(Shipment::count())->toBe(1)
        ->and(AuditLog::where('action', AuditAction::ShipmentImported)->count())->toBe(1);
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'Only MySQL matches record IDs ignoring case.')->group('mysql');

it('marks no order exported when the audit rows cannot be written', function (): void {
    DB::beforeExecuting(function (string $query): void {
        if (preg_match('/^insert into .audit_logs./', $query) === 1) {
            throw new RuntimeException('The audit log is unavailable');
        }
    });

    expect(fn () => runAuditImport([auditImportRow()]))->toThrow(RuntimeException::class, 'The audit log is unavailable')
        ->and(Shipment::where('shipment_reference', 'ORD-1')->exists())->toBeFalse()
        ->and($this->exported->getArrayCopy())->toBe([]);
});

it('records many entries as record() would', function (): void {
    $shipment = Shipment::factory()->create();
    // Creating the connection is audited too.
    AuditLog::query()->delete();

    AuditLog::recordMany([
        ['action' => AuditAction::ShipmentUpdated, 'auditable' => $shipment, 'oldValues' => ['a' => null], 'newValues' => ['a' => ['b' => 1]], 'metadata' => ['reason' => 'é "quoted"']],
        ['action' => AuditAction::ImportCompleted],
    ]);
    AuditLog::recordMany([]);

    [$first, $second] = AuditLog::orderBy('id')->get()->all();

    expect($first->action)->toBe(AuditAction::ShipmentUpdated)
        ->and($first->auditable_id)->toBe((string) $shipment->id)
        ->and($first->old_values)->toBe(['a' => null])
        ->and($first->new_values)->toBe(['a' => ['b' => 1]])
        ->and($first->metadata)->toBe(['reason' => 'é "quoted"'])
        ->and($first->created_at)->not->toBeNull()
        ->and($first->user_id)->toBe(auth()->id())
        ->and($first->ip_address)->not->toBeNull()
        ->and($second->auditable_id)->toBeNull()
        ->and($second->metadata)->toBeNull()
        ->and(AuditLog::count())->toBe(2);
});
