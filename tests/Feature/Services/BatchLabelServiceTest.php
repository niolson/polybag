<?php

use App\Contracts\PostageOfferSource;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\LabelBatchItemStatus;
use App\Enums\LabelBatchStatus;
use App\Enums\PackageStatus;
use App\Enums\PickingStatus;
use App\Enums\ShipmentStatus;
use App\Jobs\GenerateLabelJob;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\LabelBatch;
use App\Models\LabelBatchItem;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\BatchLabelService;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\FakeCarrierAdapter;
use App\Services\SettingsService;
use Illuminate\Bus\Events\BatchDispatched;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->service = new BatchLabelService;
    app(CarrierRegistry::class)->reset();
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

// --- validateShipmentsForBatch ---

it('marks already-shipped shipments as ineligible', function (): void {
    $shipment = Shipment::factory()->shipped()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->eligible)->toBeEmpty()
        ->and($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toBe('Already shipped');
});

it('marks a held shipment ineligible with its hold reason', function (): void {
    $shipment = Shipment::factory()->held('Fraud review')->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->eligible)->toBeEmpty()
        ->and($result->ineligible->first()['reason'])->toBe('On hold: Fraud review');
});

it('marks a shipment awaiting address validation ineligible only while the gate is on', function (): void {
    $shipment = Shipment::factory()->awaitingValidation()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    expect($this->service->validateShipmentsForBatch(collect([$shipment]))->eligible)->toHaveCount(1);

    app(SettingsService::class)->set('address_validation_gate_enabled', true, 'boolean');

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->eligible)->toBeEmpty()
        ->and($result->ineligible->first()['reason'])->toBe('Awaiting address validation');

    app(SettingsService::class)->clearCache();
});

it('marks Amazon-fulfilled (FBA) shipments as ineligible', function (): void {
    $shipment = Shipment::factory()->create([
        'metadata' => ['amazon_fulfilled_by' => 'AMAZON'],
    ]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->eligible)->toBeEmpty()
        ->and($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toBe('Fulfilled by Amazon (FBA)');
});

it('marks shipments without shipping method as ineligible', function (): void {
    $shipment = Shipment::factory()->withoutShippingMethod()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toBe('No shipping method assigned');
});

it('marks shipments with missing address fields as ineligible', function (): void {
    $shipment = Shipment::factory()->create(['address1' => null]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toBe('Missing address fields');
});

it('marks shipments with existing unshipped packages as ineligible', function (): void {
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);
    Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toBe('Has a package draft in progress');
});

it('marks partly shipped shipments as ineligible', function (): void {
    $shipment = Shipment::factory()->create();
    $item = ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 1]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 1]);
    $shipped = Package::factory()->shipped()->create(['shipment_id' => $shipment->id]);
    PackageItem::create(['package_id' => $shipped->id, 'shipment_item_id' => $item->id,
        'product_id' => $item->product_id, 'quantity' => 1]);
    $shipment->refresh()->updateShippedStatus();

    $result = $this->service->validateShipmentsForBatch(collect([$shipment->fresh()]));

    expect($result->eligible)->toBeEmpty()
        ->and($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toBe('Partly shipped');
});

it('never batches a package holding items an earlier package already shipped', function (): void {
    Bus::fake();
    $user = User::factory()->admin()->create();
    $shipment = Shipment::factory()->create();
    $shipped = ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 1]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 1]);

    $first = Package::factory()->shipped()->create(['shipment_id' => $shipment->id]);
    PackageItem::create(['package_id' => $first->id, 'shipment_item_id' => $shipped->id,
        'product_id' => $shipped->product_id, 'quantity' => 1]);
    $shipment->refresh()->updateShippedStatus();

    $result = $this->service->validateShipmentsForBatch(collect([$shipment->fresh()]));

    if ($result->eligible->isNotEmpty()) {
        $this->service->createBatch($result->eligible, BoxSize::factory()->create(), $user, 'pdf', null);
    }

    $batched = Package::where('shipment_id', $shipment->id)->where('status', PackageStatus::Unshipped)->first();
    expect($batched?->packageItems()->where('shipment_item_id', $shipped->id)->exists() ?? false)
        ->toBeFalse();
});

