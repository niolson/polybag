<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\LabelBatchItemStatus;
use App\Enums\PackageStatus;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Http\Integrations\Amazon\Requests\GetShippingRates;
use App\Http\Integrations\Amazon\Requests\PurchaseShipment;
use App\Jobs\GenerateLabelJob;
use App\Models\Carrier;
use App\Models\CarrierAccountScope;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\LabelBatch;
use App\Models\LabelBatchItem;
use App\Models\Package;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use Illuminate\Support\Facades\Cache;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

/**
 * `carrier-catalog-reset/15`: Amazon Shipping sold to an order from another
 * channel is a direct rate. Batch ship buys it like UPS Ground, under the
 * method's `direct` row, and a rule names it as *Direct, Amazon Shipping
 * Ground*.
 */
beforeEach(function (): void {
    Cache::put('amazon_sp_api_access_token_'.md5('external-refresh-token'), 'external-access-token', 3600);

    $this->connection = DataSource::factory()->unassigned()->offeringOffAmazonShipping()->create([
        'name' => 'Amazon Shipping (3PL)',
        'settings' => ['marketplace_ids' => ['ATVPDKIKX0DER']],
        'secret_settings' => ['refresh_token' => 'external-refresh-token'],
    ]);
    CarrierAccountScope::create(['data_source_id' => $this->connection->id]);

    $this->package = externalPackage(createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']));

    Saloon::fake([
        GetShippingRates::class => externalRatesResponse(),
        PurchaseShipment::class => MockResponse::make(['payload' => [
            'shipmentId' => 'amzn1.sid.external-1',
            'packageDocumentDetails' => [[
                'packageClientReferenceId' => '1',
                'trackingId' => 'TBA123456789000',
                'packageDocuments' => [[
                    'type' => 'LABEL',
                    'format' => 'PNG',
                    'contents' => base64_encode('EXTERNAL-LABEL-BYTES'),
                ]],
            ]],
        ]]),
    ]);
});

function batchShip(Package $package): LabelBatchItem
{
    $item = LabelBatchItem::factory()->create([
        'label_batch_id' => LabelBatch::factory()->create(['user_id' => User::factory()->create()->id])->id,
        'shipment_id' => $package->shipment_id,
        'package_id' => $package->id,
        'status' => LabelBatchItemStatus::Pending,
    ]);

    (new GenerateLabelJob($item->id, 'pdf', null))->handle();

    return $item->fresh();
}

/**
 * A direct carrier on the same shipping method, quoting cheaper than Amazon
 * Shipping, which a rule naming Amazon Shipping Ground must never buy.
 */
function cheaperDirectRate(Package $package): void
{
    $carrier = Carrier::factory()->create(['name' => 'MockCarrier', 'active' => true]);
    $service = CarrierService::factory()->create([
        'carrier_id' => $carrier->id,
        'name' => 'Ground',
        'service_code' => 'GROUND',
        'active' => true,
    ]);
    $package->shipment->shippingMethod->carrierServices()->attach($service->id);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect([
        new RateResponse(carrier: 'MockCarrier', serviceCode: 'GROUND', serviceName: 'Ground', price: 1.00, carrierServiceId: $service->id, carrierId: $carrier->id),
    ]));
    $adapter->shouldNotReceive('createShipment');

    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);
}

function ruleNamingAmazonShippingGround(Package $package, ShippingRuleAction $action = ShippingRuleAction::TryFirst): void
{
    ShippingRule::factory()
        ->state(['action' => $action])
        ->soldThrough($action === ShippingRuleAction::TryFirst ? ShippingRuleSoldThrough::Direct : ShippingRuleSoldThrough::Any)
        ->forMethods($package->shipment->shippingMethod)
        ->targetingServices(amazonShippingGround())
        ->create();
}

it('batch ships a non-Amazon order on Amazon Shipping Ground unattended, under the method\'s direct row', function (): void {
    $item = batchShip($this->package);
    $package = $this->package->fresh();

    expect($item->status)->toBe(LabelBatchItemStatus::Success)
        ->and($package->status)->toBe(PackageStatus::Shipped)
        ->and($package->carrier)->toBe(Carrier::AMAZON_SHIPPING)
        ->and($package->tracking_number)->toBe('TBA123456789000')
        ->and($package->postage_data_source_id)->toBe($this->connection->id);

    Saloon::assertSent(fn (object $request): bool => $request instanceof GetShippingRates && $request->channelType() === 'EXTERNAL');
    Saloon::assertSent(PurchaseShipment::class);
});

