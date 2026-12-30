<?php

use App\Contracts\DataSourceInterface;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\ExportDestinationInterface;
use App\Contracts\PackageLabelWorkflow;
use App\DataTransferObjects\Shipping\CancelResponse;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\PackageExportStatus;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Http\Integrations\Shopify\Requests\GraphQL;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\PackageExport;
use App\Models\PackageLabel;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\ShipmentImport\PackageExportService;
use App\Services\ShopifyGoodsFingerprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;

/*
 * A direct Label on a Shopify order is exported as a fulfillment, and the void
 * has to cancel it, or Shopify keeps the dead tracking number and the
 * fulfillment order stays closed to the next Label (`project-review/09`).
 */

beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')->andReturn(CancelResponse::success('Label voided successfully.'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

/**
 * @return list<array<string, mixed>>
 */
function cancelOnVoidLineItems(): array
{
    return [[
        'sku' => 'SKU-700',
        'remainingQuantity' => 1,
        'requiresShipping' => true,
        'variant' => ['id' => 'gid://shopify/ProductVariant/700'],
    ]];
}

/**
 * A package shipped on our own USPS account for a Shopify order, whose export
 * created the fulfillment given.
 */
function directlyShippedShopifyPackage(?string $fulfillmentId = 'gid://shopify/Fulfillment/1'): Package
{
    $source = createShopifyDataSource(['export_enabled' => true], ['oauth_access_token' => 'shpat_test_token']);

    $shipment = Shipment::factory()->create([
        'data_source_id' => $source->id,
        'source_record_id' => 'gid://shopify/FulfillmentOrder/12345',
        'metadata' => [
            'shopify_order_id' => 'gid://shopify/Order/700',
            'shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345',
            'shopify_location_id' => 'gid://shopify/Location/1',
            ShopifyGoodsFingerprint::METADATA_KEY => app(ShopifyGoodsFingerprint::class)
                ->forLineItems(cancelOnVoidLineItems(), 'remainingQuantity'),
        ],
    ]);

    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
        'exported' => $fulfillmentId !== null,
    ]);

    $package->labels()->update(['shopify_fulfillment_id' => $fulfillmentId]);

    return $package;
}

function fulfillmentCancelled(): MockResponse
{
    return MockResponse::make(['data' => ['fulfillmentCancel' => [
        'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'CANCELLED'],
        'userErrors' => [],
    ]]]);
}

/**
 * The order's fulfillable fulfillment orders after the cancel: the goods are
 * back, on the one given.
 */
function reopenedOn(string $fulfillmentOrderId): MockResponse
{
    return MockResponse::make(['data' => ['order' => [
        'id' => 'gid://shopify/Order/700',
        'fulfillmentOrders' => [
            'pageInfo' => ['hasNextPage' => false],
            'nodes' => [[
                'id' => $fulfillmentOrderId,
                'status' => 'OPEN',
                'supportedActions' => [['action' => 'CREATE_FULFILLMENT']],
                'assignedLocation' => ['location' => ['id' => 'gid://shopify/Location/1']],
                'lineItems' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => cancelOnVoidLineItems()],
            ]],
        ],
    ]]]);
}

function sentQuery(GraphQL $request): string
{
    return (string) ($request->body()->all()['query'] ?? '');
}

it('cancels the Shopify fulfillment the voided label was exported as', function (): void {
    $package = directlyShippedShopifyPackage();
    Saloon::fake([fulfillmentCancelled(), reopenedOn('gid://shopify/FulfillmentOrder/54321')]);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    Saloon::assertSent(fn (GraphQL $request): bool => str_contains(sentQuery($request), 'fulfillmentCancel')
        && $request->body()->all()['variables']['id'] === 'gid://shopify/Fulfillment/1');

    expect($result->success)->toBeTrue()
        ->and($result->warning)->toBeNull()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and(AuditLog::query()->where('auditable_type', Shipment::class)
            ->where('metadata->shopify_fulfillment_id', 'gid://shopify/Fulfillment/1')
            ->exists())->toBeTrue();
});

