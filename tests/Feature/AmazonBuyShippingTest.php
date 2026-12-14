<?php

use App\Contracts\PackageLabelWorkflow;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\AmazonChannelType;
use App\Enums\BoxSizeType;
use App\Enums\CarrierPackaging;
use App\Enums\DeliveryEstimate;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\PostageSourceKind;
use App\Http\Integrations\Amazon\Requests\CancelAmazonShipment;
use App\Http\Integrations\Amazon\Requests\ConfirmShipment;
use App\Http\Integrations\Amazon\Requests\GetAdditionalInputsSchema;
use App\Http\Integrations\Amazon\Requests\GetShipmentDocuments;
use App\Http\Integrations\Amazon\Requests\GetShipmentTracking;
use App\Http\Integrations\Amazon\Requests\GetShippingRates;
use App\Http\Integrations\Amazon\Requests\PurchaseShipment;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\ObservedService;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingOffer;
use App\Models\SourceServiceMapping;
use App\Models\SpecialService;
use App\Models\User;
use App\Services\AmazonBuyShippingService;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\PackageShipping\EloquentPackageShippingWorkflow;
use App\Services\PostageSources\ObservedServiceMapper;
use App\Services\PostageSources\OfferStore;
use App\Services\PostageSources\PostageSourceDispatcher;
use App\Services\RateSelector;
use App\Services\SettingsService;
use App\Services\ShipmentImport\PackageExportService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShippingRateService;
use App\Services\TrackingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\SpecialServiceSeeder;
use Illuminate\Support\Facades\Cache;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Request;
use Saloon\Laravel\Facades\Saloon;

/**
 * The eligible half of a `getRates` reply, shaped from the production capture in
 * `.scratch/amazon-shipping-v2/` — two carriers, priced independently, with the
 * document and value-added-service detail that varies between them.
 *
 * OnTrac is the one that matters most: a carrier we hold no row for, no account
 * with and no adapter, offered at the lowest price and with no Confirmation
 * group at all.
 *
 * @return array<int, array<string, mixed>>
 */
function amazonEligibleRates(): array
{
    return [
        [
            'rateId' => '083bd8f2-960d-43a6-83ca-af5d4c578842',
            'carrierId' => 'ONTRAC',
            'carrierName' => 'OnTrac',
            'serviceId' => 'ONTRAC_MFN_GROUND',
            'serviceName' => 'OnTrac Ground',
            'totalCharge' => ['unit' => 'USD', 'value' => 5.79],
            'requiresAdditionalInputs' => false,
            'promise' => ['deliveryWindow' => ['start' => '2026-09-08T06:59:59Z', 'end' => '2026-09-08T06:59:59Z']],
            'availableValueAddedServiceGroups' => [],
            'supportedDocumentSpecifications' => amazonDocumentSpecifications(),
        ],
        [
            'rateId' => '1f5c0d51-6b2b-4bd1-9d3e-0b6b0f4b7a41',
            'carrierId' => 'UPS',
            'carrierName' => 'UPS',
            'serviceId' => 'UPS_PTP_NEXT_DAY_AIR_SAVER',
            'serviceName' => 'UPS Next Day Air Saver®',
            'totalCharge' => ['unit' => 'USD', 'value' => 16.06],
            'requiresAdditionalInputs' => false,
            'promise' => ['deliveryWindow' => ['start' => '2026-09-06T06:59:59Z', 'end' => '2026-09-06T06:59:59Z']],
            'availableValueAddedServiceGroups' => [[
                'groupId' => 'VAS_GROUP_ID_CONFIRMATION',
                'groupDescription' => 'Confirmation',
                'isRequired' => true,
                'valueAddedServices' => [
                    ['id' => 'SIGNATURE_CONFIRMATION', 'name' => 'Signature confirmation', 'cost' => ['unit' => 'USD', 'value' => 6.25]],
                    ['id' => 'NO_CONFIRMATION', 'name' => 'No confirmation', 'cost' => ['unit' => 'USD', 'value' => 0.0]],
                ],
            ]],
            'supportedDocumentSpecifications' => amazonDocumentSpecifications(),
        ],
    ];
}

/**
 * Every rate in the production capture offered PDF twice — letter and 4x6 — plus
 * ZPL at 300 DPI and a PNG, which carries the label alone and is what the adapter
 * prefers for a raster workstation (`03`'s live run).
 *
 * The print options are the captured ones, not a simplification: file joining
 * is offered as `[true]` only, and both PDF sizes make a `PACKSLIP` mandatory
 * beside the `LABEL` (UPS's letter size says `RECEIPT` instead). A version of
 * this fixture with `LABEL` alone let 22 tests pass against a purchase body
 * Amazon refuses — `10`.
 *
 * @return array<int, array<string, mixed>>
 */
function amazonDocumentSpecifications(): array
{
    return [
        [
            'format' => 'PDF',
            'size' => ['width' => 8.5, 'length' => 11.0, 'unit' => 'INCH'],
            'printOptions' => [['supportedDPIs' => [], 'supportedPageLayouts' => ['LEFT', 'RIGHT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'PACKSLIP', 'isMandatory' => true], ['name' => 'LABEL', 'isMandatory' => true]]]],
        ],
        [
            'format' => 'ZPL',
            'size' => ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH'],
            'printOptions' => [['supportedDPIs' => [300], 'supportedPageLayouts' => ['LEFT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'LABEL', 'isMandatory' => true]]]],
        ],
        [
            'format' => 'PNG',
            'size' => ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH'],
            'printOptions' => [['supportedDPIs' => [], 'supportedPageLayouts' => ['LEFT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'LABEL', 'isMandatory' => true]]]],
        ],
        [
            'format' => 'PDF',
            'size' => ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH'],
            'printOptions' => [['supportedDPIs' => [], 'supportedPageLayouts' => ['LEFT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'PACKSLIP', 'isMandatory' => true], ['name' => 'LABEL', 'isMandatory' => true]]]],
        ],
    ];
}

/**
 * A USPS offer as captured on 2026-09-11 for a Guam order: the Confirmation
 * group is required, and it offers no `NO_CONFIRMATION` — its free option is
 * `DELIVERY_CONFIRMATION`. The vocabulary UPS's group uses for "nothing" does
 * not exist here, which is what the first live purchase found (`10`).
 *
 * @param  array<int, array<string, mixed>>|null  $confirmationOptions
 * @return array<string, mixed>
 */
function amazonUspsRate(?array $confirmationOptions = null): array
{
    return [
        'rateId' => '7c0e4b2a-3d1f-4e7b-9a8c-2f6d5e4c3b2a',
        'carrierId' => 'USPS',
        'carrierName' => 'USPS',
        'serviceId' => 'USPS_PTP_GAH',
        'serviceName' => 'USPS Ground Advantage (1 - 70 lb)',
        'totalCharge' => ['unit' => 'USD', 'value' => 10.05],
        'requiresAdditionalInputs' => false,
        'promise' => ['deliveryWindow' => ['start' => '2026-09-18T06:59:59Z', 'end' => '2026-09-20T06:59:59Z']],
        'availableValueAddedServiceGroups' => [[
            'groupId' => 'VAS_GROUP_ID_CONFIRMATION',
            'groupDescription' => 'Confirmation',
            'isRequired' => true,
            'valueAddedServices' => $confirmationOptions ?? [
                ['id' => 'SIGNATURE_CONFIRMATION', 'name' => 'Signature confirmation', 'cost' => ['unit' => 'USD', 'value' => 4.15]],
                ['id' => 'DELIVERY_CONFIRMATION', 'name' => 'Delivery confirmation', 'cost' => ['unit' => 'USD', 'value' => 0]],
            ],
        ]],
        'supportedDocumentSpecifications' => amazonDocumentSpecifications(),
    ];
}

/**
 * @param  array<int, array<string, mixed>>|null  $rates
 * @param  array<int, array<string, mixed>>|null  $ineligibleRates
 */
function amazonRatesResponse(?array $rates = null, ?array $ineligibleRates = null): MockResponse
{
    return MockResponse::make(['payload' => [
        'requestToken' => 'amzn1.rq.ca171d6e-d13b-4973-993b-6461775',
        'rates' => $rates ?? amazonEligibleRates(),
        // `01`: the reason code is `UNKNOWN` on every entry Amazon returns, so
        // identity is the only thing worth harvesting from this array.
        'ineligibleRates' => $ineligibleRates ?? [[
            'carrierId' => '4PX',
            'carrierName' => '4PX',
            'serviceId' => '4PX_GLOBAL_EXPRESS_PRI_LI',
            'serviceName' => 'AMZ-4PX Global Express Priority-Li',
            'ineligibilityReasons' => [['code' => 'UNKNOWN', 'message' => 'Not an eligible ship method for this order.']],
        ]],
    ]]);
}

function amazonPurchaseResponse(string $shipmentId = 'amzn1.sid.abc123', string $format = 'ZPL'): MockResponse
{
    return MockResponse::make(['payload' => [
        'shipmentId' => $shipmentId,
        'promise' => ['deliveryWindow' => ['start' => '2026-09-08T06:59:59Z', 'end' => '2026-09-08T06:59:59Z']],
        'packageDocumentDetails' => [[
            'packageClientReferenceId' => '1',
            'trackingId' => 'D10012345678901',
            'packageDocuments' => [[
                'type' => 'LABEL',
                'format' => $format,
                'contents' => base64_encode('LABEL-BYTES'),
            ]],
        ]],
    ]]);
}

it('records a Buy Shipping purchase to Germany as source-decided, though the rate is rebuilt from the Offer', function (): void {
    // `international-customs-terms/09`: the rebuilt rate has lost the observed
    // service that marks it Amazon's, so the Offer's channel has to say so, or
    // the Label records nothing at all.
    $this->package->shipment->update([
        'company' => null,
        'city' => 'Berlin',
        'state_or_province' => null,
        'postal_code' => '10117',
        'country' => 'DE',
    ]);
    $this->package->packageItems->first()->product->update(['country_of_origin' => 'US']);

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), [])->first();

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    $label = $this->package->fresh()->activeLabel()->firstOrFail();
    $offer = ShippingOffer::where('public_id', $rate->offerId)->sole();

    expect($result->success)->toBeTrue()
        ->and($label->customs_terms['duties_terms_source'])->toBe('source_decided')
        ->and($label->customs_terms['duties_terms'])->toBeNull()
        ->and($label->customs_terms['registration'])->toBeNull()
        ->and($label->postage_data_source_id)->toBe($this->source->id)
        ->and($offer->declared_customs_terms)->toBe($label->customs_terms);
});

it('records the stamped source-decided terms when a lost Buy Shipping purchase is recovered', function (): void {
    $this->package->shipment->update([
        'company' => null,
        'city' => 'Berlin',
        'state_or_province' => null,
        'postal_code' => '10117',
        'country' => 'DE',
    ]);
    $this->package->packageItems->first()->product->update(['country_of_origin' => 'US']);

    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), [])->first();
    $stamped = [
        'duties_terms' => null,
        'duties_terms_source' => 'source_decided',
        'registration' => null,
        'recipient_tax_id' => null,
        'export_itn' => null,
        'duties_support_version' => 'stamped-at-claim',
    ];

    // Spent with nothing heard back, the terms stamped when it was claimed.
    ShippingOffer::where('public_id', $rate->offerId)->sole()
        ->forceFill(['consumed_at' => now(), 'declared_customs_terms' => $stamped])->save();

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
    ));

    expect($result->success)->toBeTrue()
        ->and($this->package->fresh()->activeLabel()->firstOrFail()->customs_terms)->toBe($stamped);
});

function amazonBuyShippingSource(): DataSource
{
    return DataSource::factory()->create([
        'source_type' => AmazonSource::class,
        'sells_postage' => true,
        'name' => 'Amazon Buy Shipping',
        'active' => true,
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
 * A packed, unshipped parcel on an Amazon order — one line, identified the way
 * an import identifies it.
 */
function amazonBuyShippingPackage(DataSource $source, array $packageAttributes = []): Package
{
    $shipment = Shipment::factory()->create([
        'data_source_id' => $source->id,
        'shipment_reference' => '111-2222222-3333333',
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);

    $package = Package::factory()->create([
        'shipment_id' => $shipment->id,
        'weight' => 0.75,
        'length' => 9.0,
        'width' => 6.0,
        'height' => 2.0,
        ...$packageAttributes,
    ]);

    $product = Product::factory()->create(['weight' => 0.5]);
    $shipmentItem = $shipment->shipmentItems()->create([
        'product_id' => $product->id,
        'source_item_id' => 'AMAZON-ITEM-123',
        'quantity' => 1,
        'value' => 13.99,
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    return $package->fresh();
}

function amazonAdapter(): AmazonBuyShippingAdapter
{
    return new AmazonBuyShippingAdapter;
}

beforeEach(function (): void {
    Setting::updateOrCreate(['key' => 'require_mfa'], ['value' => '1', 'type' => 'boolean', 'group' => 'general']);
    app(SettingsService::class)->clearCache();

    Cache::put('amazon_sp_api_access_token_'.md5('test-refresh-token'), 'test-access-token', 3600);

    $this->source = amazonBuyShippingSource();
    $this->package = amazonBuyShippingPackage($this->source);
});

it('quotes every eligible offer under the carrier Amazon named for it', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    expect($rates->pluck('carrier')->all())->toBe(['OnTrac', 'UPS'])
        ->and($rates->pluck('serviceCode')->all())->toBe(['ONTRAC_MFN_GROUND', 'UPS_PTP_NEXT_DAY_AIR_SAVER'])
        ->and($rates->first()->price)->toBe(5.79)
        ->and($rates->first()->serviceName)->toBe('OnTrac Ground')
        // 23:59:59 Pacific on the 7th, Amazon's day (`carrier-aware-deadlines/03`).
        ->and($rates->first()->deliveryDate)->toBe('2026-09-07');
});

it('reads a promise as the marketplace day before its UTC date, against a deadline and on the page', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-01 12:00:00', 'America/Los_Angeles'));
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $onTrac = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])
        ->firstWhere('serviceCode', 'ONTRAC_MFN_GROUND');

    // OnTrac's promise ends 2026-09-08T06:59:59Z: on time for a deadline of the
    // 7th, read as UTC it was a day late; late for a deadline of the 6th.
    $classify = fn (string $deadline) => app(RateSelector::class)->classify(collect([$onTrac]), Carbon::parse($deadline))->first();

    expect($classify('2026-09-07')->isOnTime)->toBeTrue()
        ->and($classify('2026-09-07')->delivery)->toBe(DeliveryEstimate::OnTime)
        ->and($classify('2026-09-06')->isOnTime)->toBeFalse()
        ->and($classify('2026-09-06')->delivery)->toBe(DeliveryEstimate::Late)
        ->and($onTrac->deliveryDescription())->toBe('Delivers Mon, Sep 7');
});

it('sends a getRates body that conforms to the published Shipping v2 schema', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    Saloon::assertSent(function (GetShippingRates $request): bool {
        $body = $request->body()->all();

        assertMatchesSpApiSchema($body, 'GetRatesRequest', 'shippingV2');

        return $body['channelDetails'] === [
            'channelType' => 'AMAZON',
            'amazonOrderDetails' => ['orderId' => '111-2222222-3333333'],
        ]
            && $body['packages'][0]['packageClientReferenceId'] === (string) $this->package->id
            && $body['packages'][0]['items'][0]['itemIdentifier'] === 'AMAZON-ITEM-123'
            && $request->headers()->get('x-amzn-shipping-business-id') === 'AmazonShipping_US';
    });
});

it('values an Amazon order\'s items in the currency it was paid in', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);
    $this->package->shipment->update(['currency' => 'CAD']);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), []);

    Saloon::assertSent(fn (GetShippingRates $request): bool => $request->body()->all()['packages'][0]['items'][0]['itemValue']['unit'] === 'CAD'
        && $request->body()->all()['packages'][0]['insuredValue']['unit'] === 'USD');
});

it('does not offer Amazon Shipping to an order from another channel with no connection scoped to it', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $this->package->shipment->update([
        'data_source_id' => null,
        'metadata' => [],
    ]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), []);

    expect($rates)->toBeEmpty();
    Saloon::assertNothingSent();
});

it('keeps the tokens that can spend money out of the rate and in the offer', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);
    $offer = ShippingOffer::where('public_id', $rates->first()->offerId)->firstOrFail();

    expect($rates)->toHaveCount(2)
        ->and($rates->pluck('offerId')->filter()->unique())->toHaveCount(2)
        ->and($offer->postage_source)->toBe(PostageSource::PostageDataSource)
        ->and($offer->postage_data_source_id)->toBe($this->source->id)
        ->and($offer->carrier)->toBe('OnTrac')
        ->and($offer->purchase_context['rateId'])->toBe('083bd8f2-960d-43a6-83ca-af5d4c578842')
        ->and($offer->purchase_context['requestToken'])->toBe('amzn1.rq.ca171d6e-d13b-4973-993b-6461775')
        ->and($offer->expires_at)->not->toBeNull()
        // Amazon publishes no expiry, so the window is tracked from our side and
        // deliberately closes inside Amazon's ten minutes.
        ->and($offer->expires_at->lessThan(now()->addMinutes(10)))->toBeTrue()
        // The one field that can buy a label never reaches browser state.
        ->and($rates->first()->toArray())->not->toHaveKey('purchase_context')
        ->and($offer->toArray())->not->toHaveKey('purchase_context');
});

