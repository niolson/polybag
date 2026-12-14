<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingOptions;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\PackageData;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\BoxSizeType;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\FedexPackageType;
use App\Enums\PackageStatus;
use App\Enums\ServiceCapability;
use App\Filament\Pages\Ship;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Filament\Resources\PackageResource\Pages\ViewPackage;
use App\Filament\Resources\ShipmentResource\Pages\ViewShipment;
use App\Filament\Resources\ShipmentResource\RelationManagers\PackagesRelationManager;
use App\Http\Integrations\Amazon\Requests\GetShippingRates;
use App\Http\Integrations\Fedex\Requests\Rates as FedexRatesRequest;
use App\Http\Integrations\Ups\Requests\Rate as UpsRateRequest;
use App\Http\Integrations\USPS\Requests\ShippingOptions as UspsShippingOptionsRequest;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierAccountScope;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\PackageLabel;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\User;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\Carriers\AmazonShippingAdapter;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\FedexAdapter;
use App\Services\Carriers\FedexSandboxRates;
use App\Services\Carriers\UpsAdapter;
use App\Services\Carriers\UspsAdapter;
use App\Services\PostageSources\UnresolvedPurchaseResolver;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

function billableWeightRateRequest(float $weight = 2.55, float $length = 12, float $width = 10, float $height = 8, ?BoxSizeType $boxType = BoxSizeType::BOX): RateRequest
{
    return new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '10001',
        originCountry: 'US',
        destinationCountry: 'US',
        destinationCity: 'New York',
        destinationStateOrProvince: 'NY',
        residential: true,
        packages: [new PackageData(
            weight: $weight,
            length: $length,
            width: $width,
            height: $height,
            boxType: $boxType,
        )],
    );
}

it('parses UPS BillingWeight in pounds and converts kilograms to pounds', function (): void {
    createUpsAccount();

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        UpsRateRequest::class => MockResponse::make([
            'RateResponse' => [
                'RatedShipment' => [
                    [
                        'Service' => ['Code' => '03'],
                        'TotalCharges' => ['MonetaryValue' => '34.69'],
                        'BillingWeight' => [
                            'UnitOfMeasurement' => ['Code' => 'LBS', 'Description' => 'Pounds'],
                            'Weight' => '7.0',
                        ],
                    ],
                    [
                        'Service' => ['Code' => '02'],
                        'TotalCharges' => ['MonetaryValue' => '92.39'],
                        'BillingWeight' => [
                            'UnitOfMeasurement' => ['Code' => 'KGS', 'Description' => 'Kilograms'],
                            'Weight' => '3.175',
                        ],
                    ],
                    [
                        'Service' => ['Code' => '01'],
                        'TotalCharges' => ['MonetaryValue' => '194.25'],
                    ],
                ],
            ],
        ]),
    ]);

    $rates = (new UpsAdapter)->getRates(billableWeightRateRequest(), [])->keyBy('serviceCode');

    expect($rates->get('03')->billableWeight)->toBe(7.0)
        ->and($rates->get('02')->billableWeight)->toBe(7.0)
        ->and($rates->get('01')->billableWeight)->toBeNull();
});