it('moves the shipment onto the fulfillment order the cancel reopened the goods on', function (): void {
    $package = directlyShippedShopifyPackage();
    Saloon::fake([fulfillmentCancelled(), reopenedOn('gid://shopify/FulfillmentOrder/54321')]);

    app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    $shipment = $package->shipment->refresh();

    expect($shipment->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/54321')
        ->and($shipment->source_record_id)->toBe('gid://shopify/FulfillmentOrder/54321');
});

it('still records the void, and warns, when Shopify refuses the cancel', function (): void {
    $package = directlyShippedShopifyPackage();
    Saloon::fake([MockResponse::make(['data' => ['fulfillmentCancel' => [
        'fulfillment' => null,
        'userErrors' => [['field' => ['id'], 'message' => 'Fulfillment cannot be cancelled.']],
    ]]])]);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    // The carrier has voided the label, so the void stands either way.
    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($result->warning)->toContain('Fulfillment cannot be cancelled.')
        ->and($result->warning)->toContain('Cancel the fulfillment in the Shopify admin')
        ->and($package->shipment->refresh()->metadata['shopify_fulfillment_order_id'])
        ->toBe('gid://shopify/FulfillmentOrder/12345');
});

it('warns when Shopify does not confirm the fulfillment was cancelled', function (array $reply): void {
    $package = directlyShippedShopifyPackage();
    Saloon::fake([MockResponse::make($reply)]);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeTrue()
        ->and($result->warning)->toContain('did not confirm the fulfillment was cancelled')
        ->and($package->shipment->refresh()->metadata['shopify_fulfillment_order_id'])
        ->toBe('gid://shopify/FulfillmentOrder/12345');
})->with([
    'no mutation payload' => [['data' => ['fulfillmentCancel' => null]]],
    'no fulfillment' => [['data' => ['fulfillmentCancel' => ['fulfillment' => null, 'userErrors' => []]]]],
    'another fulfillment' => [['data' => ['fulfillmentCancel' => [
        'fulfillment' => ['id' => 'gid://shopify/Fulfillment/999', 'status' => 'CANCELLED'],
        'userErrors' => [],
    ]]]],
    'not cancelled' => [['data' => ['fulfillmentCancel' => [
        'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS'],
        'userErrors' => [],
    ]]]],
]);

it('warns rather than cancelling through nothing when the Shopify connection is inactive', function (): void {
    $package = directlyShippedShopifyPackage();
    $package->shipment->dataSource->update(['active' => false]);
    Saloon::fake([]);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    Saloon::assertNothingSent();

    expect($result->success)->toBeTrue()
        ->and($result->warning)->toContain('inactive');
});

it('asks Shopify nothing for a label that never became a fulfillment', function (): void {
    $package = directlyShippedShopifyPackage(fulfillmentId: null);
    Saloon::fake([]);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    Saloon::assertNothingSent();

    expect($result->success)->toBeTrue()
        ->and($result->warning)->toBeNull();
});

it('cancels the fulfillment when a void is recorded too', function (): void {
    $package = directlyShippedShopifyPackage();
    Saloon::fake([fulfillmentCancelled(), reopenedOn('gid://shopify/FulfillmentOrder/54321')]);

    $result = app(PackageLabelWorkflow::class)->recordVoid($package, User::factory()->manager()->create());

    Saloon::assertSent(fn (GraphQL $request): bool => str_contains(sentQuery($request), 'fulfillmentCancel'));

    expect($result->success)->toBeTrue()
        ->and($result->warning)->toBeNull();
});

it('exports the re-shipped label to the reopened fulfillment order, and keeps each label\'s fulfillment', function (): void {
    $package = directlyShippedShopifyPackage();
    Saloon::fake([fulfillmentCancelled(), reopenedOn('gid://shopify/FulfillmentOrder/54321')]);
    app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    $package->refresh()->update([
        'status' => PackageStatus::Shipped,
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789999',
        'postage_source' => $package->labels()->sole()->postage_source,
        'shipped_at' => now(),
    ]);
    PackageLabel::createFromPackage($package->fresh());

    Saloon::fake([MockResponse::make(['data' => ['fulfillmentCreate' => [
        'fulfillment' => ['id' => 'gid://shopify/Fulfillment/2', 'status' => 'SUCCESS', 'trackingInfo' => []],
        'userErrors' => [],
    ]]])]);

    $result = app(PackageExportService::class)->exportPackage($package->fresh());

    Saloon::assertSent(function (GraphQL $request): bool {
        $fulfillment = $request->body()->all()['variables']['fulfillment'] ?? [];

        return ($fulfillment['lineItemsByFulfillmentOrder'][0]['fulfillmentOrderId'] ?? null) === 'gid://shopify/FulfillmentOrder/54321'
            && ($fulfillment['trackingInfo']['number'] ?? null) === '9400111899223456789999';
    });

    expect($result->success)->toBeTrue()
        ->and($package->labels()->orderBy('id')->pluck('shopify_fulfillment_id')->all())
        ->toBe(['gid://shopify/Fulfillment/1', 'gid://shopify/Fulfillment/2']);
});

