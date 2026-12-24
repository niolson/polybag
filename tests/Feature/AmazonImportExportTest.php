<?php

use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\PackageExportStatus;
use App\Enums\PostageSource;
use App\Enums\ShipmentStatus;
use App\Events\PackageShipped;
use App\Http\Integrations\Amazon\AmazonSpApiConnector;
use App\Http\Integrations\Amazon\Requests\ConfirmShipment;
use App\Http\Integrations\Amazon\Requests\SearchCatalogItems;
use App\Http\Integrations\Amazon\Requests\SearchOrders;
use App\Models\Carrier;
use App\Models\CarrierAlias;
use App\Models\Channel;
use App\Models\ChannelAlias;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\PackageExport;
use App\Models\PackageItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodAlias;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\SettingsService;
use App\Services\ShipmentImport\DataSourceFactory;
use App\Services\ShipmentImport\PackageExportService;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

function amazonOrdersResponse(array $orders = [], ?string $nextToken = null): MockResponse
{
    $body = [
        'orders' => $orders,
    ];

    if ($nextToken !== null) {
        $body['pagination'] = ['nextToken' => $nextToken];
    }

    return MockResponse::make($body);
}

function amazonSourceForTest(array $overrides = []): AmazonSource
{
    return new AmazonSource(array_merge([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'shipping_method' => null,
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ], $overrides));
}

function amazonConfirmShipmentResponse(): MockResponse
{
    return MockResponse::make([], 204);
}

function amazonExportDestination(): DataSource
{
    return DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'name' => 'Amazon Export',
        'settings' => [
            'channel_name' => 'Amazon',
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'export_enabled' => true,
            'export_field_mapping' => [
                'tracking_number' => 'tracking_number',
                'carrier' => 'carrier',
                'shipment_reference' => 'shipment_reference',
                'amazon_order_id' => 'amazon_order_id',
            ],
        ],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
}

/**
 * An Amazon-order shipment with one packed, confirmable line, ready to export
 * through $exportSource.
 *
 * @param  array<string, mixed>  $packageAttributes
 */
function amazonExportPackage(DataSource $exportSource, array $packageAttributes = []): Package
{
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource->id,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);

    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK123',
        'exported' => false,
        'shipped_at' => '2026-08-07 15:30:00',
        ...$packageAttributes,
    ]);

    $product = Product::factory()->create();
    $shipmentItem = $shipment->shipmentItems()->create([
        'product_id' => $product->id,
        'source_item_id' => 'AMAZON-ITEM-123',
        'quantity' => 1,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    return $package;
}

function amazonCatalogResponse(array $items = [], array $headers = []): MockResponse
{
    return MockResponse::make([
        'numberOfResults' => count($items),
        'items' => $items,
    ], 200, $headers);
}

/**
 * A catalog item shaped like Catalog Items `2022-04-01` with
 * `includedData=identifiers,summaries`.
 *
 * @param  array<string, mixed>  $summary  merged into an `ItemSummaryByMarketplace`
 */
function amazonCatalogItem(string $asin = 'B000TEST01', ?string $upc = '012345678905', array $summary = []): array
{
    return [
        'asin' => $asin,
        'identifiers' => $upc === null ? [] : [[
            'marketplaceId' => 'ATVPDKIKX0DER',
            'identifiers' => [['identifierType' => 'UPC', 'identifier' => $upc]],
        ]],
        'summaries' => [[
            'marketplaceId' => 'ATVPDKIKX0DER',
            'brand' => 'Acme',
            'itemName' => 'Test Product',
            ...$summary,
        ]],
    ];
}

/**
 * An order whose first item (SKU-100) lists under B000TEST01. The second item
 * has no ASIN, so it never asks the catalog.
 */
function amazonOrderWithCatalogItem(): array
{
    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';

    return $order;
}

function sampleAmazonOrder(string $orderId = '111-2222222-3333333'): array
{
    return [
        'orderId' => $orderId,
        'fulfillment' => [
            'fulfillmentStatus' => 'UNSHIPPED',
            'fulfilledBy' => 'MERCHANT',
            'fulfillmentServiceLevel' => 'STANDARD',
            // Whole Pacific days, written in UTC, as Amazon sends them whatever
            // the location (`carrier-aware-deadlines/03`): Aug 12 and Aug 14–15.
            'shipByWindow' => [
                'earliestDateTime' => '2026-08-12T07:00:00Z',
                'latestDateTime' => '2026-08-13T06:59:59Z',
            ],
            'deliverByWindow' => [
                'earliestDateTime' => '2026-08-14T07:00:00Z',
                'latestDateTime' => '2026-08-16T06:59:59Z',
            ],
        ],
        'recipient' => [
            'deliveryAddress' => [
                'name' => 'Jane Smith',
                'addressLine1' => '456 Oak Ave',
                'addressLine2' => null,
                'city' => 'Seattle',
                'stateOrRegion' => 'WA',
                'postalCode' => '98101',
                'countryCode' => 'US',
                'phone' => '2065551234',
            ],
        ],
        'buyer' => [
            'buyerEmail' => 'test@marketplace.amazon.com',
        ],
        'orderItems' => sampleAmazonOrderItems(),
    ];
}

function sampleAmazonOrderItems(): array
{
    return [
        [
            'orderItemId' => 'AMAZON-ITEM-100',
            'product' => [
                'sellerSku' => 'SKU-100',
                'title' => 'Test Product',
            ],
            'quantityOrdered' => 3,
            'fulfillment' => ['quantityFulfilled' => 0],
            'proceeds' => [
                'breakdowns' => [
                    [
                        'type' => 'ITEM',
                        'subtotal' => ['amount' => '75.00', 'currencyCode' => 'USD'],
                    ],
                ],
            ],
        ],
        [
            'orderItemId' => 'AMAZON-ITEM-200',
            'product' => [
                'sellerSku' => 'SKU-200',
                'title' => 'Another Product',
            ],
            'quantityOrdered' => 1,
            'fulfillment' => ['quantityFulfilled' => 0],
            'proceeds' => [
                'breakdowns' => [
                    [
                        'type' => 'ITEM',
                        'subtotal' => ['amount' => '10.00', 'currencyCode' => 'USD'],
                    ],
                ],
            ],
        ],
    ];
}

beforeEach(function (): void {
    Setting::updateOrCreate(['key' => 'require_mfa'], ['value' => '1', 'type' => 'boolean', 'group' => 'general']);
    app(SettingsService::class)->clearCache();

    // Key format: amazon_sp_api_access_token_ + md5(refresh_token)
    Cache::put('amazon_sp_api_access_token_'.md5('test-refresh-token'), 'test-access-token', 3600);

    $this->dataSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'name' => 'Amazon',
        'settings' => ['channel_name' => 'Amazon', 'marketplace_ids' => ['ATVPDKIKX0DER']],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
});

it('imports amazon orders into shipments table with metadata', function (): void {
    $channel = tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([sampleAmazonOrder()]),
    ]);

    $source = new AmazonSource([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'shipping_method' => null,
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    $result = ShipmentImportService::forSource($source, $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(1);
    expect($result->itemsCreated)->toBe(2);
    expect($result->errors)->toBeEmpty();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->first();
    expect($shipment)->not->toBeNull();
    expect($shipment->first_name)->toBe('Jane');
    expect($shipment->last_name)->toBe('Smith');
    expect($shipment->city)->toBe('Seattle');
    expect($shipment->state_or_province)->toBe('WA');
    expect($shipment->postal_code)->toBe('98101');
    expect($shipment->country)->toBe('US');
    expect($shipment->email)->toBeNull();
    expect($shipment->channel_id)->toBe($channel->id);
    expect($shipment->source_record_id)->toBe('111-2222222-3333333');

    // Metadata stored correctly
    expect($shipment->metadata)->toBeArray();
    expect($shipment->metadata['amazon_order_id'])->toBe('111-2222222-3333333');

    // Items created
    expect($shipment->shipmentItems)->toHaveCount(2);
    expect($shipment->shipmentItems->pluck('source_item_id')->all())
        ->toBe(['AMAZON-ITEM-100', 'AMAZON-ITEM-200']);

    Saloon::assertSent(function (SearchOrders $request): bool {
        $includedData = (string) ($request->query()->all()['includedData'] ?? '');

        return str_contains($includedData, 'RECIPIENT')
            && ! str_contains($includedData, 'BUYER');
    });
    Saloon::assertNotSent(SearchCatalogItems::class);
});

it('imports definitive Amazon address classifications and keeps other address types unknown', function (
    ?string $addressType,
    ?bool $storedResidential,
    bool $effectiveResidential,
): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));

    $order = sampleAmazonOrder();

    if ($addressType !== null) {
        $order['recipient']['deliveryAddress']['addressType'] = $addressType;
    }

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
    ]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();
    $package = Package::factory()->for($shipment)->create();

    expect($shipment->residential)->toBe($storedResidential)
        ->and($shipment->metadata['amazon_address_type'])->toBe($addressType)
        ->and(RateRequest::fromPackage($package)->residential)->toBe($effectiveResidential);
})->with([
    'residential' => ['RESIDENTIAL', true, true],
    'commercial' => ['COMMERCIAL', false, false],
    'missing' => [null, null, true],
    'pickup point' => ['PICKUP_POINT', null, true],
    'unexpected' => ['LOCKER', null, true],
]);

