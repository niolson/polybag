<?php

use App\Contracts\BlindPurchaseSource;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\LabelBatchItemStatus;
use App\Enums\PackageStatus;
use App\Enums\ServiceCapability;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Exceptions\Carriers\ShopifyLabelPurchaseException;
use App\Exceptions\Carriers\UnreadablePurchaseResponseException;
use App\Jobs\GenerateLabelJob;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\LabelBatch;
use App\Models\LabelBatchItem;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingOffer;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\PackageShipping\PurchaseLock;
use App\Services\PostageSources\OfferStore;
use App\Services\SettingsService;
use Mockery\MockInterface;
use Saloon\Exceptions\Request\Statuses\RequestTimeOutException;
use Saloon\Http\Response;

beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

function createBatchContext(): array
{
    $user = User::factory()->admin()->create();

    $carrier = Carrier::factory()->create(['name' => 'MockCarrier', 'active' => true]);
    $service = CarrierService::factory()->create([
        'carrier_id' => $carrier->id,
        'name' => 'Test Service',
        'service_code' => 'TEST',
        'active' => true,
    ]);
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service->id);

    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);
    $shipmentItem = ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    $package = Package::factory()->for($shipment)->create();
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $shipmentItem->product_id,
        'quantity' => $shipmentItem->quantity,
    ]);

    $batch = LabelBatch::factory()->processing()->create([
        'user_id' => $user->id,
        'total_shipments' => 1,
    ]);

    $item = LabelBatchItem::factory()->create([
        'label_batch_id' => $batch->id,
        'shipment_id' => $shipment->id,
        'package_id' => $package->id,
    ]);

    return compact('user', 'batch', 'item', 'package', 'shipment');
}

/**
 * A direct adapter quoting the batch context's service, the rate its Prefer
 * rule selects among (`project-review/18`).
 */
function batchQuotingAdapter(): MockInterface
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect([
        new RateResponse('MockCarrier', 'TEST', 'Test Service', 7.50, carrierServiceId: CarrierService::where('service_code', 'TEST')->value('id')),
    ]));

    return $adapter;
}

it('updates batch item on successful label generation', function (): void {
    $ctx = createBatchContext();

    $mockResponse = ShipResponse::success(
        trackingNumber: 'BATCH123',
        cost: 7.50,
        carrier: 'MockCarrier',
        service: 'Test Service',
        labelData: base64_encode('fake-label'),
    );

    $mockAdapter = batchQuotingAdapter();
    $mockAdapter->shouldReceive('createShipment')->once()->andReturn($mockResponse);
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $mockAdapter);

    $job = new GenerateLabelJob($ctx['item']->id, 'pdf', null);
    $job->handle();

    $ctx['item']->refresh();
    $ctx['batch']->refresh();
    $ctx['package']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Success)
        ->and($ctx['item']->tracking_number)->toBe('BATCH123')
        ->and($ctx['item']->carrier)->toBe('MockCarrier')
        ->and($ctx['item']->service)->toBe('Test Service')
        ->and((float) $ctx['item']->cost)->toBe(7.50)
        ->and($ctx['package']->status)->toBe(PackageStatus::Shipped)
        ->and($ctx['package']->activeLabel?->label_batch_id)->toBe($ctx['batch']->id)
        ->and($ctx['batch']->successful_shipments)->toBe(1)
        ->and((float) $ctx['batch']->total_cost)->toBe(7.50);
});

it('records a Hold for a person rule as the reason on the batch item', function (): void {
    $ctx = createBatchContext();
    ShippingRule::factory()->holdForPerson()->create(['name' => 'International review', 'priority' => 10]);

    $mockAdapter = batchQuotingAdapter();
    $mockAdapter->shouldReceive('createShipment')->never();
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $mockAdapter);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    $ctx['item']->refresh();

    // Not "No shipping rates available": a packer can still buy it.
    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toContain('Held for a person by “International review”.')
        ->and($ctx['item']->error_message)->not->toContain('No shipping rates available');
});

it('handles label generation failure', function (): void {
    $ctx = createBatchContext();

    $mockAdapter = batchQuotingAdapter();
    $mockAdapter->shouldReceive('createShipment')->once()->andReturn(
        ShipResponse::failure('Address validation failed')
    );
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $mockAdapter);

    $job = new GenerateLabelJob($ctx['item']->id, 'pdf', null);
    $job->handle();

    $ctx['item']->refresh();
    $ctx['batch']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toBe('Address validation failed')
        ->and($ctx['item']->package_id)->toBeNull()
        ->and($ctx['batch']->failed_shipments)->toBe(1);

    // Package should be cleaned up
    expect(Package::find($ctx['package']->id))->toBeNull();
});

