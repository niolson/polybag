<?php

use App\DataTransferObjects\WaveFilters;
use App\Enums\Deliverability;
use App\Enums\DeliverabilityGroup;
use App\Enums\OrderShape;
use App\Enums\PickingStatus;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentStatus;
use App\Filament\Pages\GeneratePickBatch;
use App\Filament\Pages\PrintPackSlips;
use App\Models\Channel;
use App\Models\Client;
use App\Models\Location;
use App\Models\PickBatch;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\GotenbergService;
use App\Services\PackSlips\PackSlipReceipts;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use App\Services\WaveFilterOptions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    Location::factory()->create(['is_default' => true, 'timezone' => 'America/New_York']);
    Location::clearDefaultCache();
    Cache::flush();
    $this->travelTo('2026-10-20 02:00:00 UTC'); // still Monday, Oct 19 in New York

    $this->actingAs(User::factory()->create(['role' => Role::Packer]));
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');
});

afterEach(function (): void {
    config()->set('features.multi_client_enabled', false);
    app(SettingsService::class)->clearCache();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function waveShipment(array $attributes = []): Shipment
{
    return Shipment::factory()->create(['picking_status' => PickingStatus::Pending, ...$attributes]);
}

/**
 * A Shipment holding the given lines, each a [product, quantity] pair.
 *
 * @param  list<array{0: Product, 1: int}>  $lines
 */
function waveShipmentHolding(array $lines): Shipment
{
    $shipment = waveShipment();

    foreach ($lines as [$product, $quantity]) {
        ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id, 'quantity' => $quantity]);
    }

    return $shipment;
}

/**
 * @return list<int>
 */
function waveIds(WaveFilters $filters): array
{
    return Shipment::query()->inWave($filters)->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
}

function useMultiClient(): void
{
    config()->set('features.multi_client_enabled', true);
    app(SettingsService::class)->clearCache();
}

// --- The filters ---

it('takes several Channels and several Shipping Methods at once', function (): void {
    [$amazon, $shopify, $wholesale] = Channel::factory()->count(3)->create();
    [$overnight, $twoDay, $ground] = ShippingMethod::factory()->count(3)->create();

    $amazonOvernight = waveShipment(['channel_id' => $amazon->id, 'shipping_method_id' => $overnight->id]);
    $shopifyTwoDay = waveShipment(['channel_id' => $shopify->id, 'shipping_method_id' => $twoDay->id]);
    waveShipment(['channel_id' => $shopify->id, 'shipping_method_id' => $ground->id]);
    waveShipment(['channel_id' => $wholesale->id, 'shipping_method_id' => $overnight->id]);

    expect(waveIds(new WaveFilters(
        channelIds: [$amazon->id, $shopify->id],
        shippingMethodIds: [$overnight->id, $twoDay->id],
    )))->toBe([$amazonOvernight->id, $shopifyTwoDay->id]);
});

it('filters by ship-by date in the default location\'s calendar', function (): void {
    $late = waveShipment(['ship_by' => '2026-10-18']);
    $today = waveShipment(['ship_by' => '2026-10-19']);
    waveShipment(['ship_by' => '2026-10-20']);
    waveShipment(['ship_by' => null]);

    expect(waveIds(new WaveFilters(shipByDue: ShipByDue::Overdue)))->toBe([$late->id]);
    expect(waveIds(new WaveFilters(shipByDue: ShipByDue::Today)))->toBe([$today->id]);
    expect(waveIds(new WaveFilters(shipByDue: ShipByDue::TodayOrOverdue)))->toBe([$late->id, $today->id]);
});

it('sorts orders by shape, counting lines of one product as one SKU and orders with no items as no shape', function (): void {
    [$mug, $shirt] = Product::factory()->count(2)->create();

    $oneMug = waveShipmentHolding([[$mug, 1]]);
    $threeMugs = waveShipmentHolding([[$mug, 3]]);
    $mugOnTwoLines = waveShipmentHolding([[$mug, 1], [$mug, 1]]);
    $mugAndShirt = waveShipmentHolding([[$mug, 1], [$shirt, 1]]);
    $empty = waveShipment();

    expect(waveIds(new WaveFilters(orderShape: OrderShape::SingleUnit)))->toBe([$oneMug->id]);
    expect(waveIds(new WaveFilters(orderShape: OrderShape::SingleSku)))->toBe([$oneMug->id, $threeMugs->id, $mugOnTwoLines->id]);
    expect(waveIds(new WaveFilters(orderShape: OrderShape::MultiSku)))->toBe([$mugAndShirt->id]);
    expect(waveIds(new WaveFilters))->toContain($empty->id);
});

