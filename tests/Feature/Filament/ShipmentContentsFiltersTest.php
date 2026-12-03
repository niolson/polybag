<?php

use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Models\Client;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    $this->a = Product::factory()->create(['sku' => 'MUG-BLU']);
    $this->b = Product::factory()->create(['sku' => 'MUG-RED']);
    $this->c = Product::factory()->create(['sku' => 'POSTER']);
});

/**
 * An open Shipment holding the given products, one line each.
 *
 * @param  array<int, array{0: Product, 1: int}>  $lines
 */
function shipmentHolding(array $lines): Shipment
{
    $shipment = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    foreach ($lines as [$product, $quantity]) {
        ShipmentItem::factory()->create([
            'shipment_id' => $shipment->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
        ]);
    }

    return $shipment;
}

it('finds Shipments containing any of the selected products', function (): void {
    $onlyA = shipmentHolding([[$this->a, 1]]);
    $aAndC = shipmentHolding([[$this->a, 1], [$this->c, 1]]);
    $onlyB = shipmentHolding([[$this->b, 1]]);
    $onlyC = shipmentHolding([[$this->c, 1]]);

    Livewire::test(ListShipments::class)
        ->filterTable('product', ['products' => [$this->a->id, $this->b->id], 'mode' => 'any'])
        ->assertCanSeeTableRecords([$onlyA, $aAndC, $onlyB])
        ->assertCanNotSeeTableRecords([$onlyC]);
});

it('finds Shipments made up only of the selected products', function (): void {
    $onlyA = shipmentHolding([[$this->a, 1]]);
    $onlyB = shipmentHolding([[$this->b, 2]]);
    $aAndB = shipmentHolding([[$this->a, 1], [$this->b, 1]]);
    $aAndC = shipmentHolding([[$this->a, 1], [$this->c, 1]]);
    $empty = shipmentHolding([]);

    Livewire::test(ListShipments::class)
        ->filterTable('product', ['products' => [$this->a->id, $this->b->id], 'mode' => 'only'])
        ->assertCanSeeTableRecords([$onlyA, $onlyB, $aAndB])
        ->assertCanNotSeeTableRecords([$aAndC, $empty]);
});

it('filters by total units, exact or by range', function (): void {
    $one = shipmentHolding([[$this->a, 1]]);
    $two = shipmentHolding([[$this->a, 1], [$this->b, 1]]);
    $five = shipmentHolding([[$this->a, 5]]);
    $empty = shipmentHolding([]);

    Livewire::test(ListShipments::class)
        ->filterTable('units', ['min_units' => 1, 'max_units' => 1])
        ->assertCanSeeTableRecords([$one])
        ->assertCanNotSeeTableRecords([$two, $five, $empty])
        ->filterTable('units', ['min_units' => 2, 'max_units' => null])
        ->assertCanSeeTableRecords([$two, $five])
        ->assertCanNotSeeTableRecords([$one, $empty])
        ->filterTable('units', ['min_units' => null, 'max_units' => 2])
        ->assertCanSeeTableRecords([$one, $two])
        ->assertCanNotSeeTableRecords([$five, $empty]);
});

it('separates single-product Shipments from mixed ones', function (): void {
    $single = shipmentHolding([[$this->a, 3]]);
    $mixed = shipmentHolding([[$this->a, 1], [$this->b, 1]]);
    $empty = shipmentHolding([]);

    Livewire::test(ListShipments::class)
        ->filterTable('line_items', 'single')
        ->assertCanSeeTableRecords([$single])
        ->assertCanNotSeeTableRecords([$mixed, $empty])
        ->filterTable('line_items', 'multiple')
        ->assertCanSeeTableRecords([$mixed])
        ->assertCanNotSeeTableRecords([$single, $empty]);
});

