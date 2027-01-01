<?php

use App\Filament\Pages\UnmappedChannelReferences;
use App\Http\Integrations\Shopify\Requests\GraphQL;
use App\Models\Channel;
use App\Models\ChannelAlias;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\DataSourceLocation;
use App\Models\Location;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\Sources\ShopifySource;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;

/**
 * `shopify-order-channels/01`: a Shopify order's channel comes from where it
 * was placed, through the client's channel aliases.
 */
beforeEach(function (): void {
    $this->connectionChannel = Channel::factory()->create(['name' => 'Shopify']);
    $this->dataSource = shopifyConnectionOn($this->connectionChannel, 'test-shop.myshopify.com');
});

function shopifyConnectionOn(Channel $channel, string $shopDomain, ?Client $client = null): DataSource
{
    Cache::put('shopify_access_token_'.md5($shopDomain), 'shpat_test_token', 3600);

    $dataSource = DataSource::factory()->create([
        'source_type' => ShopifySource::class,
        'name' => $shopDomain,
        'settings' => ['channel_name' => (string) $channel->id, 'shop_domain' => $shopDomain],
        'secret_settings' => ['client_id' => 'test-client-id', 'client_secret' => 'test-client-secret'],
        ...($client instanceof Client ? ['client_id' => $client->id] : []),
    ]);

    DataSourceLocation::factory()->create([
        'data_source_id' => $dataSource,
        'external_id' => 'gid://shopify/Location/1',
        'location_id' => Location::factory(),
    ]);

    return $dataSource;
}

/**
 * An open fulfillment order whose order reports these source fields.
 *
 * @param  array<string, mixed>  $source
 * @return array<string, mixed>
 */
function orderPlacedThrough(string $id, array $source, string $methodType = 'SHIPPING'): array
{
    return [
        'id' => "gid://shopify/FulfillmentOrder/{$id}",
        'status' => 'OPEN',
        'deliveryMethod' => ['methodType' => $methodType, 'presentedName' => null, 'maxDeliveryDateTime' => null],
        'order' => ['id' => "gid://shopify/Order/{$id}", 'name' => "#{$id}", 'email' => 'test@example.com', ...$source],
        'destination' => [
            'firstName' => 'Jane', 'lastName' => 'Smith', 'address1' => '456 Oak Ave',
            'city' => 'Seattle', 'province' => 'WA', 'zip' => '98101', 'countryCode' => 'US',
        ],
        'assignedLocation' => ['name' => 'Warehouse', 'location' => [
            'id' => 'gid://shopify/Location/1', 'name' => 'Warehouse', 'isActive' => true,
            'address' => ['city' => 'Seattle', 'countryCode' => 'US'],
        ]],
        'lineItems' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [[
            'id' => "gid://shopify/FulfillmentOrderLineItem/{$id}",
            'sku' => "SKU-{$id}", 'productTitle' => 'Widget', 'remainingQuantity' => 1,
            'requiresShipping' => true, 'weight' => null,
            'variant' => ['id' => "gid://shopify/ProductVariant/{$id}", 'barcodes' => ['nodes' => []]],
            'lineItem' => ['originalUnitPriceSet' => ['presentmentMoney' => ['amount' => '10.00']]],
        ]]],
    ];
}

/** @return array<string, mixed> */
function orderSource(string $sourceName, string $handle, ?string $identifier = null): array
{
    return [
        'sourceName' => $sourceName,
        'sourceIdentifier' => $identifier,
        'attribution' => ['handle' => $handle, 'displayName' => ucfirst($handle)],
    ];
}

/** @param  list<array<string, mixed>>  $fulfillmentOrders */
function importShopifyOrders(DataSource $dataSource, array $fulfillmentOrders): void
{
    Saloon::fake([GraphQL::class => answeringShopifyScopes(MockResponse::make(['data' => ['fulfillmentOrders' => [
        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        'nodes' => $fulfillmentOrders,
    ]]]))]);

    expect(ShipmentImportService::forRecord($dataSource->fresh())->import()->errors)->toBe([]);
}

function shopifyShipment(string $id): Shipment
{
    return Shipment::where('source_record_id', "gid://shopify/FulfillmentOrder/{$id}")->sole();
}

it('puts the store\'s own sales on the connection\'s channel', function (array $source, string $reference): void {
    importShopifyOrders($this->dataSource, [orderPlacedThrough('1', $source)]);

    expect(shopifyShipment('1')->channel_id)->toBe($this->connectionChannel->id)
        ->and(shopifyShipment('1')->channel_reference)->toBe($reference)
        ->and(UnmappedChannelReferences::unmappedReferences()->get())->toBeEmpty();
})->with([
    'Online Store' => [fn (): array => orderSource('web', 'web'), 'web'],
    'Draft Orders' => [fn (): array => orderSource('shopify_draft_order', 'shopify-draft-orders'), 'shopify-draft-orders'],
    'POS' => [fn (): array => orderSource('pos', 'pos', '1-2-1001'), 'pos'],
]);