it('marks shipments with zero-weight products as ineligible', function (): void {
    $product = Product::factory()->create(['weight' => 0]);
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toContain('Item missing product weight');
});

it('marks shipments with transparency-required items as ineligible', function (): void {
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->withTransparency()->create(['shipment_id' => $shipment->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->ineligible)->toHaveCount(1)
        ->and($result->ineligible->first()['reason'])->toBe('Contains transparency-required items');
});

it('batch ships a shipment that has not been picked, even with picking on', function (): void {
    app(SettingsService::class)->set('picking_enabled', true);

    $shipment = Shipment::factory()->create(['picking_status' => PickingStatus::Pending]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]));

    expect($result->eligible)->toHaveCount(1)
        ->and($result->ineligible)->toBeEmpty();
});

it('correctly separates eligible and ineligible shipments', function (): void {
    $eligible = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $eligible->id]);

    $ineligible = Shipment::factory()->shipped()->create();
    ShipmentItem::factory()->create(['shipment_id' => $ineligible->id]);

    $result = $this->service->validateShipmentsForBatch(collect([$eligible, $ineligible]));

    expect($result->eligible)->toHaveCount(1)
        ->and($result->ineligible)->toHaveCount(1)
        ->and($result->hasIneligible())->toBeTrue()
        ->and($result->allIneligible())->toBeFalse();
});

it('marks all eligible when all shipments are valid', function (): void {
    $shipments = collect();
    for ($i = 0; $i < 3; $i++) {
        $s = Shipment::factory()->create();
        ShipmentItem::factory()->create(['shipment_id' => $s->id]);
        $shipments->push($s);
    }

    $result = $this->service->validateShipmentsForBatch($shipments);

    expect($result->eligible)->toHaveCount(3)
        ->and($result->ineligible)->toBeEmpty()
        ->and($result->hasIneligible())->toBeFalse();
});

// --- createBatch ---

it('creates packages with correct weight calculation', function (): void {
    Bus::fake();

    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create(['empty_weight' => 0.50, 'height' => 4, 'width' => 6, 'length' => 8]);

    $product1 = Product::factory()->create(['weight' => 1.00]);
    $product2 = Product::factory()->create(['weight' => 0.50]);

    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product1->id, 'quantity' => 2]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product2->id, 'quantity' => 1]);

    // Reload with relations for createBatch
    $shipment->load('shipmentItems.product');

    $batch = $this->service->createBatch(collect([$shipment]), $boxSize, $user, 'pdf', null)->batch;

    expect($batch)->toBeInstanceOf(LabelBatch::class)
        ->and($batch->total_shipments)->toBe(1)
        ->and($batch->status)->toBe(LabelBatchStatus::Pending);

    $package = Package::where('shipment_id', $shipment->id)->first();
    // 0.50 (box) + 2*1.00 (product1) + 1*0.50 (product2) = 3.00
    expect((float) $package->weight)->toBe(3.00)
        ->and((float) $package->height)->toBe(4.00)
        ->and((float) $package->width)->toBe(6.00)
        ->and((float) $package->length)->toBe(8.00);
});

it('creates package items from shipment items', function (): void {
    Bus::fake();

    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();

    $shipment = Shipment::factory()->create();
    $item1 = ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 3]);
    $item2 = ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 1]);

    $shipment->load('shipmentItems.product');

    $batch = $this->service->createBatch(collect([$shipment]), $boxSize, $user, 'pdf', null)->batch;

    $package = Package::where('shipment_id', $shipment->id)->first();
    $packageItems = PackageItem::where('package_id', $package->id)->get();

    expect($packageItems)->toHaveCount(2);
    expect($packageItems->firstWhere('shipment_item_id', $item1->id)->quantity)->toBe(3);
    expect($packageItems->firstWhere('shipment_item_id', $item2->id)->quantity)->toBe(1);
});