it('parses FedEx totalRateScaleWeight for Ground and totalBillingWeight for Express', function (): void {
    createFedexAccount();

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        FedexRatesRequest::class => MockResponse::make([
            'output' => [
                'rateReplyDetails' => [
                    [
                        'serviceType' => 'FEDEX_2_DAY',
                        'serviceName' => 'FedEx 2Day',
                        'ratedShipmentDetails' => [[
                            'rateType' => 'ACCOUNT',
                            'totalNetCharge' => 141.90,
                            'shipmentRateDetail' => [
                                'totalBillingWeight' => ['units' => 'LB', 'value' => 17],
                            ],
                        ]],
                    ],
                    [
                        'serviceType' => 'GROUND_HOME_DELIVERY',
                        'serviceName' => 'FedEx Home Delivery',
                        'ratedShipmentDetails' => [[
                            'rateType' => 'ACCOUNT',
                            'totalNetCharge' => 43.48,
                            'shipmentRateDetail' => [
                                'totalBillingWeight' => ['units' => 'LB', 'value' => 16.6],
                                'totalRateScaleWeight' => ['units' => 'LB', 'value' => 17],
                            ],
                        ]],
                    ],
                    [
                        'serviceType' => 'PRIORITY_OVERNIGHT',
                        'serviceName' => 'FedEx Priority Overnight',
                        'ratedShipmentDetails' => [[
                            'rateType' => 'ACCOUNT',
                            'totalNetCharge' => 213.96,
                            'shipmentRateDetail' => [
                                'totalBillingWeight' => ['units' => 'KG', 'value' => 1.81437],
                            ],
                        ]],
                    ],
                ],
            ],
        ]),
    ]);

    $rates = (new FedexAdapter)->getRates(billableWeightRateRequest(2.55, 16, 12, 12), [])->keyBy('serviceCode');

    expect($rates->get('FEDEX_2_DAY')->billableWeight)->toBe(17.0)
        ->and($rates->get('GROUND_HOME_DELIVERY')->billableWeight)->toBe(17.0)
        ->and($rates->get('PRIORITY_OVERNIGHT')->billableWeight)->toBe(4.0);
});

it('falls back to FedEx totalBillingWeight when totalRateScaleWeight is unusable', function (): void {
    createFedexAccount();

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        FedexRatesRequest::class => MockResponse::make([
            'output' => [
                'rateReplyDetails' => [
                    [
                        'serviceType' => 'FEDEX_GROUND',
                        'serviceName' => 'FedEx Ground',
                        'ratedShipmentDetails' => [[
                            'rateType' => 'ACCOUNT',
                            'totalNetCharge' => 43.48,
                            'shipmentRateDetail' => [
                                'totalBillingWeight' => ['units' => 'LB', 'value' => 17],
                                'totalRateScaleWeight' => ['units' => 'LB', 'value' => 0],
                            ],
                        ]],
                    ],
                    [
                        'serviceType' => 'GROUND_HOME_DELIVERY',
                        'serviceName' => 'FedEx Home Delivery',
                        'ratedShipmentDetails' => [[
                            'rateType' => 'ACCOUNT',
                            'totalNetCharge' => 45.10,
                            'shipmentRateDetail' => [
                                'totalBillingWeight' => ['units' => 'LB', 'value' => 16.6],
                                'totalRateScaleWeight' => ['value' => 17],
                            ],
                        ]],
                    ],
                ],
            ],
        ]),
    ]);

    $rates = (new FedexAdapter)->getRates(billableWeightRateRequest(2.55, 16, 12, 12), [])->keyBy('serviceCode');

    expect($rates->get('FEDEX_GROUND')->billableWeight)->toBe(17.0)
        ->and($rates->get('GROUND_HOME_DELIVERY')->billableWeight)->toBe(16.6);
});

it('reports computed billable weight on FedexSandboxRates for sandbox parity', function (): void {
    $standIn = new FedexSandboxRates;

    $dimRates = $standIn->ratesFor(
        billableWeightRateRequest(2.55, 12, 10, 8),
        ['FEDEX_2_DAY'],
        international: false,
        packagingType: FedexPackageType::YOUR_PACKAGING,
        packagingRequirement: PackagingRequirement::shipperPackaging(),
    );

    $actualRates = $standIn->ratesFor(
        billableWeightRateRequest(2.55, 6, 6, 4),
        ['FEDEX_2_DAY'],
        international: false,
        packagingType: FedexPackageType::YOUR_PACKAGING,
        packagingRequirement: PackagingRequirement::shipperPackaging(),
    );

    $noPackageRates = $standIn->ratesFor(
        new RateRequest(originPostalCode: '98072', destinationPostalCode: '10001', destinationStateOrProvince: 'NY'),
        ['FEDEX_2_DAY'],
        international: false,
        packagingType: FedexPackageType::YOUR_PACKAGING,
        packagingRequirement: PackagingRequirement::shipperPackaging(),
    );

    expect($dimRates->first()->billableWeight)->toBe(7.0)
        ->and($actualRates->first()->billableWeight)->toBe(3.0)
        ->and($noPackageRates->first()->billableWeight)->toBeNull()
        ->and($noPackageRates->first()->price)->toBeGreaterThan(0.0);
});

