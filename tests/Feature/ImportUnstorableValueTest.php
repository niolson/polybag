<?php

use App\Contracts\DataSourceInterface;
use App\Enums\AuditAction;
use App\Jobs\ValidateImportedShipmentsJob;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\UnstorableValue;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * `import-bad-record-ids/02`: a value its column cannot store refuses its own
 * order and nothing else. Mostly in the `mysql` group, because SQLite enforces
 * neither lengths nor ranges nor types.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->dataSource = DataSource::factory()->create(['settings' => ['on_existing' => 'update']]);
    $this->source = null;
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function unstorableRow(int $order, array $overrides = []): array
{
    return [
        'shipment_reference' => "Order {$order}",
        'first_name' => 'Pat',
        'address1' => "{$order} Private St",
        'city' => 'Seattle',
        'state_or_province' => 'WA',
        'postal_code' => '98101',
        'country' => 'US',
        ...$overrides,
    ];
}

/**
 * Import the rows, each with one line of the same new SKU unless `$items`
 * gives the order's own.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  array<string, list<array<string, mixed>>>  $items  by order
 */
function importUnstorable(array $rows, array $items = [], ?Closure $markExported = null, ?string $configurationError = null): ImportResult
{
    test()->source = new class(collect($rows), $items, $markExported, $configurationError) implements DataSourceInterface
    {
        /** @var list<string> */
        public array $itemsFetched = [];

        /** @var list<string> */
        public array $marked = [];

        public function __construct(private Collection $rows, private array $items, private ?Closure $markExported, private ?string $configurationError) {}

        public function fetchShipments(): Collection
        {
            return $this->rows;
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            $this->itemsFetched[] = $sourceRecordId;

            return collect($this->items[$sourceRecordId] ?? [unstorableItem()]);
        }

        public function validateConfiguration(): void
        {
            if ($this->configurationError !== null) {
                throw new RuntimeException($this->configurationError);
            }
        }

        public function getFieldMapping(): array
        {
            return [];
        }

        public function markExported(string $sourceRecordId): bool
        {
            $this->marked[] = $sourceRecordId;
            ($this->markExported ?? fn (): null => null)();

            return true;
        }
    };

    return ShipmentImportService::forSource(test()->source, test()->dataSource->fresh())->import();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function unstorableItem(array $overrides = []): array
{
    return ['sku' => 'WIDGET', 'name' => 'Widget', 'source_item_id' => 'line-1', 'quantity' => 1, 'value' => 5, ...$overrides];
}

dataset('unstorable values', [
    'a value too large' => [['value' => 1e15], [], "Out of range value for column 'value' in shipments"],
    'a name too long' => [['first_name' => str_repeat('x', 256)], [], "Data too long for column 'first_name' in shipments"],
    'a phone extension too long' => [['phone_extension' => '1234567'], [], "Data too long for column 'phone_extension' in shipments"],
    'a deadline that is not a date' => [['deliver_by' => 'soon'], [], "Incorrect date value: 'soon' for column 'deliver_by' in shipments"],
    'residential that is not a boolean' => [['residential' => 'maybe'], [], "Incorrect integer value: 'maybe' for column 'residential' in shipments"],
    'a product name too long' => [[], ['name' => str_repeat('x', 256)], "Data too long for column 'name' in products"],
    'a SKU too long' => [[], ['sku' => str_repeat('x', 256)], "Data too long for column 'sku' in products"],
    'a weight that is not a number' => [[], ['sku' => 'NEW', 'weight' => 'heavy'], "Incorrect decimal value: 'heavy' for column 'weight' in products"],
    'a line value too large' => [[], ['value' => 1e15], "Out of range value for column 'value' in shipment_items"],
    'a line value with a currency sign' => [[], ['value' => '$12.50'], "Incorrect decimal value: '\$12.50' for column 'value' in shipment_items"],
    'a quantity that is not a number' => [[], ['quantity' => 'abc'], "Incorrect integer value: 'abc' for column 'quantity' in shipment_items"],
    'a quantity with a thousands separator' => [[], ['quantity' => '1,200'], "Data truncated for column 'quantity' in shipment_items"],
    'a line ID too long' => [[], ['source_item_id' => str_repeat('x', 256)], "Data too long for column 'source_item_id' in shipment_items"],
]);

it('refuses only the order with a value its column cannot store, and names the column', function (array $row, array $item, string $problem): void {
    // More than one batch, so the run goes on after the one with the bad order.
    config(['shipment-import.behavior.batch_size' => 4]);
    $rows = [unstorableRow(1), unstorableRow(2), unstorableRow(3, $row), unstorableRow(4), unstorableRow(5)];

    $result = importUnstorable($rows, ['Order 3' => [unstorableItem(), unstorableItem(['source_item_id' => 'line-2', ...$item])]]);

    $imported = ['Order 1', 'Order 2', 'Order 4', 'Order 5'];

    expect($result->errors)->toBe(["Error importing shipment Order 3: {$problem}"])
        ->and(Shipment::orderBy('id')->pluck('shipment_reference')->all())->toBe($imported)
        ->and(ShipmentItem::count())->toBe(4)
        ->and(Product::pluck('sku')->all())->toBe(['WIDGET'])
        // Counted, audited and marked once each, however often the batch was split.
        ->and($result->shipmentsCreated)->toBe(4)
        ->and($result->itemsCreated)->toBe(4)
        ->and($result->productsCreated)->toBe(1)
        ->and($result->shipmentsExported)->toBe(4)
        ->and($this->source->marked)->toBe($imported)
        ->and($this->source->itemsFetched)->toBe(['Order 1', 'Order 2', 'Order 3', 'Order 4', 'Order 5'])
        ->and(AuditLog::where('action', AuditAction::ShipmentImported)->count())->toBe(4);

    // Only Shipments that were kept are sent to validation.
    Queue::assertPushed(ValidateImportedShipmentsJob::class, fn (ValidateImportedShipmentsJob $job): bool => $job->shipmentIds === Shipment::orderBy('id')->pluck('id')->all());
})->with('unstorable values')->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'SQLite stores the value')->group('mysql');