it('never reads a broken ID as no filter', function (): void {
    waveShipment();

    expect(WaveFilters::ids(['abc', '', '7']))->toBe([0, 0, 7]);
    expect(WaveFilters::ids('7'))->toBe([7]);
    expect(WaveFilters::ids(null))->toBe([]);
    expect(WaveFilters::id(''))->toBeNull();
    expect(WaveFilters::id('abc'))->toBe(0);

    expect(waveIds(new WaveFilters(clientId: 0)))->toBe([]);
    expect(waveIds(new WaveFilters(channelIds: [0])))->toBe([]);
    expect(waveIds(new WaveFilters(shippingMethodIds: [0])))->toBe([]);
});

it('offers active records and inactive ones that still have open work, marked inactive', function (): void {
    $active = ShippingMethod::factory()->create(['name' => 'Ground']);
    $retiredWithWork = ShippingMethod::factory()->create(['name' => 'Express', 'active' => false]);
    $retiredShipped = ShippingMethod::factory()->create(['name' => 'Freight', 'active' => false]);
    $retiredIdle = ShippingMethod::factory()->create(['name' => 'Courier', 'active' => false]);
    waveShipment(['shipping_method_id' => $retiredWithWork->id]);
    Shipment::factory()->shipped()->create(['shipping_method_id' => $retiredShipped->id]);

    $options = app(WaveFilterOptions::class)->shippingMethods();

    expect($options)->toHaveKey($active->id, 'Ground');
    expect($options)->toHaveKey($retiredWithWork->id, 'Express (inactive)');
    expect($options)->not->toHaveKey($retiredShipped->id);
    expect($options)->not->toHaveKey($retiredIdle->id);
});

it('applies the same rule to Clients and Channels', function (): void {
    $retiredClient = Client::factory()->create(['active' => false, 'name' => 'Old Brand']);
    $idleClient = Client::factory()->create(['active' => false]);
    $retiredChannel = Channel::factory()->create(['active' => false, 'name' => 'Old Store']);
    $idleChannel = Channel::factory()->create(['active' => false]);
    waveShipment(['client_id' => $retiredClient->id, 'channel_id' => $retiredChannel->id]);

    $options = app(WaveFilterOptions::class);

    expect($options->clients())->toHaveKey($retiredClient->id, 'Old Brand (inactive)');
    expect($options->clients())->not->toHaveKey($idleClient->id);
    expect($options->channels())->toHaveKey($retiredChannel->id, 'Old Store (inactive)');
    expect($options->channels())->not->toHaveKey($idleChannel->id);
});

// --- Generate Pick Batch ---

it('generates a batch from several methods, a ship-by date and an order shape', function (): void {
    [$overnight, $twoDay, $ground] = ShippingMethod::factory()->count(3)->create();
    $mug = Product::factory()->create();

    $match = waveShipmentHolding([[$mug, 1]]);
    $match->update(['shipping_method_id' => $twoDay->id, 'ship_by' => '2026-10-19']);
    waveShipmentHolding([[$mug, 2]])->update(['shipping_method_id' => $overnight->id, 'ship_by' => '2026-10-19']);
    waveShipmentHolding([[$mug, 1]])->update(['shipping_method_id' => $ground->id, 'ship_by' => '2026-10-19']);
    waveShipmentHolding([[$mug, 1]])->update(['shipping_method_id' => $overnight->id, 'ship_by' => '2026-10-25']);

    Livewire::test(GeneratePickBatch::class)
        ->fillForm([
            'shipping_method_ids' => [$overnight->id, $twoDay->id],
            'ship_by_due' => ShipByDue::Today->value,
            'order_shape' => OrderShape::SingleUnit->value,
        ])
        ->call('generate')
        ->assertHasNoErrors();

    expect(PickBatch::sole()->pickBatchShipments()->pluck('shipment_id')->all())->toBe([$match->id]);
});

it('lets an inactive method with open work be picked', function (): void {
    $retired = ShippingMethod::factory()->create(['active' => false]);
    $shipment = waveShipment(['shipping_method_id' => $retired->id]);

    Livewire::test(GeneratePickBatch::class)
        ->fillForm(['shipping_method_ids' => [$retired->id]])
        ->call('generate')
        ->assertHasNoErrors();

    expect(PickBatch::sole()->pickBatchShipments()->pluck('shipment_id')->all())->toBe([$shipment->id]);
});

