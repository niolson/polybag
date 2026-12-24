<?php

use App\Contracts\DataSourceInterface;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\ShipmentImport\DataSourceFactory;
use App\Services\ShipmentImport\ImportResult;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\StoredOrderCheck;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Every order and unit a source sends is stored, or named in an error.
 */
pest()->group('mysql');

beforeEach(function (): void {
    Queue::fake();

    $this->dataSource = DataSource::factory()->create(['settings' => ['on_existing' => 'update_if_changed']]);
});

/**
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function sentOrder(string $reference, array $items, array $overrides = []): array
{
    return [
        'source_record_id' => "id-{$reference}",
        'shipment_reference' => $reference,
        'first_name' => 'Pat',
        'address1' => '1 Main St',
        'city' => 'Seattle',
        'state_or_province' => 'WA',
        'postal_code' => '98101',
        'country' => 'US',
        ...$overrides,
        'items' => $items,
    ];
}

/** @param  list<array<string, mixed>>  $orders */
function importSentOrders(array $orders): ImportResult
{
    $source = new class($orders) implements DataSourceInterface
    {
        /** @param  list<array<string, mixed>>  $orders */
        public function __construct(private array $orders) {}

        public function fetchShipments(): Collection
        {
            return collect($this->orders)->map(fn (array $order): array => Arr::except($order, 'items'));
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            return collect(collect($this->orders)->firstWhere('source_record_id', $sourceRecordId)['items']);
        }

        public function validateConfiguration(): void {}

        public function getFieldMapping(): array
        {
            return [];
        }

        public function markExported(string $sourceRecordId): bool
        {
            return true;
        }
    };

    return ShipmentImportService::forSource($source, test()->dataSource->fresh())->import();
}

it('stores every order and unit, or names the order in an error', function (array $orders): void {
    Product::factory()->create(['sku' => '12345-RED']);
    $orders = [sentOrder('GOOD', [['sku' => 'OK', 'quantity' => 2]]), ...$orders];

    $errors = importSentOrders($orders)->errors;

    foreach ($orders as $order) {
        if (Arr::first($errors, fn (string $error): bool => str_contains($error, $order['shipment_reference'])) !== null) {
            continue;
        }

        $stored = Shipment::where('shipment_reference', $order['shipment_reference'])->sole()->shipmentItems()->with('product')->orderBy('id')->get();

        expect($stored->map(fn (ShipmentItem $item): array => [$item->product->sku, $item->quantity])->all())
            ->toBe(array_map(fn (array $item): array => [(string) $item['sku'], $item['quantity']], $order['items']));
    }

    expect(Shipment::where('shipment_reference', 'GOOD')->exists())->toBeTrue();
})->with([
    'blank record IDs' => [[
        sentOrder('A1', [['sku' => 'A', 'quantity' => 1]], ['source_record_id' => '']),
        sentOrder('A2', [['sku' => 'A', 'quantity' => 1]], ['source_record_id' => '']),
    ]],
    'record IDs that differ by case' => [[
        sentOrder('B1', [['sku' => 'A', 'quantity' => 1]], ['source_record_id' => '802A1x']),
        sentOrder('B2', [['sku' => 'B', 'quantity' => 1]], ['source_record_id' => '802A1X']),
    ]],
    'one record ID for two orders' => [[
        sentOrder('C1', [['sku' => 'A', 'quantity' => 1]], ['source_record_id' => '1001']),
        sentOrder('C2', [['sku' => 'A', 'quantity' => 1]], ['source_record_id' => '1001']),
    ]],
    'an integer SKU' => [[sentOrder('D1', [['sku' => 12345, 'quantity' => 2]])]],
    'line IDs that differ by case' => [[sentOrder('E1', [
        ['sku' => 'A', 'source_item_id' => 'q1x', 'quantity' => 1],
        ['sku' => 'B', 'source_item_id' => 'q1X', 'quantity' => 1],
    ])]],
    'one SKU twice with line IDs' => [[sentOrder('F1', [
        ['sku' => 'A', 'source_item_id' => '1', 'quantity' => 3],
        ['sku' => 'A', 'source_item_id' => '2', 'quantity' => 1],
    ])]],
    'one SKU twice without line IDs' => [[sentOrder('G1', [['sku' => 'A', 'quantity' => 3], ['sku' => 'A', 'quantity' => 1]])]],
    'one SKU with and without a line ID' => [[sentOrder('H1', [
        ['sku' => 'A', 'source_item_id' => '1', 'quantity' => 3],
        ['sku' => 'A', 'quantity' => 1],
    ])]],
    'a line with no SKU' => [[sentOrder('I1', [['sku' => 'A', 'quantity' => 1], ['sku' => null, 'quantity' => 5]])]],
    'a value of a million' => [[sentOrder('J1', [['sku' => 'A', 'quantity' => 1]], ['value' => 1500000])]],
]);

it('reports units that were left out or changed, and imports the rest of the order', function (array $items, string $difference): void {
    $result = importSentOrders([sentOrder('Order 1', $items)]);

    expect($result->errors)->toBe(["Shipment Order 1 was imported, but its items differ from the source: {$difference}."])
        ->and($result->shipmentsCreated)->toBe(1);
})->with([
    'no SKU' => [
        [['sku' => 'A', 'quantity' => 1], ['sku' => ' ', 'name' => 'Engraving', 'quantity' => 5]],
        'left out for having no SKU: 5 × Engraving',
    ],
]);