it('refuses every bad order in a batch, and repeats no other error', function (): void {
    $result = importUnstorable([
        unstorableRow(1, ['value' => 1e15]),
        unstorableRow(2, ['city' => null]),
        unstorableRow(3),
        unstorableRow(4, ['deliver_by' => 'soon']),
    ]);

    expect(Shipment::sole()->shipment_reference)->toBe('Order 3')
        ->and($result->errors)->toBe([
            'Validation errors for shipment Order 2: Missing city',
            "Error importing shipment Order 1: Out of range value for column 'value' in shipments",
            "Error importing shipment Order 4: Incorrect date value: 'soon' for column 'deliver_by' in shipments",
        ]);
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'SQLite stores the value')->group('mysql');

it('refuses an order whose row is repeated once', function (): void {
    $bad = unstorableRow(1, ['value' => 1e15]);

    $result = importUnstorable([$bad, unstorableRow(2), $bad]);

    expect(Shipment::sole()->shipment_reference)->toBe('Order 2')
        ->and($result->errors)->toHaveCount(1);
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'SQLite stores the value')->group('mysql');

it('leaves a Shipment it already has as it was when its order now has a bad line', function (string $field, string $value, string $table): void {
    $items = fn (string $new): array => ['Order 1' => [unstorableItem(['weight' => 1, $field => $new])]];
    importUnstorable([unstorableRow(1), unstorableRow(2)], $items('2'));

    $result = importUnstorable([
        unstorableRow(1, ['address1' => '500 Pine St']),
        unstorableRow(2, ['address1' => '600 Pine St']),
    ], $items($value));

    expect($result->errors)->toBe(["Error importing shipment Order 1: Incorrect decimal value: '{$value}' for column '{$field}' in {$table}"])
        ->and($result->shipmentsUpdated)->toBe(1)
        ->and(Shipment::orderBy('id')->pluck('address1')->all())->toBe(['1 Private St', '600 Pine St'])
        ->and(Shipment::orderBy('id')->first()->shipmentItems()->sole()->quantity)->toBe(1);
})->with([
    'value' => ['value', '$12.50', 'shipment_items'],
    'weight' => ['weight', '3 lb', 'products'],
])->group('mysql');

it('imports a line with a padded weight, however often its Product is written', function (): void {
    $items = ['Order 2' => [
        unstorableItem(['sku' => 'NEW']),
        unstorableItem(['source_item_id' => 'line-2', 'value' => '$12.50']),
    ]];
    $padded = [unstorableItem(['weight' => ' 5.00 '])];
    importUnstorable([unstorableRow(1), unstorableRow(2), unstorableRow(3)], [...$items, 'Order 1' => $padded, 'Order 3' => $padded]);

    $result = importUnstorable([unstorableRow(4)], ['Order 4' => $padded]);

    expect($result->errors)->toBe([])
        ->and(Shipment::pluck('shipment_reference')->all())->toBe(['Order 1', 'Order 3', 'Order 4'])
        ->and(Product::where('sku', 'WIDGET')->sole()->weight)->toBe('5.00');
})->group('mysql');

it('names the value that is wrong, not one that is only padded or never written', function (): void {
    importUnstorable([unstorableRow(1)], ['Order 1' => [unstorableItem(['weight' => 1])]]);

    $result = importUnstorable([unstorableRow(1)], ['Order 1' => [
        ['sku' => null, 'value' => 'n/a'],
        unstorableItem(['value' => ' 5.00 ', 'weight' => '3 lb']),
    ]]);

    expect($result->errors)->toBe(["Error importing shipment Order 1: Incorrect decimal value: '3 lb' for column 'weight' in products"]);
})->group('mysql');

it('logs the refusal without the customer\'s address', function (): void {
    $logged = '';
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message.json_encode($event->context);
    });

    importUnstorable([unstorableRow(1, ['first_name' => str_repeat('x', 256)])]);

    expect($logged)->toContain('Order 1')->toContain('first_name')
        ->and(str_contains($logged, 'Private St'))->toBeFalse()
        ->and(str_contains($logged, 'insert into'))->toBeFalse();
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'SQLite stores the value')->group('mysql');

it('imports an order of 1,500,000, and a line of it', function (): void {
    $result = importUnstorable([unstorableRow(1, ['value' => 1_500_000, 'currency' => 'IDR'])], [
        'Order 1' => [unstorableItem(['value' => 1_500_000])],
    ]);

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->value)->toBe('1500000.00')
        ->and(ShipmentItem::sole()->value)->toBe('1500000.00');
})->group('mysql');

