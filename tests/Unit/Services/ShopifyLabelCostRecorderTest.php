<?php

use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\LabelBatchItemStatus;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\VoidReason;
use App\Http\Integrations\Shopify\Requests\GraphQL;
use App\Models\DataSource;
use App\Models\LabelBatch;
use App\Models\LabelBatchItem;
use App\Models\Package;
use App\Models\Shipment;
use App\Services\ShopifyLabelCostRecorder;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function (): void {
    $this->recorder = app(ShopifyLabelCostRecorder::class);
});

/**
 * A Shopify-bought package whose shipment knows its order.
 */
function costlessShopifyPackage(array $attributes = []): Package
{
    $package = shippedShopifyPackage($attributes);

    $package->shipment->update(['metadata' => array_merge($package->shipment->metadata ?? [], [
        'shopify_order_id' => 'gid://shopify/Order/500',
    ])]);

    return $package->refresh();
}

/**
 * One `shipping_label_created_success` event, shaped as the Admin API returns it.
 *
 * @return array<string, mixed>
 */
function labelPurchaseEvent(
    string $message = 'PolyBag purchased a shipping label for $5.97.',
    int $labelId = 1,
    ?string $trackingNumber = '9400111899223197428490',
): array {
    $pairs = [[
        'type' => 'key_value_pair',
        'key' => [['type' => 'text', 'content' => 'Carrier', 'options' => []]],
        'value' => [['type' => 'text', 'content' => 'USPS Ground Advantage', 'options' => []]],
        'options' => [],
    ]];

    if ($trackingNumber !== null) {
        $pairs[] = [
            'type' => 'key_value_pair',
            'key' => [['type' => 'text', 'content' => 'Tracking number', 'options' => []]],
            'value' => [['type' => 'text', 'content' => $trackingNumber, 'options' => []]],
            'options' => [],
        ];
    }

    return [
        'action' => 'shipping_label_created_success',
        'message' => $message,
        'arguments' => [$labelId, 'shipping_label_1001.pdf', 'api_client_id', 9],
        // A JSON string, not an object: that is how the field comes back.
        'additionalContent' => json_encode(['root_component' => [
            'type' => 'root_component',
            'content' => [['type' => 'key_value_list', 'content' => $pairs, 'options' => []]],
        ]]),
    ];
}

/**
 * @param  array<int, array<string, mixed>>  $events
 */
function labelEventsResponse(array $events, string $currency = 'USD', string $moneyFormat = '${{amount}}'): MockResponse
{
    return MockResponse::make(['data' => [
        'shop' => ['currencyCode' => $currency, 'currencyFormats' => ['moneyFormat' => $moneyFormat]],
        'order' => ['events' => ['nodes' => $events]],
    ]]);
}

/**
 * A Shopify-bought package attributed to a batch, with its settled batch item.
 *
 * @return array{package: Package, item: LabelBatchItem}
 */
function batchedShopifyPackage(
    LabelBatch $batch,
    DataSource $source,
    string $orderId,
    int $labelId,
    string $trackingNumber,
    ?float $itemCost = null,
): array {
    $shipment = Shipment::factory()->create([
        'data_source_id' => $source->id,
        'metadata' => [
            'shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/'.$labelId,
            'shopify_order_id' => $orderId,
        ],
    ]);

    $package = Package::factory()->create([
        'shipment_id' => $shipment->id,
        'carrier' => 'USPS',
        'service' => 'Ground Advantage',
        'postage_source' => PostageSource::PostageDataSource,
        'postage_data_source_id' => $source->id,
        'tracking_number' => $trackingNumber,
        'status' => PackageStatus::Shipped,
        'shipped_at' => now(),
        'label_data' => base64_encode('LABEL-BYTES'),
        'metadata' => ['shopify_shipping_label_id' => 'gid://shopify/ShippingLabel/'.$labelId],
    ]);

    $package->labels()->sole()->update(['label_batch_id' => $batch->id]);

    $item = LabelBatchItem::factory()->create([
        'label_batch_id' => $batch->id,
        'shipment_id' => $shipment->id,
        'package_id' => $package->id,
        'status' => LabelBatchItemStatus::Success,
        'tracking_number' => $trackingNumber,
        'carrier' => 'USPS',
        'service' => 'Ground Advantage',
        'cost' => $itemCost,
    ]);

    return ['package' => $package->refresh(), 'item' => $item];
}

it('records the timeline price on the label and the package', function (): void {
    $package = costlessShopifyPackage();

    Saloon::fake([labelEventsResponse([labelPurchaseEvent()])]);

    $result = $this->recorder->sync();

    expect($result)->toMatchArray(['checked' => 1, 'costed' => 1, 'failed' => 0])
        ->and($package->labels()->sole()->cost)->toBe('5.97')
        ->and($package->refresh()->cost)->toBe('5.97');
});