it('previews the pending orders the filters match before generating', function (): void {
    $channel = Channel::factory()->create();
    waveShipment(['channel_id' => $channel->id, 'ship_by' => '2026-10-17', 'ordered_at' => '2026-10-15 14:30:00']);
    waveShipment(['channel_id' => $channel->id, 'ship_by' => '2026-10-18']);
    waveShipment(['channel_id' => $channel->id, 'ship_by' => '2026-10-19']);
    waveShipment(['channel_id' => $channel->id, 'ship_by' => null]);
    waveShipment(['channel_id' => $channel->id, 'picking_status' => PickingStatus::Batched]);
    waveShipment(['channel_id' => $channel->id, 'status' => ShipmentStatus::Shipped]);
    waveShipment();

    Livewire::test(GeneratePickBatch::class)
        ->fillForm(['channel_ids' => [$channel->id]])
        ->assertSeeText('4 pending orders match')
        ->assertSeeText('2 past ship-by date')
        ->assertSeeText('1 due to ship today')
        ->assertSeeText('Oldest ordered Oct 15, 2026 10:30 AM EDT');
});

it('previews an order with no order or import time without an oldest time', function (): void {
    waveShipment();
    Shipment::query()->toBase()->update(['ordered_at' => null, 'created_at' => null]);

    Livewire::test(GeneratePickBatch::class)
        ->assertSeeText('1 pending order matches')
        ->assertDontSeeText('Oldest ordered');
});

it('says when no pending orders match', function (): void {
    waveShipment();

    Livewire::test(GeneratePickBatch::class)
        ->fillForm(['ship_by_due' => ShipByDue::Overdue->value])
        ->assertSeeText('No pending orders match these filters.');
});

it('reads the same numbers the batch would draw on', function (): void {
    $channel = Channel::factory()->create();
    waveShipment(['channel_id' => $channel->id, 'ship_by' => '2026-10-17']);
    waveShipment(['channel_id' => $channel->id]);

    $preview = app(PickBatchService::class)->preview(new WaveFilters(channelIds: [$channel->id]));

    expect($preview->matching)->toBe(2);
    expect($preview->pastShipBy)->toBe(1);
    expect($preview->dueToday)->toBe(0);
});

it('asks a multi-client operator for the Client before previewing', function (): void {
    useMultiClient();
    $channel = Channel::factory()->create();
    waveShipment(['channel_id' => $channel->id]);

    Livewire::withQueryParams(['channel_ids' => [$channel->id]])
        ->test(GeneratePickBatch::class)
        ->assertSet('data.client_id', null)
        ->assertSeeText('Select a client to preview matching orders.')
        ->assertDontSeeText('pending order');
});

it('fills in the default Client on a plain visit', function (): void {
    useMultiClient();
    $default = Client::query()->where('is_default', true)->sole();

    Livewire::test(GeneratePickBatch::class)
        ->assertSet('data.client_id', $default->id);
});