it('buys Amazon Shipping Ground under a Direct rule naming it, though another direct rate is cheaper', function (): void {
    ruleNamingAmazonShippingGround($this->package);
    cheaperDirectRate($this->package);

    $item = batchShip($this->package);
    $package = $this->package->fresh();

    expect($item->status)->toBe(LabelBatchItemStatus::Success)
        ->and($package->tracking_number)->toBe('TBA123456789000')
        ->and($package->postage_data_source_id)->toBe($this->connection->id);

    Saloon::assertSent(PurchaseShipment::class);
});

it('pre-selects Amazon Shipping Ground on the Ship page under a Direct rule naming it', function (): void {
    ruleNamingAmazonShippingGround($this->package);
    cheaperDirectRate($this->package);

    $options = app(PackageShippingWorkflow::class)->prepareRates($this->package);

    expect($options->rateOptions)->toHaveCount(2)
        ->and($options->rateOptions[0]['carrier'])->toBe('MockCarrier')
        ->and($options->rateOptions[$options->selectedRateIndex]['serviceName'])->toBe('Amazon Shipping Ground');
});

it('lets a shipping rule exclude Amazon Shipping Ground', function (): void {
    ruleNamingAmazonShippingGround($this->package, ShippingRuleAction::NeverUse);

    expect(app(PackageShippingWorkflow::class)->prepareRates($this->package)->rateOptions)->toBe([]);

    $item = batchShip($this->package);

    expect($item->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($item->error_message)->toStartWith('No shipping rates available for this package.')
        // The trace's short form names the rule that removed it.
        ->and($item->error_message)->toContain('hid 1 offer from packers and automation');

    Saloon::assertNotSent(PurchaseShipment::class);
});

it('is not dropped by a rule excluding Amazon Buy Shipping', function (): void {
    ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Amazon)->forMethods($this->package->shipment->shippingMethod)->create();

    expect(batchShip($this->package)->status)->toBe(LabelBatchItemStatus::Success);
    Saloon::assertSent(PurchaseShipment::class);
});

/**
 * `international-customs-terms/09`: PolyBag sends Amazon Shipping no duties
 * terms, so unattended it is held for the destinations a source decides
 * terms for, though it is a direct rate in every other respect.
 */
function externalPackageToGermany(Package $package): void
{
    $package->shipment->update([
        'client_id' => Client::factory()->ddpToEu()->create()->id,
        'company' => null,
        'city' => 'Berlin',
        'state_or_province' => null,
        'postal_code' => '10117',
        'country' => 'DE',
    ]);
}

it('holds Amazon Shipping from batch ship into the EU, saying why', function (): void {
    externalPackageToGermany($this->package);

    $item = batchShip($this->package);

    expect($item->status)->toBe(LabelBatchItemStatus::Failed)
        ->and($item->error_message)->toContain('Amazon Shipping Ground')
        ->and($item->error_message)->toContain('Germany')
        ->and($item->error_message)->toContain('PolyBag cannot set duties terms on Amazon Shipping')
        ->and($item->error_message)->toContain('continental US');

    Saloon::assertNotSent(PurchaseShipment::class);
});

it('still buys a direct rate on the same EU package while Amazon Shipping is held', function (): void {
    externalPackageToGermany($this->package);

    $carrier = Carrier::factory()->create(['name' => 'MockCarrier', 'active' => true]);
    $service = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Ground', 'service_code' => 'GROUND', 'active' => true]);
    $this->package->shipment->shippingMethod->carrierServices()->attach($service->id);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    // Dearer than Amazon Shipping, so only the hold makes this the choice.
    $adapter->shouldReceive('getRates')->andReturn(collect([
        new RateResponse(carrier: 'MockCarrier', serviceCode: 'GROUND', serviceName: 'Ground', price: 99.00, carrierServiceId: $service->id, carrierId: $carrier->id),
    ]));
    $adapter->shouldReceive('createShipment')->once()->andReturn(ShipResponse::success(
        trackingNumber: 'DIRECT-DE-1',
        cost: 99.00,
        carrier: 'MockCarrier',
        service: 'Ground',
        labelData: base64_encode('label'),
    ));
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);

    $item = batchShip($this->package);

    expect($item->status)->toBe(LabelBatchItemStatus::Success)
        ->and($this->package->fresh()->tracking_number)->toBe('DIRECT-DE-1');

    Saloon::assertNotSent(PurchaseShipment::class);
});