it('reports part of a unit, which MySQL rounds', function (): void {
    expect(importSentOrders([sentOrder('Order 1', [['sku' => 'A', 'quantity' => 1.5]])])->errors)
        ->toBe(['Shipment Order 1 was imported, but its items differ from the source: SKU A has 1.5 units at the source and 2 here.']);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite stores 1.5 in an integer column.');

it('reports a SKU with no Product when imports do not create them', function (): void {
    config(['shipment-import.behavior.auto_update_products' => false]);

    expect(importSentOrders([sentOrder('Order 1', [['sku' => 'NEW', 'quantity' => 2]])])->errors)
        ->toBe(['Shipment Order 1 was imported, but its items differ from the source: SKU NEW has 2 units at the source and 0 here.']);
});

it('reports an order whose Shipment is missing after the write, or holds another order', function (?string $storedReference): void {
    $shipment = $storedReference === null ? null : Shipment::factory()->create(['shipment_reference' => $storedReference]);
    $order = ['row' => ['shipment_reference' => 'Order 1'], 'data' => ['shipment_reference' => 'Order 1'], 'items' => collect()];

    expect((new StoredOrderCheck)->differencesFor($shipment, $order, true))
        ->toBe(['Shipment Order 1 was read from the source but is not stored under its own reference. Check its record ID.']);
})->with(['missing' => null, 'another order' => 'Order 2']);

it('does not report a false item mismatch when packing has already begun on the Shipment', function (): void {
    $this->dataSource = DataSource::factory()->shopify()->create(['settings' => ['on_existing' => 'update']]);

    importSentOrders([sentOrder('Order 1', [
        ['sku' => 'A', 'source_item_id' => 'L1', 'quantity' => 1],
        ['sku' => 'A', 'source_item_id' => 'L2', 'quantity' => 2],
    ])]);

    Package::factory()->for(Shipment::sole())->create();

    // Source drops L2, but ShipmentItemImporter keeps it because packing began.
    $result = importSentOrders([sentOrder('Order 1', [
        ['sku' => 'A', 'source_item_id' => 'L1', 'quantity' => 1],
    ])]);

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->shipmentItems()->count())->toBe(2);
});

it('reports nothing for an order stored as it was sent', function (array $items): void {
    foreach (['1 Main St', '2 Main St'] as $address) {
        expect(importSentOrders([sentOrder('Order 1', $items, ['address1' => $address])])->errors)->toBe([]);
    }

    expect(Shipment::sole()->shipmentItems()->sole()->quantity)->toBe(2);
})->with([
    'a comment line' => [[['sku' => 'A', 'quantity' => 2], ['sku' => null, 'name' => 'Leave at door']]],
    'a line repeated for each barcode' => [[
        ['sku' => 'A', 'quantity' => 2, 'barcode' => '111'],
        ['sku' => 'A', 'quantity' => 2, 'barcode' => '222'],
    ]],
    'a line ID repeated for each barcode' => [[
        ['sku' => 'A', 'source_item_id' => '1', 'quantity' => 2, 'barcode' => '111'],
        ['sku' => 'A', 'source_item_id' => '1', 'quantity' => 2, 'barcode' => '222'],
    ]],
]);

it('matches a SKU to its Product whatever its case, accents or padding', function (string $sku): void {
    Product::factory()->create(['sku' => 'CAFE-1']);

    expect(importSentOrders([sentOrder('Order 1', [['sku' => $sku, 'quantity' => 2]])])->errors)->toBe([]);
})->with(['cafe-1', 'CAFÉ-1', 'CAFE-1  ']);

it('removes a line the source does not send, and does not report it', function (): void {
    importSentOrders([sentOrder('Order 1', [['sku' => 'A', 'quantity' => 1]])]);
    ShipmentItem::factory()->create(['shipment_id' => Shipment::sole()->id]);

    $result = importSentOrders([sentOrder('Order 1', [['sku' => 'A', 'quantity' => 3]])]);

    expect($result->errors)->toBe([])
        ->and(Shipment::sole()->shipmentItems()->sole()->quantity)->toBe(3);
});

it('does not compare a Shipment it did not write', function (): void {
    importSentOrders([sentOrder('Order 1', [['sku' => 'A', 'quantity' => 1]])]);
    ShipmentItem::query()->update(['quantity' => 9]);

    expect(importSentOrders([sentOrder('Order 1', [['sku' => 'A', 'quantity' => 1]])])->errors)->toBe([]);
});

it('refuses two lines of one SKU that have no line ID', function (array $second): void {
    $result = importSentOrders([sentOrder('Order 1', [['sku' => 'A', 'quantity' => 1, 'value' => 5], ['sku' => 'a', 'quantity' => 1, 'value' => 5, ...$second]])]);

    expect(Shipment::count())->toBe(0)
        ->and($result->errors)->toBe([
            "Error importing shipment Order 1: More than one line has the SKU 'A' and no line ID, so they cannot be told apart. Select an ID that is different for every line AS source_item_id in the items query.",
        ]);
})->with([
    'identical' => [[]],
    'another quantity' => [['quantity' => 3]],
    'another price and barcode' => [['value' => 0, 'barcode' => '222']],
]);

it('reads a line ID from a Database connection by default', function (): void {
    expect(DataSourceFactory::databaseConfigFor([], 'sqlite')['field_mapping']['shipment_item'])
        ->toHaveKey('source_item_id', 'source_item_id');
});