it('creates label batch items for each shipment', function (): void {
    Bus::fake();

    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();

    $shipments = collect();
    for ($i = 0; $i < 3; $i++) {
        $s = Shipment::factory()->create();
        ShipmentItem::factory()->create(['shipment_id' => $s->id]);
        $s->load('shipmentItems.product');
        $shipments->push($s);
    }

    $batch = $this->service->createBatch($shipments, $boxSize, $user, 'pdf', null)->batch;

    $batchItems = LabelBatchItem::where('label_batch_id', $batch->id)->get();

    expect($batchItems)->toHaveCount(3);
    expect($batchItems->pluck('status')->unique()->toArray())->toBe([LabelBatchItemStatus::Pending]);
});

it('dispatches a bus batch with jobs', function (): void {
    Bus::fake();

    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();

    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);
    $shipment->load('shipmentItems.product');

    $batch = $this->service->createBatch(collect([$shipment]), $boxSize, $user, 'zpl', 203)->batch;

    Bus::assertBatched(function ($batch): bool {
        return $batch->jobs->count() === 1;
    });

    expect($batch->label_format)->toBe('zpl')
        ->and($batch->label_dpi)->toBe(203);
});

// --- the report printer skip (shopify-shipping-carrier/07 constraint 4) ---

/**
 * An international shipment on a method that can buy from the named carriers,
 * each registered as a fake that answers the report printer gate as told.
 *
 * @param  array<string, CustomsDocumentDelivery>  $carriers
 */
function internationalShipmentOnCarriers(array $carriers): Shipment
{
    $method = ShippingMethod::factory()->create();

    foreach ($carriers as $name => $delivery) {
        $carrier = Carrier::factory()->create(['name' => $name, 'active' => true]);
        $service = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'active' => true]);
        $method->carrierServices()->attach($service->id);

        app(CarrierRegistry::class)->registerInstance($name, new FakeCarrierAdapter($name, $delivery));
    }

    $shipment = Shipment::factory()->create([
        'shipping_method_id' => $method->id,
        'address1' => '100 Queen St W',
        'city' => 'Toronto',
        'state_or_province' => 'ON',
        'postal_code' => 'M5H 2N2',
        'country' => 'CA',
    ]);
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    return $shipment;
}

it('skips an international shipment when every carrier on its method returns a separate customs form and there is no report printer', function (): void {
    $shipment = internationalShipmentOnCarriers(['UPS' => CustomsDocumentDelivery::Separate]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]), hasReportPrinter: false);

    expect($result->eligible)->toBeEmpty()
        ->and($result->ineligible->first()['reason'])->toBe('No document printer configured for the customs form');
});

it('keeps an international shipment when one carrier on its method fuses the customs form into the label', function (): void {
    // The batch has not chosen a carrier yet, and USPS's CP72 prints on the
    // label printer, so a method offering USPS beside UPS can still buy.
    $shipment = internationalShipmentOnCarriers([
        'UPS' => CustomsDocumentDelivery::Separate,
        'USPS' => CustomsDocumentDelivery::FusedIntoLabel,
    ]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]), hasReportPrinter: false);

    expect($result->eligible)->toHaveCount(1)
        ->and($result->ineligible)->toBeEmpty();
});

it('does not let an unconfigured fused-document carrier rescue the shipment from the skip', function (): void {
    // Rate shopping never asks an unconfigured adapter, so it is not a way the
    // batch could buy: the only carrier that can quote needs a report printer.
    $shipment = internationalShipmentOnCarriers(['UPS' => CustomsDocumentDelivery::Separate]);

    $usps = Carrier::factory()->create(['name' => 'USPS', 'active' => true]);
    $shipment->shippingMethod->carrierServices()->attach(
        CarrierService::factory()->create(['carrier_id' => $usps->id, 'active' => true])->id,
    );
    $unconfigured = Mockery::mock(PostageOfferSource::class);
    $unconfigured->shouldReceive('isConfigured')->andReturnFalse();
    $unconfigured->shouldNotReceive('customsDocumentDelivery');
    app(CarrierRegistry::class)->registerInstance('USPS', $unconfigured);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]), hasReportPrinter: false);

    expect($result->ineligible->first()['reason'])->toBe('No document printer configured for the customs form');
});