it('asks for the timeline in English, whatever the shop speaks', function (): void {
    costlessShopifyPackage();

    Saloon::fake([labelEventsResponse([labelPurchaseEvent()])]);

    $this->recorder->sync();

    Saloon::assertSent(fn (GraphQL $request): bool => $request->headers()->get('Accept-Language') === 'en');
});

it('matches the event to the label by ID, not by order', function (): void {
    $package = costlessShopifyPackage();

    // Another purchase on the same order — a voided earlier label, or a
    // second package — must not lend this one its price.
    Saloon::fake([labelEventsResponse([
        labelPurchaseEvent('PolyBag purchased a shipping label for $20.94.', 2, '1Z0000000000000000'),
        labelPurchaseEvent('PolyBag purchased a shipping label for $5.97.', 1),
    ])]);

    $this->recorder->sync();

    expect($package->refresh()->cost)->toBe('5.97');
});

it('leaves the cost null when no event names the label', function (): void {
    $package = costlessShopifyPackage();

    Saloon::fake([labelEventsResponse([labelPurchaseEvent(labelId: 2)])]);

    $result = $this->recorder->sync();

    expect($result['costed'])->toBe(0)
        ->and($package->refresh()->cost)->toBeNull();
});

it('refuses a match whose event names a different tracking number', function (): void {
    $package = costlessShopifyPackage();

    Saloon::fake([labelEventsResponse([labelPurchaseEvent(trackingNumber: '9400100000000000000000')])]);

    $this->recorder->sync();

    expect($package->refresh()->cost)->toBeNull();
});