it('maps the Amazon fulfillment service level to a shipping method alias', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));
    $method = ShippingMethod::factory()->create(['name' => 'Ground']);
    ShippingMethodAlias::create(['reference' => 'STANDARD', 'shipping_method_id' => $method->id]);

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([sampleAmazonOrder()])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    expect($shipment->shipping_method_id)->toBe($method->id)
        ->and($shipment->shipping_method_reference)->toBe('STANDARD')
        ->and($shipment->metadata['amazon_fulfillment_service_level'])->toBe('STANDARD');
});

it('falls back to the source default shipping method when the service level has no alias', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));
    $default = ShippingMethod::factory()->create(['name' => 'Default Ground']);

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([sampleAmazonOrder()])]);

    ShipmentImportService::forSource(amazonSourceForTest(['shipping_method' => (string) $default->id]), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    // The unmapped service level is still recorded so it surfaces for mapping.
    expect($shipment->shipping_method_id)->toBe($default->id)
        ->and($shipment->shipping_method_reference)->toBe('STANDARD');
});

it('leaves the shipping method unset when Amazon omits the service level and no default is configured', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $order = sampleAmazonOrder();
    unset($order['fulfillment']['fulfillmentServiceLevel']);

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    expect($shipment->shipping_method_id)->toBeNull()
        ->and($shipment->shipping_method_reference)->toBeNull();
});

/**
 * A v2026-01-01 order carrying everything the Order schema requires, so it can
 * be checked against Amazon's own model rather than against the docs.
 *
 * @param  list<string>|null  $programs  Omitted from the order when null.
 */
function v2026AmazonOrder(?array $programs): array
{
    $order = sampleAmazonOrder();
    unset($order['recipient']['deliveryAddress']['addressLine2']);

    $order['createdTime'] = '2026-08-11T15:00:00Z';
    $order['lastUpdatedTime'] = '2026-08-11T15:05:00Z';
    $order['salesChannel'] = ['channelName' => 'AMAZON', 'marketplaceId' => 'ATVPDKIKX0DER'];

    if ($programs !== null) {
        $order['programs'] = $programs;
    }

    return $order;
}

it('records the order-level Amazon programs as Amazon spells them', function (?array $programs, array $stored): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $order = v2026AmazonOrder($programs);
    assertMatchesSpApiSchema($order, 'Order', 'orders_2026-01-01');

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    expect($shipment->metadata)->toHaveKey('amazon_programs')
        ->and($shipment->metadata['amazon_programs'])->toBe($stored);
})->with([
    'prime' => [['PRIME'], ['PRIME']],
    'premium and business' => [['PREMIUM', 'AMAZON_BUSINESS'], ['PREMIUM', 'AMAZON_BUSINESS']],
    'ship plus is kept verbatim' => [['FBM_SHIP_PLUS'], ['FBM_SHIP_PLUS']],
    'empty list' => [[], []],
    'omitted' => [null, []],
]);

it('does not merge item-level programs into the order programs', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $order = v2026AmazonOrder(['PRIME']);
    $order['orderItems'][0]['programs'] = ['TRANSPARENCY', 'SUBSCRIBE_AND_SAVE'];
    assertMatchesSpApiSchema($order, 'Order', 'orders_2026-01-01');

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    expect($shipment->metadata['amazon_programs'])->toBe(['PRIME']);
});

it('refreshes the Amazon programs when the order is imported again', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([v2026AmazonOrder(['PRIME'])])]);
    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([v2026AmazonOrder([])])]);
    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    expect($shipment->metadata['amazon_programs'])->toBe([]);
});

it('marks an item enrolled in Transparency so Pack asks for its codes', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $order = v2026AmazonOrder(['PRIME']);
    $order['orderItems'][0]['programs'] = ['TRANSPARENCY'];
    $order['orderItems'][1]['programs'] = ['SUBSCRIBE_AND_SAVE'];
    assertMatchesSpApiSchema($order, 'Order', 'orders_2026-01-01');

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $items = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail()
        ->shipmentItems->keyBy('source_item_id');

    expect($items['AMAZON-ITEM-100']->transparency)->toBeTrue()
        ->and($items['AMAZON-ITEM-200']->transparency)->toBeFalse();
});

it('sets Transparency on an item imported before it was recorded', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([v2026AmazonOrder(['PRIME'])])]);
    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $order = v2026AmazonOrder(['PRIME']);
    $order['orderItems'][0]['programs'] = ['TRANSPARENCY'];
    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);
    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $item = ShipmentItem::where('source_item_id', 'AMAZON-ITEM-100')->firstOrFail();

    expect($item->transparency)->toBeTrue();
});

it('records the deliver-by date and ship-by window from the Amazon fulfillment block', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([sampleAmazonOrder()])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    // The Pacific day each window ends, though the default location is Eastern.
    expect($shipment->deliver_by->toDateString())->toBe('2026-08-15')
        ->and($shipment->ship_by->toDateString())->toBe('2026-08-12')
        ->and($shipment->metadata['amazon_ship_by_window']['latestDateTime'])->toBe('2026-08-13T06:59:59Z')
        ->and($shipment->metadata['amazon_deliver_by_window']['latestDateTime'])->toBe('2026-08-16T06:59:59Z');
});

it('imports deliver_by and ship_by as the marketplace day, whatever the location timezone', function (string $timezone): void {
    Location::factory()->create(['is_default' => true, 'timezone' => $timezone]);
    Location::clearDefaultCache();
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    // The real order's windows: whole Pacific days outside daylight saving time.
    $order = sampleAmazonOrder();
    $order['fulfillment']['deliverByWindow'] = ['earliestDateTime' => '2025-11-05T08:00:00Z', 'latestDateTime' => '2025-11-06T07:59:59Z'];
    $order['fulfillment']['shipByWindow'] = ['earliestDateTime' => '2025-11-03T08:00:00Z', 'latestDateTime' => '2025-11-04T07:59:59Z'];
    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    expect($shipment->deliver_by->toDateString())->toBe('2025-11-05')
        ->and($shipment->ship_by->toDateString())->toBe('2025-11-03');
})->with(['Eastern' => ['America/New_York'], 'Pacific' => ['America/Los_Angeles']]);

it('records the order\'s createdTime as when it was placed', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([v2026AmazonOrder(null)])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    expect(Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail()->ordered_at->toIso8601ZuluString())
        ->toBe('2026-08-11T15:00:00Z');
});

it('leaves deliver_by null when Amazon returns no deliver-by window', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $order = sampleAmazonOrder();
    unset($order['fulfillment']['deliverByWindow']);

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    expect(Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail()->deliver_by)->toBeNull();
});