it('accepts USPS DR dimensional rates, excludes DN, and parses dimensionalWeight only when positive', function (): void {
    createUspsAccount();

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        UspsShippingOptionsRequest::class => MockResponse::make([
            'pricingOptions' => [[
                'shippingOptions' => [
                    [
                        'mailClass' => 'USPS_GROUND_ADVANTAGE',
                        'rateOptions' => [
                            [
                                'totalBasePrice' => 37.17,
                                'rates' => [[
                                    'mailClass' => 'USPS_GROUND_ADVANTAGE',
                                    'description' => 'USPS Ground Advantage Machinable Dimensional Rectangular',
                                    'processingCategory' => 'MACHINABLE',
                                    'rateIndicator' => 'DR',
                                    'destinationEntryFacilityType' => 'NONE',
                                    'weight' => 2.55,
                                    'dimensionalWeight' => 17,
                                ]],
                            ],
                            [
                                'totalBasePrice' => 33.28,
                                'rates' => [[
                                    'mailClass' => 'USPS_GROUND_ADVANTAGE',
                                    'description' => 'USPS Ground Advantage Machinable Dimensional Nonrectangular',
                                    'processingCategory' => 'MACHINABLE',
                                    'rateIndicator' => 'DN',
                                    'destinationEntryFacilityType' => 'NONE',
                                    'weight' => 2.55,
                                    'dimensionalWeight' => 14,
                                ]],
                            ],
                        ],
                    ],
                    [
                        'mailClass' => 'PRIORITY_MAIL_EXPRESS',
                        'rateOptions' => [[
                            'totalBasePrice' => 183.68,
                            'rates' => [[
                                'mailClass' => 'PRIORITY_MAIL_EXPRESS',
                                'description' => 'Priority Mail Express Machinable Dimensional Rectangular',
                                'processingCategory' => 'MACHINABLE',
                                'rateIndicator' => 'DR',
                                'destinationEntryFacilityType' => 'NONE',
                                'weight' => 2.55,
                                'dimensionalWeight' => 17,
                            ]],
                        ]],
                    ],
                    [
                        'mailClass' => 'MEDIA_MAIL',
                        'rateOptions' => [[
                            'totalBasePrice' => 5.86,
                            'rates' => [[
                                'mailClass' => 'MEDIA_MAIL',
                                'description' => 'Media Mail Machinable Single-piece',
                                'processingCategory' => 'MACHINABLE',
                                'rateIndicator' => 'SP',
                                'destinationEntryFacilityType' => 'NONE',
                                'weight' => 2.55,
                                'dimensionalWeight' => 0,
                            ]],
                        ]],
                    ],
                ],
            ]],
        ]),
    ]);

    $adapter = new UspsAdapter;
    $rates = $adapter->getRates(billableWeightRateRequest(2.55, 16, 12, 12, BoxSizeType::BOX), []);

    expect($rates->pluck('metadata.rateIndicator')->all())->toBe(['DR', 'DR', 'SP'])
        ->and($rates->firstWhere('serviceCode', 'USPS_GROUND_ADVANTAGE')->billableWeight)->toBe(17.0)
        ->and($rates->firstWhere('serviceCode', 'USPS_GROUND_ADVANTAGE')->packagingRequirement)->toEqual(PackagingRequirement::shipperPackaging())
        ->and($rates->firstWhere('serviceCode', 'PRIORITY_MAIL_EXPRESS')->billableWeight)->toBe(17.0)
        ->and($rates->firstWhere('serviceCode', 'MEDIA_MAIL')->billableWeight)->toBeNull();
});