it('stores the packaging requirement with the offer, so the purchase restores it from there', function (): void {
    // ADR-0005: every rate says which packaging it requires, and an Amazon
    // rate's requirement travels in the offer's rate metadata rather than in a
    // column. OnTrac Ground and UPS Next Day Air Saver are shipper-packaging
    // rates; the carrier-packaging cases are below.
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);
    $offer = ShippingOffer::where('public_id', $rates->first()->offerId)->firstOrFail();

    expect($rates->first()->packagingRequirement->isShipperPackaging())->toBeTrue()
        ->and($offer->rate_metadata[PackagingRequirement::RATE_METADATA_KEY])
        ->toBe(PackagingRequirement::shipperPackaging()->toArray())
        ->and(PackagingRequirement::fromRateMetadata($offer->rate_metadata)->isShipperPackaging())->toBeTrue()
        // What the purchase asks: the same classifier, run on the same serviceId.
        ->and(amazonAdapter()->packagingRequirementFor($rates->first())->toArray())
        ->toBe($rates->first()->packagingRequirement->toArray());
});

it('tags every rate with the discovered service it is an offer of', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);
    $identity = $rates->first()->observedService;

    expect($identity)->not->toBeNull()
        ->and($identity->source)->toBe('amazon')
        ->and($identity->externalCarrierId)->toBe('ONTRAC')
        ->and($identity->externalServiceId)->toBe('ONTRAC_MFN_GROUND')
        ->and($rates->every(fn (RateResponse $rate): bool => $rate->observedService !== null))->toBeTrue();
});

it('records observed services under the order\'s marketplace, else the connection\'s primary', function (?string $orderMarketplace, string $recorded): void {
    $this->source->update(['settings' => [
        ...$this->source->settings,
        'marketplace_ids' => ['ATVPDKIKX0DER', 'A2EUQ1WTGCTBG2'],
        'primary_marketplace_id' => 'ATVPDKIKX0DER',
    ]]);
    $this->package->shipment->update(['metadata' => [
        ...$this->package->shipment->metadata,
        ...($orderMarketplace === null ? [] : ['amazon_sales_channel' => ['channelName' => 'Amazon.ca', 'marketplaceId' => $orderMarketplace]]),
    ]]);
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), []);

    expect(ObservedService::pluck('marketplace')->unique()->values()->all())->toBe([$recorded])
        ->and(app(AmazonBuyShippingService::class)->marketplaceIdFor($this->package->fresh(), $this->source->fresh()))->toBe($recorded);
})->with([
    'the order\'s own' => ['A2EUQ1WTGCTBG2', 'A2EUQ1WTGCTBG2'],
    'none recorded' => [null, 'ATVPDKIKX0DER'],
]);

it('records the ineligible catalog alongside what was on offer, and authors nothing', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $carriersBefore = Carrier::count();
    $servicesBefore = CarrierService::count();

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    expect(ObservedService::count())->toBe(3)
        ->and(ObservedService::where('external_carrier_id', 'ONTRAC')->value('last_eligible_at'))->not->toBeNull()
        ->and(ObservedService::where('external_carrier_id', '4PX')->value('last_eligible_at'))->toBeNull()
        ->and(ObservedService::where('external_carrier_id', '4PX')->value('external_service_name'))
        ->toBe('AMZ-4PX Global Express Priority-Li')
        // ADR-0003 decision 2: promotion into the authored catalog is a human act.
        ->and(Carrier::count())->toBe($carriersBefore)
        ->and(CarrierService::count())->toBe($servicesBefore);
});

it('names a rate by the carrier service somebody mapped it to', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    // Seen once so there is an identity to map, then mapped by hand.
    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    $ontrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $ground = $ontrac->carrierServices()->create([
        'name' => 'Ground',
        'service_code' => 'ONTRAC_GROUND',
    ]);

    app(ObservedServiceMapper::class)->map(
        ObservedService::where('external_carrier_id', 'ONTRAC')->firstOrFail(),
        $ground,
    );

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    expect($rates->first()->carrier)->toBe('OnTrac')
        ->and($rates->first()->carrierId)->toBe($ontrac->id)
        ->and($rates->first()->carrierServiceId)->toBe($ground->id)
        ->and($rates->first()->serviceCode)->toBe('ONTRAC_GROUND')
        ->and($rates->first()->serviceName)->toBe('Ground')
        // The identity is unchanged by naming it: approval is still keyed on
        // what Amazon called it.
        ->and($rates->first()->observedService->externalServiceId)->toBe('ONTRAC_MFN_GROUND');
});

it('ignores a mapping onto another carrier\'s service', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $ontrac = Carrier::factory()->create(['name' => 'OnTrac']);
    $groundAdvantage = Carrier::firstOrCreate(['name' => 'USPS'])->carrierServices()->create([
        'name' => 'Ground Advantage',
        'service_code' => 'USPS_GROUND_ADVANTAGE',
    ]);

    // Written before the mapper refused one.
    SourceServiceMapping::map(PostageSourceKind::Amazon, 'ONTRAC', 'ONTRAC_MFN_GROUND', $groundAdvantage->id);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    expect($rate->carrier)->toBe('OnTrac')
        ->and($rate->carrierId)->toBe($ontrac->id)
        ->and($rate->carrierServiceId)->toBeNull()
        ->and($rate->serviceCode)->toBe('ONTRAC_MFN_GROUND');
});

it('keeps Amazon\'s carrier of record when the mapped carrier is one it cannot name', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    // No OnTrac row and no alias, so the mapper cannot tell this is wrong.
    $groundAdvantage = Carrier::firstOrCreate(['name' => 'USPS'])->carrierServices()->create([
        'name' => 'Ground Advantage',
        'service_code' => 'USPS_GROUND_ADVANTAGE',
    ]);
    SourceServiceMapping::map(PostageSourceKind::Amazon, 'ONTRAC', 'ONTRAC_MFN_GROUND', $groundAdvantage->id);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    // The mapping names the service; who carries the parcel is still Amazon's word.
    expect($rate->carrier)->toBe('OnTrac')
        ->and($rate->carrierId)->toBeNull()
        ->and($rate->carrierServiceId)->toBe($groundAdvantage->id);
});

it('drops an offer that cannot honor a hard-required signature, and keeps the one that can', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $request = RateRequest::fromPackage($this->package)
        ->withSpecialServiceCodes(['signature_required'], requiredCodes: ['signature_required']);

    $rates = amazonAdapter()->getRates($request, []);

    // OnTrac offers no Confirmation group at all; UPS offers one.
    expect($rates->pluck('carrier')->all())->toBe(['UPS']);
});

it('keeps an Amazon offer that cannot add a signature the method only prefers', function (): void {
    (new SpecialServiceSeeder)->run();
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    amazonShippingMethodFor($this->package);
    $this->package->shipment->fresh()->shippingMethod->specialServices()->attach(
        SpecialService::where('code', 'signature_required')->value('id'),
        ['mode' => 'default'],
    );

    $rates = app(ShippingRateService::class)->getShippingRates($this->package->id);

    // OnTrac offers no Confirmation group; a preference must not remove it.
    expect($rates->pluck('carrier')->sort()->values()->all())->toBe(['OnTrac', 'UPS']);
});

it('drops an Amazon offer that cannot add a signature the method requires', function (): void {
    (new SpecialServiceSeeder)->run();
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    amazonShippingMethodFor($this->package);
    $this->package->shipment->fresh()->shippingMethod->specialServices()->attach(
        SpecialService::where('code', 'signature_required')->value('id'),
        ['mode' => 'required'],
    );

    $rates = app(ShippingRateService::class)->getShippingRates($this->package->id);

    expect($rates->pluck('carrier')->all())->toBe(['UPS']);
});