it('puts an order with no attribution on the connection\'s channel, whatever its aliases', function (array $source): void {
    // An ERP's code that happens to be the connection's channel ID is not this order's source.
    ChannelAlias::create(['reference' => (string) $this->connectionChannel->id, 'channel_id' => Channel::factory()->create()->id]);

    importShopifyOrders($this->dataSource, [orderPlacedThrough('1', $source)]);

    expect(shopifyShipment('1')->channel_id)->toBe($this->connectionChannel->id);
})->with([
    'none' => [['sourceName' => '1234567', 'sourceIdentifier' => null, 'attribution' => null]],
    'blank handle' => [['sourceName' => '1234567', 'sourceIdentifier' => null, 'attribution' => ['handle' => ' ', 'displayName' => null]]],
]);

it('gives POS orders the channel aliased to them and leaves web orders on the connection\'s', function (): void {
    $pos = Channel::factory()->create(['name' => 'POS']);
    $orders = [orderPlacedThrough('1', orderSource('pos', 'pos')), orderPlacedThrough('2', orderSource('web', 'web'))];
    importShopifyOrders($this->dataSource, $orders);
    expect(shopifyShipment('1')->channel_id)->toBe($this->connectionChannel->id);

    // The alias also moves an open order already imported, though nothing about it changed at Shopify.
    ChannelAlias::create(['reference' => 'pos', 'channel_id' => $pos->id]);
    importShopifyOrders($this->dataSource, $orders);

    expect(shopifyShipment('1')->channel_id)->toBe($pos->id)
        ->and(shopifyShipment('2')->channel_id)->toBe($this->connectionChannel->id);
});

it('imports a POS order that ships and skips one sold in store', function (): void {
    importShopifyOrders($this->dataSource, [
        orderPlacedThrough('1', orderSource('pos', 'pos')),
        orderPlacedThrough('2', orderSource('pos', 'pos'), 'RETAIL'),
    ]);

    expect(Shipment::pluck('shipment_reference')->all())->toBe(['#1']);
});

it('imports two marketplaces on one connection onto their own channels', function (): void {
    $walmart = Channel::factory()->create(['name' => 'Walmart']);
    $ebay = Channel::factory()->create(['name' => 'eBay']);
    ChannelAlias::create(['reference' => 'walmart-us', 'channel_id' => $walmart->id]);
    ChannelAlias::create(['reference' => 'ebay-us', 'channel_id' => $ebay->id]);

    importShopifyOrders($this->dataSource, [
        orderPlacedThrough('1', orderSource('1234567', 'walmart-us')),
        orderPlacedThrough('2', orderSource('1234567', 'ebay-us')),
    ]);

    expect(shopifyShipment('1')->channel_id)->toBe($walmart->id)
        ->and(shopifyShipment('2')->channel_id)->toBe($ebay->id);
});

it('lists an unmapped source for mapping, which moves the orders waiting on it', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $walmart = Channel::factory()->create(['name' => 'Walmart']);
    importShopifyOrders($this->dataSource, [orderPlacedThrough('1', orderSource('1234567', 'walmart-us'))]);

    $shipment = shopifyShipment('1');
    expect($shipment->channel_id)->toBeNull()
        ->and($shipment->channel_reference)->toBe('walmart-us')
        ->and(UnmappedChannelReferences::unmappedReferences()->pluck('channel_reference')->all())->toBe(['walmart-us']);

    Livewire::test(UnmappedChannelReferences::class)
        ->callAction(TestAction::make('assign')->table($shipment), ['channel_id' => $walmart->id])
        ->assertHasNoActionErrors();

    expect($shipment->fresh()->channel_id)->toBe($walmart->id);
});

it('maps one source to a different channel for each client', function (): void {
    $otherClient = Client::factory()->create();
    $otherSource = shopifyConnectionOn($this->connectionChannel, 'other-shop.myshopify.com', $otherClient);
    $ours = Channel::factory()->create();
    $theirs = Channel::factory()->create();
    ChannelAlias::create(['client_id' => $this->dataSource->client_id, 'reference' => 'walmart-us', 'channel_id' => $ours->id]);
    ChannelAlias::create(['client_id' => $otherClient->id, 'reference' => 'walmart-us', 'channel_id' => $theirs->id]);

    importShopifyOrders($this->dataSource, [orderPlacedThrough('1', orderSource('1234567', 'walmart-us'))]);
    importShopifyOrders($otherSource, [orderPlacedThrough('2', orderSource('1234567', 'walmart-us'))]);

    expect(shopifyShipment('1')->channel_id)->toBe($ours->id)
        ->and(shopifyShipment('2')->channel_id)->toBe($theirs->id);
});