it('bills a USPS DR rate on the actual weight when it is heavier than the dimensional weight', function (): void {
    createUspsAccount();

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        UspsShippingOptionsRequest::class => MockResponse::make([
            'pricingOptions' => [[
                'shippingOptions' => [[
                    'mailClass' => 'USPS_GROUND_ADVANTAGE',
                    'rateOptions' => [[
                        'totalBasePrice' => 61.40,
                        'rates' => [[
                            'mailClass' => 'USPS_GROUND_ADVANTAGE',
                            'description' => 'USPS Ground Advantage Machinable Dimensional Rectangular',
                            'processingCategory' => 'MACHINABLE',
                            'rateIndicator' => 'DR',
                            'destinationEntryFacilityType' => 'NONE',
                            'weight' => 29.4,
                            'dimensionalWeight' => 17,
                        ]],
                    ]],
                ]],
            ]],
        ]),
    ]);

    $rates = (new UspsAdapter)->getRates(billableWeightRateRequest(29.4, 16, 12, 12, BoxSizeType::BOX), []);

    expect($rates->first()->billableWeight)->toBe(30.0);
});

it('converts Amazon Shipping v2 metric billedWeight to pounds on RateResponse and ShippingOffer', function (): void {
    Cache::put('amazon_sp_api_access_token_'.md5('billable-refresh-token'), 'amz-access-token', 3600);

    $source = DataSource::factory()->unassigned()->offeringOffAmazonShipping()->create([
        'active' => true,
        'sells_postage' => true,
        'settings' => ['marketplace_ids' => ['ATVPDKIKX0DER']],
        'secret_settings' => ['refresh_token' => 'billable-refresh-token'],
    ]);
    CarrierAccountScope::create(['data_source_id' => $source->id]);

    $carrier = Carrier::firstOrCreate(['name' => Carrier::AMAZON_SHIPPING], ['active' => true, 'is_system' => true]);
    CarrierService::factory()->create([
        'carrier_id' => $carrier->id,
        'service_code' => 'amzn-ground',
        'name' => 'Amazon Shipping Ground',
        'active' => true,
    ]);

    $shipment = Shipment::factory()->create([
        'data_source_id' => $source->id,
        'metadata' => ['amazon_order_id' => '111-1111111-1111111'],
    ]);
    $product = Product::factory()->create(['weight' => 2.0]);
    $shipmentItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'source_item_id' => 'ITEM-1',
    ]);

    $package = Package::factory()->for($shipment)->create([
        'status' => PackageStatus::Unshipped,
        'weight' => 2.55,
        'length' => 12,
        'width' => 10,
        'height' => 8,
    ]);
    $package->packageItems()->create([
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    Saloon::fake([
        GetShippingRates::class => MockResponse::make([
            'payload' => [
                'requestToken' => 'req-tok-1',
                'rates' => [[
                    'rateId' => 'rate-1',
                    'carrierId' => 'AMZN_US',
                    'carrierName' => 'Amazon Shipping',
                    'serviceId' => 'amzn-ground',
                    'serviceName' => 'Amazon Shipping Ground',
                    'billedWeight' => ['unit' => 'KILOGRAM', 'value' => 3.175],
                    'totalCharge' => ['unit' => 'USD', 'value' => 12.50],
                    'supportedDocumentSpecifications' => [['format' => 'PDF', 'size' => ['width' => 4, 'length' => 6, 'unit' => 'INCH']]],
                    'requiresAdditionalInputs' => false,
                ]],
            ],
        ]),
    ]);

    $request = RateRequest::fromPackage($package);
    $rates = app(AmazonBuyShippingAdapter::class)->getRates($request, []);

    expect($rates)->toHaveCount(1)
        ->and($rates->first()->billableWeight)->toBe(7.0);

    $offer = ShippingOffer::where('public_id', $rates->first()->offerId)->firstOrFail();
    expect((float) $offer->billable_weight)->toBe(7.0);

    // Off-Amazon Shipping adapter converts GRAM to pounds as well
    $offAmazonShipment = Shipment::factory()->create(['data_source_id' => createShopifyDataSource()->id]);
    $offAmazonItem = ShipmentItem::factory()->create([
        'shipment_id' => $offAmazonShipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);
    $offAmazonPackage = Package::factory()->for($offAmazonShipment)->create([
        'status' => PackageStatus::Unshipped,
        'weight' => 2.55,
        'length' => 12,
        'width' => 10,
        'height' => 8,
    ]);
    $offAmazonPackage->packageItems()->create([
        'shipment_item_id' => $offAmazonItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    Saloon::fake([
        GetShippingRates::class => MockResponse::make([
            'payload' => [
                'requestToken' => 'req-tok-2',
                'rates' => [[
                    'rateId' => 'rate-2',
                    'carrierId' => 'AMZN_US',
                    'carrierName' => 'Amazon Shipping',
                    'serviceId' => 'amzn-ground',
                    'serviceName' => 'Amazon Shipping Ground',
                    'billedWeight' => ['unit' => 'GRAM', 'value' => 1814.37],
                    'totalCharge' => ['unit' => 'USD', 'value' => 11.20],
                    'supportedDocumentSpecifications' => [['format' => 'PDF', 'size' => ['width' => 4, 'length' => 6, 'unit' => 'INCH']]],
                    'requiresAdditionalInputs' => false,
                ]],
            ],
        ]),
    ]);

    $offAmazonRates = app(AmazonShippingAdapter::class)->getRates(RateRequest::fromPackage($offAmazonPackage), ['amzn-ground']);

    expect($offAmazonRates)->toHaveCount(1)
        ->and($offAmazonRates->first()->billableWeight)->toBe(4.0);

    $offAmazonOffer = ShippingOffer::where('public_id', $offAmazonRates->first()->offerId)->firstOrFail();
    expect((float) $offAmazonOffer->billable_weight)->toBe(4.0);
});

it('persists billable_weight from ShippingOffer onto PackageLabel on purchase and recovery, and exposes Ship notice in prepareRates', function (): void {
    $user = User::factory()->admin()->create();
    $carrier = Carrier::firstOrCreate(['name' => Carrier::UPS], ['active' => true, 'is_system' => true]);
    $service = CarrierService::factory()->create([
        'carrier_id' => $carrier->id,
        'service_code' => '03',
        'name' => 'UPS Ground',
        'active' => true,
    ]);
    $account = CarrierAccount::factory()->create(['carrier_id' => $carrier->id, 'active' => true]);
    CarrierAccountScope::factory()->forAccount($account)->global()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service->id);

    $product = Product::factory()->create(['weight' => 2.55]);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);
    $shipmentItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);
    $package = Package::factory()->for($shipment)->create([
        'status' => PackageStatus::Unshipped,
        'weight' => 2.55,
        'length' => 12,
        'width' => 10,
        'height' => 8,
    ]);
    $package->packageItems()->create([
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $rate = new RateResponse(
        carrier: Carrier::UPS,
        serviceCode: '03',
        serviceName: 'UPS Ground',
        price: 34.69,
        packagingRequirement: PackagingRequirement::shipperPackaging(),
        carrierAccountId: $account->id,
        carrierServiceId: $service->id,
        carrierId: $carrier->id,
        billableWeight: 7.0,
    );

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('getCarrierName')->andReturn(Carrier::UPS);
    $adapter->shouldReceive('isConfigured')->andReturn(true);
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect([$rate]));
    $adapter->shouldReceive('serviceCapability')->andReturn(ServiceCapability::NotImplemented);
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::None);
    $adapter->shouldReceive('createShipment')->withArgs(
        // The purchase restores the rate from the offer, not the browser.
        fn (ShipRequest $shipRequest): bool => $shipRequest->selectedRate?->billableWeight === 7.0,
    )->andReturn(ShipResponse::success(
        trackingNumber: '1Z999AA10123456784',
        cost: 34.69,
        carrier: Carrier::UPS,
        service: 'UPS Ground',
        labelData: base64_encode('pdf'),
        carrierAccountId: $account->id,
    ));
    app(CarrierRegistry::class)->registerInstance(Carrier::UPS, $adapter);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    expect($options->rateOptions)->toHaveCount(1)
        ->and($options->rateOptions[0]['billableWeight'])->toBe(7.0)
        ->and($options->rateOptions[0]['billableWeightNotice'])->toBe('Billed as 7 lb (dimensional)');

    $quotedRate = RateResponse::fromArray([...$options->rateOptions[0], 'billableWeight' => null]);
    $offer = ShippingOffer::where('public_id', $quotedRate->offerId)->firstOrFail();
    expect((float) $offer->billable_weight)->toBe(7.0);

    $result = app(PackageShippingWorkflow::class)->ship(
        $package,
        new PackageShippingRequest(
            selectedRate: $quotedRate,
            labelFormat: 'pdf',
            userId: $user->id,
        ),
    );

    expect($result->success)->toBeTrue($result->message ?? 'Ship failed');

    $label = $package->fresh()->activeLabel;
    expect($label)->not->toBeNull()
        ->and((float) $label->billable_weight)->toBe(7.0);

    // UnresolvedPurchaseResolver preserves billable_weight on manual recovery too
    $package2 = Package::factory()->for(Shipment::factory()->create(['shipping_method_id' => $method->id]))->create([
        'status' => PackageStatus::Unshipped,
        'weight' => 1.1,
    ]);
    $unresolvedOffer = ShippingOffer::factory()
        ->direct()
        ->awaitingConfirmation()
        ->for($package2)
        ->create([
            'carrier' => Carrier::UPS,
            'carrier_account_id' => $account->id,
            'carrier_id' => $carrier->id,
            'carrier_service_id' => $service->id,
            'service_code' => '03',
            'service_name' => 'UPS Ground',
            'price' => 18.00,
            'billable_weight' => 4.0,
        ]);

    app(UnresolvedPurchaseResolver::class)->recordLabel($unresolvedOffer, '1Z999AA10123456785', $user, 'Confirmed on UPS');

    expect((float) $package2->fresh()->activeLabel->billable_weight)->toBe(4.0);
});