it('remembers the fulfillment on the active label without cancelling when no void raced the export', function (): void {
    $package = directlyShippedShopifyPackage(fulfillmentId: null);

    Saloon::fake([
        GraphQL::class => MockResponse::make(['data' => ['fulfillmentCreate' => [
            'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS', 'trackingInfo' => []],
            'userErrors' => [],
        ]]]),
    ]);

    $result = app(PackageExportService::class)->exportPackage($package);

    Saloon::assertSentCount(1);
    Saloon::assertNotSent(fn (GraphQL $request): bool => str_contains(sentQuery($request), 'fulfillmentCancel'));

    $label = $package->labels()->sole();

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->exported)->toBeTrue()
        ->and($label->voided_at)->toBeNull()
        ->and($label->shopify_fulfillment_id)->toBe('gid://shopify/Fulfillment/1');
});

it('cancels the Shopify fulfillment and repoints the shipment when the label is voided while fulfillmentCreate is in flight', function (): void {
    $package = directlyShippedShopifyPackage(fulfillmentId: null);
    $manager = User::factory()->manager()->create();
    $voidResult = null;

    Saloon::fake([
        GraphQL::class => function (PendingRequest $pendingRequest) use ($package, $manager, &$voidResult): MockResponse {
            $request = $pendingRequest->getRequest();
            assert($request instanceof GraphQL);
            $query = sentQuery($request);

            if (str_contains($query, 'fulfillmentCreate')) {
                // Simulate the operator voiding the label while Shopify is processing fulfillmentCreate.
                $voidResult = app(PackageLabelWorkflow::class)->voidLabel($package->fresh(), $manager);

                return MockResponse::make(['data' => ['fulfillmentCreate' => [
                    'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS', 'trackingInfo' => []],
                    'userErrors' => [],
                ]]]);
            }

            if (str_contains($query, 'fulfillmentCancel')) {
                return fulfillmentCancelled();
            }

            return reopenedOn('gid://shopify/FulfillmentOrder/54321');
        },
    ]);

    $exportResult = app(PackageExportService::class)->exportPackage($package);

    Saloon::assertSent(fn (GraphQL $request): bool => str_contains(sentQuery($request), 'fulfillmentCancel')
        && $request->body()->all()['variables']['id'] === 'gid://shopify/Fulfillment/1');

    $voidedLabel = $package->labels()->sole();
    $shipment = $package->shipment->refresh();

    expect($voidResult)->not->toBeNull()
        ->and($voidResult->success)->toBeTrue()
        ->and($voidResult->warning)->toBeNull()
        ->and($exportResult->success)->toBeFalse()
        ->and($exportResult->shouldRetry())->toBeFalse()
        ->and($exportResult->hasErrors())->toBeFalse()
        ->and($voidedLabel->voided_at)->not->toBeNull()
        ->and($voidedLabel->shopify_fulfillment_id)->toBe('gid://shopify/Fulfillment/1')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($package->fresh()->exported)->toBeFalse()
        ->and($package->packageExports()->count())->toBe(0)
        ->and($shipment->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/54321')
        ->and($shipment->source_record_id)->toBe('gid://shopify/FulfillmentOrder/54321')
        ->and(AuditLog::query()->where('auditable_type', Shipment::class)
            ->where('metadata->shopify_fulfillment_id', 'gid://shopify/Fulfillment/1')
            ->exists())->toBeTrue();

    // Re-shipping and exporting the replacement label afterward succeeds on the reopened fulfillment order.
    Event::fake();
    $package->fresh()->markShipped(ShipResponse::success(
        trackingNumber: '9400111899223456789999',
        cost: 8.50,
        carrier: 'USPS',
        service: 'Priority Mail',
    ), PostageSource::CarrierAccount);

    Saloon::fake([
        GraphQL::class => MockResponse::make(['data' => ['fulfillmentCreate' => [
            'fulfillment' => ['id' => 'gid://shopify/Fulfillment/2', 'status' => 'SUCCESS', 'trackingInfo' => []],
            'userErrors' => [],
        ]]]),
    ]);

    $replacementResult = app(PackageExportService::class)->exportPackage($package->fresh());

    Saloon::assertSent(function (GraphQL $request): bool {
        $fulfillment = $request->body()->all()['variables']['fulfillment'] ?? [];

        return ($fulfillment['lineItemsByFulfillmentOrder'][0]['fulfillmentOrderId'] ?? null) === 'gid://shopify/FulfillmentOrder/54321'
            && ($fulfillment['trackingInfo']['number'] ?? null) === '9400111899223456789999';
    });

    expect($replacementResult->success)->toBeTrue()
        ->and($package->fresh()->exported)->toBeTrue()
        ->and($package->labels()->orderBy('id')->pluck('shopify_fulfillment_id')->all())
        ->toBe(['gid://shopify/Fulfillment/1', 'gid://shopify/Fulfillment/2']);
});