it('holds a required signature when the method only prefers an adult one', function (): void {
    (new SpecialServiceSeeder)->run();
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    amazonShippingMethodFor($this->package);
    $method = $this->package->shipment->fresh()->shippingMethod;
    $method->specialServices()->attach(SpecialService::where('code', 'signature_required')->value('id'), ['mode' => 'required']);
    $method->specialServices()->attach(SpecialService::where('code', 'adult_signature_required')->value('id'), ['mode' => 'default']);

    $rates = app(ShippingRateService::class)->getShippingRates($this->package->id);

    // The adult signature is a preference; the plain one is still owed.
    expect($rates->pluck('carrier')->all())->toBe(['UPS']);

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rates->first(),
        labelFormat: 'zpl',
    ));

    // UPS offers no adult signature, so the required plain one is bought.
    Saloon::assertSent(fn (Request $request): bool => $request instanceof PurchaseShipment
        && $request->body()->all()['requestedValueAddedServices'] === [['id' => 'SIGNATURE_CONFIRMATION']]);
});

it('buys a preferred signature on a mapped Amazon offer whatever the catalog scopes', function (): void {
    (new SpecialServiceSeeder)->run();
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    // Seen once so there is an identity to map.
    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    $ups = Carrier::firstOrCreate(['name' => 'UPS']);
    $saver = $ups->carrierServices()->create(['name' => 'Next Day Air Saver', 'service_code' => '13']);
    $ground = $ups->carrierServices()->create(['name' => 'Ground', 'service_code' => '03']);

    // Catalog scoping says only UPS Ground carries a signature. It binds
    // direct offers only (ADR-0006 decision 10).
    $signature = SpecialService::where('code', 'signature_required')->sole();
    $signature->carrierServices()->attach($ground->id);

    app(ObservedServiceMapper::class)->map(
        ObservedService::where('external_service_id', 'UPS_PTP_NEXT_DAY_AIR_SAVER')->firstOrFail(),
        $saver,
    );

    amazonShippingMethodFor($this->package);
    $this->package->shipment->fresh()->shippingMethod->specialServices()->attach($signature->id, ['mode' => 'default']);

    $rate = app(ShippingRateService::class)->getShippingRates($this->package->id)->firstWhere('carrier', 'UPS');

    // Fresh: the first quote cached the shipment's method before it changed.
    app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
    ));

    Saloon::assertSent(fn (Request $request): bool => $request instanceof PurchaseShipment
        && $request->body()->all()['requestedValueAddedServices'] === [['id' => 'SIGNATURE_CONFIRMATION']]);
});

it('drops an offer that can add only an adult signature when a plain one is required', function (): void {
    (new SpecialServiceSeeder)->run();

    $adultOnly = amazonEligibleRates()[1];
    $adultOnly['availableValueAddedServiceGroups'][0]['valueAddedServices'] = [
        ['id' => 'ADULT_SIGNATURE_CONFIRMATION', 'name' => 'Adult signature confirmation', 'cost' => ['unit' => 'USD', 'value' => 8.50]],
        ['id' => 'NO_CONFIRMATION', 'name' => 'No confirmation', 'cost' => ['unit' => 'USD', 'value' => 0.0]],
    ];

    Saloon::fake([GetShippingRates::class => amazonRatesResponse([$adultOnly])]);

    amazonShippingMethodFor($this->package);
    $this->package->shipment->fresh()->shippingMethod->specialServices()->attach(
        SpecialService::where('code', 'signature_required')->value('id'),
        ['mode' => 'required'],
    );

    // Its purchase would ask for a plain signature it does not have, and the
    // required group would then be answered with no confirmation at all.
    expect(app(ShippingRateService::class)->getShippingRates($this->package->id))->toBeEmpty();
});

it('retires an offer when a special service it was quoted as preferring becomes required', function (): void {
    (new SpecialServiceSeeder)->run();
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    amazonShippingMethodFor($this->package);
    $method = $this->package->shipment->fresh()->shippingMethod;
    $signatureId = SpecialService::where('code', 'signature_required')->value('id');
    $method->specialServices()->attach($signatureId, ['mode' => 'default']);

    $ontrac = app(ShippingRateService::class)->getShippingRates($this->package->id)->firstWhere('carrier', 'OnTrac');
    $offer = ShippingOffer::where('public_id', $ontrac->offerId)->sole();

    expect($offer->quoteInputsChangedSince($this->package))->toBeFalse();

    $method->specialServices()->updateExistingPivot($signatureId, ['mode' => 'required']);

    // OnTrac cannot add a signature, and one is now owed.
    expect($offer->quoteInputsChangedSince($this->package))->toBeTrue();
});

it('drops an offer it could not print, before any money is spent', function (): void {
    $unprintable = amazonEligibleRates();
    $unprintable[0]['supportedDocumentSpecifications'] = [[
        'format' => 'EPL',
        'size' => ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH'],
        'printOptions' => [['supportedDPIs' => [], 'supportedPageLayouts' => ['LEFT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'LABEL', 'isMandatory' => true]]]],
    ]];

    Saloon::fake([GetShippingRates::class => amazonRatesResponse($unprintable)]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    expect($rates->pluck('carrier')->all())->toBe(['UPS']);
});

/**
 * An eligible USPS rate under a different serviceId, for the packaging filter:
 * everything Amazon returns for a flat-rate envelope is shaped like Ground
 * Advantage apart from the id and the name.
 *
 * @return array<string, mixed>
 */
function amazonUspsRateFor(string $serviceId, string $serviceName): array
{
    return [
        ...amazonUspsRate(),
        'rateId' => 'rate-'.strtolower($serviceId),
        'serviceId' => $serviceId,
        'serviceName' => $serviceName,
    ];
}

/**
 * A FedEx Express Saver One Rate offer, the shape the 2026-09-11 live run
 * listed for a 4x6x6 box (`amazon-buy-shipping/12`).
 *
 * @return array<string, mixed>
 */
function amazonFedexOneRate(): array
{
    return [
        ...amazonUspsRate(),
        'rateId' => 'rate-fedex-one-rate',
        'carrierId' => 'FEDEX',
        'carrierName' => 'FedEx',
        'serviceId' => 'FEDEX_PTP_EXPRESS_SAVER_ONE_RATE',
        'serviceName' => 'FedEx Express Saver® One Rate',
        'availableValueAddedServiceGroups' => [],
    ];
}

/**
 * The Package under test, put in a box size of the given type and carrier
 * packaging — the two things {@see AmazonBuyShippingAdapter} reads to decide
 * what an offer's packaging has to be.
 */
function amazonPackageIn(Package $package, BoxSizeType $type, ?CarrierPackaging $carrierPackaging = null): Package
{
    $package->update(['box_size_id' => BoxSize::factory()->create([
        'type' => $type,
        'carrier_packaging' => $carrierPackaging,
    ])->id]);

    return $package->fresh();
}

it('drops a flat-rate envelope offer for a parcel in a box', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        ...amazonEligibleRates(),
        amazonUspsRateFor('USPS_PTP_PRI_FRE', 'USPS Priority Mail Flat Rate Envelope'),
        amazonUspsRateFor('USPS_PTP_EXP_PFRE_INTL', 'USPS Priority Mail Express International Padded Flat Rate Envelope'),
    ])]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    expect($rates->pluck('serviceCode')->all())->toBe(['ONTRAC_MFN_GROUND', 'UPS_PTP_NEXT_DAY_AIR_SAVER']);
});

it('drops a flat-rate box offer even when the parcel is a box', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        ...amazonEligibleRates(),
        amazonUspsRateFor('USPS_PTP_PRI_MFRB', 'USPS Priority Mail Medium Flat Rate Box'),
    ])]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    // A box is not *that* box: `USPS_PTP_PRI_MFRB` is `exactly(UspsMediumFlatRateBox)`,
    // and this box size declares no carrier packaging.
    expect($rates->pluck('serviceCode')->all())->toBe(['ONTRAC_MFN_GROUND', 'UPS_PTP_NEXT_DAY_AIR_SAVER']);
});

it('drops FedEx One Rate for the packer\'s own box and keeps it for FedEx packaging', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([amazonFedexOneRate()])]);

    $ownBox = amazonPackageIn($this->package, BoxSizeType::BOX);

    expect(amazonAdapter()->getRates(RateRequest::fromPackage($ownBox), []))->toBeEmpty();

    $fedexPak = amazonPackageIn($this->package, BoxSizeType::PADDED_MAILER, CarrierPackaging::FedexPak);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($fedexPak), []);

    // One Rate says FedEx-supplied and never which, so the requirement is
    // every FedEx packaging and a Pak meets it.
    expect($rates->pluck('serviceCode')->all())->toBe(['FEDEX_PTP_EXPRESS_SAVER_ONE_RATE'])
        ->and($rates->first()->packagingRequirement->accepts(CarrierPackaging::FedexPak))->toBeTrue()
        ->and($rates->first()->packagingRequirement->accepts(CarrierPackaging::Fedex25kgBox))->toBeTrue()
        ->and($rates->first()->packagingRequirement->accepts(CarrierPackaging::UspsFlatRateEnvelope))->toBeFalse()
        ->and($rates->first()->packagingRequirement->accepts(null))->toBeFalse();
});

it('offers nothing for a Package in UPS packaging, which Amazon never quotes for', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        ...amazonEligibleRates(),
        amazonUspsRateFor('USPS_PTP_PRI_MFRB', 'USPS Priority Mail Medium Flat Rate Box'),
        amazonFedexOneRate(),
    ])]);

    // Every Amazon offer is the shipper's packaging, a USPS flat-rate
    // packaging or FedEx packaging; none of them is `exactly(UpsPak)`, so a
    // Package in one sees no Amazon offers and only direct UPS rates it.
    $upsPak = amazonPackageIn($this->package, BoxSizeType::PADDED_MAILER, CarrierPackaging::UpsPak);

    expect(amazonAdapter()->getRates(RateRequest::fromPackage($upsPak), []))->toBeEmpty();
});

/**
 * The four content-restricted services Amazon has been seen to name, for
 * `carrier-catalog-reset/04`. No capture has ever returned one as eligible —
 * Amazon refused all of them for the products in the order — so these are
 * fixtures shaped like the eligible USPS offers beside them, under the carrier
 * Amazon names for each.
 *
 * @return array<int, array<string, mixed>>
 */
function amazonContentRestrictedRates(): array
{
    $ups = ['carrierId' => 'UPS', 'carrierName' => 'UPS'];

    return [
        amazonUspsRateFor('USPS_PTP_MM', 'USPS Media Mail'),
        amazonUspsRateFor('USPS_PTP_BPM', 'USPS Bound Printed Matter'),
        [...amazonUspsRateFor('UPS_PTP_SUREPOST_MEDIA', 'UPS Ground Saver Media (Tender to UPS only)'), ...$ups],
        [...amazonUspsRateFor('UPS_PTP_SUREPOST_BPM', 'UPS Ground Saver BPM (Tender to UPS only)'), ...$ups],
    ];
}

/**
 * Mark every product in the Package as media, so it qualifies for Media Mail.
 */
function amazonMediaPackage(Package $package): Package
{
    $package->packageItems->each(fn (PackageItem $item) => $item->product->update(['is_media' => true]));

    return $package->fresh();
}

it('drops both Media Mail services for a package that does not qualify, and keeps Bound Printed Matter as attended-only', function (): void {
    $this->seed(ReferenceDataSeeder::class);
    Saloon::fake([GetShippingRates::class => amazonRatesResponse(amazonContentRestrictedRates())]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    expect($rates->pluck('serviceCode')->all())->toBe(['USPS_PTP_BPM'])
        ->and($rates->first()->contentRestricted)->toBeTrue()
        // No offer is issued for a rate nobody is shown.
        ->and(ShippingOffer::where('package_id', $package->id)->pluck('service_code')->all())->toBe(['USPS_PTP_BPM'])
        // The catalog still learns every one of them exists.
        ->and(ObservedService::whereIn('external_service_id', [
            'USPS_PTP_MM', 'USPS_PTP_BPM', 'UPS_PTP_SUREPOST_MEDIA', 'UPS_PTP_SUREPOST_BPM',
        ])->count())->toBe(4);
});

it('offers both Media Mail services as the seeded catalog services to a package whose items are all media, and still drops Ground Saver BPM', function (): void {
    $this->seed(ReferenceDataSeeder::class);
    Saloon::fake([GetShippingRates::class => amazonRatesResponse(amazonContentRestrictedRates())]);

    $package = amazonMediaPackage(amazonPackageIn($this->package, BoxSizeType::BOX));

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), [])->keyBy('serviceCode');
    $groundSaverMedia = CarrierService::query()->where('service_code', '95')->sole();

    expect($rates->pluck('serviceCode')->all())->toBe(['MEDIA_MAIL', 'USPS_PTP_BPM', '95'])
        ->and($rates['MEDIA_MAIL']->contentRestricted)->toBeFalse()
        ->and($rates['95']->carrier)->toBe(Carrier::UPS)
        ->and($rates['95']->serviceName)->toBe('UPS Ground Saver Media')
        ->and($rates['95']->carrierServiceId)->toBe($groundSaverMedia->id)
        ->and($rates['95']->contentRestricted)->toBeFalse()
        // Bound Printed Matter stays attended-only, qualifying or not: nothing
        // vouches for bound printed matter.
        ->and($rates['USPS_PTP_BPM']->contentRestricted)->toBeTrue();
});