it('stops the run on a deadlock or a lost connection, refusing no order', function (string $state, int $code, string $message): void {
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($state, $code, $message): void {
        if (str_starts_with($query, 'insert into') && str_contains($query, 'shipments')) {
            $error = new PDOException("SQLSTATE[{$state}]: {$message}");
            $error->errorInfo = [$state, $code, $message];

            throw new QueryException('mysql', $query, $bindings, $error);
        }
    });

    expect(fn (): ImportResult => importUnstorable([unstorableRow(1), unstorableRow(2)]))->toThrow(PDOException::class)
        ->and($this->source->marked)->toBe([])
        ->and($this->source->itemsFetched)->toBe(['Order 1', 'Order 2']);
})->with([
    'deadlock' => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
    'lost connection' => ['HY000', 2006, 'MySQL server has gone away'],
]);

it('writes an order again when it deadlocks, and stops the run at the third deadlock', function (int $deadlocks): void {
    // Out of the suite's own transaction, since Laravel never retries one inside
    // another, and with the manager the app runs with: the suite's expects that
    // transaction. RefreshDatabase migrates afresh for the next test.
    DB::commit();
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $deadlocked = 0;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$deadlocked, $deadlocks): void {
        // The order's last write, so each attempt has everything else to undo.
        if (in_array(AuditAction::ShipmentImported->value, $bindings, true) && $deadlocked < $deadlocks) {
            $deadlocked++;
            $error = new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock; try restarting transaction');
            $error->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

            throw new QueryException('mysql', $query, $bindings, $error);
        }
    });
    $import = fn (): ImportResult => importUnstorable([unstorableRow(1), unstorableRow(2)]);

    if ($deadlocks === 3) {
        expect($import)->toThrow(QueryException::class, 'Deadlock found')
            ->and($deadlocked)->toBe(3)
            ->and(Shipment::count())->toBe(0)
            ->and($this->source->marked)->toBe([]);

        return;
    }

    $result = $import();

    expect($deadlocked)->toBe(2)
        ->and($result->errors)->toBe([])
        ->and($result->shipmentsCreated)->toBe(2)
        ->and($result->itemsCreated)->toBe(2)
        ->and($result->productsCreated)->toBe(1)
        ->and(Shipment::pluck('shipment_reference')->all())->toBe(['Order 1', 'Order 2'])
        ->and(ShipmentItem::count())->toBe(2)
        ->and(Product::sole()->sku)->toBe('WIDGET')
        ->and(AuditLog::where('action', AuditAction::ShipmentImported)->count())->toBe(2)
        ->and($this->source->itemsFetched)->toBe(['Order 1', 'Order 2'])
        ->and($this->source->marked)->toBe(['Order 1', 'Order 2']);
    Queue::assertPushed(ValidateImportedShipmentsJob::class, 1);
})->with(['two deadlocks' => [2], 'three' => [3]]);