it('does not let a fused-document carrier that cannot reach the destination rescue the shipment from the skip', function (): void {
    // The same destination-capability filter rate shopping applies: a
    // military address is customs-declared, and a USPS service flagged unable
    // to reach it is not offered, leaving UPS alone.
    $shipment = internationalShipmentOnCarriers([
        'UPS' => CustomsDocumentDelivery::Separate,
        'USPS' => CustomsDocumentDelivery::FusedIntoLabel,
    ]);
    $shipment->update(['city' => 'FPO', 'state_or_province' => 'AE', 'postal_code' => '09532', 'country' => 'US']);
    CarrierService::query()->update(['can_ship_to_military_addresses' => true]);
    CarrierService::whereHas('carrier', fn ($q) => $q->where('name', 'USPS'))->update(['can_ship_to_military_addresses' => false]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]), hasReportPrinter: false);

    expect($result->ineligible->first()['reason'])->toBe('No document printer configured for the customs form');
});

it('keeps an international shipment on a separate-document carrier once a report printer is configured', function (): void {
    $shipment = internationalShipmentOnCarriers(['UPS' => CustomsDocumentDelivery::Separate]);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]), hasReportPrinter: true);

    expect($result->eligible)->toHaveCount(1);
});

it('never asks about a report printer for a domestic shipment', function (): void {
    $shipment = internationalShipmentOnCarriers(['UPS' => CustomsDocumentDelivery::Separate]);
    $shipment->update(['city' => 'Portland', 'state_or_province' => 'OR', 'postal_code' => '97201', 'country' => 'US']);

    $result = $this->service->validateShipmentsForBatch(collect([$shipment]), hasReportPrinter: false);

    expect($result->eligible)->toHaveCount(1);
});

it('hands the report printer flag to every label job in the batch', function (): void {
    Bus::fake();

    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();

    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);
    $shipment->load('shipmentItems.product');

    $this->service->createBatch(collect([$shipment]), $boxSize, $user, 'pdf', null, hasReportPrinter: true);

    Bus::assertBatched(fn ($batch): bool => $batch->jobs->every(fn (GenerateLabelJob $job): bool => $job->hasReportPrinter));
});

it('queues the batch only after its rows commit', function (): void {
    $levels = [];
    Event::listen(BatchDispatched::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });
    $baseline = DB::transactionLevel();

    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => Product::factory()->create(['weight' => 1.0])->id]);

    $this->service->createBatch(collect([$shipment->load('shipmentItems.product')]), BoxSize::factory()->create(), User::factory()->admin()->create(), 'pdf', null);

    expect($levels)->not->toBeEmpty()
        ->and(collect($levels)->every(fn (int $level): bool => $level === $baseline))->toBeTrue();
});

it('puts every label job on the labels queue, whichever way the batch is pushed', function (): void {
    Queue::fake();

    $shipments = collect(range(1, 3))->map(function (): Shipment {
        $shipment = Shipment::factory()->create();
        ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

        return $shipment->load('shipmentItems.product');
    });

    $this->service->createBatch($shipments, BoxSize::factory()->create(), User::factory()->admin()->create(), 'pdf', null);

    Queue::assertPushedOn(GenerateLabelJob::QUEUE, GenerateLabelJob::class);
    Queue::assertPushed(GenerateLabelJob::class, 3);
    Queue::assertNotPushed(GenerateLabelJob::class, fn (GenerateLabelJob $job, ?string $queue): bool => $queue !== GenerateLabelJob::QUEUE);
});

// --- a label job that dies (import-memory/02) ---