it('names an offer for a seeded identifier as its catalog service, under its carrier of record', function (): void {
    $this->seed(ReferenceDataSeeder::class);
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->keyBy('carrier');
    $onTracGround = CarrierService::query()->where('service_code', 'ONTRAC_MFN_GROUND')->sole();
    $offer = ShippingOffer::where('public_id', $rates['OnTrac']->offerId)->sole();

    expect($rates->keys()->all())->toBe([Carrier::ONTRAC, Carrier::UPS])
        ->and($rates['OnTrac']->serviceName)->toBe('OnTrac Ground')
        ->and($rates['OnTrac']->carrierServiceId)->toBe($onTracGround->id)
        ->and($rates['OnTrac']->carrierId)->toBe($onTracGround->carrier_id)
        ->and($offer->carrier_service_id)->toBe($onTracGround->id)
        ->and($rates['UPS']->serviceCode)->toBe('13')
        ->and($rates['UPS']->serviceName)->toBe('UPS Next Day Air Saver');
});

it('holds mapped Media Mail to the requirement of the service it is mapped to', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        amazonUspsRateFor('USPS_PTP_MM', 'USPS Media Mail'),
        amazonUspsRateFor('USPS_PTP_GAH', 'USPS Ground Advantage (1 - 70 lb)'),
    ])]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX);
    amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    $usps = Carrier::factory()->usps()->create();
    $mediaMail = CarrierService::factory()->uspsMediaMail()->for($usps)->create();
    app(ObservedServiceMapper::class)->map(
        ObservedService::where('external_service_id', 'USPS_PTP_MM')->firstOrFail(),
        $mediaMail,
    );

    expect(amazonAdapter()->getRates(RateRequest::fromPackage($package), [])->pluck('serviceCode')->all())
        ->toBe(['USPS_PTP_GAH']);

    $media = amazonMediaPackage($package);
    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($media), [])->keyBy('serviceCode');
    $offer = ShippingOffer::where('public_id', $rates['MEDIA_MAIL']->offerId)->sole();

    expect($rates->keys()->all())->toBe(['MEDIA_MAIL', 'USPS_PTP_GAH'])
        ->and($rates['MEDIA_MAIL']->carrierServiceId)->toBe($mediaMail->id)
        ->and($rates['MEDIA_MAIL']->carrierId)->toBe($usps->id)
        ->and($offer->carrier_service_id)->toBe($mediaMail->id)
        ->and($offer->carrier_id)->toBe($usps->id);
});

it('drops an offer mapped to a service that requires media, whatever Amazon calls it', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    $mediaMail = CarrierService::factory()->uspsMediaMail()->for(Carrier::factory()->usps()->create())->create();
    app(ObservedServiceMapper::class)->map(
        ObservedService::where('external_carrier_id', 'ONTRAC')->firstOrFail(),
        $mediaMail,
    );

    expect(amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->pluck('carrier')->all())
        ->toBe(['UPS']);
});

it('names the carrier of every offer, mapped or not, and stores it with the offer', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $ups = Carrier::factory()->ups()->create();
    $ontrac = Carrier::factory()->create(['name' => 'OnTrac']);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->keyBy('carrier');

    expect($rates['OnTrac']->carrierId)->toBe($ontrac->id)
        ->and($rates['UPS']->carrierId)->toBe($ups->id)
        ->and($rates->every(fn (RateResponse $rate): bool => $rate->carrierServiceId === null))->toBeTrue()
        ->and(ShippingOffer::where('public_id', $rates['OnTrac']->offerId)->value('carrier_id'))->toBe($ontrac->id)
        ->and(ShippingOffer::where('public_id', $rates['UPS']->offerId)->value('carrier_id'))->toBe($ups->id);
});

it('names no carrier for an offer whose carrier has no row', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->keyBy('carrier');

    expect($rates['OnTrac']->carrierId)->toBeNull();
});

it('keeps Ground Advantage, Priority Mail and Priority Mail Cubic', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        amazonUspsRateFor('USPS_PTP_GAH', 'USPS Ground Advantage (1 - 70 lb)'),
        amazonUspsRateFor('USPS_PTP_PRI', 'USPS Priority Mail'),
        amazonUspsRateFor('USPS_PTP_PRI_CUBIC', 'USPS Priority Mail Cubic'),
        amazonUspsRateFor('USPS_PTP_FC', 'USPS First Class'),
    ])]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    // `USPS_PTP_FC` in particular: the flat-rate envelope token must match a
    // whole path segment, not any `F`. All four are the packer's own packaging.
    expect($rates->pluck('serviceCode')->all())
        ->toBe(['USPS_PTP_GAH', 'USPS_PTP_PRI', 'USPS_PTP_PRI_CUBIC', 'USPS_PTP_FC'])
        ->and($rates->every(fn (RateResponse $rate): bool => $rate->packagingRequirement->isShipperPackaging()))->toBeTrue();
});

it('still records an observation for a dropped offer', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        amazonUspsRateFor('USPS_PTP_PRI_FRE', 'USPS Priority Mail Flat Rate Envelope'),
    ])]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    // The catalog learns the service exists so that an operator can map it to
    // a flat-rate-envelope service; the predicate only decides what the packer
    // is shown for the packaging this parcel is in.
    expect($rates)->toBeEmpty()
        ->and(ObservedService::where('external_service_id', 'USPS_PTP_PRI_FRE')->exists())->toBeTrue()
        ->and(ObservedService::where('external_service_id', 'USPS_PTP_PRI_FRE')->value('last_eligible_at'))->not->toBeNull();
});

it('drops carrier-packaging offers for a manual-ship package with no box size', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        ...amazonEligibleRates(),
        amazonUspsRateFor('USPS_PTP_PRI_FRE', 'USPS Priority Mail Flat Rate Envelope'),
        amazonFedexOneRate(),
    ])]);

    $package = amazonBuyShippingPackage($this->source, ['box_size_id' => null]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    expect($rates->pluck('serviceCode')->all())->toBe(['ONTRAC_MFN_GROUND', 'UPS_PTP_NEXT_DAY_AIR_SAVER']);
});

/**
 * The Amazon fixture a flat-rate-box parcel is quoted against: the offer for
 * that box, the envelope offers beside it, and the shipper-packaging ones.
 *
 * @return array<int, array<string, mixed>>
 */
function amazonCarrierPackagingCatalog(): array
{
    return [
        amazonUspsRateFor('USPS_PTP_GAH', 'USPS Ground Advantage (1 - 70 lb)'),
        amazonUspsRateFor('USPS_PTP_PRI_FRE', 'USPS Priority Mail Flat Rate Envelope'),
        amazonUspsRateFor('USPS_PTP_EXP_FRE', 'USPS Priority Mail Express Flat Rate Envelope'),
        amazonUspsRateFor('USPS_PTP_PRI_MFRB', 'USPS Priority Mail Medium Flat Rate Box'),
        amazonFedexOneRate(),
    ];
}

/**
 * Put the Package's shipment on a shipping method that asks Amazon, so that
 * {@see ShippingRateService::getShippingRates()} — and its shared
 * {@see PackagingFilter} — is what quotes it. The method's `amazon` policy row
 * asks; the rates come back under whichever carrier Amazon names.
 */
function amazonShippingMethodFor(Package $package): void
{
    $method = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->amazon()->for($method)->create();

    $package->shipment->update(['shipping_method_id' => $method->id]);
}

it('classifies a flat-rate serviceId to the packaging it names', function (string $serviceId, CarrierPackaging $packaging): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([amazonUspsRateFor($serviceId, $serviceId)])]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX, $packaging);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    // `exactly()` that one packaging: the rate is kept for a Package in it and
    // its requirement admits nothing else, the packer's own included.
    expect($rates->pluck('serviceCode')->all())->toBe([$serviceId])
        ->and($rates->first()->packagingRequirement->toArray())
        ->toBe(PackagingRequirement::exactly($packaging)->toArray());
})->with([
    'Priority Mail envelope' => ['USPS_PTP_PRI_FRE', CarrierPackaging::UspsFlatRateEnvelope],
    'Priority Mail legal envelope' => ['USPS_PTP_PRI_LFRE', CarrierPackaging::UspsLegalFlatRateEnvelope],
    'Priority Mail padded envelope' => ['USPS_PTP_PRI_PFRE', CarrierPackaging::UspsPaddedFlatRateEnvelope],
    'Priority Mail Express envelope' => ['USPS_PTP_EXP_FRE', CarrierPackaging::UspsExpressFlatRateEnvelope],
    'Priority Mail Express legal envelope' => ['USPS_PTP_EXP_LFRE', CarrierPackaging::UspsExpressLegalFlatRateEnvelope],
    'Priority Mail Express padded envelope' => ['USPS_PTP_EXP_PFRE', CarrierPackaging::UspsExpressPaddedFlatRateEnvelope],
    'international padded envelope' => ['USPS_PTP_EXP_PFRE_INTL', CarrierPackaging::UspsExpressPaddedFlatRateEnvelope],
    'small flat-rate box' => ['USPS_PTP_PRI_SFRB', CarrierPackaging::UspsSmallFlatRateBox],
    'medium flat-rate box' => ['USPS_PTP_PRI_MFRB', CarrierPackaging::UspsMediumFlatRateBox],
    'large flat-rate box' => ['USPS_PTP_PRI_LFRB', CarrierPackaging::UspsLargeFlatRateBox],
    'customs variant of a flat-rate box' => ['USPS_PTP_PRI_MFRB_CUSTOMS', CarrierPackaging::UspsMediumFlatRateBox],
]);

it('keeps a flat-rate envelope token off the packer\'s packaging even under a mail class it has not seen', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        amazonUspsRateFor('USPS_PTP_NEW_PFRE', 'USPS Something Padded Flat Rate Envelope'),
    ])]);

    // Neither `PRI` nor `EXP` in the id. `12` dropped every `_FRE` token for a
    // plain box, and the classifier keeps that promise: the requirement is one
    // of the two padded envelopes, never the packer's own.
    expect(amazonAdapter()->getRates(RateRequest::fromPackage(amazonPackageIn($this->package, BoxSizeType::BOX)), []))
        ->toBeEmpty();

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage(
        amazonPackageIn($this->package, BoxSizeType::PADDED_MAILER, CarrierPackaging::UspsExpressPaddedFlatRateEnvelope),
    ), []);

    expect($rates->pluck('serviceCode')->all())->toBe(['USPS_PTP_NEW_PFRE'])
        ->and($rates->first()->packagingRequirement->accepts(CarrierPackaging::UspsPaddedFlatRateEnvelope))->toBeTrue()
        ->and($rates->first()->packagingRequirement->accepts(CarrierPackaging::UspsFlatRateEnvelope))->toBeFalse();
});

it('tells a Priority Mail envelope from a Priority Mail Express one', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        amazonUspsRateFor('USPS_PTP_PRI_FRE', 'USPS Priority Mail Flat Rate Envelope'),
        amazonUspsRateFor('USPS_PTP_EXP_FRE', 'USPS Priority Mail Express Flat Rate Envelope'),
    ])]);

    // A packer uses the service printed on the envelope: an Express envelope
    // gets the Express offer and not the Priority one, and the reverse.
    $express = amazonPackageIn($this->package, BoxSizeType::PADDED_MAILER, CarrierPackaging::UspsExpressFlatRateEnvelope);

    expect(amazonAdapter()->getRates(RateRequest::fromPackage($express), [])->pluck('serviceCode')->all())
        ->toBe(['USPS_PTP_EXP_FRE']);

    $priority = amazonPackageIn($this->package, BoxSizeType::PADDED_MAILER, CarrierPackaging::UspsFlatRateEnvelope);

    expect(amazonAdapter()->getRates(RateRequest::fromPackage($priority), [])->pluck('serviceCode')->all())
        ->toBe(['USPS_PTP_PRI_FRE']);
});

it('quotes a parcel in a Medium Flat Rate Box that box\'s offer through rate shopping, and nothing else', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse(amazonCarrierPackagingCatalog())]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX, CarrierPackaging::UspsMediumFlatRateBox);
    amazonShippingMethodFor($package);

    $rates = app(ShippingRateService::class)->getShippingRates($package->id);

    // The first thing an operator can buy because of ADR-0005: the box size
    // says it is USPS's medium box, and Amazon's offer for that box is the one
    // rate shown — not the envelopes, not the shipper-packaging services.
    expect($rates->pluck('serviceCode')->all())->toBe(['USPS_PTP_PRI_MFRB'])
        ->and($rates->first()->carrier)->toBe('USPS')
        ->and($rates->first()->packagingRequirement->toArray())
        ->toBe(PackagingRequirement::exactly(CarrierPackaging::UspsMediumFlatRateBox)->toArray());
});