it('exports package to amazon as shipment confirmation', function (): void {
    $channel = Channel::factory()->create(['name' => 'Amazon']);

    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'name' => 'Amazon Export',
        'settings' => [
            'channel_name' => 'Amazon',
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'export_enabled' => true,
            'export_field_mapping' => [
                'tracking_number' => 'tracking_number',
                'carrier' => 'carrier',
                'shipment_reference' => 'shipment_reference',
                'amazon_order_id' => 'amazon_order_id',
            ],
        ],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);

    $shipment = Shipment::factory()->create([
        'channel_id' => $channel->id,
        'data_source_id' => $exportSource->id,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => [
            'amazon_order_id' => '111-2222222-3333333',
        ],
    ]);

    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK123',
        'carrier' => 'USPS',
        'service' => 'Priority Mail',
        'exported' => false,
        'shipped_at' => '2026-08-07 15:30:00',
    ]);

    $product = Product::factory()->create();
    $shipmentItem = $shipment->shipmentItems()->create([
        'product_id' => $product->id,
        'source_item_id' => 'AMAZON-ITEM-123',
        'quantity' => 2,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 2,
        'transparency_codes' => ['AZ:TRANSPARENCY'],
    ]);

    Saloon::fake([
        ConfirmShipment::class => amazonConfirmShipmentResponse(),
    ]);

    $service = new PackageExportService;
    $result = $service->exportPackage($package);

    expect($result->success)->toBeTrue();
    expect($result->destinationsAttempted)->toBe(1);
    expect($result->destinationsSucceeded)->toBe(1);
    expect($package->fresh()->exported)->toBeTrue();

    Saloon::assertSent(function (ConfirmShipment $request) use ($package): bool {
        $body = $request->body()->all();

        assertMatchesSpApiSchema($body, 'ConfirmShipmentRequest');

        return $request->resolveEndpoint() === '/orders/v0/orders/111-2222222-3333333/shipmentConfirmation'
            && $body === [
                'marketplaceId' => 'ATVPDKIKX0DER',
                'packageDetail' => [
                    'packageReferenceId' => (string) $package->id,
                    'carrierCode' => 'USPS',
                    'shippingMethod' => 'Priority Mail',
                    'trackingNumber' => 'TRACK123',
                    'shipDate' => '2026-08-07T15:30:00+00:00',
                    'orderItems' => [[
                        'orderItemId' => 'AMAZON-ITEM-123',
                        'quantity' => 2,
                        'transparencyCodes' => ['AZ:TRANSPARENCY'],
                    ]],
                ],
            ];
    });

    $secondPackage = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK456',
        'carrier' => 'USPS',
        'service' => 'Priority Mail',
        'exported' => false,
    ]);
    PackageItem::factory()->create([
        'package_id' => $secondPackage->id,
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $secondResult = $service->exportPackage($secondPackage);

    expect($secondResult->success)->toBeTrue();
    Saloon::assertSent(function (ConfirmShipment $request) use ($secondPackage): bool {
        assertMatchesSpApiSchema($request->body()->all(), 'ConfirmShipmentRequest');

        $packageDetail = $request->body()->all()['packageDetail'] ?? [];

        return ($packageDetail['packageReferenceId'] ?? null) === (string) $secondPackage->id
            && ($packageDetail['trackingNumber'] ?? null) === 'TRACK456';
    });
    Saloon::assertSentCount(2);
});

it('confirms a Shopify-bought label under the carrier that carries it', function (): void {
    $usps = Carrier::factory()->usps()->create();
    CarrierAlias::factory()->for($usps)->create(['alias' => 'United States Postal Service']);

    $exportSource = amazonExportDestination();
    $shopifySource = DataSource::factory()->shopify()->create();
    $package = amazonExportPackage($exportSource, [
        // Shipped below instead, so the purchase writes the carrier of record.
        'status' => 'unshipped',
        'tracking_number' => null,
    ]);

    // Export explicitly below rather than through the ship-time listener.
    Event::fake([PackageShipped::class]);

    // Shopify picks the carrier itself and reports it in its own spelling. What
    // it bought is never reported, so only the preference is on record.
    $package->markShipped(new ShipResponse(
        success: true,
        trackingNumber: 'TRACK123',
        carrier: 'United States Postal Service',
        service: null,
        postageSource: PostageSource::PostageDataSource,
        postageDataSourceId: $shopifySource->id,
        requestedService: 'Standard',
    ), PostageSource::PostageDataSource);

    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    expect((new PackageExportService)->exportPackage($package)->success)->toBeTrue();

    Saloon::assertSent(function (ConfirmShipment $request): bool {
        $body = $request->body()->all();
        $packageDetail = $body['packageDetail'] ?? [];

        assertMatchesSpApiSchema($body, 'ConfirmShipmentRequest');

        return ($packageDetail['carrierCode'] ?? null) === 'USPS'
            && ! array_key_exists('carrierName', $packageDetail)
            // A preference is not a purchase: Amazon is told the carrier and
            // the tracking number, and nothing about the service.
            && ! array_key_exists('shippingMethod', $packageDetail)
            && ($packageDetail['trackingNumber'] ?? null) === 'TRACK123';
    });
});

it('confirms an unmapped carrier of record as Other under its own name', function (): void {
    $package = amazonExportPackage(amazonExportDestination(), [
        'carrier' => 'Poste Italiane',
        'normalized_carrier_id' => null,
    ]);

    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    expect((new PackageExportService)->exportPackage($package)->success)->toBeTrue();

    Saloon::assertSent(function (ConfirmShipment $request): bool {
        $body = $request->body()->all();
        $packageDetail = $body['packageDetail'] ?? [];

        assertMatchesSpApiSchema($body, 'ConfirmShipmentRequest');

        return ($packageDetail['carrierCode'] ?? null) === 'Other'
            && ($packageDetail['carrierName'] ?? null) === 'Poste Italiane';
    });
});

it('retries amazon shipment confirmation authentication failures', function (int $status): void {
    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => [
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'export_enabled' => true,
        ],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment,
        'tracking_number' => 'TRACK-AUTH',
        'carrier' => 'USPS',
        'exported' => false,
        'shipped_at' => now(),
    ]);
    $item = ShipmentItem::factory()->create([
        'shipment_id' => $shipment,
        'source_item_id' => 'AMAZON-AUTH-ITEM',
    ]);
    PackageItem::factory()->create([
        'package_id' => $package,
        'shipment_item_id' => $item,
        'product_id' => $item->product_id,
        'quantity' => 1,
    ]);
    Saloon::fake([
        ConfirmShipment::class => MockResponse::make([
            'errors' => [['code' => 'Unauthorized', 'message' => 'Try again']],
        ], $status),
    ]);

    $result = (new PackageExportService)->exportPackage($package);
    $export = PackageExport::query()->where('package_id', $package->id)->firstOrFail();

    expect($result->shouldRetry())->toBeTrue()
        ->and($export->status)->toBe(PackageExportStatus::RetryableFailed);
})->with([401, 403]);

it('treats an already shipped amazon response as idempotent success', function (): void {
    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => ['marketplace_ids' => ['ATVPDKIKX0DER'], 'export_enabled' => true],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment,
        'tracking_number' => 'TRACK-DUPLICATE',
        'carrier' => 'USPS',
        'exported' => false,
    ]);
    $item = ShipmentItem::factory()->create([
        'shipment_id' => $shipment,
        'source_item_id' => 'AMAZON-DUPLICATE-ITEM',
    ]);
    PackageItem::factory()->create([
        'package_id' => $package,
        'shipment_item_id' => $item,
        'product_id' => $item->product_id,
        'quantity' => 1,
    ]);
    Saloon::fake([
        ConfirmShipment::class => MockResponse::make([
            'errors' => [['code' => 'InvalidInput', 'message' => 'The order has already been shipped.']],
        ], 400),
    ]);

    $result = (new PackageExportService)->exportPackage($package);
    $export = PackageExport::query()->where('package_id', $package->id)->firstOrFail();

    expect($result->errors)->toBeEmpty()
        ->and($result->success)->toBeTrue()
        ->and($export->status)->toBe(PackageExportStatus::Succeeded)
        ->and($package->fresh()->exported)->toBeTrue();
});

it('reports a safe amazon package reference when shipment reference is not mapped', function (): void {
    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => [
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'export_enabled' => true,
            'export_field_mapping' => [
                'amazon_order_id' => 'amazon_order_id',
                'carrier' => 'carrier',
            ],
        ],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment,
        'tracking_number' => 'TRACK-MISSING-MAPPING',
        'carrier' => 'USPS',
        'exported' => false,
    ]);
    $item = ShipmentItem::factory()->create([
        'shipment_id' => $shipment,
        'source_item_id' => 'AMAZON-MISSING-MAPPING-ITEM',
    ]);
    PackageItem::factory()->create([
        'package_id' => $package,
        'shipment_item_id' => $item,
        'product_id' => $item->product_id,
        'quantity' => 1,
    ]);

    $result = (new PackageExportService)->exportPackage($package);

    expect($result->errors[0])->toContain("package {$package->id}")
        ->and($result->errors[0])->toContain('tracking_number is missing')
        ->and($result->errors[0])->not->toContain('Undefined array key');
});

it('handles package without amazon metadata gracefully in export', function (): void {
    $channel = Channel::factory()->create(['name' => 'Amazon']);

    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'name' => 'Amazon Export',
        'settings' => [
            'channel_name' => 'Amazon',
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'export_enabled' => true,
            'export_field_mapping' => [
                'tracking_number' => 'tracking_number',
                'carrier' => 'carrier',
                'shipment_reference' => 'shipment_reference',
                'amazon_order_id' => 'amazon_order_id',
            ],
        ],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);

    $shipment = Shipment::factory()->create([
        'channel_id' => $channel->id,
        'data_source_id' => $exportSource->id,
        'shipment_reference' => '111-0000000-0000000',
        'metadata' => null,
    ]);

    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK456',
        'carrier' => 'USPS',
        'exported' => false,
    ]);

    $service = new PackageExportService;
    $result = $service->exportPackage($package);

    // Should fail gracefully (no Amazon order ID)
    expect($result->success)->toBeFalse();
    expect($result->errors)->not->toBeEmpty();
    expect($result->errors[0])->toContain('Amazon order ID');
});