it('finishes a batch on its real counts when its last label job dies', function (): void {
    $queue = Queue::fake();

    $user = User::factory()->admin()->create();
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);
    $shipment->load('shipmentItems.product');

    $batch = $this->service->createBatch(collect([$shipment]), BoxSize::factory()->create(), $user, 'pdf', null)->batch;
    $batch->items()->sole()->update(['status' => LabelBatchItemStatus::Processing]);

    /** @var GenerateLabelJob $job */
    $job = $queue->pushed(GenerateLabelJob::class)->sole();
    $died = new RuntimeException('Allowed memory size exhausted');

    // In Laravel's order (`CallQueuedHandler::failed()`): the batch records
    // the failure, running its `finally`, before the job's own `failed()`.
    $job->batch()->recordFailedJob('dead-job-uuid', $died);
    $job->failed($died);

    $batch->refresh();
    $notification = $user->notifications()->sole();

    expect($batch->status)->toBe(LabelBatchStatus::Failed)
        ->and($batch->failed_shipments)->toBe(1)
        ->and($batch->completed_at)->not->toBeNull()
        ->and($notification->data['title'])->toBe("Batch #{$batch->id} Failed")
        ->and($notification->data['body'])->toStartWith('0 labels bought, 1 failed');
});

it('finishes a batch once, however many callers find it settled', function (): void {
    $user = User::factory()->admin()->create();
    $batch = LabelBatch::factory()->processing()->create(['user_id' => $user->id, 'successful_shipments' => 1]);
    LabelBatchItem::factory()->create(['label_batch_id' => $batch->id, 'status' => LabelBatchItemStatus::Success]);

    $this->service->finishIfSettled($batch);
    $this->service->finishIfSettled($batch);

    expect($batch->refresh()->status)->toBe(LabelBatchStatus::Completed)
        ->and($user->notifications()->count())->toBe(1);
});

it('leaves a batch running while an item has not settled', function (): void {
    $user = User::factory()->admin()->create();
    $batch = LabelBatch::factory()->processing()->create(['user_id' => $user->id]);
    LabelBatchItem::factory()->create(['label_batch_id' => $batch->id, 'status' => LabelBatchItemStatus::Success]);
    LabelBatchItem::factory()->create(['label_batch_id' => $batch->id, 'status' => LabelBatchItemStatus::Processing]);

    $this->service->finishIfSettled($batch);

    expect($batch->refresh()->status)->toBe(LabelBatchStatus::Processing)
        ->and($user->notifications()->count())->toBe(0);
});

// --- an overlapping run (release-polish/06) ---

/** A Shipment ready to batch, as validation leaves it. */
function batchableShipment(): Shipment
{
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    return $shipment->load('shipmentItems.product');
}

it('skips a Shipment an overlapping run drafted after validation, and batches the rest', function (): void {
    Bus::fake();
    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();
    $overlapping = batchableShipment();
    $other = batchableShipment();

    // Both runs validated the Shipment before either drafted it.
    $first = $this->service->createBatch(collect([$overlapping]), $boxSize, $user, 'pdf', null);
    $second = $this->service->createBatch(collect([$overlapping, $other]), $boxSize, $user, 'pdf', null);

    expect($first->skipped)->toBeEmpty()
        ->and($second->skipped)->toHaveCount(1)
        ->and($second->skipped->first()['shipment']->id)->toBe($overlapping->id)
        ->and($second->skipped->first()['reason'])->toBe('Shipment already has an active package draft.')
        ->and($second->batch->total_shipments)->toBe(1)
        ->and($second->batch->items()->sole()->shipment_id)->toBe($other->id)
        ->and(Package::where('shipment_id', $overlapping->id)->count())->toBe(1);
});

it('starts no batch when an overlapping run took every Shipment', function (): void {
    Bus::fake();
    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();
    $shipment = batchableShipment();

    $this->service->createBatch(collect([$shipment]), $boxSize, $user, 'pdf', null);
    $second = $this->service->createBatch(collect([$shipment]), $boxSize, $user, 'pdf', null);

    expect($second->batch)->toBeNull()
        ->and($second->skipped)->toHaveCount(1)
        ->and(LabelBatch::count())->toBe(1);
    Bus::assertBatchCount(1);
});