it('shows the quiet billable weight note on Ship only when billable weight exceeds rounded actual weight', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $carrier = Carrier::factory()->ups()->create();
    $service = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'service_code' => '03', 'name' => 'UPS Ground']);
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service->id);
    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);
    $package = Package::factory()->for($shipment)->create([
        'status' => PackageStatus::Unshipped,
        'weight' => 2.55,
        'length' => 12,
        'width' => 10,
        'height' => 8,
    ]);

    app()->instance(PackageShippingWorkflow::class, new class implements PackageShippingWorkflow
    {
        public function prepareRates(Package $package): PackageShippingOptions
        {
            return new PackageShippingOptions(
                rateOptions: [
                    0 => [
                        'carrier' => 'UPS',
                        'serviceCode' => '03',
                        'serviceName' => 'UPS Ground',
                        'price' => 34.69,
                        'deliveryCommitment' => null,
                        'deliveryDate' => null,
                        'transitTime' => '5 business days',
                        'metadata' => [],
                        'billableWeight' => 7.0,
                        'billableWeightNotice' => 'Billed as 7 lb (dimensional)',
                    ],
                    1 => [
                        'carrier' => 'USPS',
                        'serviceCode' => 'USPS_GROUND_ADVANTAGE',
                        'serviceName' => 'USPS Ground Advantage',
                        'price' => 16.30,
                        'deliveryCommitment' => null,
                        'deliveryDate' => null,
                        'transitTime' => '5 days',
                        'metadata' => [],
                        'billableWeight' => 3.0,
                    ],
                ],
                rateOptionLabels: [0 => '[UPS] UPS Ground', 1 => '[USPS] USPS Ground Advantage'],
                rateOptionDescriptions: [0 => '5 business days', 1 => '5 days'],
                deliverByDate: null,
                allRatesLate: false,
                exclusions: [],
                selectedRateIndex: 0,
            );
        }

        public function ship(Package $package, PackageShippingRequest $request): PackageShippingResult
        {
            throw new BadMethodCallException;
        }

        public function autoShip(Package $package, PackageAutoShippingRequest $request): PackageShippingResult
        {
            throw new BadMethodCallException;
        }

        public function checkEarlierPurchases(Package $package, string $labelFormat = 'pdf', ?int $labelDpi = null, ?int $userId = null): ?PackageShippingResult
        {
            return null;
        }
    });

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSee('Billed as 7 lb (dimensional)')
        ->assertDontSee('Billed as 3 lb');
});