it('does not send an amazon confirmation without packed order item identifiers', function (): void {
    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'name' => 'Amazon Export',
        'settings' => [
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'export_enabled' => true,
        ],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource->id,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK123',
        'carrier' => 'USPS',
        'exported' => false,
    ]);

    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    $service = new PackageExportService;
    $result = $service->exportPackage($package);
    $export = PackageExport::query()->where('package_id', $package->id)->firstOrFail();

    expect($result->success)->toBeFalse()
        ->and($result->errors[0])->toContain('no Amazon order items were packed')
        ->and($package->fresh()->exported)->toBeFalse()
        ->and($export->status)->toBe(PackageExportStatus::PermanentlyFailed);
    $this->travel(5)->minutes();
    expect($service->exportUnexported())->not->toHaveKey($package->id);
    Saloon::assertNotSent(ConfirmShipment::class);
});

it('exports legacy amazon packages in sandbox without production item context', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true, 'boolean');
    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => ['marketplace_ids' => ['ATVPDKIKX0DER'], 'export_enabled' => true],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource,
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment,
        'exported' => false,
    ]);
    $legacyItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment,
        'source_item_id' => null,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package,
        'shipment_item_id' => $legacyItem,
        'product_id' => $legacyItem->product_id,
    ]);
    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    $result = (new PackageExportService)->exportPackage($package);

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->exported)->toBeTrue();
    Saloon::assertSent(ConfirmShipment::class);
});

// The sandbox import and the sandbox export are unrelated fixtures, not two halves of
// one order: the import drives Amazon's JP Orders v2026 test case on the FE host, while
// the export posts Amazon's US confirmShipment test case, which only the NA host serves.
// Asserted on the URL the export actually sends, because the pairing reads the other way.
it('sends a sandbox shipment confirmation to the North America host', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true, 'boolean');
    $package = amazonExportPackage(amazonExportDestination());

    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    expect((new PackageExportService)->exportPackage($package)->success)->toBeTrue();

    Saloon::assertSent(fn (ConfirmShipment $request, $response): bool => $response->getPendingRequest()->getUrl()
        === 'https://sandbox.sellingpartnerapi-na.amazon.com/orders/v0/orders/902-1106328-1059050/shipmentConfirmation');
});

it('sends a sandbox order search to the Far East host', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));
    app(SettingsService::class)->set('sandbox_mode', true, 'boolean');

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([sampleAmazonOrder()])]);

    $source = new AmazonSource([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'shipping_method' => null,
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    ShipmentImportService::forSource($source, $this->dataSource)->import();

    Saloon::assertSent(fn (SearchOrders $request, $response): bool => $response->getPendingRequest()->getUrl()
        === 'https://sandbox.sellingpartnerapi-fe.amazon.com/orders/2026-01-01/orders');
});

it('does not send a partial amazon shipment confirmation', function (): void {
    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => ['marketplace_ids' => ['ATVPDKIKX0DER'], 'export_enabled' => true],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource->id,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK123',
        'carrier' => 'USPS',
        'exported' => false,
    ]);
    $mappedItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'source_item_id' => 'AMAZON-ITEM-123',
    ]);
    $unmappedItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'source_item_id' => null,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $mappedItem->id,
        'product_id' => $mappedItem->product_id,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $unmappedItem->id,
        'product_id' => $unmappedItem->product_id,
    ]);

    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    $result = (new PackageExportService)->exportPackage($package);

    expect($result->success)->toBeFalse()
        ->and($result->errors[0])->toContain('every packed item')
        ->and($package->fresh()->exported)->toBeFalse();
    Saloon::assertNotSent(ConfirmShipment::class);
});

it('omits zero quantity package rows from amazon shipment confirmation', function (): void {
    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => ['marketplace_ids' => ['ATVPDKIKX0DER'], 'export_enabled' => true],
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);
    $shipment = Shipment::factory()->create([
        'data_source_id' => $exportSource->id,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK123',
        'carrier' => 'USPS',
    ]);
    $packedItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'source_item_id' => 'PACKED-LINE',
    ]);
    $unpackedItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'source_item_id' => 'UNPACKED-LINE',
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $packedItem->id,
        'product_id' => $packedItem->product_id,
        'quantity' => 1,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $unpackedItem->id,
        'product_id' => $unpackedItem->product_id,
        'quantity' => 0,
    ]);
    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    $result = (new PackageExportService)->exportPackage($package);

    expect($result->success)->toBeTrue();
    Saloon::assertSent(function (ConfirmShipment $request): bool {
        assertMatchesSpApiSchema($request->body()->all(), 'ConfirmShipmentRequest');

        return ($request->body()->all()['packageDetail']['orderItems'] ?? []) === [[
            'orderItemId' => 'PACKED-LINE',
            'quantity' => 1,
        ]];
    });
});

it('imports multiple pages of amazon orders', function (): void {
    $channel = tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    // Sequential mocks: SearchOrders(page1) → SearchOrders(page2)
    // Items are embedded in the order response — no separate fetch needed
    $mockClient = Saloon::fake([
        amazonOrdersResponse(
            [sampleAmazonOrder('111-1111111-1111111')],
            nextToken: 'token_page2'
        ),
        amazonOrdersResponse(
            [sampleAmazonOrder('111-2222222-2222222')],
        ),
    ]);

    $source = new AmazonSource([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'shipping_method' => null,
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    $result = ShipmentImportService::forSource($source, $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(2);
    expect(Shipment::where('shipment_reference', '111-1111111-1111111')->exists())->toBeTrue();
    expect(Shipment::where('shipment_reference', '111-2222222-2222222')->exists())->toBeTrue();

    $searchRequests = collect($mockClient->getRecordedResponses())
        ->map(fn ($response) => $response->getPendingRequest()->getRequest())
        ->filter(fn ($request): bool => $request instanceof SearchOrders)
        ->values();
    $firstQuery = $searchRequests[0]->query()->all();
    $secondQuery = $searchRequests[1]->query()->all();

    expect($secondQuery['paginationToken'])->toBe('token_page2')
        ->and($secondQuery['lastUpdatedAfter'])->toBe($firstQuery['lastUpdatedAfter'])
        ->and($secondQuery['fulfillmentStatuses'])->toBe($firstQuery['fulfillmentStatuses'])
        ->and($secondQuery['maxResultsPerPage'])->toBe(100);
});

it('fills a new product\'s barcode from the catalog on a regular import', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));

    // The first live Buy Shipping order came in through the scheduled import
    // with no barcode, because only the historical import asked the catalog.
    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => amazonCatalogResponse([[
            'asin' => 'B000TEST01',
            'identifiers' => [[
                'marketplaceId' => 'ATVPDKIKX0DER',
                'identifiers' => [
                    ['identifierType' => 'UPC', 'identifier' => '012345678905'],
                ],
            ]],
        ]]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->barcode)->toBe('012345678905')
        ->and(Product::where('sku', 'SKU-200')->firstOrFail()->barcode)->toBeNull();

    Saloon::assertSent(fn (SearchCatalogItems $request): bool => $request->query()->all()['identifiers'] === 'B000TEST01');
});

it('does not ask the catalog about a product that already has a barcode', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));

    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'barcode' => '012345678905',
    ]);

    // A scheduled import sees the same open orders run after run; looking
    // every ASIN up each time would spend the catalog rate limit on nothing.
    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => amazonCatalogResponse(),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->barcode)->toBe('012345678905');

    Saloon::assertNotSent(SearchCatalogItems::class);
});

it('still looks an ASIN up when one of its SKUs lacks a barcode and another has one', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));

    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'barcode' => '012345678905',
    ]);

    // Two seller SKUs listed under the same ASIN, in one order. The first
    // already has its barcode; the second is new and needs the lookup.
    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';
    $order['orderItems'][1]['product']['asin'] = 'B000TEST01';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => amazonCatalogResponse([[
            'asin' => 'B000TEST01',
            'identifiers' => [[
                'marketplaceId' => 'ATVPDKIKX0DER',
                'identifiers' => [
                    ['identifierType' => 'UPC', 'identifier' => '012345678905'],
                ],
            ]],
        ]]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-200')->firstOrFail()->barcode)->toBe('012345678905');

    Saloon::assertSent(fn (SearchCatalogItems $request): bool => $request->query()->all()['identifiers'] === 'B000TEST01');
});