it('quotes a parcel in a FedEx Pak the One Rate offers through rate shopping, and nothing else', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse(amazonCarrierPackagingCatalog())]);

    $package = amazonPackageIn($this->package, BoxSizeType::PADDED_MAILER, CarrierPackaging::FedexPak);
    amazonShippingMethodFor($package);

    $rates = app(ShippingRateService::class)->getShippingRates($package->id);

    expect($rates->pluck('serviceCode')->all())->toBe(['FEDEX_PTP_EXPRESS_SAVER_ONE_RATE']);
});

it('issues an offer only for a rate it returns, so a hidden rate never holds purchase authority', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse(amazonCarrierPackagingCatalog())]);

    // At the adapter, not through ShippingRateService: the shared filter there
    // would hide the same rates, but only after the adapter had issued an
    // offer row for each. The predicate has to run before the side effect.
    $box = amazonPackageIn($this->package, BoxSizeType::BOX);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($box), []);

    $dropped = ['USPS_PTP_PRI_FRE', 'USPS_PTP_EXP_FRE', 'USPS_PTP_PRI_MFRB', 'FEDEX_PTP_EXPRESS_SAVER_ONE_RATE'];

    expect($rates->pluck('serviceCode')->all())->toBe(['USPS_PTP_GAH'])
        ->and(ShippingOffer::count())->toBe(1)
        ->and(ShippingOffer::pluck('service_code')->all())->toBe(['USPS_PTP_GAH']);

    foreach ($dropped as $serviceId) {
        expect(ShippingOffer::where('service_code', $serviceId)->exists())->toBeFalse()
            ->and(ObservedService::where('external_service_id', $serviceId)->exists())->toBeTrue();
    }

    // The same quote for the flat-rate box: one row, and it is the box's.
    ShippingOffer::query()->delete();
    $flatRateBox = amazonPackageIn($this->package, BoxSizeType::BOX, CarrierPackaging::UspsMediumFlatRateBox);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($flatRateBox), []);

    expect($rates->pluck('serviceCode')->all())->toBe(['USPS_PTP_PRI_MFRB'])
        ->and(ShippingOffer::count())->toBe(1)
        ->and(ShippingOffer::sole()->service_code)->toBe('USPS_PTP_PRI_MFRB')
        ->and(ShippingOffer::sole()->public_id)->toBe($rates->first()->offerId);
});

it('buys a flat-rate box offer for the box it was quoted for, and refuses it once the parcel is in something else', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(amazonCarrierPackagingCatalog()),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $package = amazonPackageIn($this->package, BoxSizeType::BOX, CarrierPackaging::UspsMediumFlatRateBox);
    $quoted = amazonAdapter()->getRates(RateRequest::fromPackage($package), [])->first();

    // The Livewire round-trip, and the offer store behind it: `exactly()` is
    // intact on both sides.
    $selected = RateResponse::fromArray($quoted->toArray());
    $offer = ShippingOffer::where('public_id', $selected->offerId)->firstOrFail();
    $required = PackagingRequirement::exactly(CarrierPackaging::UspsMediumFlatRateBox)->toArray();

    expect($selected->packagingRequirement->toArray())->toBe($required)
        ->and(PackagingRequirement::fromRateMetadata($offer->rate_metadata)->toArray())->toBe($required);

    // Re-scanned into a plain box after the quote: the purchase re-check —
    // `01`'s, reachable now that a rate can say `exactly()` — refuses it.
    $rescanned = amazonPackageIn($package, BoxSizeType::BOX);

    $refused = app(EloquentPackageShippingWorkflow::class)->ship($rescanned, new PackageShippingRequest(
        selectedRate: $selected,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    expect($refused->success)->toBeFalse()
        ->and($refused->title)->toBe('Packaging Mismatch')
        ->and($refused->message)->toContain('USPS Medium Flat Rate Box')
        ->and($refused->requiresRequote)->toBeTrue()
        ->and($offer->fresh()->consumed_at)->toBeNull()
        ->and($rescanned->fresh()->status)->not->toBe(PackageStatus::Shipped);

    Saloon::assertNotSent(PurchaseShipment::class);

    // Back in the box it was quoted for, the same offer buys.
    $inTheBox = amazonPackageIn($package, BoxSizeType::BOX, CarrierPackaging::UspsMediumFlatRateBox);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($inTheBox, new PackageShippingRequest(
        selectedRate: $selected,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    expect($result->success)->toBeTrue()
        ->and($inTheBox->fresh()->status)->toBe(PackageStatus::Shipped)
        ->and($inTheBox->fresh()->service)->toBe('USPS Priority Mail Medium Flat Rate Box');

    Saloon::assertSent(fn (PurchaseShipment $request): bool => $request->body()->all()['rateId'] === 'rate-usps_ptp_pri_mfrb');
});

it('buys the offer that was chosen and records what Amazon called the shipment', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    $package = $this->package->fresh();

    expect($result->success)->toBeTrue()
        ->and($package->status)->toBe(PackageStatus::Shipped)
        ->and($package->tracking_number)->toBe('D10012345678901')
        // The carrier of record is who is carrying it; the postage source is who
        // sold it. ADR-0002's split, on one row.
        ->and($package->carrier)->toBe('OnTrac')
        ->and($package->service)->toBe('OnTrac Ground')
        ->and($package->serviceIsInferred())->toBeFalse()
        ->and((float) $package->cost)->toBe(5.79)
        ->and($package->postage_source)->toBe(PostageSource::PostageDataSource)
        ->and($package->postage_data_source_id)->toBe($this->source->id)
        ->and($package->carrier_account_id)->toBeNull()
        ->and($package->label_format)->toBe('zpl')
        ->and($package->metadata['amazon_shipment_id'])->toBe('amzn1.sid.abc123')
        // And on the label record, where it outlives the void that strips it
        // from the package.
        ->and($package->activeLabel->source_label_reference)->toBe('amzn1.sid.abc123')
        ->and($package->metadata['amazon_carrier_id'])->toBe('ONTRAC')
        // The offer is spent and settled against Amazon's own identifier, not
        // against the weaker tracking-number backstop.
        ->and(ShippingOffer::where('public_id', $rate->offerId)->value('purchase_reference'))
        ->toBe('amzn1.sid.abc123');

    Saloon::assertSent(function (PurchaseShipment $request) use ($rate): bool {
        $body = $request->body()->all();

        assertMatchesSpApiSchema($body, 'PurchaseShipmentRequest', 'shippingV2');

        return $body['rateId'] === '083bd8f2-960d-43a6-83ca-af5d4c578842'
            && $body['requestToken'] === 'amzn1.rq.ca171d6e-d13b-4973-993b-6461775'
            && $body['requestedDocumentSpecification']['format'] === 'ZPL'
            && $body['requestedDocumentSpecification']['size'] === ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH']
            && $body['requestedDocumentSpecification']['dpi'] === 300
            // ZPL carries the label alone, and joining is the only option
            // the rate published — `false` is refused (`10`).
            && $body['requestedDocumentSpecification']['requestedDocumentTypes'] === ['LABEL']
            && $body['requestedDocumentSpecification']['needFileJoining'] === true
            // The idempotency key is the offer, which is what lets an
            // unanswered purchase be asked about instead of repeated.
            && $request->headers()->get('x-amzn-IdempotencyKey') === $rate->offerId;
    });
});

it('buys for an EU consumer when a product has no part number, which Buy Shipping has nowhere to send', function (): void {
    // `product-identifier-import/07`: the identifier guard refuses this label
    // on a direct carrier, but a Shipping v2 item carries no identifier, so
    // nothing on the Product could reach it. The exemption has to survive the
    // purchase rebuilding the rate from the stored offer.
    $this->package->shipment->update([
        'company' => null,
        'city' => 'Paris',
        'state_or_province' => null,
        'postal_code' => '75001',
        'country' => 'FR',
    ]);
    $this->package->packageItems->first()->product->update([
        'manufacturer_part_number' => null,
        'country_of_origin' => 'US',
    ]);

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), [])->first();

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    expect($result->success)->toBeTrue()
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Shipped)
        ->and(ShippingOffer::where('public_id', $rate->offerId)->sole()->amazonChannelType())->toBe(AmazonChannelType::Amazon);

    Saloon::assertSent(PurchaseShipment::class);
});

it('buys the label alone as a PNG for a PDF workstation, never the joined pack slip', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(format: 'PNG'),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    // The joined PDF is two 4x6 pages, label then pack slip, and the second
    // live purchase printed both on the label printer. PNG carries the label
    // alone and prints through the same pixel path as a PDF would.
    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'pdf',
    ));

    expect($result->success)->toBeTrue()
        ->and($this->package->fresh()->label_format)->toBe('image');

    Saloon::assertSent(function (PurchaseShipment $request): bool {
        $spec = $request->body()->all()['requestedDocumentSpecification'];

        return $spec['format'] === 'PNG'
            && $spec['size'] === ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH']
            && ! array_key_exists('dpi', $spec)
            && $spec['requestedDocumentTypes'] === ['LABEL']
            && $spec['needFileJoining'] === true;
    });
});

it('asks for a 4x6 PDF, joined with its pack slip, only when nothing label-only is offered', function (): void {
    $pdfOnly = array_merge(amazonEligibleRates()[0], ['supportedDocumentSpecifications' => array_values(array_filter(
        amazonDocumentSpecifications(),
        fn (array $spec): bool => $spec['format'] === 'PDF',
    ))]);

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([$pdfOnly]),
        PurchaseShipment::class => amazonPurchaseResponse(format: 'PDF'),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'pdf',
    ));

    Saloon::assertSent(function (PurchaseShipment $request): bool {
        $spec = $request->body()->all()['requestedDocumentSpecification'];

        return $spec['format'] === 'PDF'
            && $spec['size'] === ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH']
            // PDF is offered with no DPI list, so none is asked for.
            && ! array_key_exists('dpi', $spec)
            // Every PDF print option makes the pack slip mandatory, and a
            // request naming the label alone is refused — so it is asked
            // for, joined, which is the only joining option published.
            && $spec['requestedDocumentTypes'] === ['PACKSLIP', 'LABEL']
            && $spec['needFileJoining'] === true;
    });
});

it('does not take a lone document that Amazon did not call a label', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => MockResponse::make(['payload' => [
            'shipmentId' => 'amzn1.sid.packsliponly',
            'packageDocumentDetails' => [[
                'packageClientReferenceId' => '1',
                'trackingId' => 'D10012345678901',
                'packageDocuments' => [['type' => 'PACKSLIP', 'format' => 'PDF', 'contents' => base64_encode('PACKSLIP-BYTES')]],
            ]],
        ]]),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'pdf',
    ));

    // Paid for, so the failure names the shipment that can void it — but a
    // pack slip is never recorded and printed as the label.
    expect($result->success)->toBeFalse()
        ->and($result->message)->toContain('amzn1.sid.packsliponly')
        ->and($this->package->fresh()->label_data)->toBeNull()
        ->and(ShippingOffer::where('public_id', $rate->offerId)->value('purchase_reference'))->toBe('amzn1.sid.packsliponly');
});

it('leaves a document unjoined only where the rate allows it', function (): void {
    $unjoined = amazonEligibleRates();
    // Index 2 is the PNG, which is what a PDF workstation is bought.
    $unjoined[0]['supportedDocumentSpecifications'][2]['printOptions'][0]['supportedFileJoiningOptions'] = [false, true];

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse($unjoined),
        PurchaseShipment::class => amazonPurchaseResponse(format: 'PNG'),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'pdf',
    ));

    Saloon::assertSent(fn (PurchaseShipment $request): bool => $request->body()->all()['requestedDocumentSpecification']['needFileJoining'] === false);
});

it('buys the confirmation a shipment requires, and an explicit refusal when it requires none', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])
        ->firstWhere('carrier', 'UPS');

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
    ));

    // The Confirmation group is `isRequired`, and nothing was asked for, so the
    // honest and cheapest answer is the explicit "no".
    Saloon::assertSent(fn (PurchaseShipment $request): bool => $request->body()->all()['requestedValueAddedServices']
        === [['id' => 'NO_CONFIRMATION']]);
});