it('opens a Dashboard link with its slice selected', function (): void {
    useMultiClient();
    $client = Client::factory()->create();
    $channel = Channel::factory()->create();
    $method = ShippingMethod::factory()->create();
    waveShipment(['client_id' => $client->id, 'channel_id' => $channel->id, 'shipping_method_id' => $method->id]);

    parse_str((string) parse_url(GeneratePickBatch::waveUrl($client->id, $channel->id, $method->id), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)
        ->test(GeneratePickBatch::class)
        ->assertSet('data.client_id', $client->id)
        ->assertSet('data.channel_ids', [$channel->id])
        ->assertSet('data.shipping_method_ids', [$method->id])
        ->assertSeeText('1 pending order matches')
        ->assertDontSeeText('could not be applied');
});

it('keeps a link to a deleted channel from widening the batch', function (): void {
    waveShipment();

    parse_str((string) parse_url(GeneratePickBatch::waveUrl(channelId: 999_999), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)
        ->test(GeneratePickBatch::class)
        ->assertSeeText('A filter could not be applied')
        ->assertSeeText('This filter names a channel that no longer exists or has no open orders, so no orders match.')
        ->assertSeeText('No pending orders match these filters.')
        ->call('generate')
        ->assertHasErrors('data.channel_ids.0');

    expect(PickBatch::count())->toBe(0);
});

it('drops the warning once the operator clears the broken filter', function (): void {
    waveShipment();

    Livewire::withQueryParams(['channel_ids' => [999_999]])
        ->test(GeneratePickBatch::class)
        ->assertSeeText('could not be applied')
        ->fillForm(['channel_ids' => []])
        ->assertDontSeeText('could not be applied')
        ->assertSeeText('1 pending order matches');
});

// --- Print Pack Slips ---

it('filters the queue by several Channels, ship-by date and order shape', function (): void {
    [$amazon, $shopify, $wholesale] = Channel::factory()->count(3)->create();
    $mug = Product::factory()->create();

    $amazonLate = waveShipmentHolding([[$mug, 1]]);
    $amazonLate->update(['channel_id' => $amazon->id, 'ship_by' => '2026-10-18']);
    $shopifyLate = waveShipmentHolding([[$mug, 1]]);
    $shopifyLate->update(['channel_id' => $shopify->id, 'ship_by' => '2026-10-17']);
    $twoUnits = waveShipmentHolding([[$mug, 2]]);
    $twoUnits->update(['channel_id' => $amazon->id, 'ship_by' => '2026-10-18']);
    $wholesaleLate = waveShipmentHolding([[$mug, 1]]);
    $wholesaleLate->update(['channel_id' => $wholesale->id, 'ship_by' => '2026-10-18']);
    $amazonFuture = waveShipmentHolding([[$mug, 1]]);
    $amazonFuture->update(['channel_id' => $amazon->id, 'ship_by' => '2026-10-25']);

    Livewire::test(PrintPackSlips::class)
        ->filterTable('channel', [$amazon->id, $shopify->id])
        ->filterTable('ship_by_due', ShipByDue::Overdue->value)
        ->filterTable('order_shape', OrderShape::SingleUnit->value)
        ->assertCanSeeTableRecords([$amazonLate, $shopifyLate])
        ->assertCanNotSeeTableRecords([$twoUnits, $wholesaleLate, $amazonFuture]);
});

it('prints next N from the same filters the table shows', function (): void {
    $gotenberg = Mockery::mock(GotenbergService::class);
    $gotenberg->shouldReceive('pdfFromView')->andReturn('%PDF-fake');
    app()->instance(GotenbergService::class, $gotenberg);

    $late = waveShipment(['ship_by' => '2026-10-18']);
    waveShipment(['ship_by' => null, 'created_at' => now()->subYear()]);

    $page = Livewire::test(PrintPackSlips::class)
        ->filterTable('ship_by_due', ShipByDue::Overdue->value)
        ->assertCanSeeTableRecords([$late])
        ->callAction('printNext')
        ->assertDispatched('print-pack-slips');

    $jobs = collect($page->effects['dispatches'])->firstWhere('name', 'print-pack-slips')['params']['jobs'];
    $printed = collect(fetchPackSlipJobs($this, $jobs))
        ->flatMap(fn (array $job): array => array_keys(app(PackSlipReceipts::class)->open($job['receipt'], auth()->user())->itemsVersions))
        ->all();

    expect($printed)->toBe([$late->id]);
});

it('opens a Dashboard link with its slice selected, from the URL', function (): void {
    $channel = Channel::factory()->create();
    $method = ShippingMethod::factory()->create();
    $match = waveShipment(['channel_id' => $channel->id, 'shipping_method_id' => $method->id]);
    $other = waveShipment(['channel_id' => $channel->id]);

    parse_str((string) parse_url(PrintPackSlips::waveUrl(channelId: $channel->id, shippingMethodId: $method->id), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)
        ->test(PrintPackSlips::class)
        ->assertCanSeeTableRecords([$match])
        ->assertCanNotSeeTableRecords([$other])
        ->assertDontSeeText('could not be applied');
});

it('matches nothing for a link to a deleted method, and says so until the filters are reset', function (): void {
    $shipment = waveShipment();

    parse_str((string) parse_url(PrintPackSlips::waveUrl(shippingMethodId: 999_999), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)
        ->test(PrintPackSlips::class)
        ->assertCanNotSeeTableRecords([$shipment])
        ->assertSeeText('This filter names a shipping method that no longer exists or has no open orders, so no Shipments match.')
        ->callAction('printNext')
        ->assertNotDispatched('print-pack-slips')
        ->call('removeTableFilters')
        ->assertDontSeeText('could not be applied')
        ->assertCanSeeTableRecords([$shipment]);
});

it('filters by the Client a link carries in multi-client mode', function (): void {
    useMultiClient();
    $client = Client::factory()->create();
    $match = waveShipment(['client_id' => $client->id]);
    $other = waveShipment();

    parse_str((string) parse_url(PrintPackSlips::waveUrl(clientId: $client->id), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)
        ->test(PrintPackSlips::class)
        ->assertCanSeeTableRecords([$match])
        ->assertCanNotSeeTableRecords([$other])
        ->assertDontSeeText('could not be applied');
});

it('ignores a Client a link carries when there is one Client, since the page has no Client filter to show it', function (): void {
    $client = Client::factory()->create();
    $shipment = waveShipment();

    Livewire::withQueryParams(['filters' => ['client' => ['value' => (string) $client->id]]])
        ->test(PrintPackSlips::class)
        ->assertCanSeeTableRecords([$shipment])
        ->assertDontSeeText('could not be applied');
});

it('matches nothing for a garbled link, rather than letting Filament drop it to All', function (array $filters): void {
    useMultiClient();
    $shipment = waveShipment();

    Livewire::withQueryParams(['filters' => $filters])
        ->test(PrintPackSlips::class)
        ->assertCanNotSeeTableRecords([$shipment])
        ->assertSeeText('could not be applied')
        ->callAction('printNext')
        ->assertNotDispatched('print-pack-slips');
})->with([
    'a word for a list' => [['channel' => ['values' => 'abc']]],
    'a blank list entry' => [['channel' => ['values' => ['']]]],
    'a nested list' => [['shipping_method' => ['values' => [['x']]]]],
    'a list for one Client' => [['client' => ['value' => ['999']]]],
    'false for a Client' => [['client' => ['value' => 'false']]],
]);

it('refuses a link to a deleted Client on Generate Pick Batch', function (): void {
    useMultiClient();
    waveShipment();

    Livewire::withQueryParams(['client_id' => 999_999])
        ->test(GeneratePickBatch::class)
        ->assertSeeText('This filter names a client that no longer exists')
        ->assertSeeText('No pending orders match these filters.')
        ->call('generate')
        ->assertHasErrors('data.client_id');

    expect(PickBatch::count())->toBe(0);
});

it('names every broken filter in one warning', function (): void {
    Livewire::withQueryParams(['channel_ids' => [999_998], 'shipping_method_ids' => [999_999]])
        ->test(GeneratePickBatch::class)
        ->assertSeeText('These filters name a channel and a shipping method that no longer exist or have no open orders');
});

it('reads each option list once per request', function (): void {
    waveShipment();
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (preg_match('/from "channels"/', $query->sql) === 1) {
            $reads++;
        }
    });

    Livewire::withQueryParams(['channel_ids' => [999_999]])->test(GeneratePickBatch::class);
    expect($reads)->toBe(1);

    $reads = 0;
    Livewire::withQueryParams(['filters' => ['channel' => ['values' => ['999999']]]])->test(PrintPackSlips::class);
    expect($reads)->toBe(1);
});

// --- Deliverability ---

it('filters by deliverability group, as the Shipments list tabs group it', function (): void {
    $deliverable = waveShipment(['deliverability' => Deliverability::Yes]);
    $verified = waveShipment(['deliverability' => Deliverability::Verified]);
    $partial = waveShipment(['deliverability' => Deliverability::Partial]);
    $unverified = waveShipment(['deliverability' => Deliverability::Unverified]);
    $undeliverable = waveShipment(['deliverability' => Deliverability::No]);
    $notChecked = waveShipment(['deliverability' => Deliverability::NotChecked]);

    expect(waveIds(new WaveFilters(deliverability: DeliverabilityGroup::Confirmed)))->toBe([$deliverable->id, $verified->id])
        ->and(waveIds(new WaveFilters(deliverability: DeliverabilityGroup::NeedsReview)))->toBe([$partial->id, $unverified->id, $undeliverable->id])
        ->and(waveIds(new WaveFilters(deliverability: DeliverabilityGroup::NotChecked)))->toBe([$notChecked->id])
        ->and(waveIds(new WaveFilters))->toHaveCount(6);
});

it('generates a batch from confirmed addresses only', function (): void {
    $confirmed = waveShipment(['deliverability' => Deliverability::Yes]);
    waveShipment(['deliverability' => Deliverability::Partial]);
    waveShipment(['deliverability' => Deliverability::NotChecked]);

    Livewire::test(GeneratePickBatch::class)
        ->fillForm(['deliverability' => DeliverabilityGroup::Confirmed->value])
        ->assertSeeText('1 pending order matches')
        ->call('generate')
        ->assertHasNoErrors();

    expect(PickBatch::sole()->pickBatchShipments()->pluck('shipment_id')->all())->toBe([$confirmed->id]);
});

it('filters the pack slip queue by deliverability group', function (): void {
    $confirmed = waveShipment(['deliverability' => Deliverability::Verified]);
    $review = waveShipment(['deliverability' => Deliverability::Unverified]);
    $notChecked = waveShipment(['deliverability' => Deliverability::NotChecked]);

    Livewire::test(PrintPackSlips::class)
        ->filterTable('deliverability', DeliverabilityGroup::NeedsReview->value)
        ->assertCanSeeTableRecords([$review])
        ->assertCanNotSeeTableRecords([$confirmed, $notChecked]);
});