it('does not replace a manually assigned product barcode during catalog enrichment', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));

    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'barcode' => 'MANUAL-BARCODE',
    ]);

    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => amazonCatalogResponse([[
            'asin' => 'B000TEST01',
            'identifiers' => [[
                'marketplaceId' => 'ATVPDKIKX0DER',
                'identifiers' => [
                    ['identifierType' => 'UPC', 'identifier' => '012345678905'],
                ],
            ]],
        ]]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->barcode)->toBe('MANUAL-BARCODE');
});

it('fills a blank part number from the catalog summary', function (array $summary, ?string $expected): void {
    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse([amazonCatalogItem(summary: $summary)]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->manufacturer_part_number)->toBe($expected);
})->with([
    'part number' => [['partNumber' => 'AC-1000', 'modelNumber' => 'M-1'], 'AC-1000'],
    'model number only' => [['modelNumber' => 'M-1'], 'M-1'],
    'neither' => [[], null],
    'trimmed and cut to 100 characters' => [['partNumber' => '  '.str_repeat('X', 120).'  '], str_repeat('X', 100)],
]);

it('skips a catalog part number that names no part', function (array $summary, ?string $expected): void {
    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse([amazonCatalogItem(summary: $summary)]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->manufacturer_part_number)->toBe($expected);
})->with([
    'the ASIN' => [['partNumber' => 'b000test01', 'modelNumber' => 'M-1'], 'M-1'],
    'the brand' => [['partNumber' => 'ACME', 'modelNumber' => 'M-1'], 'M-1'],
    'N/A' => [['partNumber' => 'N/A', 'modelNumber' => 'M-1'], 'M-1'],
    'does not apply' => [['partNumber' => 'Does Not Apply', 'modelNumber' => 'M-1'], 'M-1'],
    'generic' => [['partNumber' => 'Generic', 'modelNumber' => 'M-1'], 'M-1'],
    'only dashes' => [['partNumber' => '---', 'modelNumber' => 'M-1'], 'M-1'],
    'only zeros and dots' => [['partNumber' => '0.00', 'modelNumber' => 'M-1'], 'M-1'],
    'no usable model number' => [['partNumber' => 'N/A', 'modelNumber' => 'unknown'], null],
    // A manufacturer may use the S-PID as the NS-PID.
    'the item\'s own UPC' => [['partNumber' => '012345678905', 'modelNumber' => 'M-1'], '012345678905'],
]);

it('reads the part number from another marketplace when the order\'s has none', function (): void {
    $item = amazonCatalogItem();
    $item['summaries'] = [['marketplaceId' => 'A2EUQ1WTGCTBG2', 'brand' => 'Acme', 'partNumber' => 'AC-CA']];

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse([$item]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->manufacturer_part_number)->toBe('AC-CA');
});

it('fills a book whose ASIN is all digits', function (): void {
    // A book's ASIN is its ISBN-10, which PHP turns into an integer array key.
    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = '3551551677';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => amazonCatalogResponse([
            amazonCatalogItem('3551551677', '9783551551672', ['partNumber' => 'BK-1']),
        ]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    $product = Product::where('sku', 'SKU-100')->firstOrFail();

    expect($product->barcode)->toBe('9783551551672')
        ->and($product->manufacturer_part_number)->toBe('BK-1')
        ->and($product->identifiers_checked_at?->isToday())->toBeTrue();
});

it('records only the returned ASINs as checked when Amazon pages the answer', function (): void {
    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';
    $order['orderItems'][1]['product']['asin'] = 'B000TEST02';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => MockResponse::make([
            'numberOfResults' => 2,
            'pagination' => ['nextToken' => 'page-2'],
            'items' => [amazonCatalogItem(summary: ['partNumber' => 'AC-1000'])],
        ]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    $returned = Product::where('sku', 'SKU-100')->firstOrFail();

    expect($returned->manufacturer_part_number)->toBe('AC-1000')
        ->and($returned->identifiers_checked_at?->isToday())->toBeTrue()
        ->and(Product::where('sku', 'SKU-200')->firstOrFail()->identifiers_checked_at)->toBeNull();
});

it('keeps a part number already on the product', function (): void {
    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'barcode' => null,
        'manufacturer_part_number' => 'HAND-ENTERED',
    ]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse([amazonCatalogItem(summary: ['partNumber' => 'AC-1000'])]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    $product = Product::where('sku', 'SKU-100')->firstOrFail();

    expect($product->manufacturer_part_number)->toBe('HAND-ENTERED')
        ->and($product->barcode)->toBe('012345678905');
});

it('looks up a product with a barcode but no part number, and not one with both', function (?string $partNumber, bool $lookedUp): void {
    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'barcode' => '012345678905',
        'manufacturer_part_number' => $partNumber,
    ]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse([amazonCatalogItem(summary: ['partNumber' => 'AC-1000'])]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    if ($lookedUp) {
        Saloon::assertSent(SearchCatalogItems::class);
    } else {
        Saloon::assertNotSent(SearchCatalogItems::class);
    }

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->manufacturer_part_number)->toBe($partNumber ?? 'AC-1000');
})->with([
    'barcode only' => [null, true],
    'both' => ['MPN-1', false],
]);

it('does not look a product up again within thirty days of the catalog answering', function (int $daysAgo, bool $lookedUp): void {
    $checkedAt = now()->subDays($daysAgo)->startOfSecond();
    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'barcode' => null,
        'manufacturer_part_number' => null,
        'identifiers_checked_at' => $checkedAt,
    ]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse(),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    $stamp = Product::where('sku', 'SKU-100')->firstOrFail()->identifiers_checked_at;

    if ($lookedUp) {
        Saloon::assertSent(SearchCatalogItems::class);
        expect($stamp->isToday())->toBeTrue();
    } else {
        Saloon::assertNotSent(SearchCatalogItems::class);
        expect($stamp->equalTo($checkedAt))->toBeTrue();
    }
})->with([
    'checked 10 days ago' => [10, false],
    'checked 40 days ago' => [40, true],
]);

it('leaves the check stamp alone when the catalog lookup fails', function (): void {
    $checkedAt = now()->subDays(40)->startOfSecond();
    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'barcode' => null,
        'manufacturer_part_number' => null,
        'identifiers_checked_at' => $checkedAt,
    ]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => MockResponse::make(['errors' => [['code' => 'InternalFailure']]], 500),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    Saloon::assertSent(SearchCatalogItems::class);
    expect(Product::where('sku', 'SKU-100')->firstOrFail()->identifiers_checked_at->equalTo($checkedAt))->toBeTrue();
});

it('stamps a new SKU on the import that creates its product', function (): void {
    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse(),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->identifiers_checked_at?->isToday())->toBeTrue()
        // SKU-200 has no ASIN, so the catalog was never asked about it.
        ->and(Product::where('sku', 'SKU-200')->firstOrFail()->identifiers_checked_at)->toBeNull();
});

it('does not count a product as updated when only its check stamp changed', function (): void {
    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-100',
        'name' => 'Test Product',
        'barcode' => '012345678905',
        'manufacturer_part_number' => null,
        'active' => true,
    ]);
    Product::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'sku' => 'SKU-200',
        'name' => 'Another Product',
        'active' => true,
    ]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse(),
    ]);

    $result = ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Product::where('sku', 'SKU-100')->firstOrFail()->identifiers_checked_at?->isToday())->toBeTrue()
        ->and($result->productsUpdated)->toBe(0);
});

it('skips the catalog lookup when imports do not update products', function (): void {
    config(['shipment-import.behavior.auto_update_products' => false]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderWithCatalogItem()]),
        SearchCatalogItems::class => amazonCatalogResponse(),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    Saloon::assertNotSent(SearchCatalogItems::class);
});

it('does not ask the catalog about an item with no SKU', function (): void {
    $order = sampleAmazonOrder();
    $order['orderItems'] = [$order['orderItems'][0]];
    $order['orderItems'][0]['product'] = ['asin' => 'B000TEST01', 'title' => 'Test Product'];

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => amazonCatalogResponse(),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    Saloon::assertNotSent(SearchCatalogItems::class);
});