it('answers a required group with its cheapest option when it offers no refusal', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonUspsRate()]),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    expect($rate)->not->toBeNull();

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
    ));

    // USPS's group has no NO_CONFIRMATION; leaving it unanswered, or naming an
    // option it does not offer, is refused by Amazon. Delivery confirmation is
    // free, so it is what "nothing asked for" buys here.
    Saloon::assertSent(function (PurchaseShipment $request): bool {
        $body = $request->body()->all();

        assertMatchesSpApiSchema($body, 'PurchaseShipmentRequest', 'shippingV2');

        return $body['requestedValueAddedServices'] === [['id' => 'DELIVERY_CONFIRMATION']];
    });
});

it('prefers the least demanding option when a required group offers several for free', function (): void {
    // Priority Mail Express, as captured: a signature at $0 listed first.
    $expressLike = amazonUspsRate([
        ['id' => 'SIGNATURE_CONFIRMATION', 'name' => 'Signature confirmation', 'cost' => ['unit' => 'USD', 'value' => 0]],
        ['id' => 'DELIVERY_CONFIRMATION', 'name' => 'Delivery confirmation', 'cost' => ['unit' => 'USD', 'value' => 0]],
    ]);

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([$expressLike]),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
    ));

    // Free is not harmless: a signature nobody asked for is a parcel that
    // comes back when nobody is home.
    Saloon::assertSent(fn (PurchaseShipment $request): bool => $request->body()->all()['requestedValueAddedServices']
        === [['id' => 'DELIVERY_CONFIRMATION']]);
});

it('drops an offer whose required group can only be answered with a surcharge nobody asked for', function (): void {
    $paidOnly = amazonUspsRate([
        ['id' => 'SIGNATURE_CONFIRMATION', 'name' => 'Signature confirmation', 'cost' => ['unit' => 'USD', 'value' => 4.15]],
        ['id' => 'ADULT_SIGNATURE_CONFIRMATION', 'name' => 'Adult signature confirmation', 'cost' => ['unit' => 'USD', 'value' => 9.35]],
    ]);

    Saloon::fake([GetShippingRates::class => amazonRatesResponse([...amazonEligibleRates(), $paidOnly])]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    // Buying it would have meant a $4.15 signature the quoted price did not
    // include; the offers beside it are unaffected.
    expect($rates->pluck('carrier')->all())->toBe(['OnTrac', 'UPS']);
});

it('keeps a paid-only required group when the shipment asked for that service', function (): void {
    $paidOnly = amazonUspsRate([
        ['id' => 'SIGNATURE_CONFIRMATION', 'name' => 'Signature confirmation', 'cost' => ['unit' => 'USD', 'value' => 4.15]],
    ]);

    Saloon::fake([GetShippingRates::class => amazonRatesResponse([$paidOnly])]);

    $request = RateRequest::fromPackage($this->package)->withSpecialServiceCodes(['signature_required']);

    expect(amazonAdapter()->getRates($request, [])->pluck('carrier')->all())->toBe(['USPS']);
});

it('buys a PNG when the rate does not publish ZPL at the resolution the device prints', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(format: 'PNG'),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    // The device prints ZPL at 203; this rate publishes ZPL at 300 and nothing
    // else. A 300 DPI ZPL is unprintable there — the first live purchase
    // bought one and the print path refused it — while a PNG rasterizes for
    // any printer and, unlike the PDF, carries no pack slip.
    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 203,
    ));

    expect($result->success)->toBeTrue()
        ->and($this->package->fresh()->label_format)->toBe('image');

    Saloon::assertSent(function (PurchaseShipment $request): bool {
        $spec = $request->body()->all()['requestedDocumentSpecification'];

        return $spec['format'] === 'PNG'
            && ! array_key_exists('dpi', $spec)
            && $spec['requestedDocumentTypes'] === ['LABEL'];
    });
});

it('refuses to buy ZPL at a resolution the device cannot print when nothing else is offered', function (): void {
    $zplOnly = array_merge(amazonEligibleRates()[0], ['supportedDocumentSpecifications' => array_values(array_filter(
        amazonDocumentSpecifications(),
        fn (array $spec): bool => $spec['format'] === 'ZPL',
    ))]);

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([$zplOnly]),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    // Raw 300 DPI ZPL on a 203 DPI head prints at two-thirds size, and the
    // workstation print path refuses it outright — buying it is paying for
    // a label nobody can print.
    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 203,
    ));

    expect($result->success)->toBeFalse()
        ->and($result->message)->toContain('zpl at 203 DPI')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);

    Saloon::assertNotSent(PurchaseShipment::class);
});

it('refuses to buy a second label for a package that already has one', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);
    $workflow = app(EloquentPackageShippingWorkflow::class);

    expect($workflow->ship($this->package, new PackageShippingRequest(selectedRate: $rates->first()))->success)->toBeTrue();

    // The Ship page keeps the package it loaded before the purchase, and stays
    // open when the label could not be printed. Shipping again from it, with
    // another rate selected, must not pay for a second label.
    $stale = $this->package;
    $stale->status = PackageStatus::Unshipped;

    $second = $workflow->ship($stale, new PackageShippingRequest(selectedRate: $rates->last()));

    expect($second->success)->toBeFalse()
        ->and($second->title)->toBe('Already Shipped')
        ->and($second->message)->toContain('already has a label')
        ->and($second->message)->toContain('D10012345678901');

    Saloon::assertSentCount(2);
});

it('buys on the Amazon account that quoted the offer, not the one the shipment now points at', function (): void {
    Cache::put('amazon_sp_api_access_token_'.md5('test-refresh-token'), 'token-for-account-a', 3600);
    Cache::put('amazon_sp_api_access_token_'.md5('other-refresh-token'), 'token-for-account-b', 3600);

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    // The shipment is re-pointed at a second Amazon account between quote and
    // purchase. Account A's requestToken and rateId mean nothing to account B.
    $accountB = amazonBuyShippingSource();
    $accountB->update(['secret_settings' => [
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'refresh_token' => 'other-refresh-token',
    ]]);
    $this->package->shipment->update(['data_source_id' => $accountB->id]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
    ));

    expect($result->success)->toBeTrue()
        ->and($this->package->fresh()->postage_data_source_id)->toBe($this->source->id);

    Saloon::assertSent(fn (PurchaseShipment $request, $response): bool => $response
        ->getPendingRequest()
        ->headers()
        ->get('x-amz-access-token') === 'token-for-account-a');
});

it('refuses rather than buying when the account that quoted the offer is gone', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    $this->source->update(['active' => false]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
    ));

    expect($result->success)->toBeFalse()
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped)
        // Amazon answered nothing because it was never asked, so the offer
        // resolves as declined and the package is free to be quoted again.
        ->and(ShippingOffer::where('public_id', $rate->offerId)->value('purchase_failed_at'))->not->toBeNull();
});

it('refuses an offer quoted before its connection was set not to sell postage', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    $this->source->update(['sells_postage' => false]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
    ));

    expect($result->success)->toBeFalse()
        ->and($result->message)->toContain('does not sell postage')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and(ShippingOffer::where('public_id', $rate->offerId)->value('purchase_failed_at'))->not->toBeNull();

    Saloon::assertNotSent(PurchaseShipment::class);
});

it('skips a settled confirmation even when the credentials to send one are gone', function (): void {
    $package = amazonShippedPackage($this->source);

    // Rotated out, or revoked, after the label was bought. There is nothing
    // left to send, so an export that failed here would strand a correctly
    // shipped package as permanently unexported.
    $this->source->update(['secret_settings' => []]);

    expect(app(PackageExportService::class)->exportPackage($package)->success)->toBeTrue()
        ->and($package->fresh()->exported)->toBeTrue();

    Saloon::assertNothingSent();
});

it('refuses to buy an Amazon rate that carries no offer behind it', function (): void {
    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: new RateResponse(
            carrier: AmazonBuyShippingAdapter::SOURCE_NAME,
            serviceCode: 'ONTRAC_MFN_GROUND',
            serviceName: 'OnTrac Ground',
            price: 0.01,
        ),
    ));

    expect($result->success)->toBeFalse()
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);

    Saloon::assertNothingSent();
});

it('re-quotes instead of failing the packer when the chosen offer has expired', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    ShippingOffer::where('public_id', $rate->offerId)->update(['expires_at' => now()->subMinute()]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
    ));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Expired')
        // What the Ship page acts on: a fresh quote is the whole remedy, so it
        // produces one rather than telling a packer to.
        ->and($result->requiresRequote)->toBeTrue()
        ->and($result->leavePackageIntact)->toBeTrue()
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('never re-quotes automatically for an offer that was already spent', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(selectedRate: $rate));

    // A second attempt on the same offer. A label exists, so re-quoting would
    // invite a second one — somebody has to look first.
    $result = app(EloquentPackageShippingWorkflow::class)->ship(
        $this->package->fresh(),
        new PackageShippingRequest(selectedRate: $rate),
    );

    expect($result->success)->toBeFalse()
        ->and($result->requiresRequote)->toBeFalse();
});

it('recovers a purchase whose reply never arrived instead of buying a second label', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();
    $offer = ShippingOffer::where('public_id', $rate->offerId)->firstOrFail();

    // Spent, with nothing heard back: the state a timeout leaves behind, and the
    // one that used to block the package for good.
    $offer->forceFill(['consumed_at' => now()])->save();

    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseResponse(),
    ]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
    ));

    $package = $this->package->fresh();

    expect($result->success)->toBeTrue()
        ->and($package->status)->toBe(PackageStatus::Shipped)
        ->and($package->tracking_number)->toBe('D10012345678901')
        ->and($offer->fresh()->purchase_reference)->toBe('amzn1.sid.abc123');

    // One quote and one purchase. The recovery *is* the retry, recognized by
    // the idempotency key — a second `purchaseShipment` would be a second label.
    Saloon::assertSentCount(2);
});

/**
 * Amazon's `getShipmentDocuments` answer for a shipment already bought, in the
 * shape of the published example.
 */
function amazonShipmentDocumentsResponse(string $shipmentId = 'amzn1.sid.abc123', string $trackingId = 'D10012345678901'): MockResponse
{
    return MockResponse::make(['payload' => [
        'shipmentId' => $shipmentId,
        'packageDocumentDetail' => [
            'packageClientReferenceId' => '1',
            'trackingId' => $trackingId,
            'packageDocuments' => [[
                'type' => 'LABEL',
                'format' => 'ZPL',
                'contents' => base64_encode('REFETCHED-LABEL'),
            ]],
        ],
    ]]);
}

// `postage-source-split/16`: a sale Amazon confirmed is fetched by its
// shipment ID, never replayed — the purchase tokens may long have expired.
it('fetches the documents of a sale Amazon confirmed but was never saved, instead of replaying the purchase', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();
    $offer = ShippingOffer::where('public_id', $rate->offerId)->firstOrFail();
    $offer->forceFill(['consumed_at' => now(), 'purchase_reference' => 'amzn1.sid.abc123'])->save();

    Saloon::fake([GetShipmentDocuments::class => amazonShipmentDocumentsResponse()]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(selectedRate: $rate));

    $package = $this->package->fresh();

    expect($result->success)->toBeTrue()
        ->and($package->status)->toBe(PackageStatus::Shipped)
        ->and($package->tracking_number)->toBe('D10012345678901')
        ->and(base64_decode((string) $package->label_data))->toBe('REFETCHED-LABEL')
        ->and($package->postage_source)->toBe(PostageSource::PostageDataSource)
        ->and(AmazonBuyShippingAdapter::shipmentIdFor($package))->toBe('amzn1.sid.abc123');

    Saloon::assertNotSent(PurchaseShipment::class);
    // An Amazon order's own postage: Amazon refuses format and dpi here.
    Saloon::assertSent(fn (GetShipmentDocuments $request): bool => $request->resolveEndpoint() === '/shipping/v2/shipments/amzn1.sid.abc123/documents'
        && $request->query()->all() === ['packageClientReferenceId' => (string) $this->package->id]);
});

it('keeps the tracking number the purchase reported over the one a re-fetch returns', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();
    $offer = ShippingOffer::where('public_id', $rate->offerId)->firstOrFail();
    $offer->forceFill(['consumed_at' => now(), 'purchase_reference' => 'amzn1.sid.abc123'])->save();
    app(OfferStore::class)->recordReportedTrackingNumber($offer, 'TBA000000000001');

    // The sandbox has answered a re-fetch with a different, made-up number.
    Saloon::fake([GetShipmentDocuments::class => amazonShipmentDocumentsResponse(trackingId: '1234567890')]);

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(selectedRate: $rate));

    expect($this->package->fresh()->tracking_number)->toBe('TBA000000000001');
});