it('cancels the dead fulfillment and repoints without clobbering a replacement direct label shipped mid-flight', function (): void {
    $package = directlyShippedShopifyPackage(fulfillmentId: null);
    $manager = User::factory()->manager()->create();

    Saloon::fake([
        GraphQL::class => function (PendingRequest $pendingRequest) use ($package, $manager): MockResponse {
            $request = $pendingRequest->getRequest();
            assert($request instanceof GraphQL);
            $query = sentQuery($request);

            if (str_contains($query, 'fulfillmentCreate')) {
                app(PackageLabelWorkflow::class)->voidLabel($package->fresh(), $manager);

                Event::fake();
                $package->fresh()->markShipped(ShipResponse::success(
                    trackingNumber: '9400111899223456789999',
                    cost: 9.25,
                    carrier: 'USPS',
                    service: 'Priority Mail',
                ), PostageSource::CarrierAccount);

                return MockResponse::make(['data' => ['fulfillmentCreate' => [
                    'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS', 'trackingInfo' => []],
                    'userErrors' => [],
                ]]]);
            }

            if (str_contains($query, 'fulfillmentCancel')) {
                return fulfillmentCancelled();
            }

            return reopenedOn('gid://shopify/FulfillmentOrder/54321');
        },
    ]);

    $lateResult = app(PackageExportService::class)->exportPackage($package);

    $fresh = $package->fresh();
    $labels = $package->labels()->orderBy('id')->get();
    $shipment = $package->shipment->refresh();

    expect($lateResult->success)->toBeFalse()
        ->and($lateResult->shouldRetry())->toBeFalse()
        ->and($fresh->status)->toBe(PackageStatus::Shipped)
        ->and($fresh->tracking_number)->toBe('9400111899223456789999')
        ->and($fresh->exported)->toBeFalse()
        ->and($labels)->toHaveCount(2)
        ->and($labels[0]->voided_at)->not->toBeNull()
        ->and($labels[0]->shopify_fulfillment_id)->toBe('gid://shopify/Fulfillment/1')
        ->and($labels[1]->voided_at)->toBeNull()
        ->and($labels[1]->shopify_fulfillment_id)->toBeNull()
        ->and($shipment->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/54321')
        ->and($shipment->source_record_id)->toBe('gid://shopify/FulfillmentOrder/54321');

    // Exporting the replacement label now succeeds against the reopened fulfillment order.
    Saloon::fake([
        GraphQL::class => MockResponse::make(['data' => ['fulfillmentCreate' => [
            'fulfillment' => ['id' => 'gid://shopify/Fulfillment/2', 'status' => 'SUCCESS', 'trackingInfo' => []],
            'userErrors' => [],
        ]]]),
    ]);

    $replacementResult = app(PackageExportService::class)->exportPackage($fresh);

    expect($replacementResult->success)->toBeTrue()
        ->and($fresh->fresh()->exported)->toBeTrue()
        ->and($package->labels()->orderBy('id')->pluck('shopify_fulfillment_id')->all())
        ->toBe(['gid://shopify/Fulfillment/1', 'gid://shopify/Fulfillment/2']);
});