it('records nothing for a label priced in another currency', function (): void {
    $package = costlessShopifyPackage();

    Saloon::fake([labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for £2.24 GBP.')])]);

    $this->recorder->sync();

    expect($package->refresh()->cost)->toBeNull();
});

it('records nothing for a bare amount in a shop that does not bill in USD', function (): void {
    $package = costlessShopifyPackage();

    // A CAD shop prints its own currency bare, with the same glyph.
    Saloon::fake([labelEventsResponse([labelPurchaseEvent()], 'CAD', '${{amount}}')]);

    $this->recorder->sync();

    expect($package->refresh()->cost)->toBeNull();
});

it('puts a voided label\'s cost on the label but not on the package', function (): void {
    $package = costlessShopifyPackage();
    $package->clearShipping(VoidReason::VoidedUpstream);

    Saloon::fake([labelEventsResponse([labelPurchaseEvent()])]);

    $this->recorder->sync();

    expect($package->labels()->sole()->cost)->toBe('5.97')
        ->and($package->refresh()->cost)->toBeNull();
});

it('never overwrites a cost already recorded', function (): void {
    $package = costlessShopifyPackage(['cost' => 7.5]);

    Saloon::fake([]);

    $result = $this->recorder->sync();

    expect($result['checked'])->toBe(0)
        ->and($package->refresh()->cost)->toBe('7.50');
});

it('stops asking about labels older than the window', function (): void {
    costlessShopifyPackage(['shipped_at' => now()->subDays(8)]);

    Saloon::fake([]);

    expect($this->recorder->candidates())->toBeEmpty()
        ->and($this->recorder->candidates(days: 10))->toHaveCount(1);
});

it('does not use the credentials of a disabled connection', function (): void {
    $package = costlessShopifyPackage();
    $package->postageDataSource->update(['active' => false]);

    Saloon::fake([]);

    expect($this->recorder->sync()['checked'])->toBe(0);

    Saloon::assertNothingSent();
});

it('counts a failed lookup without touching the package', function (): void {
    $package = costlessShopifyPackage();

    Saloon::fake([MockResponse::make(['errors' => [['message' => 'Throttled']]])]);

    $result = $this->recorder->sync();

    expect($result)->toMatchArray(['checked' => 1, 'costed' => 0, 'failed' => 1])
        ->and($package->refresh()->cost)->toBeNull();
});

it('parses the sentence Shopify writes', function (string $message, string $currency, string $format, ?array $expected): void {
    expect($this->recorder->priceFrom($message, $currency, $format))->toBe($expected);
})->with([
    'bare, shop currency' => ['PolyBag purchased a shipping label for $5.68.', 'USD', '${{amount}}', ['amount' => '5.68', 'currency' => 'USD']],
    'thousands separator' => ['PolyBag purchased a shipping label for $1,204.50.', 'USD', '${{amount}}', ['amount' => '1204.50', 'currency' => 'USD']],
    'coded, other currency' => ['PolyBag purchased a shipping label for £2.24 GBP.', 'USD', '${{amount}}', ['amount' => '2.24', 'currency' => 'GBP']],
    'coded USD in a CAD shop' => ['PolyBag purchased a shipping label for $5.68 USD.', 'CAD', '${{amount}}', ['amount' => '5.68', 'currency' => 'USD']],
    'a person bought it' => ['A Staff Member purchased a shipping label for $5.69.', 'USD', '${{amount}}', ['amount' => '5.69', 'currency' => 'USD']],
    'glyph disagrees with the shop format' => ['PolyBag purchased a shipping label for €5.68.', 'USD', '${{amount}}', null],
    'shop format not plain' => ['PolyBag purchased a shipping label for $5.68.', 'USD', '<span class=money>${{amount}}</span>', null],
    'another language' => ['PolyBag a acheté une étiquette d’expédition de 2,24 £ GBP.', 'USD', '${{amount}}', null],
    'a void, not a purchase' => ['A Staff Member voided a $5.97 shipping label.', 'USD', '${{amount}}', null],
    'no decimals' => ['PolyBag purchased a shipping label for $6.', 'USD', '${{amount}}', null],
]);

it('runs from the command', function (): void {
    $package = costlessShopifyPackage();

    Saloon::fake([labelEventsResponse([labelPurchaseEvent()])]);

    $this->artisan('packages:sync-shopify-label-costs')
        ->expectsOutputToContain('Checked 1 label(s): 1 costed, 0 failed.')
        ->assertSuccessful();

    expect($package->refresh()->cost)->toBe('5.97');
});

it('writes recovered costs to every batch item and sums them into the batch total', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $batch = LabelBatch::factory()->completed()->create([
        'total_shipments' => 3,
        'successful_shipments' => 3,
        'total_cost' => 0,
    ]);

    ['package' => $firstPackage, 'item' => $firstItem] = batchedShopifyPackage(
        $batch,
        $source,
        'gid://shopify/Order/501',
        101,
        '9400111899223197428501',
    );
    ['package' => $secondPackage, 'item' => $secondItem] = batchedShopifyPackage(
        $batch,
        $source,
        'gid://shopify/Order/502',
        102,
        '9400111899223197428502',
    );
    ['package' => $thirdPackage, 'item' => $thirdItem] = batchedShopifyPackage(
        $batch,
        $source,
        'gid://shopify/Order/503',
        103,
        '9400111899223197428503',
    );

    Saloon::fake([
        labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for $5.97.', 101, '9400111899223197428501')]),
        labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for $6.23.', 102, '9400111899223197428502')]),
        labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for $4.15.', 103, '9400111899223197428503')]),
    ]);

    $result = $this->recorder->sync();

    expect($result)->toMatchArray(['checked' => 3, 'costed' => 3, 'failed' => 0])
        ->and($firstPackage->refresh()->cost)->toBe('5.97')
        ->and($secondPackage->refresh()->cost)->toBe('6.23')
        ->and($thirdPackage->refresh()->cost)->toBe('4.15')
        ->and($firstItem->refresh()->cost)->toBe('5.97')
        ->and($secondItem->refresh()->cost)->toBe('6.23')
        ->and($thirdItem->refresh()->cost)->toBe('4.15')
        ->and($batch->refresh()->total_cost)->toBe('16.35');
});

it('adds only the Shopify label cost to a mixed batch total', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $batch = LabelBatch::factory()->completed()->create([
        'total_shipments' => 2,
        'successful_shipments' => 2,
        'total_cost' => 8.25,
    ]);

    $directPackage = Package::factory()->usps()->create(['cost' => 8.25]);
    $directPackage->labels()->sole()->update(['label_batch_id' => $batch->id]);
    $directItem = LabelBatchItem::factory()->success()->create([
        'label_batch_id' => $batch->id,
        'shipment_id' => $directPackage->shipment_id,
        'package_id' => $directPackage->id,
        'tracking_number' => $directPackage->tracking_number,
        'cost' => 8.25,
    ]);

    ['item' => $shopifyItem] = batchedShopifyPackage(
        $batch,
        $source,
        'gid://shopify/Order/510',
        201,
        '9400111899223197428601',
    );

    Saloon::fake([
        labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for $5.97.', 201, '9400111899223197428601')]),
    ]);

    $result = $this->recorder->sync();

    expect($result)->toMatchArray(['checked' => 1, 'costed' => 1, 'failed' => 0])
        ->and($directItem->refresh()->cost)->toBe('8.25')
        ->and($shopifyItem->refresh()->cost)->toBe('5.97')
        ->and($batch->refresh()->total_cost)->toBe('14.22');
});