it('skips a Shipment held after validation, and drafts nothing for it', function (): void {
    Bus::fake();
    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();
    $heldSince = batchableShipment();
    $other = batchableShipment();

    // Validation passed; then a manager held it before the batch drafted it.
    Shipment::whereKey($heldSince->id)->update(['on_hold' => true, 'hold_reason' => 'Customer called']);

    $result = $this->service->createBatch(collect([$heldSince, $other]), $boxSize, $user, 'pdf', null);

    expect($result->skipped)->toHaveCount(1)
        ->and($result->skipped->first()['shipment']->id)->toBe($heldSince->id)
        ->and($result->skipped->first()['reason'])->toBe('On hold: Customer called')
        ->and($result->batch->items()->sole()->shipment_id)->toBe($other->id)
        ->and(Package::where('shipment_id', $heldSince->id)->exists())->toBeFalse();
});

it('does not skip a held order closed after validation for its stale hold', function (): void {
    Bus::fake();
    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();
    $shipment = batchableShipment();

    // Held, then cancelled: closing keeps the hold fields.
    Shipment::whereKey($shipment->id)->update([
        'on_hold' => true,
        'hold_reason' => 'Customer called',
        'status' => ShipmentStatus::Cancelled,
    ]);

    $result = $this->service->createBatch(collect([$shipment]), $boxSize, $user, 'pdf', null);

    // Left to the purchase, which refuses it as cancelled.
    expect($result->skipped)->toBeEmpty();
});

it('keeps the batch in the selected order', function (): void {
    Bus::fake();
    $shipments = collect([batchableShipment(), batchableShipment(), batchableShipment()])->reverse()->values();
    $boxSize = BoxSize::factory()->create();
    $user = User::factory()->admin()->create();

    $batch = $this->service->createBatch($shipments, $boxSize, $user, 'pdf', null)->batch;

    expect($batch->items()->orderBy('id')->pluck('shipment_id')->all())->toBe($shipments->pluck('id')->all());
});

it('drafts the items a Shipment has now, not those it was loaded with', function (): void {
    Bus::fake();
    $shipment = batchableShipment();
    $added = ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'quantity' => 3]);

    $result = $this->service->createBatch(collect([$shipment]), BoxSize::factory()->create(), User::factory()->admin()->create(), 'pdf', null);

    $packed = $result->batch->items()->sole()->package->packageItems;
    expect($packed)->toHaveCount(2)
        ->and($packed->firstWhere('shipment_item_id', $added->id)->quantity)->toBe(3);
});

it('creates the batch again when it deadlocks, listing a skipped Shipment once', function (): void {
    Bus::fake();
    $user = User::factory()->admin()->create();
    $boxSize = BoxSize::factory()->create();
    $taken = batchableShipment();
    $other = batchableShipment();
    $this->service->createBatch(collect([$taken]), $boxSize, $user, 'pdf', null);

    // Out of the suite's own transaction, since Laravel never retries one inside
    // another, and with the manager the app runs with: the suite's expects that
    // transaction. RefreshDatabase migrates afresh for the next test.
    DB::commit();
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $deadlocked = 0;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$deadlocked): void {
        // One of the batch's last writes, so there are drafts and a skip to undo.
        if ($deadlocked === 0 && str_starts_with($query, 'insert into') && str_contains($query, 'label_batch_items')) {
            $deadlocked++;
            $error = new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock; try restarting transaction');
            $error->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

            throw new QueryException('mysql', $query, $bindings, $error);
        }
    });

    $result = $this->service->createBatch(collect([$taken, $other]), $boxSize, $user, 'pdf', null);

    expect($deadlocked)->toBe(1)
        ->and($result->skipped)->toHaveCount(1)
        ->and($result->batch->total_shipments)->toBe(1)
        ->and(LabelBatch::count())->toBe(2)
        ->and(Package::where('shipment_id', $other->id)->count())->toBe(1);
});