it('does not clobber a replacement label that has already fulfilled the shipment when the late export cancels the dead fulfillment', function (): void {
    $package = directlyShippedShopifyPackage(fulfillmentId: null);
    $manager = User::factory()->manager()->create();
    $source = $package->shipment->dataSource;

    Saloon::fake([
        GraphQL::class => function (PendingRequest $pendingRequest) use ($package, $manager, $source): MockResponse {
            $request = $pendingRequest->getRequest();
            assert($request instanceof GraphQL);
            $query = sentQuery($request);

            if (str_contains($query, 'fulfillmentCreate')) {
                app(PackageLabelWorkflow::class)->voidLabel($package->fresh(), $manager);

                Event::fake();
                $reshipped = $package->fresh();
                $reshipped->markShipped(ShipResponse::success(
                    trackingNumber: '9400111899223456789999',
                    cost: 9.25,
                    carrier: 'USPS',
                    service: 'Priority Mail',
                ), PostageSource::CarrierAccount);
                $reshipped->update(['exported' => true]);
                $reshipped->activeLabel()->update(['shopify_fulfillment_id' => 'gid://shopify/Fulfillment/2']);
                PackageExport::query()->create([
                    'package_id' => $reshipped->id,
                    'data_source_id' => $source->id,
                    'status' => PackageExportStatus::Succeeded,
                    'attempts' => 1,
                    'completed_at' => now(),
                ]);
                $reshipped->shipment->update([
                    'source_record_id' => 'gid://shopify/FulfillmentOrder/99999',
                    'metadata' => array_merge($reshipped->shipment->metadata ?? [], [
                        'shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/99999',
                    ]),
                ]);

                return MockResponse::make(['data' => ['fulfillmentCreate' => [
                    'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS', 'trackingInfo' => []],
                    'userErrors' => [],
                ]]]);
            }

            if (str_contains($query, 'fulfillmentCancel')) {
                return fulfillmentCancelled();
            }

            // The replacement closed the order's last fulfillment order. Asking
            // would find none for these goods and clear the shipment's ID.
            return MockResponse::make(['data' => ['order' => [
                'id' => 'gid://shopify/Order/700',
                'fulfillmentOrders' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => []],
            ]]]);
        },
    ]);

    $lateResult = app(PackageExportService::class)->exportPackage($package);

    Saloon::assertSent(fn (GraphQL $request): bool => str_contains(sentQuery($request), 'fulfillmentCancel')
        && $request->body()->all()['variables']['id'] === 'gid://shopify/Fulfillment/1');
    Saloon::assertNotSent(fn (GraphQL $request): bool => str_contains(sentQuery($request), 'ShopifyOrderFulfillmentOrders'));

    $fresh = $package->fresh();
    $shipment = $package->shipment->refresh();
    $replacementExport = PackageExport::query()
        ->where('package_id', $package->id)
        ->where('data_source_id', $source->id)
        ->sole();

    expect($lateResult->success)->toBeFalse()
        ->and($fresh->status)->toBe(PackageStatus::Shipped)
        ->and($fresh->exported)->toBeTrue()
        ->and($package->labels()->orderBy('id')->pluck('shopify_fulfillment_id')->all())
        ->toBe(['gid://shopify/Fulfillment/1', 'gid://shopify/Fulfillment/2'])
        ->and($shipment->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/99999')
        ->and($shipment->source_record_id)->toBe('gid://shopify/FulfillmentOrder/99999')
        ->and($replacementExport->status)->toBe(PackageExportStatus::Succeeded);
});

