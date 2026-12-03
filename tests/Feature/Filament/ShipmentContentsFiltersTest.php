<?php

use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Models\Client;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\SettingsService;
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

/**
 * The Shipments list with the Contents panel opened, as an operator opens it.
 */
function listWithContentsOpen(): mixed
{
    return Livewire::test(ListShipments::class)->set('contentsSummaryOpen', true);
}

/**
 * The Contents summary's rows as label => order count, "Other" last when it has orders.
 *
 * @return array<string, int>
 */
function contentsSummaryRows(mixed $component): array
{
    $summary = $component->instance()->contentsSummary();

    if ($summary === null) {
        return [];
    }

    $rows = collect($summary->makeups)->mapWithKeys(fn ($makeup): array => [$makeup->label => $makeup->orders])->all();

    return $summary->otherOrders > 0 ? [...$rows, 'Other' => $summary->otherOrders] : $rows;
}

/**
 * The key of the summary row with the given label.
 */
function contentsMakeupKey(mixed $component, string $label): string
{
    return collect($component->instance()->contentsSummary()->makeups)->firstWhere('label', $label)->key;
}

it('summarizes open orders by make-up, most orders first, by SKU within a make-up', function (): void {
    $coaster = Product::factory()->create(['sku' => 'COASTER']);

    shipmentHolding([[$this->a, 1]]);
    shipmentHolding([[$this->a, 1]]);
    shipmentHolding([[$this->a, 1]]);
    shipmentHolding([[$this->a, 1]]);
    shipmentHolding([[$this->a, 2]]);
    shipmentHolding([[$this->a, 1], [$coaster, 1]]);
    shipmentHolding([[$coaster, 1], [$this->a, 1]]);
    shipmentHolding([[$this->a, 1], [$coaster, 1]]);
    // Two lines of one product are one quantity: a discounted and a full-price unit.
    shipmentHolding([[$this->a, 1], [$this->a, 1]]);
    shipmentHolding([]);
    $shipped = shipmentHolding([[$this->b, 1]]);
    $shipped->update(['status' => ShipmentStatus::Shipped]);

    expect(contentsSummaryRows(listWithContentsOpen()))->toBe([
        '1× MUG-BLU' => 4,
        '1× COASTER + 1× MUG-BLU' => 3,
        '2× MUG-BLU' => 2,
    ]);
});

it('lists the top 10 make-ups and adds the rest up under Other', function (): void {
    foreach (range(1, 12) as $quantity) {
        foreach (range(1, 13 - $quantity) as $order) {
            shipmentHolding([[$this->a, $quantity]]);
        }
    }

    $rows = contentsSummaryRows(listWithContentsOpen());

    expect($rows)->toHaveCount(11)
        ->and(array_key_first($rows))->toBe('1× MUG-BLU')
        ->and($rows['1× MUG-BLU'])->toBe(12)
        ->and($rows['10× MUG-BLU'])->toBe(3)
        ->and($rows)->not->toHaveKey('11× MUG-BLU')
        ->and($rows['Other'])->toBe(2 + 1);
});

it('filters the list to exactly the clicked make-up, and its chip removes it', function (): void {
    $aAndB = shipmentHolding([[$this->a, 1], [$this->b, 1]]);
    $bAndA = shipmentHolding([[$this->b, 1], [$this->a, 1]]);
    $twoAndTwo = shipmentHolding([[$this->a, 2], [$this->b, 2]]);
    $twoOfA = shipmentHolding([[$this->a, 2]]);
    $withC = shipmentHolding([[$this->a, 1], [$this->b, 1], [$this->c, 1]]);
    $onlyA = shipmentHolding([[$this->a, 1]]);

    $component = listWithContentsOpen();

    $component->call('filterByContents', contentsMakeupKey($component, '1× MUG-BLU + 1× MUG-RED'))
        ->assertCanSeeTableRecords([$aAndB, $bAndA])
        ->assertCanNotSeeTableRecords([$twoAndTwo, $twoOfA, $withC, $onlyA])
        ->assertSee('Contents: 1× MUG-BLU + 1× MUG-RED')
        ->call('removeTableFilter', 'contents')
        ->assertCanSeeTableRecords([$aAndB, $bAndA, $twoAndTwo, $twoOfA, $withC, $onlyA])
        ->assertDontSee('Contents: 1× MUG-BLU + 1× MUG-RED');
});

it('filters a single-SKU make-up by its quantity', function (): void {
    $one = shipmentHolding([[$this->a, 1]]);
    $two = shipmentHolding([[$this->a, 2]]);
    $splitTwo = shipmentHolding([[$this->a, 1], [$this->a, 1]]);

    $component = listWithContentsOpen();

    $component->call('filterByContents', contentsMakeupKey($component, '2× MUG-BLU'))
        ->assertCanSeeTableRecords([$two, $splitTwo])
        ->assertCanNotSeeTableRecords([$one]);
});

it('clears the other contents filters when a make-up is clicked, and ignores them in the summary', function (): void {
    shipmentHolding([[$this->a, 1]]);
    $onlyB = shipmentHolding([[$this->b, 1]]);

    $component = listWithContentsOpen()
        ->filterTable('product', ['products' => [$this->a->id], 'mode' => 'only']);

    expect(contentsSummaryRows($component))->toBe(['1× MUG-BLU' => 1, '1× MUG-RED' => 1]);

    $component->call('filterByContents', contentsMakeupKey($component, '1× MUG-RED'))
        ->assertCanSeeTableRecords([$onlyB])
        ->assertDontSee('Only: MUG-BLU');
});