it('preserves an existing buyer email when Amazon omits buyer data', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));

    Shipment::factory()->create([
        'client_id' => $this->dataSource->client_id,
        'data_source_id' => $this->dataSource->id,
        'source_record_id' => '111-2222222-3333333',
        'shipment_reference' => '111-2222222-3333333',
        'status' => ShipmentStatus::Open,
        'email' => 'preserve@example.com',
    ]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([sampleAmazonOrder()]),
    ]);

    ShipmentImportService::forRecord($this->dataSource)->import();

    expect(Shipment::where('source_record_id', '111-2222222-3333333')->value('email'))
        ->toBe('preserve@example.com');
});

it('batches Amazon catalog lookups into at most twenty ASINs', function (): void {
    Sleep::fake();
    // Requests are paced from when the last one started; with the clock
    // stopped, no latency counts toward the interval, so the wait is all of it.
    $this->freezeTime();

    $order = sampleAmazonOrder();
    $order['orderItems'] = collect(range(1, 21))->map(fn (int $number): array => [
        'product' => [
            'asin' => 'B'.str_pad((string) $number, 9, '0', STR_PAD_LEFT),
            'sellerSku' => 'SKU-'.$number,
            'title' => 'Product '.$number,
        ],
        'quantityOrdered' => 1,
        'fulfillment' => ['quantityFulfilled' => 0],
    ])->all();

    $mockClient = Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => amazonCatalogResponse(headers: ['x-amzn-RateLimit-Limit' => '4']),
    ]);

    $source = new AmazonSource([
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
    ]);

    expect($source->fetchShipments())->toHaveCount(1);

    $catalogRequests = collect($mockClient->getRecordedResponses())
        ->map(fn ($response) => $response->getPendingRequest()->getRequest())
        ->filter(fn ($request): bool => $request instanceof SearchCatalogItems)
        ->values();
    $firstQuery = $catalogRequests[0]->query()->all();

    expect($catalogRequests)->toHaveCount(2)
        ->and($catalogRequests[0]->resolveEndpoint())->toBe('/catalog/2022-04-01/items')
        ->and($firstQuery['marketplaceIds'])->toBe('ATVPDKIKX0DER')
        ->and($firstQuery['identifiersType'])->toBe('ASIN')
        ->and($firstQuery['includedData'])->toBe('identifiers,summaries')
        ->and($firstQuery['pageSize'])->toBe(20)
        ->and(explode(',', $firstQuery['identifiers']))->toHaveCount(20)
        ->and(explode(',', $catalogRequests[1]->query()->all()['identifiers']))->toHaveCount(1);

    Sleep::assertSlept(
        fn ($duration): bool => $duration->totalMilliseconds === 250.0,
        times: 1,
    );
});

it('continues an Amazon order import when the catalog lookup fails', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));

    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
        SearchCatalogItems::class => MockResponse::make(['errors' => [['code' => 'Unauthorized']]], 403),
    ]);

    $source = new AmazonSource([
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
    ]);

    $result = ShipmentImportService::forSource($source, $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(1)
        ->and($result->itemsCreated)->toBe(2)
        ->and($result->errors)->toBeEmpty()
        ->and(Product::where('sku', 'SKU-100')->firstOrFail()->barcode)->toBeNull();
});

it('backs off and recovers when Amazon rate limits a catalog lookup', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));
    Sleep::fake();

    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['asin'] = 'B000TEST01';

    Saloon::fake([
        amazonOrdersResponse([$order]),
        MockResponse::make(['errors' => [['code' => 'QuotaExceeded']]], 429, ['x-amzn-RateLimit-Limit' => '2', 'Retry-After' => '3']),
        MockResponse::make(['errors' => [['code' => 'QuotaExceeded']]], 429, ['x-amzn-RateLimit-Limit' => '2']),
        MockResponse::make(['errors' => [['code' => 'QuotaExceeded']]], 429, ['x-amzn-RateLimit-Limit' => '2']),
        amazonCatalogResponse([
            [
                'asin' => 'B000TEST01',
                'identifiers' => [
                    [
                        'marketplaceId' => 'ATVPDKIKX0DER',
                        'identifiers' => [
                            ['identifierType' => 'UPC', 'identifier' => '012345678905'],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $source = new AmazonSource([
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
    ]);

    $result = ShipmentImportService::forSource($source, $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(1)
        ->and($result->errors)->toBeEmpty()
        ->and(Product::where('sku', 'SKU-100')->firstOrFail()->barcode)->toBe('012345678905');

    Sleep::assertSequence([
        Sleep::for(3)->seconds(),
        Sleep::for(1)->second(),
        Sleep::for(2)->seconds(),
    ]);
});

it('validates amazon configuration requires credentials', function (): void {
    $source = new AmazonSource([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    expect(fn () => $source->validateConfiguration())
        ->toThrow(InvalidArgumentException::class, 'client credentials');
});

it('validates amazon configuration requires mfa to be enabled', function (): void {
    Setting::where('key', 'require_mfa')->delete();
    app(SettingsService::class)->clearCache();

    $source = new AmazonSource([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    expect(fn () => $source->validateConfiguration())
        ->toThrow(RuntimeException::class, 'Multi-factor authentication must be enabled');
});

it('imports sandbox order with full quantities even when already fulfilled', function (): void {
    $channel = tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    app(SettingsService::class)->set('sandbox_mode', true);

    // Sandbox order where items are already fulfilled
    $order = sampleAmazonOrder();
    $order['orderItems'] = [
        [
            'product' => [
                'sellerSku' => 'SKU-100',
                'title' => 'Fulfilled Item',
            ],
            'quantityOrdered' => 3,
            'fulfillment' => ['quantityFulfilled' => 3],
            'proceeds' => [
                'breakdowns' => [
                    [
                        'type' => 'ITEM',
                        'subtotal' => ['amount' => '30.00', 'currencyCode' => 'USD'],
                    ],
                ],
            ],
        ],
    ];

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
    ]);

    $source = new AmazonSource([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'shipping_method' => null,
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    $result = ShipmentImportService::forSource($source, $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(1);

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->first();
    // In sandbox mode, full quantityOrdered (3) is used, not 0
    expect((float) $shipment->value)->toBe(30.0);

    $lineItem = $shipment->shipmentItems->first();
    expect($lineItem->quantity)->toBe(3);
    expect((float) $lineItem->value)->toBe(10.0);
});

it('calculates item unit prices correctly from proceeds breakdowns', function (): void {
    $channel = tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $order = sampleAmazonOrder();
    $order['orderItems'] = [
        [
            'product' => [
                'sellerSku' => 'SKU-300',
                'title' => 'Bulk Item',
            ],
            'quantityOrdered' => 4,
            'fulfillment' => ['quantityFulfilled' => 1],
            'proceeds' => [
                'breakdowns' => [
                    [
                        'type' => 'ITEM',
                        'subtotal' => ['amount' => '40.00', 'currencyCode' => 'USD'],
                    ],
                ],
            ],
        ],
    ];

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$order]),
    ]);

    $source = new AmazonSource([
        'source_type' => AmazonSource::class,
        'enabled' => true,
        'channel_name' => 'Amazon',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'test-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'shipping_method' => null,
        'lookback_days' => 30,
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    $result = ShipmentImportService::forSource($source, $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(1);

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->first();
    // Unit price = 40/4 = 10, qty remaining = 3, total = 30
    expect((float) $shipment->value)->toBe(30.0);

    $lineItem = $shipment->shipmentItems->first();
    expect($lineItem->quantity)->toBe(3);
    expect((float) $lineItem->value)->toBe(10.0);
});

it('validates when per-source client_id and client_secret are present without tenant credentials', function (): void {
    $source = new AmazonSource([
        'client_id' => 'per_source_client_id',
        'client_secret' => 'per_source_client_secret',
        'refresh_token' => 'per_source_refresh_token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'channel_name' => 'Amazon',
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    $source->validateConfiguration();
    expect(true)->toBeTrue();
});

it('refreshes an OAuth-connected Amazon source through polybag-connect', function (): void {
    config([
        'services.oauth.broker_url' => 'https://connect.polybag.app',
        'services.oauth.broker_secret' => 'broker-secret',
        'services.oauth.instance_id' => 'test-instance',
    ]);
    Cache::forget('amazon_sp_api_access_token_'.md5('oauth-refresh-token'));

    Http::fake([
        'connect.polybag.app/oauth/sp-api/refresh' => Http::response([
            'access_token' => 'broker-access-token',
            'expires_in' => 3600,
        ]),
    ]);
    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse(),
    ]);

    $source = new AmazonSource([
        'auth_mode' => 'authorization_code',
        'refresh_token' => 'oauth-refresh-token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'channel_name' => 'Amazon',
        'lookback_days' => 30,
    ]);

    $source->validateConfiguration();
    $source->fetchShipments();

    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://connect.polybag.app/oauth/sp-api/refresh'
            && $request['refresh_token'] === 'oauth-refresh-token'
            && $request['instance_id'] === 'test-instance'
            && $request['signature'] === hash_hmac('sha256', 'oauth-refresh-token', 'broker-secret');
    });
});

it('persists a rotated Amazon refresh token returned by polybag-connect', function (): void {
    config([
        'services.oauth.broker_url' => 'https://connect.polybag.app',
        'services.oauth.broker_secret' => 'broker-secret',
        'services.oauth.instance_id' => 'test-instance',
    ]);
    $dataSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => [
            'auth_mode' => 'authorization_code',
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'channel_name' => 'Amazon',
        ],
        'secret_settings' => ['refresh_token' => 'old-refresh-token'],
    ]);
    Cache::forget('amazon_sp_api_access_token_'.md5('old-refresh-token'));
    Cache::forget('amazon_sp_api_access_token_'.md5('rotated-refresh-token'));

    Http::fake([
        'connect.polybag.app/oauth/sp-api/refresh' => Http::response([
            'access_token' => 'broker-access-token',
            'refresh_token' => 'rotated-refresh-token',
            'expires_in' => 3600,
        ]),
    ]);
    Saloon::fake([
        amazonOrdersResponse(nextToken: 'second-page'),
        amazonOrdersResponse(),
    ]);

    $source = app(DataSourceFactory::class)->make($dataSource);
    $source->fetchShipments();

    expect($dataSource->refresh()->secret('refresh_token'))->toBe('rotated-refresh-token')
        ->and(Cache::get('amazon_sp_api_access_token_'.md5('old-refresh-token')))->toBeNull()
        ->and(Cache::get('amazon_sp_api_access_token_'.md5('rotated-refresh-token')))->toBe('broker-access-token');
    Http::assertSentCount(1);
    Saloon::assertSentCount(2);
});

it('reuses the rotated-token cache when Amazon headers are resolved again', function (): void {
    config([
        'services.oauth.broker_url' => 'https://connect.polybag.app',
        'services.oauth.broker_secret' => 'broker-secret',
        'services.oauth.instance_id' => 'test-instance',
    ]);
    $dataSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'settings' => ['auth_mode' => 'authorization_code'],
        'secret_settings' => ['refresh_token' => 'old-refresh-token'],
    ]);
    Cache::forget('amazon_sp_api_access_token_'.md5('old-refresh-token'));
    Cache::forget('amazon_sp_api_access_token_'.md5('rotated-refresh-token'));

    Http::fake([
        'connect.polybag.app/oauth/sp-api/refresh' => Http::response([
            'access_token' => 'broker-access-token',
            'refresh_token' => 'rotated-refresh-token',
            'expires_in' => 3600,
        ]),
    ]);

    $connector = new class(baseUrl: 'https://sellingpartnerapi-na.amazon.com', sandboxUrl: 'https://sandbox.sellingpartnerapi-na.amazon.com', clientId: '', clientSecret: '', refreshToken: 'old-refresh-token', authMode: 'authorization_code', dataSourceId: $dataSource->id) extends AmazonSpApiConnector
    {
        public function accessTokenHeader(): string
        {
            return $this->defaultHeaders()['x-amz-access-token'];
        }
    };

    expect($connector->accessTokenHeader())->toBe('broker-access-token')
        ->and($connector->accessTokenHeader())->toBe('broker-access-token');
    Http::assertSentCount(1);
});

it('fails validation when only per-source client_id but no client_secret and no tenant credentials', function (): void {
    $source = new AmazonSource([
        'client_id' => 'per_source_client_id',
        'refresh_token' => 'per_source_refresh_token',
        'marketplace_ids' => ['ATVPDKIKX0DER'],
        'channel_name' => 'Amazon',
        'export' => ['enabled' => false, 'field_mapping' => []],
    ]);

    // client_secret is absent, so the source has no usable credentials.
    expect(fn () => $source->validateConfiguration())
        ->toThrow(InvalidArgumentException::class, 'client credentials');
});

// ── FBA (Amazon-fulfilled) orders ─────────────────────────────────────────────

it('skips Amazon-fulfilled orders by default', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $fba = sampleAmazonOrder('111-4444444-4444444');
    $fba['fulfillment']['fulfilledBy'] = 'AMAZON';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([sampleAmazonOrder(), $fba]),
    ]);

    $result = ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(1)
        ->and($result->errors)->toBeEmpty()
        ->and(Shipment::where('shipment_reference', '111-4444444-4444444')->exists())->toBeFalse()
        ->and(Shipment::where('shipment_reference', '111-2222222-3333333')->exists())->toBeTrue();
});

it('imports Amazon-fulfilled orders when the source opts in, and marks them', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($c) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $c->id]));

    $fba = sampleAmazonOrder('111-4444444-4444444');
    $fba['fulfillment']['fulfilledBy'] = 'AMAZON';

    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$fba])]);

    $result = ShipmentImportService::forSource(
        amazonSourceForTest(['import_fba_orders' => true]),
        $this->dataSource,
    )->import();

    expect($result->shipmentsCreated)->toBe(1);

    $shipment = Shipment::where('shipment_reference', '111-4444444-4444444')->firstOrFail();

    expect($shipment->metadata['amazon_fulfilled_by'])->toBe('AMAZON')
        ->and($shipment->isAmazonFulfilled())->toBeTrue();
});

