<?php

use App\Contracts\DataSourceInterface;
use App\Enums\AuditAction;
use App\Enums\DutiesTerms;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\DataSourceLocation;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * `import-reopens-shipped/01`: an import never undoes a change made to a
 * Shipment while it was running. The change is made as the order's items are
 * fetched, after the batch is read and before it is written.
 */
pest()->group('mysql');

beforeEach(function (): void {
    Queue::fake();

    $this->dataSource = DataSource::factory()->create();
    $this->source = null;
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function concurrentRow(int $order, array $overrides = []): array
{
    return [
        'shipment_reference' => "Order {$order}",
        'first_name' => 'Pat',
        'address1' => "{$order} Main St",
        'city' => 'Seattle',
        'state_or_province' => 'WA',
        'postal_code' => '98101',
        'country' => 'US',
        ...$overrides,
    ];
}

/**
 * Import the rows, calling `$meanwhile` while the first order's items are
 * fetched.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  array<string, array<string, mixed>>  $items  changes to an order's one line, by order
 */
function importWhile(array $rows, ?Closure $meanwhile = null, array $items = []): ImportResult
{
    test()->source = new class(collect($rows), $meanwhile, $items) implements DataSourceInterface
    {
        /** @var list<string> */
        public array $marked = [];

        public function __construct(private Collection $rows, private ?Closure $meanwhile, private array $items) {}

        public function fetchShipments(): Collection
        {
            return $this->rows;
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            $meanwhile = $this->meanwhile;
            $this->meanwhile = null;

            if ($meanwhile !== null) {
                $meanwhile();
            }

            return collect([[
                'sku' => 'WIDGET',
                'name' => 'Widget',
                'source_item_id' => 'line-1',
                'quantity' => 1,
                'value' => 5,
                ...$this->items[$sourceRecordId] ?? [],
            ]]);
        }

        public function validateConfiguration(): void {}

        public function getFieldMapping(): array
        {
            return [];
        }

        public function markExported(string $sourceRecordId): bool
        {
            $this->marked[] = $sourceRecordId;

            return true;
        }
    };

    return ShipmentImportService::forSource(test()->source, test()->dataSource->fresh())->import();
}

function concurrentShipment(int $order = 1): Shipment
{
    return Shipment::where('shipment_reference', "Order {$order}")->sole();
}

function shipmentUpdatesAudited(): int
{
    return AuditLog::where('action', AuditAction::ShipmentUpdated)->count();
}

it('leaves a Shipment closed when it closes during the import', function (ShipmentStatus $status, ShipmentStatusOrigin $origin, string $onExisting, bool $changedAtSource): void {
    $this->dataSource->update(['settings' => ['on_existing' => $onExisting]]);
    importWhile([concurrentRow(1)]);

    $result = importWhile(
        [concurrentRow(1, $changedAtSource ? ['address1' => '500 Pine St'] : [])],
        fn () => concurrentShipment()->update(['status' => $status, 'status_origin' => $origin]),
        ['Order 1' => $changedAtSource ? ['quantity' => 2] : []],
    );

    $shipment = concurrentShipment();

    expect($shipment->status)->toBe($status)
        ->and($shipment->status_origin)->toBe($origin)
        ->and($shipment->address1)->toBe('1 Main St')
        ->and($shipment->shipmentItems()->sole()->quantity)->toBe(1)
        ->and($result->errors)->toBe([])
        ->and($result->shipmentsUpdated)->toBe(0)
        ->and($result->shipmentsSkipped)->toBe(1)
        ->and($result->itemsUpdated)->toBe(0)
        ->and($this->source->marked)->toBe(['Order 1'])
        ->and(shipmentUpdatesAudited())->toBe(0);
})->with([
    'shipped' => [ShipmentStatus::Shipped, ShipmentStatusOrigin::PolyBag],
    'cancelled' => [ShipmentStatus::Cancelled, ShipmentStatusOrigin::Manager],
])->with(['update', 'update_if_changed', 'skip'])->with([
    'unchanged at the source' => [false],
    'changed at the source' => [true],
]);

it('leaves it closed when a bad value in another order splits the batch', function (): void {
    $this->dataSource->update(['settings' => ['on_existing' => 'update']]);
    importWhile([concurrentRow(1), concurrentRow(2), concurrentRow(3), concurrentRow(4)]);

    $result = importWhile(
        array_map(fn (int $order): array => concurrentRow($order, ['address1' => "{$order}00 Pine St"]), [1, 2, 3, 4]),
        function (): void {
            concurrentShipment(1)->update(['status' => ShipmentStatus::Shipped]);
            concurrentShipment(3)->update(['status' => ShipmentStatus::Cancelled]);
        },
        ['Order 2' => ['value' => '$12.50']],
    );

    expect(Shipment::orderBy('id')->pluck('status')->all())->toBe([
        ShipmentStatus::Shipped, ShipmentStatus::Open, ShipmentStatus::Cancelled, ShipmentStatus::Open,
    ])
        ->and(Shipment::orderBy('id')->pluck('address1')->all())->toBe(['1 Main St', '2 Main St', '3 Main St', '400 Pine St'])
        ->and($result->errors)->toHaveCount(1)
        ->and($result->shipmentsUpdated)->toBe(1)
        ->and($result->shipmentsSkipped)->toBe(2)
        ->and($this->source->marked)->toBe(['Order 1', 'Order 3', 'Order 4']);
});

it('leaves a later order closed when it ships while an earlier bad order rolls back', function (): void {
    $this->dataSource->update(['settings' => ['on_existing' => 'update']]);
    importWhile([concurrentRow(1), concurrentRow(2)]);
    $closed = false;
    $outside = DB::transactionLevel();
    Event::listen(TransactionRolledBack::class, function () use (&$closed, $outside): void {
        // Order 1 rolls back on its bad line; Order 2 ships before its own transaction runs.
        if (! $closed && DB::transactionLevel() === $outside) {
            $closed = true;
            concurrentShipment(2)->update(['status' => ShipmentStatus::Shipped]);
        }
    });

    $result = importWhile(
        [concurrentRow(1), concurrentRow(2, ['address1' => '500 Pine St'])],
        items: ['Order 1' => ['value' => '$12.50']],
    );

    expect($closed)->toBeTrue()
        ->and(concurrentShipment(2)->status)->toBe(ShipmentStatus::Shipped)
        ->and(concurrentShipment(2)->address1)->toBe('2 Main St')
        ->and($result->shipmentsSkipped)->toBe(1)
        ->and($result->errors)->toHaveCount(1);
});

it('leaves a Shipment open when a manager reopens it during the import that would close it', function (): void {
    $this->dataSource->update(['settings' => ['on_existing' => 'update']]);
    importWhile([concurrentRow(1)]);

    importWhile(
        [concurrentRow(1, ['_import_status' => 'cancelled', 'address1' => '500 Pine St'])],
        fn () => concurrentShipment()->update(['status_origin' => ShipmentStatusOrigin::Manager]),
    );

    expect(concurrentShipment()->status)->toBe(ShipmentStatus::Open)
        ->and(concurrentShipment()->status_origin)->toBe(ShipmentStatusOrigin::Manager)
        ->and(concurrentShipment()->address1)->toBe('500 Pine St');
});

it('leaves a Shipment open when packing begins during the import that would close it', function (): void {
    importWhile([concurrentRow(1)]);

    importWhile(
        [concurrentRow(1, ['_import_status' => 'cancelled'])],
        fn () => Package::factory()->for(concurrentShipment())->create(),
    );

    expect(concurrentShipment()->status)->toBe(ShipmentStatus::Open);
});

it('keeps an edit made during the import to a field the import preserves', function (): void {
    $this->dataSource->update(['settings' => ['on_existing' => 'update']]);
    importWhile([concurrentRow(1, ['currency' => 'USD', 'residential' => true])]);

    importWhile(
        [concurrentRow(1, ['address1' => '500 Pine St'])],
        fn () => concurrentShipment()->update(['currency' => 'CAD', 'residential' => false, 'duties_terms' => DutiesTerms::Ddp, 'recipient_tax_id' => 'ABC123']),
    );

    $shipment = concurrentShipment();

    expect($shipment->address1)->toBe('500 Pine St')
        ->and($shipment->currency)->toBe('CAD')
        ->and($shipment->residential)->toBeFalse()
        ->and($shipment->duties_terms)->toBe(DutiesTerms::Ddp)
        ->and($shipment->recipient_tax_id)->toBe('ABC123');
});

/**
 * @return array{Location, Location, Closure(Location): array<string, mixed>} two mapped Locations, and the order's row when assigned to one
 */
function assignableLocations(): array
{
    [$first, $second] = Location::factory()->count(2)->create()->all();

    foreach ([$first, $second] as $location) {
        DataSourceLocation::factory()->create([
            'data_source_id' => test()->dataSource,
            'external_id' => "source-{$location->id}",
            'location_id' => $location,
        ]);
    }

    return [$first, $second, fn (Location $location): array => concurrentRow(1, ['source_location' => ['external_id' => "source-{$location->id}"]])];
}

it('keeps the location of a Shipment whose packing begins during the import', function (string $onExisting): void {
    $this->dataSource->update(['settings' => ['on_existing' => $onExisting]]);
    [$first, $second, $rowAt] = assignableLocations();
    importWhile([$rowAt($first), concurrentRow(2)]);

    $result = importWhile(
        [$rowAt($second), concurrentRow(2, ['address1' => '500 Pine St'])],
        fn () => Package::factory()->for(concurrentShipment())->for($first)->create(),
        ['Order 1' => ['quantity' => 2]],
    );

    expect(concurrentShipment()->location_id)->toBe($first->id)
        ->and(concurrentShipment()->shipmentItems()->sole()->quantity)->toBe(1)
        ->and($result->errors)->toBe(['Shipment Order 1 was reassigned after packing began; its existing Package location was preserved.'])
        ->and($result->shipmentsSkipped)->toBe(1)
        ->and($result->shipmentsUpdated)->toBe(1)
        ->and(concurrentShipment(2)->address1)->toBe('500 Pine St')
        // Not marked, so the source offers it again.
        ->and($this->source->marked)->toBe(['Order 2']);
})->with(['update', 'update_if_changed']);

it('writes nothing when every order in the batch was reassigned after packing began', function (): void {
    [$first, $second, $rowAt] = assignableLocations();
    importWhile([$rowAt($first)]);
    Package::factory()->for(concurrentShipment())->for($first)->create();

    $result = importWhile([$rowAt($second)]);

    expect(concurrentShipment()->location_id)->toBe($first->id)
        ->and($result->errors)->toHaveCount(1)
        ->and($result->shipmentsSkipped)->toBe(1)
        ->and($this->source->marked)->toBe([]);
});

it('skips a reassigned Shipment that ships during the import, without an error', function (): void {
    [$first, $second, $rowAt] = assignableLocations();
    importWhile([$rowAt($first)]);

    $result = importWhile([$rowAt($second)], function () use ($first): void {
        Package::factory()->shipped()->for(concurrentShipment())->for($first)->create();
        concurrentShipment()->update(['status' => ShipmentStatus::Shipped]);
    });

    expect(concurrentShipment()->status)->toBe(ShipmentStatus::Shipped)
        ->and(concurrentShipment()->location_id)->toBe($first->id)
        ->and($result->errors)->toBe([])
        ->and($result->shipmentsSkipped)->toBe(1)
        ->and($this->source->marked)->toBe(['Order 1']);
});

it('skips unchanged orders without taking locks, and locks changed orders by primary key before checking packages', function (): void {
    importWhile([concurrentRow(1)]);
    /** @var ArrayObject<int, string> $queries */
    $queries = new ArrayObject;
    DB::listen(function (QueryExecuted $query) use ($queries): void {
        $queries->append($query->sql);
    });

    // Unchanged Order 1 is fast-skipped with no row lock; new Order 2 inserts without locking gaps.
    importWhile([concurrentRow(1), concurrentRow(2)]);

    $locksOnUnchanged = array_values(array_filter(
        $queries->getArrayCopy(),
        fn (string $sql): bool => str_contains($sql, 'for update') && str_contains($sql, '`shipments`'),
    ));
    expect($locksOnUnchanged)->toBe([]);

    // Changed Order 1 locks only its own primary key, then checks `packages`.
    $queries->exchangeArray([]);
    importWhile([concurrentRow(1, ['address1' => '500 Pine St'])]);

    $changedQueries = $queries->getArrayCopy();
    $locking = array_values(array_filter(
        $changedQueries,
        fn (string $sql): bool => str_contains($sql, 'for update') && str_contains($sql, '`shipments`'),
    ));
    $asking = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, '`packages`'), $changedQueries), true);

    expect($locking)->toBe(['select * from `shipments` where `shipments`.`id` = ? limit 1 for update'])
        ->and($asking)->toBeGreaterThan(array_search($locking[0], $changedQueries, true));
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'SQLite has no row locks');