it('leaves unrelated batches untouched for a non-batch Shopify label', function (): void {
    $batch = LabelBatch::factory()->completed()->create([
        'total_shipments' => 1,
        'successful_shipments' => 1,
        'total_cost' => 4.50,
    ]);
    $package = costlessShopifyPackage();

    expect($package->labels()->sole()->label_batch_id)->toBeNull();

    Saloon::fake([labelEventsResponse([labelPurchaseEvent()])]);

    $result = $this->recorder->sync();

    expect($result)->toMatchArray(['checked' => 1, 'costed' => 1, 'failed' => 0])
        ->and($package->labels()->sole()->cost)->toBe('5.97')
        ->and($package->refresh()->cost)->toBe('5.97')
        ->and($batch->refresh()->total_cost)->toBe('4.50');
});

it('updates batch cost for a voided batch Shopify label without projecting onto the unshipped package', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $batch = LabelBatch::factory()->completed()->create([
        'total_shipments' => 1,
        'successful_shipments' => 1,
        'total_cost' => 0,
    ]);

    ['package' => $package, 'item' => $item] = batchedShopifyPackage(
        $batch,
        $source,
        'gid://shopify/Order/520',
        301,
        '9400111899223197428701',
    );
    $package->clearShipping(VoidReason::VoidedUpstream);

    Saloon::fake([
        labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for $5.97.', 301, '9400111899223197428701')]),
    ]);

    $result = $this->recorder->sync();

    expect($result)->toMatchArray(['checked' => 1, 'costed' => 1, 'failed' => 0])
        ->and($package->labels()->sole()->cost)->toBe('5.97')
        ->and($package->refresh()->cost)->toBeNull()
        ->and($item->refresh()->cost)->toBe('5.97')
        ->and($batch->refresh()->total_cost)->toBe('5.97');
});

it('updates batch cost for a voided batch Shopify label without overwriting a re-shipped package', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $batch = LabelBatch::factory()->completed()->create([
        'total_shipments' => 1,
        'successful_shipments' => 1,
        'total_cost' => 0,
    ]);

    ['package' => $package, 'item' => $item] = batchedShopifyPackage(
        $batch,
        $source,
        'gid://shopify/Order/521',
        302,
        '9400111899223197428702',
    );
    $voidedLabel = $package->labels()->sole();
    $package->clearShipping(VoidReason::VoidedUpstream);

    $package->markShipped(
        new ShipResponse(
            success: true,
            trackingNumber: '9400111899223197428799',
            cost: 9.40,
            carrier: 'USPS',
            service: 'Priority Mail',
            labelData: base64_encode('REPLACEMENT-LABEL'),
        ),
        PostageSource::CarrierAccount,
    );

    Saloon::fake([
        labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for $5.97.', 302, '9400111899223197428702')]),
    ]);

    $result = $this->recorder->sync();

    expect($result)->toMatchArray(['checked' => 1, 'costed' => 1, 'failed' => 0])
        ->and($voidedLabel->refresh()->cost)->toBe('5.97')
        ->and($package->refresh()->cost)->toBe('9.40')
        ->and($item->refresh()->cost)->toBe('5.97')
        ->and($batch->refresh()->total_cost)->toBe('5.97');
});

it('does not double-increment the batch total when the batch item already has a cost', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $batch = LabelBatch::factory()->completed()->create([
        'total_shipments' => 1,
        'successful_shipments' => 1,
        'total_cost' => 5.97,
    ]);

    ['package' => $package, 'item' => $item] = batchedShopifyPackage(
        $batch,
        $source,
        'gid://shopify/Order/530',
        401,
        '9400111899223197428801',
        itemCost: 5.97,
    );

    Saloon::fake([
        labelEventsResponse([labelPurchaseEvent('PolyBag purchased a shipping label for $5.97.', 401, '9400111899223197428801')]),
    ]);

    $firstRun = $this->recorder->sync();
    $secondRun = $this->recorder->sync();

    expect($firstRun)->toMatchArray(['checked' => 1, 'costed' => 1, 'failed' => 0])
        ->and($secondRun)->toMatchArray(['checked' => 0, 'costed' => 0, 'failed' => 0])
        ->and($package->labels()->sole()->cost)->toBe('5.97')
        ->and($package->refresh()->cost)->toBe('5.97')
        ->and($item->refresh()->cost)->toBe('5.97')
        ->and($batch->refresh()->total_cost)->toBe('5.97');
});