it('follows the list\'s other filters', function (): void {
    config()->set('features.multi_client_enabled', true);

    $acme = Client::factory()->create(['name' => 'Acme']);
    $globex = Client::factory()->create(['name' => 'Globex']);
    shipmentHolding([[$this->a, 1]])->update(['client_id' => $acme->id]);
    shipmentHolding([[$this->b, 1]])->update(['client_id' => $globex->id]);

    $component = listWithContentsOpen()->filterTable('client', $acme->id);

    expect(array_keys(contentsSummaryRows($component)))->toBe(['1× MUG-BLU']);
});

it('keeps identical SKUs from two clients as separate make-ups in multi-client mode', function (): void {
    config()->set('features.multi_client_enabled', true);

    $acme = Client::factory()->create(['name' => 'Acme']);
    $globex = Client::factory()->create(['name' => 'Globex']);
    $acmeTee = Product::factory()->create(['client_id' => $acme->id, 'sku' => 'TEE-S']);
    $globexTee = Product::factory()->create(['client_id' => $globex->id, 'sku' => 'TEE-S']);

    $acmeOrder = shipmentHolding([[$acmeTee, 1]]);
    $acmeOrder->update(['client_id' => $acme->id]);
    shipmentHolding([[$acmeTee, 1]])->update(['client_id' => $acme->id]);
    $globexOrder = shipmentHolding([[$globexTee, 1]]);
    $globexOrder->update(['client_id' => $globex->id]);

    $component = listWithContentsOpen();

    expect(contentsSummaryRows($component))->toBe([
        '1× TEE-S (Acme)' => 2,
        '1× TEE-S (Globex)' => 1,
    ]);

    $component->call('filterByContents', contentsMakeupKey($component, '1× TEE-S (Globex)'))
        ->assertCanSeeTableRecords([$globexOrder])
        ->assertCanNotSeeTableRecords([$acmeOrder])
        ->assertSee('Contents: 1× TEE-S (Globex)');

    $component->filterTable('client', $acme->id);

    expect(contentsSummaryRows($component))->toBe(['1× TEE-S' => 2]);
});

it('shows the Contents summary only while the list shows open Shipments', function (string $tab, ?string $statusFilter, bool $shown): void {
    shipmentHolding([[$this->a, 1]]);

    $component = listWithContentsOpen()->set('activeStatusTab', $tab);

    if ($statusFilter !== null) {
        $component->filterTable('status', $statusFilter);
    }

    $shown
        ? $component->assertSee('1× MUG-BLU')->assertTableFilterVisible('contents')
        : $component->assertDontSee('1× MUG-BLU')->assertTableFilterHidden('contents');

    expect(contentsSummaryRows($component) !== [])->toBe($shown);
})->with([
    'Open tab' => ['open', null, true],
    'All tab' => ['all', null, false],
    'Shipped tab' => ['shipped', null, false],
    'Cancelled tab' => ['cancelled', null, false],
    'Status filter set to Open' => ['all', 'open', true],
]);

it('starts with the panel collapsed, running no summary query until opened', function (): void {
    shipmentHolding([[$this->a, 1]]);

    $component = Livewire::test(ListShipments::class)
        ->assertSee('Contents')
        ->assertDontSee('1× MUG-BLU');

    expect(contentsSummaryRows($component))->toBe([]);

    $component->call('toggleContentsSummary')->assertSee('1× MUG-BLU');

    expect(contentsSummaryRows($component))->toBe(['1× MUG-BLU' => 1]);

    $component->call('toggleContentsSummary')->assertDontSee('1× MUG-BLU');
});

it('offers the Contents summary only with batch shipping on', function (): void {
    $onlyA = shipmentHolding([[$this->a, 1]]);
    $onlyB = shipmentHolding([[$this->b, 1]]);
    $key = contentsMakeupKey(listWithContentsOpen(), '1× MUG-BLU');

    app(SettingsService::class)->set('batch_shipping_enabled', false, 'boolean');

    $component = listWithContentsOpen()
        ->assertDontSee('The most common order make-ups')
        ->assertTableFilterHidden('contents')
        ->call('filterByContents', $key)
        ->assertCanSeeTableRecords([$onlyA, $onlyB]);

    expect(contentsSummaryRows($component))->toBe([]);
});

it('ignores a make-up key that is not well formed', function (string $key): void {
    $onlyA = shipmentHolding([[$this->a, 1]]);

    listWithContentsOpen()
        ->call('filterByContents', $key)
        ->assertCanSeeTableRecords([$onlyA])
        ->assertDontSee('Contents:');
})->with(['', 'abc', '1:1,1:2', '1;1', '0:1']);

it('clears the Contents filter with the other filters', function (): void {
    $onlyA = shipmentHolding([[$this->a, 1]]);
    $onlyB = shipmentHolding([[$this->b, 1]]);

    $component = listWithContentsOpen();

    $component->call('filterByContents', contentsMakeupKey($component, '1× MUG-BLU'))
        ->assertCanNotSeeTableRecords([$onlyB])
        ->call('removeTableFilters')
        ->assertCanSeeTableRecords([$onlyA, $onlyB]);

    $component->call('filterByContents', contentsMakeupKey($component, '1× MUG-BLU'))
        ->assertCanNotSeeTableRecords([$onlyB])
        ->call('resetTableFiltersForm')
        ->assertCanSeeTableRecords([$onlyA, $onlyB]);
});

it('does not let the browser call the summary directly', function (): void {
    Livewire::test(ListShipments::class)
        ->call('contentsSummary')
        ->assertForbidden();
});