it('combines the contents filters into a batch of one product, one unit', function (): void {
    $batchable = shipmentHolding([[$this->a, 1]]);
    $twoOfA = shipmentHolding([[$this->a, 2]]);
    $mixed = shipmentHolding([[$this->a, 1], [$this->c, 1]]);
    $shipped = shipmentHolding([[$this->a, 1]]);
    $shipped->update(['status' => ShipmentStatus::Shipped]);

    Livewire::test(ListShipments::class)
        ->filterTable('product', ['products' => [$this->a->id], 'mode' => 'only'])
        ->filterTable('units', ['min_units' => 1, 'max_units' => 1])
        ->assertCanSeeTableRecords([$batchable])
        ->assertCanNotSeeTableRecords([$twoOfA, $mixed, $shipped]);
});

it('limits the product search to the selected client', function (): void {
    config()->set('features.multi_client_enabled', true);

    $acme = Client::factory()->create(['name' => 'Acme']);
    $globex = Client::factory()->create(['name' => 'Globex']);
    $acmeMug = Product::factory()->create(['client_id' => $acme->id, 'sku' => 'TEE-S']);
    $globexMug = Product::factory()->create(['client_id' => $globex->id, 'sku' => 'TEE-S']);

    $component = Livewire::test(ListShipments::class);

    expect(searchProductFilter($component, 'TEE'))->toEqualCanonicalizing([
        "TEE-S — {$acmeMug->name} (Acme)",
        "TEE-S — {$globexMug->name} (Globex)",
    ]);

    $component->filterTable('client', $acme->id);

    expect(searchProductFilter($component, 'TEE'))->toBe(["TEE-S — {$acmeMug->name}"]);
});

/**
 * The labels the Product filter lists for a search, as the browser asks for them.
 *
 * @return array<int, string>
 */
function searchProductFilter(mixed $component, string $search): array
{
    $results = $component
        ->call('callSchemaComponentMethod', 'tableFiltersForm.product.products', 'getSearchResultsForJs', ['search' => $search])
        ->effects['returns'][0] ?? [];

    return array_column($results, 'label');
}

it('names the filters in their indicators', function (): void {
    Livewire::test(ListShipments::class)
        ->filterTable('product', ['products' => [$this->b->id, $this->a->id], 'mode' => 'only'])
        ->filterTable('units', ['min_units' => 1, 'max_units' => 1])
        ->filterTable('line_items', 'single')
        ->assertSee('Only: MUG-BLU, MUG-RED')
        ->assertSee('Total Units: 1')
        ->assertSee('SKUs on Order: Single SKU');
});

it('offers the contents filters only while the list shows open Shipments', function (string $tab, ?string $statusFilter, bool $offered): void {
    $component = Livewire::test(ListShipments::class)->set('activeStatusTab', $tab);

    if ($statusFilter !== null) {
        $component->filterTable('status', $statusFilter);
    }

    foreach (['product', 'units', 'line_items'] as $filter) {
        $offered
            ? $component->assertTableFilterVisible($filter)
            : $component->assertTableFilterHidden($filter);
    }
})->with([
    'Open tab' => ['open', null, true],
    'All tab' => ['all', null, false],
    'Shipped tab' => ['shipped', null, false],
    'Status filter set to Open' => ['all', 'open', true],
    'Status filter set to Shipped' => ['all', 'shipped', false],
]);

it('stops applying a contents filter when the list leaves open Shipments', function (): void {
    $onlyA = shipmentHolding([[$this->a, 1]]);
    $onlyC = shipmentHolding([[$this->c, 1]]);

    Livewire::test(ListShipments::class)
        ->filterTable('product', ['products' => [$this->a->id], 'mode' => 'only'])
        ->assertCanNotSeeTableRecords([$onlyC])
        ->set('activeStatusTab', 'all')
        ->assertCanSeeTableRecords([$onlyA, $onlyC])
        ->assertDontSee('Only: MUG-BLU');
});

it('redraws the filters form in the same request that leaves or returns to open Shipments', function (): void {
    Livewire::test(ListShipments::class)
        ->assertSee('Total Units (Min)')
        ->set('activeStatusTab', 'all')
        ->assertDontSee('Total Units (Min)')
        ->set('activeStatusTab', 'open')
        ->assertSee('Total Units (Min)')
        ->filterTable('status', 'shipped')
        ->assertDontSee('Total Units (Min)');
});