it('still dispatches validation for committed orders when a later order stops the run', function (): void {
    DB::commit();
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $inserts = 0;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$inserts): void {
        if (str_starts_with($query, 'insert into') && str_contains($query, 'shipments') && ++$inserts >= 2) {
            $error = new PDOException('SQLSTATE[HY000]: MySQL server has gone away');
            $error->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

            throw new QueryException('mysql', $query, $bindings, $error);
        }
    });

    expect(fn (): ImportResult => importUnstorable([unstorableRow(1), unstorableRow(2)]))->toThrow(QueryException::class);

    $committed = Shipment::where('shipment_reference', 'Order 1')->sole();
    Queue::assertPushed(ValidateImportedShipmentsJob::class, fn (ValidateImportedShipmentsJob $job): bool => $job->shipmentIds === [$committed->id]);
});

it('does not take a failure that would pass for a bad value', function (string $state, int $code): void {
    $error = new PDOException('Failed');
    $error->errorInfo = [$state, $code, 'Failed'];

    // Direct, because inside this suite's own transaction Laravel throws a
    // deadlock as another exception, which the import never catches.
    expect(UnstorableValue::caused(new QueryException('mysql', 'insert into `shipments`', [], $error)))->toBeFalse();
})->with([
    'deadlock' => ['40001', 1213],
    'lock wait timeout' => ['HY000', 1205],
    'lost connection' => ['HY000', 2006],
    'foreign key' => ['23000', 1452],
]);

it('marks an order exported only once its write is committed', function (): void {
    $outside = DB::transactionLevel();
    $levels = [];

    importUnstorable([unstorableRow(1)], markExported: function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    expect($levels)->toBe([$outside]);
});

it('reports a source that fails with text that is not valid UTF-8', function (): void {
    $admin = User::factory()->admin()->create();

    $result = importUnstorable([], configurationError: "No access for Fr\xE9d");

    expect($result->errors)->toBe(['No access for Fr?d'])
        ->and($admin->notifications()->count())->toBe(1);
});

it('reports an error that is not valid UTF-8 as text that can be stored', function (): void {
    $admin = User::factory()->admin()->create();

    $result = importUnstorable([unstorableRow(1)], markExported: fn (): never => throw new RuntimeException("No access for Fr\xE9d"));

    expect($result->errors)->toBe(['Error marking shipment Order 1 as exported: No access for Fr?d'])
        ->and($admin->notifications()->count())->toBe(1);
});