/**
 * A shipped, unexported package on an FBA-flagged Amazon order, wired to an
 * export destination. Returns the package.
 */
function amazonFbaPackageForExport(array $sourceSettings = []): Package
{
    $channel = Channel::factory()->create(['name' => 'Amazon']);

    $exportSource = DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'name' => 'Amazon Export',
        'settings' => array_merge([
            'channel_name' => 'Amazon',
            'marketplace_ids' => ['ATVPDKIKX0DER'],
            'export_enabled' => true,
            'export_field_mapping' => [
                'tracking_number' => 'tracking_number',
                'carrier' => 'carrier',
                'shipment_reference' => 'shipment_reference',
                'amazon_order_id' => 'amazon_order_id',
            ],
        ], $sourceSettings),
        'secret_settings' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ],
    ]);

    $shipment = Shipment::factory()->create([
        'channel_id' => $channel->id,
        'data_source_id' => $exportSource->id,
        'shipment_reference' => '111-4444444-4444444',
        'metadata' => [
            'amazon_order_id' => '111-4444444-4444444',
            'amazon_fulfilled_by' => 'AMAZON',
        ],
    ]);

    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => 'TRACK-FBA',
        'carrier' => 'USPS',
        'service' => 'Priority Mail',
        'exported' => false,
        'shipped_at' => '2026-08-07 15:30:00',
    ]);

    $product = Product::factory()->create();
    $shipmentItem = $shipment->shipmentItems()->create([
        'product_id' => $product->id,
        'source_item_id' => 'AMAZON-ITEM-FBA',
        'quantity' => 1,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    return $package;
}

it('refuses to confirm a shipment for an Amazon-fulfilled order', function (): void {
    $package = amazonFbaPackageForExport();

    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    $result = (new PackageExportService)->exportPackage($package);

    expect($result->success)->toBeFalse()
        ->and($result->errors[0])->toContain('fulfilled by Amazon (FBA)');

    // Permanent, so it is not left to retry against an order Amazon will never accept.
    expect($package->fresh()->exported)->toBeFalse();
    Saloon::assertNotSent(ConfirmShipment::class);
});

it('refuses an FBA order permanently even when the source credentials are missing', function (): void {
    // Credentials are absent, so validateExportConfiguration() would throw a
    // retryable InvalidArgumentException. The FBA refusal has to win, or the
    // export retries 32 times for a confirmation that can never be valid.
    $package = amazonFbaPackageForExport();
    $package->shipment->dataSource->update(['secret_settings' => []]);

    $result = (new PackageExportService)->exportPackage($package);

    expect($result->success)->toBeFalse()
        ->and($result->errors[0])->toContain('fulfilled by Amazon (FBA)')
        ->and($result->errors[0])->not->toContain('credentials are not configured');

    $export = PackageExport::where('package_id', $package->id)->firstOrFail();

    expect($export->status)->toBe(PackageExportStatus::PermanentlyFailed);
});

it('refuses an FBA order rather than silently passing it as a Buy Shipping label', function (): void {
    // Both flags set is a contradiction: Amazon does not fulfill an order we
    // bought postage for. It must not be recorded as a successful export.
    $package = amazonFbaPackageForExport();
    $package->update([
        'metadata' => array_merge($package->metadata ?? [], [
            AmazonBuyShippingAdapter::SHIPMENT_ID_KEY => 'amzn-shipment-id',
        ]),
    ]);

    $result = (new PackageExportService)->exportPackage($package);

    expect($result->success)->toBeFalse()
        ->and($result->errors[0])->toContain('fulfilled by Amazon (FBA)')
        ->and($package->fresh()->exported)->toBeFalse();
});

// ── One connection, several marketplaces (`connection-identity/01`) ─────────────

/**
 * An order placed in a marketplace, as Orders v2026-01-01 reports it.
 */
function amazonOrderInMarketplace(string $orderId, string $marketplaceId, ?string $asin = null): array
{
    $order = sampleAmazonOrder($orderId);
    $order['salesChannel'] = ['channelName' => 'Amazon', 'marketplaceId' => $marketplaceId];

    if ($asin !== null) {
        $order['orderItems'][0]['product']['asin'] = $asin;
    }

    return $order;
}

it('imports every selected marketplace in one search and records each order\'s marketplace', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));
    $this->dataSource->update(['settings' => [...$this->dataSource->settings, 'marketplace_ids' => ['ATVPDKIKX0DER', 'A2EUQ1WTGCTBG2']]]);

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([
            amazonOrderInMarketplace('111-0000000-0000001', 'ATVPDKIKX0DER'),
            amazonOrderInMarketplace('702-0000000-0000002', 'A2EUQ1WTGCTBG2'),
        ]),
    ]);

    ShipmentImportService::forRecord($this->dataSource->fresh())->import();

    expect(Shipment::where('source_record_id', '111-0000000-0000001')->sole()->amazonMarketplaceId())->toBe('ATVPDKIKX0DER')
        ->and(Shipment::where('source_record_id', '702-0000000-0000002')->sole()->amazonMarketplaceId())->toBe('A2EUQ1WTGCTBG2');

    Saloon::assertSentCount(1);
    Saloon::assertSent(fn (SearchOrders $request): bool => $request->query()->all()['marketplaceIds'] === 'ATVPDKIKX0DER,A2EUQ1WTGCTBG2');
});