it('keeps the package blocked when Amazon will not return a confirmed sale\'s documents', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();
    ShippingOffer::where('public_id', $rate->offerId)->update(['consumed_at' => now(), 'purchase_reference' => 'amzn1.sid.abc123']);

    Saloon::fake([GetShipmentDocuments::class => MockResponse::make(['errors' => [['code' => 'InternalFailure', 'message' => 'Try again.']]], 500)]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(selectedRate: $rate));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Unfinished Label Purchase')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);

    Saloon::assertNotSent(PurchaseShipment::class);
});

it('fakes getShipmentDocuments in the published response shape', function (): void {
    assertMatchesSpApiSchema(amazonShipmentDocumentsResponse()->body()->all(), 'GetShipmentDocumentsResponse', 'shippingV2');
});

it('keeps the package blocked when the source cannot say whether a label exists', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();
    ShippingOffer::where('public_id', $rate->offerId)->update(['consumed_at' => now()]);

    Saloon::fake([
        PurchaseShipment::class => MockResponse::make([
            'errors' => [['code' => 'TOKEN_EXPIRED', 'message' => 'The request token has expired.']],
        ], 400),
    ]);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
    ));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Unfinished Label Purchase')
        ->and($result->requiresRequote)->toBeFalse()
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('voids through Amazon with the shipment id Amazon issued', function (): void {
    Saloon::fake([CancelAmazonShipment::class => MockResponse::make(['payload' => []])]);

    $package = amazonShippedPackage($this->source);

    $response = app(PostageSourceDispatcher::class)->voidLabel($package);

    expect($response->success)->toBeTrue();

    Saloon::assertSent(fn (CancelAmazonShipment $request): bool => $request->resolveEndpoint()
        === '/shipping/v2/shipments/amzn1.sid.abc123/cancel');
});

it('forgets the Amazon shipment once its label is voided, so a re-ship confirms the order', function (): void {
    Saloon::fake([CancelAmazonShipment::class => MockResponse::make(['payload' => []])]);

    $package = amazonShippedPackage($this->source, [
        'metadata' => [
            AmazonBuyShippingAdapter::SHIPMENT_ID_KEY => 'amzn1.sid.abc123',
            AmazonBuyShippingAdapter::CARRIER_ID_KEY => 'ONTRAC',
            AmazonBuyShippingAdapter::SERVICE_ID_KEY => 'ONTRAC_MFN_GROUND',
            'unrelated' => 'kept',
        ],
    ]);

    // The first live void left the shipment ID behind (`03`), and the
    // channel export reads it as "Amazon already confirmed this order".
    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($package->fresh()->metadata)->toBe(['unrelated' => 'kept'])
        ->and(AmazonBuyShippingAdapter::shipmentIdFor($package->fresh()))->toBeNull();
});

it('tracks through Amazon with the carrier identifier it recorded', function (): void {
    Saloon::fake([GetShipmentTracking::class => MockResponse::make(['payload' => [
        'trackingId' => 'D10012345678901',
        'alternateLegTrackingId' => null,
        'promisedDeliveryDate' => '2026-09-08T06:59:59Z',
        'summary' => ['status' => 'OutForDelivery'],
        'eventHistory' => [
            ['eventCode' => 'PickupDone', 'eventTime' => '2026-09-06T15:00:00Z', 'location' => ['city' => 'Kent', 'stateOrRegion' => 'WA', 'countryCode' => 'US']],
            ['eventCode' => 'OutForDelivery', 'eventTime' => '2026-09-08T13:00:00Z', 'location' => ['city' => 'Seattle', 'stateOrRegion' => 'WA', 'countryCode' => 'US']],
        ],
    ]])]);

    $package = amazonShippedPackage($this->source);

    $response = app(TrackingService::class)->refreshPackage($package);

    expect($response->success)->toBeTrue()
        ->and($response->status->value)->toBe('out_for_delivery')
        ->and($response->events)->toHaveCount(2)
        // Newest first, and located from Amazon's own vocabulary.
        ->and($response->events[0]->description)->toBe('Out for delivery')
        ->and($response->events[0]->location)->toBe('Seattle, WA, US')
        // Amazon's promised day, the 7th Pacific, not the UTC 8th
        // (`carrier-aware-deadlines/03`), stored and shown that way.
        ->and($response->estimatedDeliveryAt?->toIso8601String())->toBe('2026-09-07T23:59:59-07:00')
        ->and(view('filament.components.package-tracking', ['package' => $package->fresh()])->render())->toContain('Sep 7, 2026');

    Saloon::assertSent(fn (GetShipmentTracking $request): bool => $request->query()->all() === [
        'trackingId' => 'D10012345678901',
        'carrierId' => 'ONTRAC',
    ]);
});

it('never puts an Amazon-bought parcel on a manifest of ours', function (): void {
    expect(app(PostageSourceDispatcher::class)->supportsPackageManifest(amazonShippedPackage($this->source)))
        ->toBeFalse();
});

it('does not confirm the Amazon order a second time for a Buy Shipping label', function (): void {
    Saloon::fake([ConfirmShipment::class => MockResponse::make([], 204)]);

    $package = amazonShippedPackage($this->source);

    $result = app(PackageExportService::class)->exportPackage($package);

    // The export succeeded — there was simply nothing left to tell Amazon. A
    // manual confirm here 400s on a Ship+ order and would mark the export
    // permanently failed for a package that shipped correctly.
    expect($result->success)->toBeTrue()
        ->and($package->fresh()->exported)->toBeTrue();

    Saloon::assertNothingSent();
});

it('still confirms the Amazon order for a label bought somewhere else', function (): void {
    Saloon::fake([ConfirmShipment::class => MockResponse::make([], 204)]);

    $package = amazonShippedPackage($this->source, [
        'carrier' => 'USPS',
        'postage_source' => PostageSource::CarrierAccount,
        'postage_data_source_id' => null,
        'metadata' => null,
    ]);

    expect(app(PackageExportService::class)->exportPackage($package)->success)->toBeTrue();

    Saloon::assertSent(ConfirmShipment::class);
});

/**
 * A parcel shipped on Amazon Buy Shipping: OnTrac carrying it, Amazon having
 * sold the postage, and the two Amazon identifiers everything afterwards is
 * keyed on.
 */
function amazonShippedPackage(DataSource $source, array $attributes = []): Package
{
    $package = amazonBuyShippingPackage($source, [
        'status' => PackageStatus::Shipped,
        'shipped_at' => now(),
        'tracking_number' => 'D10012345678901',
        'carrier' => 'OnTrac',
        'service' => 'OnTrac Ground',
        'cost' => 5.79,
        'postage_source' => PostageSource::PostageDataSource,
        'postage_data_source_id' => $source->id,
        'metadata' => [
            AmazonBuyShippingAdapter::SHIPMENT_ID_KEY => 'amzn1.sid.abc123',
            AmazonBuyShippingAdapter::CARRIER_ID_KEY => 'ONTRAC',
        ],
        ...$attributes,
    ]);

    return $package->fresh();
}

it('holds an offer nothing can be asked to buy any more', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    // The source is re-pointed at a driver that sells no postage between the
    // quote and the purchase. Falling back to the carrier here would buy the
    // label on an account of ours that never quoted this price.
    $this->source->update(['source_type' => 'App\\Services\\ShipmentImport\\Sources\\DatabaseSource']);
    app(OfferStore::class);

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package->fresh(), new PackageShippingRequest(
        selectedRate: $rate,
    ));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Not Purchasable')
        ->and($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

/**
 * A cross-border offer, synthesized from the Shipping v2 schema rather than
 * captured: no foreign order exists in the account (`09`). Its shape follows
 * what Amazon support stated on 2026-09-16 — the customs declaration is a
 * `CUSTOM_FORM` document declared in the print option's
 * `supportedDocumentDetails` — with `requiresAdditionalInputs` as given, since
 * that is the other thing a cross-border rate may say and nothing here can
 * satisfy yet (`13`).
 *
 * @return array<string, mixed>
 */
function amazonInternationalRate(bool $requiresAdditionalInputs = false, bool $customsFormMandatory = false): array
{
    $customsForm = ['name' => 'CUSTOM_FORM', 'isMandatory' => $customsFormMandatory];

    return [
        'rateId' => '5e2a7c31-8d4b-4f6e-b1a9-3c7d2e8f9a0b',
        'carrierId' => 'USPS',
        'carrierName' => 'USPS',
        'serviceId' => 'USPS_PTP_PRI_INTL',
        'serviceName' => 'USPS Priority Mail International',
        'totalCharge' => ['unit' => 'USD', 'value' => 42.15],
        'requiresAdditionalInputs' => $requiresAdditionalInputs,
        'promise' => ['deliveryWindow' => ['start' => '2026-09-24T06:59:59Z', 'end' => '2026-09-30T06:59:59Z']],
        'availableValueAddedServiceGroups' => [],
        'supportedDocumentSpecifications' => [
            [
                'format' => 'ZPL',
                'size' => ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH'],
                'printOptions' => [['supportedDPIs' => [300], 'supportedPageLayouts' => ['LEFT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'LABEL', 'isMandatory' => true], $customsForm]]],
            ],
            [
                'format' => 'PNG',
                'size' => ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH'],
                'printOptions' => [['supportedDPIs' => [], 'supportedPageLayouts' => ['LEFT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'LABEL', 'isMandatory' => true], $customsForm]]],
            ],
            [
                'format' => 'PDF',
                'size' => ['width' => 4.0, 'length' => 6.0, 'unit' => 'INCH'],
                'printOptions' => [['supportedDPIs' => [], 'supportedPageLayouts' => ['LEFT'], 'supportedFileJoiningOptions' => [true], 'supportedDocumentDetails' => [['name' => 'PACKSLIP', 'isMandatory' => true], ['name' => 'LABEL', 'isMandatory' => true], $customsForm]]],
            ],
        ],
    ];
}

/**
 * A purchase that returned the label and a customs document as two package
 * documents, which is what Amazon support says a cross-border purchase does.
 */
function amazonPurchaseWithCustomsFormResponse(string $customsFormFormat = 'PDF'): MockResponse
{
    return MockResponse::make(['payload' => [
        'shipmentId' => 'amzn1.sid.intl001',
        'promise' => ['deliveryWindow' => ['start' => '2026-09-24T06:59:59Z', 'end' => '2026-09-30T06:59:59Z']],
        'packageDocumentDetails' => [[
            'packageClientReferenceId' => '1',
            'trackingId' => 'LZ123456789US',
            'packageDocuments' => [
                ['type' => 'LABEL', 'format' => 'ZPL', 'contents' => base64_encode('LABEL-BYTES')],
                ['type' => 'CUSTOM_FORM', 'format' => $customsFormFormat, 'contents' => base64_encode('CUSTOMS-FORM-BYTES')],
            ],
        ]],
    ]]);
}

/**
 * What `getAdditionalInputs` is expected to answer for a rate that asks — the
 * shape of the one documented example, not an observed schema. The real one is
 * exactly what this test's code path exists to record.
 */
function amazonAdditionalInputsSchema(): array
{
    return [
        'title' => 'Additional Inputs',
        'type' => 'object',
        'properties' => [
            'harmonizedSystemCode' => ['type' => 'string', 'description' => 'The harmonized system code of the item'],
            'packageClientReferenceId' => ['type' => 'string'],
        ],
        'required' => ['harmonizedSystemCode'],
    ];
}

it('synthesizes international fixtures that conform to the published Shipping v2 schema', function (): void {
    assertMatchesSpApiSchema(amazonInternationalRate(requiresAdditionalInputs: true), 'Rate', 'shippingV2');
    assertMatchesSpApiSchema(amazonInternationalRate(customsFormMandatory: true), 'Rate', 'shippingV2');
    assertMatchesSpApiSchema(amazonPurchaseWithCustomsFormResponse()->body()->all(), 'PurchaseShipmentResponse', 'shippingV2');
    assertMatchesSpApiSchema(amazonPurchaseWithCustomsFormResponse('PNG')->body()->all(), 'PurchaseShipmentResponse', 'shippingV2');
    assertMatchesSpApiSchema(['payload' => amazonAdditionalInputsSchema()], 'GetAdditionalInputsResponse', 'shippingV2');
});

it('never offers a rate that requires additional inputs, and records that it was quoted', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate(requiresAdditionalInputs: true), ...amazonEligibleRates()]),
        GetAdditionalInputsSchema::class => MockResponse::make(['payload' => amazonAdditionalInputsSchema()]),
    ]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    // The purchase would need `additionalInputs` nothing can build yet, so the
    // rate is refused before an offer exists and before the money — but the
    // catalog still learns the service was on offer.
    expect($rates->pluck('serviceCode')->all())->toBe(['ONTRAC_MFN_GROUND', 'UPS_PTP_NEXT_DAY_AIR_SAVER'])
        ->and(ShippingOffer::where('service_code', 'USPS_PTP_PRI_INTL')->exists())->toBeFalse()
        ->and(ObservedService::where('external_service_id', 'USPS_PTP_PRI_INTL')->value('last_eligible_at'))->not->toBeNull();
});

it('fetches and records the additional-inputs schema for a rate that asks, once per rate', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate(requiresAdditionalInputs: true), ...amazonEligibleRates()]),
        GetAdditionalInputsSchema::class => MockResponse::make(['payload' => amazonAdditionalInputsSchema()]),
    ]);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);
    // The same reply parsed again — a re-render, a retry — must not ask twice.
    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    $observed = ObservedService::where('external_service_id', 'USPS_PTP_PRI_INTL')->sole();

    // The schema, and nothing about the order: it is the one input the next
    // piece of work needs and the sandbox cannot produce.
    expect($observed->additional_inputs_schema)->toBe(amazonAdditionalInputsSchema())
        ->and($observed->additional_inputs_schema_seen_at)->not->toBeNull()
        ->and(ObservedService::where('external_service_id', 'ONTRAC_MFN_GROUND')->value('additional_inputs_schema'))->toBeNull();

    // Two quotes, one schema call.
    Saloon::assertSentCount(3);
    Saloon::assertSent(fn (Request $request): bool => $request instanceof GetAdditionalInputsSchema
        && $request->resolveEndpoint() === '/shipping/v2/shipments/additionalInputs/schema'
        && $request->query()->all() === [
            'requestToken' => 'amzn1.rq.ca171d6e-d13b-4973-993b-6461775',
            'rateId' => '5e2a7c31-8d4b-4f6e-b1a9-3c7d2e8f9a0b',
        ]
        && $request->headers()->get('x-amzn-shipping-business-id') === 'AmazonShipping_US');
});