it('logs a warning and keeps the voided fulfillment ID when cancelling after a mid-flight void fails', function (): void {
    $package = directlyShippedShopifyPackage(fulfillmentId: null);
    $manager = User::factory()->manager()->create();

    $logChannel = Mockery::mock();
    $logChannel->shouldReceive('log')
        ->once()
        ->with(
            'warning',
            'Shopify fulfillment created during a void could not be cancelled automatically',
            Mockery::on(fn (array $context): bool => $context['package_id'] === $package->id
                && $context['shopify_fulfillment_id'] === 'gid://shopify/Fulfillment/1'
                && str_contains((string) $context['warning'], 'Fulfillment cannot be cancelled.')),
        );

    Log::shouldReceive('channel')->with(config('shipment-import.logging.channel', 'stack'))->andReturn($logChannel);
    Log::shouldReceive('warning')->zeroOrMoreTimes();
    Log::shouldReceive('info')->zeroOrMoreTimes();

    Saloon::fake([
        GraphQL::class => function (PendingRequest $pendingRequest) use ($package, $manager): MockResponse {
            $request = $pendingRequest->getRequest();
            assert($request instanceof GraphQL);

            if (str_contains(sentQuery($request), 'fulfillmentCreate')) {
                app(PackageLabelWorkflow::class)->voidLabel($package->fresh(), $manager);

                return MockResponse::make(['data' => ['fulfillmentCreate' => [
                    'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS', 'trackingInfo' => []],
                    'userErrors' => [],
                ]]]);
            }

            return MockResponse::make(['data' => ['fulfillmentCancel' => [
                'fulfillment' => null,
                'userErrors' => [['field' => ['id'], 'message' => 'Fulfillment cannot be cancelled.']],
            ]]]);
        },
    ]);

    $exportResult = app(PackageExportService::class)->exportPackage($package);

    $voidedLabel = $package->labels()->sole();

    expect($exportResult->success)->toBeFalse()
        ->and($exportResult->shouldRetry())->toBeFalse()
        ->and($voidedLabel->voided_at)->not->toBeNull()
        ->and($voidedLabel->shopify_fulfillment_id)->toBe('gid://shopify/Fulfillment/1')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($package->fresh()->exported)->toBeFalse();
});

it('stops before exporting to global destinations when the label was voided during the Shopify export', function (): void {
    config()->set('features.multi_client_enabled', true);

    $globalDriver = new class([]) implements DataSourceInterface, ExportDestinationInterface
    {
        public static int $exports = 0;

        public function __construct(array $config = []) {} // @phpstan-ignore constructor.unusedParameter

        public function fetchShipments(): Collection
        {
            return collect();
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            return collect();
        }

        public function validateConfiguration(): void {}

        public function getFieldMapping(): array
        {
            return [];
        }

        public function markExported(string $sourceRecordId): bool
        {
            return false;
        }

        public function getDestinationName(): string
        {
            return 'global-test';
        }

        public function exportPackage(array $data): ?string
        {
            self::$exports++;

            return null;
        }

        public function validateExportConfiguration(): void {}
    };
    $globalDriverClass = $globalDriver::class;
    $globalDriverClass::$exports = 0;

    DataSource::factory()->create([
        'source_type' => $globalDriverClass,
        'global_export' => true,
        'active' => true,
        'settings' => ['export_enabled' => true],
    ]);

    $package = directlyShippedShopifyPackage(fulfillmentId: null);
    $manager = User::factory()->manager()->create();

    Saloon::fake([
        GraphQL::class => function (PendingRequest $pendingRequest) use ($package, $manager): MockResponse {
            $request = $pendingRequest->getRequest();
            assert($request instanceof GraphQL);
            $query = sentQuery($request);

            if (str_contains($query, 'fulfillmentCreate')) {
                app(PackageLabelWorkflow::class)->voidLabel($package->fresh(), $manager);

                return MockResponse::make(['data' => ['fulfillmentCreate' => [
                    'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS', 'trackingInfo' => []],
                    'userErrors' => [],
                ]]]);
            }

            if (str_contains($query, 'fulfillmentCancel')) {
                return fulfillmentCancelled();
            }

            return reopenedOn('gid://shopify/FulfillmentOrder/54321');
        },
    ]);

    $result = app(PackageExportService::class)->exportPackage($package);

    expect($result->success)->toBeFalse()
        ->and($globalDriverClass::$exports)->toBe(0)
        ->and($package->packageExports()->count())->toBe(0)
        ->and($package->fresh()->exported)->toBeFalse();
});