it('always shows billable weight on ViewPackage and adds a tooltip icon on package weight tables', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $shipment = Shipment::factory()->create();
    $packageWithBilled = Package::factory()->shipped()->for($shipment)->create([
        'weight' => 1.10,
    ]);
    $packageWithBilled->activeLabel->update(['billable_weight' => 2.00]);

    // Add a voided label with a different billable weight to verify Labels table history
    PackageLabel::factory()->voided()->for($packageWithBilled)->create([
        'billable_weight' => 7.00,
    ]);

    $packageWithoutBilled = Package::factory()->shipped()->for($shipment)->create([
        'weight' => 1.50,
    ]);

    Livewire::test(ViewPackage::class, ['record' => $packageWithBilled->getRouteKey()])
        ->assertSee('Billed: 2 lb')
        ->assertSee('Billed Weight')
        ->assertSee('2 lb')
        ->assertSee('7 lb');

    // PackageResource list table tooltip + icon
    $list = Livewire::test(ListPackages::class)->instance();
    expect($list)->toBeInstanceOf(ListPackages::class);
    assert($list instanceof ListPackages);

    $weightColumn = $list->getTable()->getColumn('weight');
    expect($weightColumn)->toBeInstanceOf(TextColumn::class);
    assert($weightColumn instanceof TextColumn);

    $packageWithBilled->load('activeLabel');
    $packageWithoutBilled->load('activeLabel');

    $weightColumn->record($packageWithBilled);
    expect($weightColumn->getTooltip(1.10))->toBe('Billed weight: 2 lb')
        ->and($weightColumn->getIcon(1.10))->toBe('heroicon-o-information-circle');

    $weightColumn->record($packageWithoutBilled);
    expect($weightColumn->getTooltip(1.50))->toBeNull()
        ->and($weightColumn->getIcon(1.50))->toBeNull();

    // Shipment PackagesRelationManager tooltip + icon
    $relation = Livewire::test(PackagesRelationManager::class, [
        'ownerRecord' => $shipment,
        'pageClass' => ViewShipment::class,
    ])->instance();
    expect($relation)->toBeInstanceOf(PackagesRelationManager::class);
    assert($relation instanceof PackagesRelationManager);

    $relWeightColumn = $relation->getTable()->getColumn('weight');
    expect($relWeightColumn)->toBeInstanceOf(TextColumn::class);
    assert($relWeightColumn instanceof TextColumn);

    $relWeightColumn->record($packageWithBilled);
    expect($relWeightColumn->getTooltip(1.10))->toBe('Billed weight: 2 lb')
        ->and($relWeightColumn->getIcon(1.10))->toBe('heroicon-o-information-circle');

    $relWeightColumn->record($packageWithoutBilled);
    expect($relWeightColumn->getTooltip(1.50))->toBeNull()
        ->and($relWeightColumn->getIcon(1.50))->toBeNull();
});