it('keeps the package and its unresolved offer when the purchase goes unanswered', function (): void {
    // project-review/01: the job deleted every unshipped package on failure,
    // and the cascade took the offer recording that a label may exist — so
    // the shipment was eligible for the next batch, which bought again.
    $ctx = createBatchContext();

    $mockAdapter = batchQuotingAdapter();
    $mockAdapter->shouldReceive('createShipment')->once()
        ->andThrow(new RequestTimeOutException(Mockery::mock(Response::class), 'timed out'));
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $mockAdapter);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    $ctx['item']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toContain('A label may already exist')
        ->and($ctx['item']->package_id)->toBe($ctx['package']->id)
        ->and(Package::find($ctx['package']->id))->not->toBeNull()
        ->and(ShippingOffer::whereNotNull('consumed_at')->sole()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

it('keeps the package and its unresolved offer when the carrier accepted but its reply could not be read', function (): void {
    // project-review/11: a 2xx the adapter cannot read is a label that exists
    // and is paid for, so the batch must not clean the package up either.
    $ctx = createBatchContext();

    $mockAdapter = batchQuotingAdapter();
    $mockAdapter->shouldReceive('createShipment')->once()
        ->andThrow(new UnreadablePurchaseResponseException('MockCarrier', 'response missing label data'));
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $mockAdapter);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    $ctx['item']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->package_id)->toBe($ctx['package']->id)
        ->and(Package::find($ctx['package']->id))->not->toBeNull()
        ->and(ShippingOffer::whereNotNull('consumed_at')->sole()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

/**
 * An unshipped package whose Shopify method is the sole choice, with a Shopify
 * blind source whose purchase stamps progress onto the purchase-time offer and
 * then fails or declines.
 *
 * @return array{package: Package, item: LabelBatchItem}
 */
function blindPurchaseOutcome(
    bool $purchaseMayExist,
    string $error,
    ?string $resultId = null,
    ?string $labelId = null,
): array {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $method = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    $shipment = Shipment::factory()->for($method)->create([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);
    $package = Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
    allowBlindPurchase($package);

    $shopify = Mockery::mock(BlindPurchaseSource::class);
    $shopify->shouldReceive('getCarrierName')->andReturn('Shopify');
    $shopify->shouldReceive('isConfigured')->andReturnTrue();
    $shopify->shouldReceive('offerCapability')->andReturn(ServiceCapability::Unguaranteed);
    $shopify->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $shopify->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::Separate);
    $shopify->shouldReceive('blindPurchaseOffers')->andReturn(collect([new BlindPurchaseOffer(
        source: 'Shopify',
        sourceLabel: 'Shopify Shipping',
        serviceCode: 'auto',
        selectionLabel: "Shopify's choice",
        postageDataSourceId: $source->id,
    )]));
    $shopify->shouldReceive('createShipment')->once()->andReturnUsing(function (ShipRequest $request) use ($purchaseMayExist, $error, $resultId, $labelId): ShipResponse {
        if ($request->offer !== null) {
            if ($resultId !== null) {
                app(OfferStore::class)->updatePurchaseContext($request->offer, ['shopify_purchase_result_id' => $resultId]);
            }

            if ($labelId !== null) {
                app(OfferStore::class)->recordPurchase($request->offer, $labelId);
            }
        }

        if ($purchaseMayExist) {
            throw new ShopifyLabelPurchaseException($error, purchaseMayExist: true);
        }

        return ShipResponse::failure($error);
    });
    app(CarrierRegistry::class)->registerInstance('Shopify', $shopify);

    $batch = LabelBatch::factory()->create(['user_id' => User::factory()->admin()->create()->id]);
    $item = LabelBatchItem::factory()->create([
        'label_batch_id' => $batch->id,
        'shipment_id' => $shipment->id,
        'package_id' => $package->id,
        'status' => LabelBatchItemStatus::Pending,
    ]);

    return ['package' => $package, 'item' => $item];
}

it('keeps a package whose Shopify purchase may still be running or may have sold a label', function (?string $resultId, ?string $labelId): void {
    // release-polish/02: an unaccounted blind purchase offer is the package's
    // record of the purchase. Deleting the package would cascade-delete the
    // offer and let the next batch buy a second label.
    $ctx = blindPurchaseOutcome(
        purchaseMayExist: true,
        error: 'Shopify stopped reporting on the label purchase before it finished.',
        resultId: $resultId,
        labelId: $labelId,
    );

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    $ctx['item']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toContain('Shopify stopped reporting')
        ->and($ctx['item']->error_message)->toContain('A label may already exist')
        ->and($ctx['item']->package_id)->toBe($ctx['package']->id)
        ->and(Package::find($ctx['package']->id))->not->toBeNull()
        ->and(ShippingOffer::query()->where('package_id', $ctx['package']->id)->unaccounted()->exists())->toBeTrue();
})->with([
    'unanswered attempt' => [null, null],
    'purchase in flight' => ['gid://shopify/ShippingLabelPurchaseResult/1', null],
    'label sold' => [null, 'gid://shopify/ShippingLabel/1'],
]);

it('still cleans up a package whose Shopify purchase was declined outright', function (): void {
    $ctx = blindPurchaseOutcome(
        purchaseMayExist: false,
        error: 'Shopify could not buy the label and gave no reason.',
    );

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    expect($ctx['item']->fresh()->package_id)->toBeNull()
        ->and(Package::find($ctx['package']->id))->toBeNull();
});

it('keeps a package holding a Shopify purchase when auto-ship cleans up after itself', function (): void {
    $ctx = blindPurchaseOutcome(
        purchaseMayExist: true,
        error: 'Shopify is still buying the label.',
        resultId: 'gid://shopify/ShippingLabelPurchaseResult/1',
    );

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $ctx['package'],
        new PackageAutoShippingRequest(userId: $ctx['item']->labelBatch->user_id),
    );

    expect($result->success)->toBeFalse()
        ->and(Package::find($ctx['package']->id))->not->toBeNull();
});

it('handles exceptions during label generation', function (): void {
    $ctx = createBatchContext();

    $mockAdapter = batchQuotingAdapter();
    $mockAdapter->shouldReceive('createShipment')->once()->andThrow(new RuntimeException('Carrier API timeout'));
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $mockAdapter);

    $job = new GenerateLabelJob($ctx['item']->id, 'pdf', null);
    $job->handle();

    $ctx['item']->refresh();
    $ctx['batch']->refresh();

    // The exception came after the offer was claimed, so nobody knows whether
    // a label was bought: the package is kept rather than cleaned up
    // (project-review/01).
    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toStartWith('Carrier API timeout')
        ->and($ctx['batch']->failed_shipments)->toBe(1)
        ->and(Package::find($ctx['package']->id))->not->toBeNull();
});

it('does nothing when batch item not found', function (): void {
    $job = new GenerateLabelJob(999999, 'pdf', null);
    $job->handle();

    // Should not throw
    expect(true)->toBeTrue();
});

it('makes one attempt, since a second only follows a process that died mid-purchase', function (): void {
    expect((new GenerateLabelJob(1, 'pdf', null))->tries)->toBe(1);
});

it('sets a timeout that fits within the Redis retry_after window', function (): void {
    $timeout = (new GenerateLabelJob(1, 'pdf', null))->timeout;

    expect($timeout)->toBeGreaterThan(60)
        ->and($timeout)->toBeLessThan(config('queue.connections.redis.retry_after'));
});

it('keeps the package when failed() runs while another worker holds its purchase lock', function (): void {
    $ctx = createBatchContext();
    $ctx['item']->update(['status' => LabelBatchItemStatus::Processing]);

    $lock = PurchaseLock::for($ctx['package']);
    expect($lock->get())->toBeTrue();

    try {
        (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->failed(new RuntimeException('Worker timed out'));
    } finally {
        $lock->release();
    }

    $ctx['item']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toContain('A label may already exist')
        ->and($ctx['item']->package_id)->toBe($ctx['package']->id)
        ->and(Package::find($ctx['package']->id))->not->toBeNull();
});

it('records a label job that died as failed in its batch', function (): void {
    $ctx = createBatchContext();
    $ctx['item']->update(['status' => LabelBatchItemStatus::Processing]);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->failed(new RuntimeException('Allowed memory size exhausted'));

    $ctx['item']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toBe('This label stopped before it finished. Try it from the Ship page.')
        ->and($ctx['batch']->refresh()->failed_shipments)->toBe(1)
        ->and(Package::find($ctx['package']->id))->toBeNull();
});

it('keeps the package of a label job that died after claiming its offer', function (): void {
    // A fatal between the claim and the carrier's reply: the carrier may have
    // sold the label, and the claim was committed before the call.
    $ctx = createBatchContext();
    $ctx['item']->update(['status' => LabelBatchItemStatus::Processing]);
    ShippingOffer::factory()->direct()->create([
        'package_id' => $ctx['package']->id,
        'consumed_at' => now(),
    ]);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->failed(new RuntimeException('Allowed memory size exhausted'));

    $ctx['item']->refresh();

    expect($ctx['item']->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->error_message)->toContain('A label may already exist')
        ->and($ctx['item']->package_id)->toBe($ctx['package']->id)
        ->and(Package::find($ctx['package']->id))->not->toBeNull();
});

it('leaves a batch item alone when the job had already settled it', function (): void {
    $ctx = createBatchContext();
    $ctx['item']->update(['status' => LabelBatchItemStatus::Success]);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->failed(new RuntimeException('Allowed memory size exhausted'));

    expect($ctx['item']->refresh()->status)->toBe(LabelBatchItemStatus::Success)
        ->and($ctx['batch']->refresh()->failed_shipments)->toBe(0)
        ->and(Package::find($ctx['package']->id))->not->toBeNull();
});

it('never settles an item without its batch count', function (): void {
    // Another worker finishes the batch once no item is left unsettled. An
    // item settled ahead of its count would finish it on the wrong totals.
    $ctx = createBatchContext();
    $ctx['item']->update(['status' => LabelBatchItemStatus::Processing]);

    LabelBatch::updating(function (): never {
        throw new RuntimeException('The batch count could not be written');
    });

    expect(fn () => (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->failed(new RuntimeException('Allowed memory size exhausted')))
        ->toThrow(RuntimeException::class, 'The batch count could not be written');

    expect($ctx['item']->refresh()->status)->toBe(LabelBatchItemStatus::Processing);
});

it('buys nothing for an order shipped after the batch chose it', function (): void {
    $ctx = createBatchContext();

    $adapter = batchQuotingAdapter();
    $adapter->shouldNotReceive('createShipment');
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);

    // The import closes it between batch selection and the job.
    Shipment::whereKey($ctx['shipment']->id)->update([
        'status' => ShipmentStatus::Shipped,
        'status_origin' => ShipmentStatusOrigin::Source,
    ]);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    expect($ctx['item']->fresh()->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->fresh()->error_message)->toBe('This shipment was marked shipped after the batch began, so no label was bought for it.')
        ->and($ctx['batch']->fresh()->failed_shipments)->toBe(1);
});

it('buys nothing for an order held after the batch chose it, and fails the item with the hold reason', function (): void {
    $ctx = createBatchContext();

    $adapter = batchQuotingAdapter();
    $adapter->shouldNotReceive('getRates');
    $adapter->shouldNotReceive('createShipment');
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);

    // A manager holds it, or address validation does, while the job waits.
    Shipment::whereKey($ctx['shipment']->id)->update(['on_hold' => true, 'hold_reason' => 'Address issue.']);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    expect($ctx['item']->fresh()->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($ctx['item']->fresh()->error_message)->toBe('On hold: Address issue. No label was bought; a manager can release it.')
        // The batch's own draft goes, as on any failure, so a released order
        // can go into a later batch.
        ->and($ctx['package']->fresh())->toBeNull()
        ->and($ctx['batch']->fresh()->failed_shipments)->toBe(1);
});

it('buys nothing for an order that went behind the validation gate after the batch chose it', function (): void {
    $ctx = createBatchContext();
    app(SettingsService::class)->set('address_validation_gate_enabled', true, 'boolean');

    $adapter = batchQuotingAdapter();
    $adapter->shouldNotReceive('createShipment');
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);

    Shipment::whereKey($ctx['shipment']->id)->update(['awaiting_validation' => true]);

    (new GenerateLabelJob($ctx['item']->id, 'pdf', null))->handle();

    expect($ctx['item']->fresh()->error_message)->toBe('Awaiting address validation. No label was bought; a manager can release it.');

    app(SettingsService::class)->clearCache();
});