it('still quotes the other offers when the schema cannot be fetched', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate(requiresAdditionalInputs: true), ...amazonEligibleRates()]),
        GetAdditionalInputsSchema::class => MockResponse::make(['errors' => [['code' => 'InternalFailure', 'message' => 'try again']]], 500),
    ]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    expect($rates->pluck('carrier')->all())->toBe(['OnTrac', 'UPS'])
        ->and(ObservedService::where('external_service_id', 'USPS_PTP_PRI_INTL')->value('additional_inputs_schema'))->toBeNull();
});

it('asks again on the next quote when the schema fetch failed', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate(requiresAdditionalInputs: true)]),
        GetAdditionalInputsSchema::class => MockResponse::make(['errors' => [['code' => 'InternalFailure', 'message' => 'try again']]], 500),
    ]);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    // A failed fetch must not be remembered as a fetch: the same rate, asked
    // about again, is asked about again — this may be the only time this
    // account is quoted a rate that asks before the offer expires.
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate(requiresAdditionalInputs: true)]),
        GetAdditionalInputsSchema::class => MockResponse::make(['payload' => amazonAdditionalInputsSchema()]),
    ]);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    expect(ObservedService::where('external_service_id', 'USPS_PTP_PRI_INTL')->value('additional_inputs_schema'))
        ->toBe(amazonAdditionalInputsSchema());
});

it('does not ask for a schema when nothing requires additional inputs', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        GetAdditionalInputsSchema::class => MockResponse::make(['payload' => []]),
    ]);

    amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);

    Saloon::assertNotSent(GetAdditionalInputsSchema::class);
});

it('stamps whether a purchase returns a separate customs document, from the offering rather than the address', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([amazonInternationalRate(), amazonEligibleRates()[0]])]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), []);
    [$international, $domestic] = [$rates->get(0), $rates->get(1)];
    $adapter = amazonAdapter();

    expect($international->serviceCode)->toBe('USPS_PTP_PRI_INTL')
        ->and($international->metadata[AmazonBuyShippingAdapter::CUSTOMS_DOCUMENT_METADATA_KEY])->toBeTrue()
        ->and($domestic->metadata[AmazonBuyShippingAdapter::CUSTOMS_DOCUMENT_METADATA_KEY])->toBeFalse()
        // Re-derived from the stored offer, the way the purchase reads it.
        ->and($adapter->returnsSeparateCustomsDocument(RateResponse::fromArray($international->toArray())))->toBeTrue()
        ->and($adapter->returnsSeparateCustomsDocument(RateResponse::fromArray($domestic->toArray())))->toBeFalse()
        ->and(ShippingOffer::where('public_id', $international->offerId)->sole()->rate_metadata[AmazonBuyShippingAdapter::CUSTOMS_DOCUMENT_METADATA_KEY])->toBeTrue();
});

it('does not gate a territory Amazon quoted as plain domestic, whatever the address predicate says', function (): void {
    // The four-territory shape from `09`: Puerto Rico, Guam, the Northern
    // Marianas and American Samoa were each quoted as domestic USPS with no
    // CUSTOM_FORM in any print option, while requiresCustomsDeclaration() is
    // true for all of them. A gate on the address would refuse these for a
    // report printer that would print nothing.
    $this->package->shipment->update([
        'city' => 'San Juan',
        'state_or_province' => 'PR',
        'postal_code' => '00901',
        'country' => 'US',
        'validated_state_or_province' => null,
        'validated_country' => null,
    ]);

    Saloon::fake([GetShippingRates::class => amazonRatesResponse([amazonUspsRate()])]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), [])->sole();

    expect(AddressData::fromShipment($this->package->shipment->fresh())->requiresCustomsDeclaration())->toBeTrue()
        ->and($rate->metadata[AmazonBuyShippingAdapter::CUSTOMS_DOCUMENT_METADATA_KEY])->toBeFalse()
        ->and(amazonAdapter()->returnsSeparateCustomsDocument($rate))->toBeFalse();
});

it('requests the customs form the offering declares and stores what comes back beside the label', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate()]),
        PurchaseShipment::class => amazonPurchaseWithCustomsFormResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->sole();

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    $package = $this->package->fresh();

    expect($result->success)->toBeTrue()
        ->and($package->tracking_number)->toBe('LZ123456789US')
        ->and(base64_decode((string) $package->label_data))->toBe('LABEL-BYTES')
        ->and($package->label_format)->toBe('zpl')
        // Through the same slot UPS and Shopify fill, so `07`'s storage and
        // report-printer path apply unchanged — with the format Amazon stated.
        ->and(base64_decode((string) $package->customs_form_data))->toBe('CUSTOMS-FORM-BYTES')
        ->and($package->customs_form_format)->toBe('pdf');

    Saloon::assertSent(function (PurchaseShipment $request): bool {
        $body = $request->body()->all();

        assertMatchesSpApiSchema($body, 'PurchaseShipmentRequest', 'shippingV2');

        // Declared but not mandatory on the fixture, and asked for anyway.
        return $body['requestedDocumentSpecification']['format'] === 'ZPL'
            && $body['requestedDocumentSpecification']['requestedDocumentTypes'] === ['LABEL', 'CUSTOM_FORM'];
    });
});

it('carries the format of a customs form that is not a PDF', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate(customsFormMandatory: true)]),
        PurchaseShipment::class => amazonPurchaseWithCustomsFormResponse('PNG'),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->sole();

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    // `image`, the word the print path uses for a raster document, so the
    // report printer renders it as one rather than as a PDF it is not.
    expect($this->package->fresh()->customs_form_format)->toBe('image');

    Saloon::assertSent(fn (PurchaseShipment $request): bool => $request->body()->all()['requestedDocumentSpecification']['requestedDocumentTypes'] === ['LABEL', 'CUSTOM_FORM']);
});

it('records a ZPL customs form as ZPL, so the browser sends it raw to the label printer', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate()]),
        PurchaseShipment::class => amazonPurchaseWithCustomsFormResponse('ZPL'),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->sole();

    app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    // The report path is pixel-only; `zpl` is what tells `printCustomsForm()`
    // to take the raw label-printer path instead of declaring the bytes a PDF.
    expect($this->package->fresh()->customs_form_format)->toBe('zpl');
});

it('never requests a customs form the offering did not declare, but keeps one that arrives anyway', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse(),
        PurchaseShipment::class => amazonPurchaseWithCustomsFormResponse(),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->first();

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    // Amazon refuses a specification naming a document the offering did not
    // publish, so nothing is asked for — and Amazon is the authority on what
    // it sends back, so a document that came regardless is not thrown away.
    expect($result->success)->toBeTrue()
        ->and($rate->metadata[AmazonBuyShippingAdapter::CUSTOMS_DOCUMENT_METADATA_KEY])->toBeFalse()
        ->and(base64_decode((string) $this->package->fresh()->customs_form_data))->toBe('CUSTOMS-FORM-BYTES');

    Saloon::assertSent(fn (PurchaseShipment $request): bool => $request->body()->all()['requestedDocumentSpecification']['requestedDocumentTypes'] === ['LABEL']);
});

it('does not take a customs form as the label when no label came back', function (): void {
    Saloon::fake([
        GetShippingRates::class => amazonRatesResponse([amazonInternationalRate()]),
        PurchaseShipment::class => MockResponse::make(['payload' => [
            'shipmentId' => 'amzn1.sid.customsonly',
            'packageDocumentDetails' => [[
                'packageClientReferenceId' => '1',
                'trackingId' => 'LZ123456789US',
                'packageDocuments' => [['type' => 'CUSTOM_FORM', 'format' => 'PDF', 'contents' => base64_encode('CUSTOMS-FORM-BYTES')]],
            ]],
        ]]),
    ]);

    $rate = amazonAdapter()->getRates(RateRequest::fromPackage($this->package), [])->sole();

    $result = app(EloquentPackageShippingWorkflow::class)->ship($this->package, new PackageShippingRequest(
        selectedRate: $rate,
        labelFormat: 'zpl',
        labelDpi: 300,
    ));

    expect($result->success)->toBeFalse()
        ->and($result->message)->toContain('amzn1.sid.customsonly')
        ->and($this->package->fresh()->customs_form_data)->toBeNull();
});

it('reads a customs form off the offering regardless of which print option is chosen', function (): void {
    $service = app(AmazonBuyShippingService::class);

    expect(AmazonBuyShippingService::declaresCustomsForm(amazonInternationalRate()['supportedDocumentSpecifications']))->toBeTrue()
        ->and(AmazonBuyShippingService::declaresCustomsForm(amazonDocumentSpecifications()))->toBeFalse()
        ->and(AmazonBuyShippingService::declaresCustomsForm([]))->toBeFalse()
        // Each print option asks for it under its own format.
        ->and($service->documentSpecification(amazonInternationalRate()['supportedDocumentSpecifications'], 'pdf', null)['requestedDocumentTypes'])->toBe(['LABEL', 'CUSTOM_FORM'])
        ->and($service->documentSpecification(amazonInternationalRate()['supportedDocumentSpecifications'], 'zpl', 300)['requestedDocumentTypes'])->toBe(['LABEL', 'CUSTOM_FORM']);
});

it('drops an offer whose mapped service cannot reach a PO Box', function (): void {
    $this->seed(ReferenceDataSeeder::class);
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        ...amazonEligibleRates(),
        amazonUspsRateFor('USPS_PTP_GAH', 'USPS Ground Advantage (1 - 70 lb)'),
    ])]);

    $this->package->shipment->update(['address1' => 'PO Box 123', 'validated_address1' => null, 'validated_address2' => null, 'validated_carrier_route' => null]);
    $package = $this->package->fresh();

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($package), []);

    // OnTrac Ground and UPS Next Day Air Saver cannot reach a PO Box, so
    // neither is shown, nor holds an offer.
    expect($rates->pluck('carrier')->all())->toBe([Carrier::USPS])
        ->and(ShippingOffer::where('package_id', $package->id)->count())->toBe(1);
});

it('drops an offer whose mapped service cannot reach a military address', function (): void {
    $this->seed(ReferenceDataSeeder::class);
    Saloon::fake([GetShippingRates::class => amazonRatesResponse([
        ...amazonEligibleRates(),
        amazonUspsRateFor('USPS_PTP_GAH', 'USPS Ground Advantage (1 - 70 lb)'),
    ])]);

    $this->package->shipment->update(['city' => 'APO', 'state_or_province' => 'AE', 'validated_city' => null, 'validated_state_or_province' => null]);

    $rates = amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), []);

    expect($rates->pluck('carrier')->all())->toBe([Carrier::USPS]);
});

it('keeps an unmapped offer for a PO Box, having no catalog service to read', function (): void {
    Saloon::fake([GetShippingRates::class => amazonRatesResponse()]);

    $this->package->shipment->update(['address1' => 'PO Box 123', 'validated_address1' => null, 'validated_address2' => null, 'validated_carrier_route' => null]);

    expect(amazonAdapter()->getRates(RateRequest::fromPackage($this->package->fresh()), []))->toHaveCount(2);
});