it('keeps a channel set by hand until the order reports another unmapped source', function (): void {
    $chosen = Channel::factory()->create();
    $order = orderPlacedThrough('1', orderSource('1234567', 'walmart-us'));
    importShopifyOrders($this->dataSource, [$order]);
    shopifyShipment('1')->update(['channel_id' => $chosen->id]);

    // Another change to the order, so the import writes it again.
    $order['destination']['address1'] = '789 Pine St';
    importShopifyOrders($this->dataSource, [$order]);

    expect(shopifyShipment('1')->address1)->toBe('789 Pine St')
        ->and(shopifyShipment('1')->channel_id)->toBe($chosen->id);

    $order['order'] = [...$order['order'], ...orderSource('1234567', 'ebay-us')];
    importShopifyOrders($this->dataSource, [$order]);

    expect(shopifyShipment('1')->channel_id)->toBeNull()
        ->and(shopifyShipment('1')->channel_reference)->toBe('ebay-us');
});

it('moves an order imported before sources were read, on the next full read', function (): void {
    $orders = [orderPlacedThrough('1', orderSource('web', 'web')), orderPlacedThrough('2', orderSource('1234567', 'walmart-us'))];
    importShopifyOrders($this->dataSource, $orders);
    // As the import used to leave every order: the connection's Channel, and its ID as the reference.
    Shipment::query()->update([
        'channel_id' => $this->connectionChannel->id,
        'channel_reference' => (string) $this->connectionChannel->id,
        'source_checksum' => 'before',
    ]);

    importShopifyOrders($this->dataSource, $orders);

    expect(shopifyShipment('1')->channel_id)->toBe($this->connectionChannel->id)
        ->and(shopifyShipment('1')->channel_reference)->toBe('web')
        ->and(shopifyShipment('2')->channel_id)->toBeNull()
        ->and(shopifyShipment('2')->channel_reference)->toBe('walmart-us');
});

it('saves where the order was placed, leaving out what Shopify left blank', function (): void {
    importShopifyOrders($this->dataSource, [
        orderPlacedThrough('1', orderSource('pos', 'pos', '1-2-1001')),
        orderPlacedThrough('2', ['sourceName' => 'web', 'sourceIdentifier' => null, 'attribution' => null]),
    ]);

    expect(shopifyShipment('1')->metadata)->toMatchArray([
        'shopify_source_name' => 'pos',
        'shopify_source_identifier' => '1-2-1001',
        'shopify_attribution_handle' => 'pos',
        'shopify_attribution_name' => 'Pos',
    ])
        ->and(array_filter(
            shopifyShipment('2')->metadata ?? [],
            fn (string $key): bool => str_starts_with($key, 'shopify_source_') || str_starts_with($key, 'shopify_attribution_'),
            ARRAY_FILTER_USE_KEY,
        ))->toBe(['shopify_source_name' => 'web']);
});

it('asks for the source of every order it imports, in a full read and a read of what changed', function (): void {
    $order = orderPlacedThrough('1', orderSource('web', 'web'));
    $queries = [];
    Saloon::fake([GraphQL::class => function (PendingRequest $pendingRequest) use ($order, &$queries): MockResponse {
        $query = (string) ($pendingRequest->body()?->all()['query'] ?? '');
        preg_match('/^\s*query\s+(\w+)/', $query, $matches);
        $queries[$matches[1] ?? ''] = $query;
        $page = fn (array $nodes): array => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => $nodes];

        return match ($matches[1] ?? '') {
            'AccessScopes' => shopifyAccessScopesResponse([...ShopifySource::REQUIRED_SCOPES, ShopifySource::ALL_ORDERS_SCOPE]),
            'FulfillmentOrderIdentities', 'FulfillmentOrders' => MockResponse::make(['data' => ['fulfillmentOrders' => $page([$order])]]),
            'ChangedOrders' => MockResponse::make(['data' => ['orders' => $page([
                ['id' => $order['order']['id'], 'fulfillmentOrders' => $page([['id' => $order['id'], 'status' => 'OPEN']])],
            ])]]),
            default => MockResponse::make(['data' => ['nodes' => [$order]]]),
        };
    }]);

    ShipmentImportService::forRecord($this->dataSource->fresh())->import();
    ShipmentImportService::forRecord($this->dataSource->fresh())->import();

    expect($queries)->toHaveKeys(['FulfillmentOrders', 'ChangedFulfillmentOrders']);

    foreach (['FulfillmentOrders', 'ChangedFulfillmentOrders'] as $operation) {
        expect($queries[$operation])
            ->toContain('sourceName sourceIdentifier')
            ->toContain('attribution { handle displayName }');
    }
});