it('looks each ASIN up in the catalog of the marketplace its order was placed in', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));
    $this->dataSource->update(['settings' => [...$this->dataSource->settings, 'marketplace_ids' => ['ATVPDKIKX0DER', 'A2EUQ1WTGCTBG2']]]);
    $us = amazonOrderInMarketplace('111-0000000-0000001', 'ATVPDKIKX0DER', 'B000USONLY');
    $canada = amazonOrderInMarketplace('702-0000000-0000002', 'A2EUQ1WTGCTBG2', 'B000CAONLY');
    $canada['orderItems'][0]['product']['sellerSku'] = 'SKU-CA';

    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([$us, $canada]),
        SearchCatalogItems::class => amazonCatalogResponse(),
    ]);

    ShipmentImportService::forRecord($this->dataSource->fresh())->import();

    foreach (['B000USONLY' => 'ATVPDKIKX0DER', 'B000CAONLY' => 'A2EUQ1WTGCTBG2'] as $asin => $marketplaceId) {
        Saloon::assertSent(fn (mixed $request): bool => $request instanceof SearchCatalogItems
            && $request->query()->all()['identifiers'] === $asin
            && $request->query()->all()['marketplaceIds'] === $marketplaceId);
    }
});

it('looks an ASIN ordered in two marketplaces up once, in the primary, keeping its barcode', function (): void {
    tap(Channel::factory()->create(['name' => 'Amazon']), fn ($channel) => ChannelAlias::create(['reference' => 'Amazon', 'channel_id' => $channel->id]));
    $this->dataSource->update(['settings' => [...$this->dataSource->settings, 'marketplace_ids' => ['ATVPDKIKX0DER', 'A2EUQ1WTGCTBG2']]]);

    // The Canadian order comes first; Canada's catalog has nothing for the ASIN.
    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([
            amazonOrderInMarketplace('702-0000000-0000002', 'A2EUQ1WTGCTBG2', 'B000TEST01'),
            amazonOrderInMarketplace('111-0000000-0000001', 'ATVPDKIKX0DER', 'B000TEST01'),
        ]),
        SearchCatalogItems::class => fn (mixed $pendingRequest): MockResponse => $pendingRequest->getRequest()->query()->all()['marketplaceIds'] === 'ATVPDKIKX0DER'
            ? amazonCatalogResponse([amazonCatalogItem('B000TEST01', '012345678905')])
            : amazonCatalogResponse(),
    ]);

    ShipmentImportService::forRecord($this->dataSource->fresh())->import();

    expect(Product::where('sku', 'SKU-100')->sole()->barcode)->toBe('012345678905');
    Saloon::assertSent(fn (mixed $request): bool => $request instanceof SearchCatalogItems
        && $request->query()->all()['marketplaceIds'] === 'ATVPDKIKX0DER');
    Saloon::assertNotSent(fn (mixed $request): bool => $request instanceof SearchCatalogItems
        && $request->query()->all()['marketplaceIds'] === 'A2EUQ1WTGCTBG2');
});

it('confirms a shipment to its order\'s marketplace, even one the connection no longer imports, else to the primary', function (?string $orderMarketplace, string $confirmedTo): void {
    $exportSource = amazonExportDestination();
    $package = amazonExportPackage($exportSource);
    $package->shipment->update(['metadata' => [
        ...$package->shipment->metadata,
        ...($orderMarketplace === null ? [] : ['amazon_sales_channel' => ['channelName' => 'Amazon.ca', 'marketplaceId' => $orderMarketplace]]),
    ]]);

    Saloon::fake([ConfirmShipment::class => amazonConfirmShipmentResponse()]);

    expect((new PackageExportService)->exportPackage($package->fresh())->success)->toBeTrue();

    Saloon::assertSent(fn (ConfirmShipment $request): bool => $request->body()->all()['marketplaceId'] === $confirmedTo);
})->with([
    'the order\'s own' => ['A2EUQ1WTGCTBG2', 'A2EUQ1WTGCTBG2'],
    'none recorded' => [null, 'ATVPDKIKX0DER'],
]);

/**
 * @param  array<string, mixed>  $order
 * @param  list<string>  $currencies  The currency of each item's ITEM proceeds, in order
 * @return array<string, mixed>
 */
function amazonOrderPricedIn(array $order, array $currencies): array
{
    foreach ($currencies as $index => $currency) {
        $order['orderItems'][$index]['proceeds']['breakdowns'][0]['subtotal']['currencyCode'] = $currency;
    }

    return $order;
}

it('imports an order priced in CAD with its currency and its CAD amounts', function (): void {
    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderPricedIn(sampleAmazonOrder(), ['CAD', 'CAD'])]),
    ]);

    $result = ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    $shipment = Shipment::where('shipment_reference', '111-2222222-3333333')->firstOrFail();

    expect($result->errors)->toBeEmpty()
        ->and($shipment->currency)->toBe('CAD')
        ->and((float) $shipment->value)->toBe(85.0)
        ->and($shipment->shipmentItems->sortBy('source_item_id')->map(fn (ShipmentItem $item): float => (float) $item->value)->values()->all())
        ->toBe([25.0, 10.0]);
});

it('imports an order whose proceeds carry no currency code as USD', function (): void {
    $order = sampleAmazonOrder();
    unset($order['orderItems'][0]['proceeds']['breakdowns'][0]['subtotal']['currencyCode'], $order['orderItems'][1]['proceeds']['breakdowns'][0]['subtotal']['currencyCode']);
    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    expect(Shipment::where('shipment_reference', '111-2222222-3333333')->value('currency'))->toBe('USD');
});

it('fails the row of an order whose items are priced in more than one currency, rather than summing them', function (): void {
    Saloon::fake([
        SearchOrders::class => amazonOrdersResponse([amazonOrderPricedIn(sampleAmazonOrder(), ['USD', 'CAD'])]),
    ]);

    $result = ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    expect($result->shipmentsCreated)->toBe(0)
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toContain('more than one currency (CAD, USD)')
        ->and(Shipment::where('shipment_reference', '111-2222222-3333333')->exists())->toBeFalse();
});

it('truncates product titles longer than 255 characters on order import', function (): void {
    $order = sampleAmazonOrder();
    $order['orderItems'][0]['product']['title'] = str_repeat('A', 300);
    Saloon::fake([SearchOrders::class => amazonOrdersResponse([$order])]);

    $result = ShipmentImportService::forSource(amazonSourceForTest(), $this->dataSource)->import();

    expect($result->errors)->toBeEmpty()
        ->and(mb_strlen((string) Product::where('sku', 'SKU-100')->sole()->name))->toBe(255);
});
