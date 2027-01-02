<?php

use App\DataTransferObjects\Customs\ConvertedAmount;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\CustomsItem;
use App\DataTransferObjects\Shipping\PackageData;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\Enums\CarrierPackaging;
use App\Enums\LabelReferenceSource;
use App\Enums\TrackingStatus;
use App\Exceptions\Carriers\CarrierRateFetchException;
use App\Exceptions\UnconvertibleCustomsValueException;
use App\Http\Integrations\Fedex\Requests\CancelShipment;
use App\Http\Integrations\Fedex\Requests\CreateShipment;
use App\Http\Integrations\Fedex\Requests\Rates;
use App\Http\Integrations\Fedex\Requests\TrackShipment;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierAccountScope;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\Location;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\Carriers\FedexAdapter;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function (): void {
    $this->adapter = new FedexAdapter;
    createFedexAccount();
});

it('returns FedEx as carrier name', function (): void {
    expect($this->adapter->getCarrierName())->toBe('FedEx');
});

it('supports multi-package shipments', function (): void {
    expect($this->adapter->supportsMultiPackage())->toBeTrue();
});

it('checks if adapter is configured', function (): void {
    // createFedexAccount() in beforeEach provides an active FedEx CarrierAccount.
    expect($this->adapter->isConfigured())->toBeTrue();
});

it('returns false when not configured', function (): void {
    CarrierAccount::query()->delete();

    expect($this->adapter->isConfigured())->toBeFalse();
});

it('returns false when only an empty active account exists', function (): void {
    CarrierAccount::query()->delete();
    CarrierAccount::factory()->fedex()->create([
        'carrier_id' => Carrier::where('name', 'FedEx')->value('id'),
        'credentials' => null,
        'secret_credentials' => null,
    ]);

    expect($this->adapter->isConfigured())->toBeFalse();
});

it('is configured in sandbox mode with only sandbox credentials', function (): void {
    CarrierAccount::query()->delete();
    createFedexAccount([
        'api_key' => null,
        'api_secret' => null,
        'sandbox_api_key' => 'sandbox_key',
        'sandbox_api_secret' => 'sandbox_secret',
    ]);

    app(SettingsService::class)->set('sandbox_mode', true);

    expect($this->adapter->isConfigured())->toBeTrue();
});

it('is not configured in production mode when only sandbox credentials are set', function (): void {
    CarrierAccount::query()->delete();
    createFedexAccount([
        'api_key' => null,
        'api_secret' => null,
        'sandbox_api_key' => 'sandbox_key',
        'sandbox_api_secret' => 'sandbox_secret',
    ]);

    app(SettingsService::class)->set('sandbox_mode', false);

    expect($this->adapter->isConfigured())->toBeFalse();
});

it('buys sandbox labels on the sandbox account number', function (): void {
    CarrierAccount::query()->delete();
    createFedexAccount(
        secrets: [
            'api_key' => null,
            'api_secret' => null,
            'sandbox_api_key' => 'sandbox_key',
            'sandbox_api_secret' => 'sandbox_secret',
        ],
        credentials: [
            'production_account_number' => 'production_account',
            'sandbox_account_number' => 'sandbox_account',
        ],
    );

    app(SettingsService::class)->set('sandbox_mode', true);
    fakeFedexShipEndpoints();

    $package = Package::factory()->for(Shipment::factory()->create(['country' => 'US']))->create();
    $rate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'FEDEX_2_DAY',
        serviceName: 'FedEx 2Day',
        price: 12.75,
        metadata: ['serviceType' => 'FEDEX_2_DAY'],
    );

    $this->adapter->createShipment(ShipRequest::fromPackageAndRate($package, $rate));

    Saloon::assertSent(function ($request): bool {
        return $request instanceof CreateShipment
            && data_get($request->body()->all(), 'accountNumber.value') === 'sandbox_account';
    });
});

it('prepares FedEx rates without keeping account state on the adapter', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    CarrierAccount::query()->delete();

    $carrier = Carrier::firstOrCreate(['name' => 'FedEx']);
    $firstClient = Client::factory()->create();
    $secondClient = Client::factory()->create();

    $firstAccount = CarrierAccount::factory()->fedex()->create([
        'carrier_id' => $carrier->id,
        'credentials' => ['production_account_number' => 'first_account', 'sandbox_account_number' => 'first_account'],
        'secret_credentials' => ['api_key' => 'first_key', 'api_secret' => 'first_secret'],
    ]);
    $secondAccount = CarrierAccount::factory()->fedex()->create([
        'carrier_id' => $carrier->id,
        'credentials' => ['production_account_number' => 'second_account', 'sandbox_account_number' => 'second_account'],
        'secret_credentials' => ['api_key' => 'second_key', 'api_secret' => 'second_secret'],
    ]);

    CarrierAccountScope::factory()->forAccount($firstAccount)->clientScoped($firstClient)->create();
    CarrierAccountScope::factory()->forAccount($secondAccount)->clientScoped($secondClient)->create();

    $this->adapter->getRates(rateRequestForClient($firstClient->id), ['FEDEX_GROUND']);
    $this->adapter->getRates(rateRequestForClient($secondClient->id), ['FEDEX_GROUND']);

    Saloon::assertSent(function ($request): bool {
        return $request instanceof Rates
            && data_get($request->body()->all(), 'accountNumber.value') === 'second_account';
    });

    expect((new ReflectionClass($this->adapter))->hasProperty('currentAccount'))->toBeFalse();
});

it('keeps the client account through FedEx Saturday retry and One Rate follow-up', function (): void {
    $sentAccountNumbers = [];
    $oneRateAccountNumbers = [];

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        function (PendingRequest $pendingRequest) use (&$sentAccountNumbers): MockResponse {
            $body = $pendingRequest->body()->all();
            $sentAccountNumbers[] = data_get($body, 'accountNumber.value');

            return MockResponse::make([
                'errors' => [
                    ['code' => 'SERVICE.PACKAGECOMBINATION.INVALID', 'message' => 'Saturday delivery is not available.'],
                ],
            ], 400);
        },
        function (PendingRequest $pendingRequest) use (&$sentAccountNumbers): MockResponse {
            $body = $pendingRequest->body()->all();
            $sentAccountNumbers[] = data_get($body, 'accountNumber.value');

            return MockResponse::make(['output' => ['rateReplyDetails' => []]]);
        },
        function (PendingRequest $pendingRequest) use (&$sentAccountNumbers, &$oneRateAccountNumbers): MockResponse {
            $body = $pendingRequest->body()->all();
            $sentAccountNumbers[] = data_get($body, 'accountNumber.value');

            if (in_array('FEDEX_ONE_RATE', data_get($body, 'requestedShipment.shipmentSpecialServices.specialServiceTypes', []), true)) {
                $oneRateAccountNumbers[] = data_get($body, 'accountNumber.value');
            }

            return MockResponse::make(['output' => ['rateReplyDetails' => []]]);
        },
    ]);

    CarrierAccount::query()->delete();

    $carrier = Carrier::firstOrCreate(['name' => 'FedEx']);
    $client = Client::factory()->create();

    $globalAccount = CarrierAccount::factory()->fedex()->create([
        'carrier_id' => $carrier->id,
        'credentials' => ['production_account_number' => 'global_account', 'sandbox_account_number' => 'global_account'],
        'secret_credentials' => ['api_key' => 'global_key', 'api_secret' => 'global_secret'],
    ]);
    $clientAccount = CarrierAccount::factory()->fedex()->create([
        'carrier_id' => $carrier->id,
        'credentials' => ['production_account_number' => 'client_account', 'sandbox_account_number' => 'client_account'],
        'secret_credentials' => ['api_key' => 'client_key', 'api_secret' => 'client_secret'],
    ]);

    CarrierAccountScope::factory()->forAccount($globalAccount)->global()->create();
    CarrierAccountScope::factory()->forAccount($clientAccount)->clientScoped($client)->create();

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(
            weight: 5.0,
            length: 12,
            width: 10,
            height: 8,
            carrierPackaging: CarrierPackaging::FedexSmallBox,
        )],
        specialServiceCodes: ['saturday_delivery'],
        clientId: $client->id,
        shipDate: CarbonImmutable::parse('2026-07-03'),
    );

    $this->adapter->getRates($request, ['FIRST_OVERNIGHT']);

    expect($sentAccountNumbers)->toBe(['client_account', 'client_account', 'client_account'])
        ->and($oneRateAccountNumbers)->toBe(['client_account']);
});

it('fetches rates from FedEx API', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make([
            'output' => [
                'rateReplyDetails' => [
                    [
                        'serviceType' => 'FEDEX_GROUND',
                        'serviceName' => 'FedEx Ground',
                        'ratedShipmentDetails' => [
                            ['totalNetCharge' => 12.75],
                        ],
                        'commit' => [
                            'dateDetail' => ['dayOfWeek' => 'FRIDAY'],
                            'transitDays' => 'THREE_DAYS',
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    $rates = $this->adapter->getRates($request, ['FEDEX_GROUND']);

    expect($rates)->toHaveCount(1);

    $rate = $rates->first();
    expect($rate)->toBeInstanceOf(RateResponse::class)
        ->and($rate->carrier)->toBe('FedEx')
        ->and($rate->serviceCode)->toBe('FEDEX_GROUND')
        ->and($rate->serviceName)->toBe('FedEx Ground')
        ->and($rate->price)->toBe(12.75)
        ->and($rate->transitTime)->toBe('THREE_DAYS');

    Saloon::assertSent(Rates::class);
});

// `carrier-aware-deadlines/03`: a rate carries the calendar day it delivers.
it('gives a rate the calendar day of its commit', function (array $dateDetail, ?string $deliveryDate): void {
    $this->travelTo(CarbonImmutable::parse('2026-07-06 10:00:00')); // a Monday

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => [[
            'serviceType' => 'FEDEX_GROUND',
            'serviceName' => 'FedEx Ground',
            'ratedShipmentDetails' => [['totalNetCharge' => 12.75]],
            'commit' => ['dateDetail' => $dateDetail],
        ]]]]),
    ]);

    $rates = $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    ), ['FEDEX_GROUND']);

    expect($rates->sole()->deliveryDate)->toBe($deliveryDate);
})->with([
    'a local date-time' => [['dayFormat' => '2026-07-10T23:59:00', 'dayOfWeek' => 'FRI'], '2026-07-10'],
    'a date' => [['dayFormat' => '2026-07-10'], '2026-07-10'],
    'only a weekday, read as the next one' => [['dayOfWeek' => 'FRIDAY'], '2026-07-10'],
    'nothing' => [[], null],
]);

// FedEx's Rate API refuses any duties payment type but SENDER
// (RATE.PAYMENTTYPE.NOTALLOWED); only the ship request bills the recipient.
it('uses request countries and sends the only duties payment type FedEx rating accepts', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make([
            'output' => [
                'rateReplyDetails' => [],
            ],
        ]),
    ]);

    $request = new RateRequest(
        originPostalCode: 'L4W5K6',
        destinationPostalCode: '99502',
        originCountry: 'CA',
        destinationCountry: 'US',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    $this->adapter->getRates($request, ['FEDEX_GROUND']);

    Saloon::assertSent(function (Rates $request): bool {
        $body = $request->body()->all();

        return ($body['requestedShipment']['shipper']['address']['countryCode'] ?? null) === 'CA'
            && ($body['requestedShipment']['recipient']['address']['countryCode'] ?? null) === 'US'
            && ($body['requestedShipment']['customsClearanceDetail']['dutiesPayment'] ?? null) === ['paymentType' => 'SENDER'];
    });
});

it('filters rates by service codes', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make([
            'output' => [
                'rateReplyDetails' => [
                    [
                        'serviceType' => 'FEDEX_GROUND',
                        'serviceName' => 'FedEx Ground',
                        'ratedShipmentDetails' => [['totalNetCharge' => 12.75]],
                    ],
                    [
                        'serviceType' => 'FEDEX_EXPRESS_SAVER',
                        'serviceName' => 'FedEx Express Saver',
                        'ratedShipmentDetails' => [['totalNetCharge' => 25.00]],
                    ],
                    [
                        'serviceType' => 'PRIORITY_OVERNIGHT',
                        'serviceName' => 'Priority Overnight',
                        'ratedShipmentDetails' => [['totalNetCharge' => 50.00]],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    // Only request FEDEX_GROUND and PRIORITY_OVERNIGHT
    $rates = $this->adapter->getRates($request, ['FEDEX_GROUND', 'PRIORITY_OVERNIGHT']);

    expect($rates)->toHaveCount(2);

    $serviceCodes = $rates->pluck('serviceCode')->toArray();
    expect($serviceCodes)->toContain('FEDEX_GROUND')
        ->and($serviceCodes)->toContain('PRIORITY_OVERNIGHT')
        ->and($serviceCodes)->not->toContain('FEDEX_EXPRESS_SAVER');
});

it('includes smart post info detail for sub-pound smart post rate requests', function (): void {
    $location = Location::factory()->create(['fedex_hub_id' => '5015']);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make([
            'output' => [
                'rateReplyDetails' => [
                    [
                        'serviceType' => 'SMART_POST',
                        'serviceName' => 'FedEx Ground Economy',
                        'ratedShipmentDetails' => [
                            ['totalNetCharge' => 9.25],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 0.75, length: 10, width: 8, height: 6)],
        locationId: $location->id,
    );

    $this->adapter->getRates($request, ['SMART_POST']);

    Saloon::assertSent(function (Rates $request): bool {
        $body = $request->body()->all();

        return ($body['requestedShipment']['shipper']['address']['postalCode'] ?? null) === '98072'
            && ($body['requestedShipment']['recipient']['address']['postalCode'] ?? null) === '90210'
            && ($body['requestedShipment']['pickupType'] ?? null) === 'USE_SCHEDULED_PICKUP'
            && ($body['requestedShipment']['rateRequestType'] ?? null) === ['ACCOUNT']
            && ($body['requestedShipment']['serviceType'] ?? null) === 'SMART_POST'
            && ($body['requestedShipment']['smartPostInfoDetail']['hubId'] ?? null) === '5015'
            && ($body['requestedShipment']['smartPostInfoDetail']['indicia'] ?? null) === 'PRESORTED_STANDARD'
            && ($body['requestedShipment']['smartPostInfoDetail']['ancillaryEndorsement'] ?? null) === 'ADDRESS_CORRECTION'
            && ($body['requestedShipment']['requestedPackageLineItems'][0]['weight']['value'] ?? null) === 0.75
            && ($body['requestedShipment']['requestedPackageLineItems'][0]['dimensions'] ?? null) === ['length' => 10, 'width' => 8, 'height' => 6, 'units' => 'IN']
            && ! isset($body['requestedShipment']['shipDatestamp']);
    });
});

it('includes parcel select smart post info detail for 1lb and up rate requests', function (): void {
    $location = Location::factory()->create(['fedex_hub_id' => '5015']);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make([
            'output' => [
                'rateReplyDetails' => [
                    [
                        'serviceType' => 'SMART_POST',
                        'serviceName' => 'FedEx Ground Economy',
                        'ratedShipmentDetails' => [
                            ['totalNetCharge' => 10.50],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 2.0, length: 12, width: 10, height: 8)],
        locationId: $location->id,
    );

    $this->adapter->getRates($request, ['SMART_POST']);

    Saloon::assertSent(function (Rates $request): bool {
        $body = $request->body()->all();
        $detail = $body['requestedShipment']['smartPostInfoDetail'] ?? [];

        return ($body['requestedShipment']['shipper']['address']['postalCode'] ?? null) === '98072'
            && ($body['requestedShipment']['recipient']['address']['postalCode'] ?? null) === '90210'
            && ($body['requestedShipment']['pickupType'] ?? null) === 'USE_SCHEDULED_PICKUP'
            && ($body['requestedShipment']['rateRequestType'] ?? null) === ['ACCOUNT']
            && ($body['requestedShipment']['serviceType'] ?? null) === 'SMART_POST'
            && ($detail['hubId'] ?? null) === '5015'
            && ($detail['indicia'] ?? null) === 'PARCEL_SELECT'
            && ($body['requestedShipment']['requestedPackageLineItems'][0]['weight']['value'] ?? null) === 2.0
            && ! array_key_exists('ancillaryEndorsement', $detail)
            && ! isset($body['requestedShipment']['shipDatestamp']);
    });
});

it('sends the full destination and explicit residential boolean on rate requests', function (bool $residential): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        destinationCity: 'Beverly Hills',
        destinationStateOrProvince: 'CA',
        residential: $residential,
        packages: [new PackageData(weight: 2.0, length: 10, width: 8, height: 4)],
        destinationStreetAddress: '12345678901234567890123456789012345',
        destinationStreetAddress2: 'Suite 45678901234567890123456789012',
    ), ['FEDEX_GROUND']);

    Saloon::assertSent(function ($request) use ($residential): bool {
        if (! $request instanceof Rates) {
            return false;
        }

        $address = $request->body()->all()['requestedShipment']['recipient']['address'];

        return $address === [
            'streetLines' => ['12345678901234567890123456789012345', 'Suite 45678901234567890123456789012'],
            'city' => 'Beverly Hills',
            'stateOrProvinceCode' => 'CA',
            'postalCode' => '90210',
            'countryCode' => 'US',
            'residential' => $residential,
        ];
    });
})->with([true, false]);

it('sends FedEx its own state code, or none, on international rate requests', function (string $country, string $stored, ?string $expected): void {
    // Verified against production FedEx 2026-09-30: every stored value below
    // except US/CA codes failed the whole rate request with
    // RECIPIENT.ADDRESSSTATEORPROVINCECODE.MAXCHAREXCEEDED.
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '12345',
        destinationCountry: $country,
        destinationCity: 'Somewhere',
        destinationStateOrProvince: $stored,
        packages: [new PackageData(weight: 2.0, length: 10, width: 8, height: 4)],
        destinationStreetAddress: '1 Main St',
    ), ['INTERNATIONAL_PRIORITY']);

    Saloon::assertSent(function ($request) use ($expected): bool {
        if (! $request instanceof Rates) {
            return false;
        }

        $address = $request->body()->all()['requestedShipment']['recipient']['address'];

        return $expected === null
            ? ! array_key_exists('stateOrProvinceCode', $address)
            : ($address['stateOrProvinceCode'] ?? null) === $expected;
    });
})->with([
    'US code' => ['US', 'CA', 'CA'],
    'Canadian code' => ['CA', 'ON', 'ON'],
    'Mexican abbreviation' => ['MX', 'PUE.', 'PU'],
    'Mexico City' => ['MX', 'CDMX', 'DF'],
    'Indian state name' => ['IN', 'MAHARASHTRA', 'MH'],
    'Emirate name' => ['AE', 'DUBAI', 'DU'],
    'Australian state' => ['AU', 'VIC', null],
    'Japanese prefecture' => ['JP', 'TOKYO', null],
    'Indian state FedEx has no code for' => ['IN', 'TELANGANA', null],
]);

it('sends the FedEx state code on an international label request', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => ['shipmentRateDetails' => [['totalNetCharge' => 42.10]]],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '4255551234',
        ),
        toAddress: new AddressData(
            firstName: 'Ana',
            lastName: 'López',
            streetAddress: 'Av Reforma 100',
            city: 'Puebla',
            stateOrProvince: 'PUE.',
            postalCode: '72000',
            country: 'MX',
            phone: '2225551234',
        ),
        packageData: new PackageData(weight: 2.0, length: 10, width: 8, height: 6),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'INTERNATIONAL_PRIORITY',
            serviceName: 'FedEx International Priority',
            price: 42.10,
            metadata: ['serviceType' => 'INTERNATIONAL_PRIORITY'],
        ),
        customsItems: [
            new CustomsItem(description: 'Dictionaries', quantity: 2, unitValue: 25.00, weight: 0.8),
        ],
    );

    expect($this->adapter->createShipment($request)->success)->toBeTrue();

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        $body = $request->body()->all();
        assertMatchesFedexSchema($body, 'CreateShipmentRequest');

        return $body['requestedShipment']['recipients'][0]['address']['stateOrProvinceCode'] === 'PU'
            && $body['requestedShipment']['shipper']['address']['stateOrProvinceCode'] === 'WA';
    });
});

it('sends no FedEx rate request in sandbox mode', function (string $country, array $serviceCodes): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: $country === 'US' ? '90210' : 'M5H 2N2',
        destinationCountry: $country,
        packages: [new PackageData(weight: 2.0, length: 10, width: 8, height: 4)],
    );

    expect($this->adapter->getRates($request, $serviceCodes))->not->toBeEmpty()
        ->and($this->adapter->prepareRateRequest($request, $serviceCodes))->toBeNull();

    Saloon::assertNotSent(Rates::class);
})->with([
    'domestic' => ['US', ['FEDEX_2_DAY']],
    'international' => ['CA', ['FEDEX_INTERNATIONAL_PRIORITY']],
]);

it('quotes Home Delivery to a residence and FedEx Ground to a business in sandbox mode', function (bool $residential, string $expected): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    $rates = $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '30332',
        residential: $residential,
        packages: [new PackageData(weight: 0.7, length: 6, width: 6, height: 6)],
    ), ['FEDEX_GROUND', 'GROUND_HOME_DELIVERY']);

    expect($rates)->toHaveCount(1)
        ->and($rates->first()->serviceCode)->toBe($expected)
        ->and($rates->first()->metadata['serviceType'])->toBe($expected);
})->with([
    'residence' => [true, 'GROUND_HOME_DELIVERY'],
    'business' => [false, 'FEDEX_GROUND'],
]);

it('cancels a FedEx shipment', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CancelShipment::class => MockResponse::make([
            'output' => ['cancelledShipment' => true],
        ], 200),
    ]);

    $shipment = Shipment::factory()->create();
    $package = Package::factory()->shipped()->for($shipment)->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'),
        'tracking_number' => '794644790138',
    ]);

    config(['services.fedex.account_number' => 'test_account']);

    $response = $this->adapter->cancelShipment('794644790138', $package);

    expect($response->success)->toBeTrue()
        ->and($response->message)->toBe('FedEx voided the label.');

    Saloon::assertSent(CancelShipment::class);
});

it('does not read a FedEx reply that cancelled nothing as a void', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CancelShipment::class => MockResponse::make([
            'output' => [
                'cancelledShipment' => false,
                'cancelledHistory' => false,
                'alerts' => [['code' => 'SHIPMENT.CANCEL.NOTALLOWED', 'message' => 'Shipment already tendered']],
            ],
        ], 200),
    ]);

    $package = Package::factory()->shipped()->for(Shipment::factory())->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'), 'tracking_number' => '794644790138',
    ]);
    config(['services.fedex.account_number' => 'test_account']);

    $response = $this->adapter->cancelShipment('794644790138', $package);

    expect($response->success)->toBeFalse()
        ->and($response->message)->toContain('Shipment already tendered');
});

it('does not read a FedEx 2xx it cannot read as a void', function (MockResponse $reply): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CancelShipment::class => $reply,
    ]);

    $package = Package::factory()->shipped()->for(Shipment::factory())->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'), 'tracking_number' => '794644790138',
    ]);
    config(['services.fedex.account_number' => 'test_account']);

    $response = $this->adapter->cancelShipment('794644790138', $package);

    expect($response->success)->toBeFalse()
        ->and($response->message)->toContain('could not be read');
})->with([
    'empty body' => fn (): MockResponse => MockResponse::make([], 200),
    'no cancelledShipment' => fn (): MockResponse => MockResponse::make(['output' => ['transactionId' => 'abc']], 200),
    'not JSON' => fn (): MockResponse => MockResponse::make('<html>gateway</html>', 200),
    'JSON that is not an object' => fn (): MockResponse => MockResponse::make('true', 200),
]);

it('returns failure when FedEx cancel errors', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CancelShipment::class => MockResponse::make([
            'errors' => [['message' => 'Tracking number not found']],
        ], 404),
    ]);

    $shipment = Shipment::factory()->create();
    $package = Package::factory()->shipped()->for($shipment)->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'),
        'tracking_number' => '000000000000',
    ]);

    config(['services.fedex.account_number' => 'test_account']);

    $response = $this->adapter->cancelShipment('000000000000', $package);

    expect($response->success)->toBeFalse()
        ->and($response->message)->toContain('404');
});

it('returns empty collection when API returns no rates', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    $rates = $this->adapter->getRates($request, ['FEDEX_GROUND']);

    expect($rates)->toHaveCount(0);
});

/**
 * FedEx's reply to a label request from a Location with no phone number.
 *
 * @return array<string, mixed>
 */
function fedexNullShipperPhoneReply(string $object = 'shipShipmentInputVO'): array
{
    return ['errors' => [[
        'code' => 'INVALID.INPUT.EXCEPTION',
        'message' => "Validation failed for object='{$object}'. Error count: 1",
        'parameterList' => [[
            'key' => "NotNull.{$object}.requestedShipment.shipper.contact.phoneNumber",
            'value' => 'phoneNumber cannot be null',
        ]],
    ]]];
}

it('says which field FedEx rejected when a label purchase fails', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make(fedexNullShipperPhoneReply(), 422),
    ]);

    $response = $this->adapter->createShipment(new ShipRequest(
        fromAddress: new AddressData(firstName: 'Shipping', lastName: 'Center', streetAddress: '123 Warehouse St', city: 'Seattle', stateOrProvince: 'WA', postalCode: '98072'),
        toAddress: new AddressData(firstName: 'Jane', lastName: 'Doe', streetAddress: '1 Main St', city: 'Beverly Hills', stateOrProvince: 'CA', postalCode: '90210'),
        packageData: new PackageData(weight: 2.0, length: 10, width: 8, height: 6),
        selectedRate: new RateResponse(carrier: 'FedEx', serviceCode: 'FEDEX_GROUND', serviceName: 'FedEx Ground', price: 9.50, metadata: ['serviceType' => 'FEDEX_GROUND']),
    ));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toBe('The ship-from location has no phone number. Add one under Locations.');
});

it('throws the field FedEx rejected when a rate request fails', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(fedexNullShipperPhoneReply('rateRequestInputVO'), 422),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    expect(fn () => $this->adapter->getRates($request, ['FEDEX_GROUND']))->toThrow(
        CarrierRateFetchException::class,
        'FedEx could not rate this package: The ship-from location has no phone number. Add one under Locations.',
    );
});

it('stands in for international rates the FedEx sandbox cannot quote', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: 'M5H 2N2',
        destinationCountry: 'CA',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
        shipDate: CarbonImmutable::parse('2026-03-02'),
    );

    $rates = $this->adapter->getRates($request, ['FEDEX_INTERNATIONAL_PRIORITY', 'INTERNATIONAL_ECONOMY']);

    expect($rates->pluck('serviceCode')->all())
        ->toBe(['INTERNATIONAL_ECONOMY', 'FEDEX_INTERNATIONAL_PRIORITY']);

    $priority = $rates->firstWhere('serviceCode', 'FEDEX_INTERNATIONAL_PRIORITY');
    expect($priority->carrier)->toBe('FedEx')
        ->and($priority->price)->toBeGreaterThan(0.0)
        // createShipment reads the service type off the metadata, so a stubbed
        // rate has to carry it exactly as a quoted one does.
        ->and($priority->metadata['serviceType'])->toBe('FEDEX_INTERNATIONAL_PRIORITY')
        ->and($priority->metadata['isSandboxStub'])->toBeTrue()
        ->and($priority->deliveryDate)->toBe('2026-03-05');

    // The sandbox rate API is never asked: it would answer domestic services.
    Saloon::assertNotSent(Rates::class);
});

it('prices a sandbox international rate the same way every time it is quoted', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: 'M5H 2N2',
        destinationCountry: 'CA',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    $first = $this->adapter->getRates($request, ['FEDEX_INTERNATIONAL_PRIORITY']);
    $second = $this->adapter->getRates($request, ['FEDEX_INTERNATIONAL_PRIORITY']);

    expect($second->first()->price)->toBe($first->first()->price);
});

it('names a sandbox international rate the way the service catalog does', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    CarrierService::create([
        'carrier_id' => Carrier::where('name', 'FedEx')->value('id'),
        'service_code' => 'FEDEX_INTERNATIONAL_PRIORITY',
        'name' => 'FedEx International Priority®',
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: 'M5H 2N2',
        destinationCountry: 'CA',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    $rates = $this->adapter->getRates($request, ['FEDEX_INTERNATIONAL_PRIORITY']);

    expect($rates->first()->serviceName)->toBe('FedEx International Priority®');
});

it('quotes nothing in sandbox when no requested service ships internationally', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: 'M5H 2N2',
        destinationCountry: 'CA',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    expect($this->adapter->getRates($request, ['FEDEX_GROUND']))->toBeEmpty();
});

it('stands in for domestic rates in sandbox mode', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    // Woodinville to Mountain View, a residence, 2.5 lb in a 10 × 8 × 6 box:
    // the sandbox engine quoted Home Delivery at $25.93 and 2Day at $65.60
    // for this parcel on 2026-12-13, and dated both Wednesday 2026-12-16.
    $rates = $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '94043',
        residential: true,
        packages: [new PackageData(weight: 2.5, length: 10, width: 8, height: 6)],
        shipDate: CarbonImmutable::parse('2026-12-13'),
    ), []);

    expect($rates->pluck('serviceCode')->all())->toBe([
        'GROUND_HOME_DELIVERY',
        'FEDEX_EXPRESS_SAVER',
        'FEDEX_2_DAY',
        'FEDEX_2_DAY_AM',
        'STANDARD_OVERNIGHT',
        'PRIORITY_OVERNIGHT',
        'FIRST_OVERNIGHT',
    ]);

    $homeDelivery = $rates->firstWhere('serviceCode', 'GROUND_HOME_DELIVERY');
    $twoDay = $rates->firstWhere('serviceCode', 'FEDEX_2_DAY');

    expect($homeDelivery->price)->toEqualWithDelta(25.93, 2.5)
        ->and($homeDelivery->metadata)->toMatchArray([
            'serviceType' => 'GROUND_HOME_DELIVERY',
            'packagingType' => 'YOUR_PACKAGING',
            'isSandboxStub' => true,
        ])
        ->and($twoDay->price)->toEqualWithDelta(65.60, 2.5)
        // A Sunday ship date counts from Monday, as FedEx's commit dates do.
        ->and($homeDelivery->deliveryDate)->toBe('2026-12-16')
        ->and($twoDay->deliveryDate)->toBe('2026-12-16')
        ->and($rates->firstWhere('serviceCode', 'PRIORITY_OVERNIGHT')->deliveryDate)->toBe('2026-12-15');
});

it('prices and dates a sandbox ground rate by distance', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    $quote = fn (string $postalCode) => $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: $postalCode,
        residential: false,
        packages: [new PackageData(weight: 2.5, length: 10, width: 8, height: 6)],
        shipDate: CarbonImmutable::parse('2026-12-14'),
    ), ['FEDEX_GROUND'])->first();

    $near = $quote('94043');
    $far = $quote('10118');

    // The sandbox engine quoted FedEx Ground to a New York business at $26.30,
    // five business days out.
    expect($far->price)->toEqualWithDelta(26.30, 1.0)
        ->and($far->price)->toBeGreaterThan($near->price)
        ->and($near->deliveryDate)->toBe('2026-12-16')
        ->and($far->deliveryDate)->toBe('2026-12-21');
});

it('prices a sandbox rate by billable weight', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    $quote = fn (float $weight, array $box) => $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '94043',
        packages: [new PackageData($weight, ...$box)],
    ), ['FEDEX_2_DAY'])->first()->price;

    $small = $quote(1.0, [6, 4, 2]);
    $heavy = $quote(20.0, [6, 4, 2]);
    // 18 × 14 × 12 in weighs 22 lb dimensionally, more than its 20 lb.
    $bulky = $quote(20.0, [18, 14, 12]);

    expect($heavy)->toBeGreaterThan($small)
        ->and($bulky)->toBeGreaterThan($heavy);
});

it('quotes no ground service in FedEx packaging in sandbox mode', function (): void {
    app(SettingsService::class)->set('sandbox_mode', true);

    $rates = $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 2.0, length: 12, width: 10, height: 8, carrierPackaging: CarrierPackaging::FedexPak)],
    ), ['FEDEX_EXPRESS_SAVER', 'FEDEX_GROUND', 'GROUND_HOME_DELIVERY']);

    expect($rates->pluck('serviceCode')->all())->toBe(['FEDEX_EXPRESS_SAVER'])
        // The label declares the packaging the rate was quoted in.
        ->and($rates->first()->metadata['packagingType'])->toBe('FEDEX_PAK')
        ->and($rates->first()->packagingRequirement->isShipperPackaging())->toBeFalse();
});

it('asks FedEx for international rates outside sandbox mode', function (): void {
    app(SettingsService::class)->set('sandbox_mode', false);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: 'M5H 2N2',
        destinationCountry: 'CA',
        packages: [new PackageData(weight: 5.0, length: 12, width: 10, height: 8)],
    );

    $this->adapter->getRates($request, ['FEDEX_INTERNATIONAL_PRIORITY']);

    Saloon::assertSent(Rates::class);
});

it('records a sandbox stand-in rate\'s price as the label cost', function (bool $stub, float $expectedCost): void {
    fakeFedexShipEndpoints();

    $package = Package::factory()->for(Shipment::factory()->create(['country' => 'US']))->create();
    $rate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'FEDEX_2_DAY',
        serviceName: 'FedEx 2Day',
        price: 9.99,
        metadata: ['serviceType' => 'FEDEX_2_DAY', ...($stub ? ['isSandboxStub' => true] : [])],
    );

    // The faked label charges $12.75.
    expect($this->adapter->createShipment(ShipRequest::fromPackageAndRate($package, $rate))->cost)->toBe($expectedCost);
})->with([
    'stand-in rate' => [true, 9.99],
    'quoted rate' => [false, 12.75],
]);

it('creates shipment and sends the resolved residential classification', function (?bool $classification, bool $expectedResidential): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => [
                                'shipmentRateDetails' => [
                                    ['totalNetCharge' => 12.75],
                                ],
                            ],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [
                                    ['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $fromAddress = new AddressData(
        firstName: 'Shipping',
        lastName: 'Center',
        streetAddress: '123 Warehouse St',
        city: 'Seattle',
        stateOrProvince: 'WA',
        postalCode: '98072',
        company: 'Test Company',
        phone: '555-123-4567',
    );

    $toAddress = new AddressData(
        firstName: 'John',
        lastName: 'Doe',
        streetAddress: '12345678901234567890123456789012345',
        city: 'Los Angeles',
        stateOrProvince: 'CA',
        postalCode: '90210',
        phone: '555-987-6543',
        residential: $classification,
    );

    $packageData = new PackageData(weight: 5.0, length: 12, width: 10, height: 8);

    $selectedRate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'FEDEX_GROUND',
        serviceName: 'FedEx Ground',
        price: 12.75,
        metadata: [
            'serviceType' => 'FEDEX_GROUND',
        ],
    );

    $request = new ShipRequest(
        fromAddress: $fromAddress,
        toAddress: $toAddress,
        packageData: $packageData,
        selectedRate: $selectedRate,
    );

    $response = $this->adapter->createShipment($request);

    expect($response->success)->toBeTrue()
        ->and($response->trackingNumber)->toBe('794644790138')
        ->and($response->cost)->toBe(12.75)
        ->and($response->carrier)->toBe('FedEx')
        ->and($response->service)->toBe('FedEx Ground')
        ->and($response->labelData)->toBe('JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh');

    Saloon::assertSent(function ($request) use ($expectedResidential): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        $body = $request->body()->all();

        assertMatchesFedexSchema($body, 'CreateShipmentRequest');

        return ($body['requestedShipment']['serviceType'] ?? null) === 'FEDEX_GROUND'
            && ($body['requestedShipment']['packagingType'] ?? null) === 'YOUR_PACKAGING'
            && ! isset($body['requestedShipment']['customsClearanceDetail'])
            && ! isset($body['requestedShipment']['smartPostInfoDetail'])
            && ! isset($body['requestedShipment']['shipmentSpecialServices'])
            && $body['requestedShipment']['recipients'][0]['address']['streetLines'] === ['12345678901234567890123456789012345']
            && ($body['requestedShipment']['recipients'][0]['address']['residential'] ?? null) === $expectedResidential
            && ! array_key_exists('residential', $body['requestedShipment']['shipper']['address']);
    });
})->with([
    'validated or imported residential' => [true, true],
    'validated or imported commercial' => [false, false],
    'unknown falls back to residential' => [null, true],
]);

it('bills FedEx customs duties to the recipient and transportation to the sender account', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => [
                                'shipmentRateDetails' => [
                                    ['totalNetCharge' => 12.75],
                                ],
                            ],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [
                                    ['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $fromAddress = new AddressData(
        firstName: 'Shipping',
        lastName: 'Center',
        streetAddress: '5985 EXPLORER DR',
        city: 'Mississauga',
        stateOrProvince: 'ON',
        postalCode: 'L4W5K6',
        country: 'CA',
        company: 'RTC',
        phone: '9052125456',
    );

    $toAddress = new AddressData(
        firstName: 'John',
        lastName: 'Doe',
        streetAddress: '1 MARKET ST',
        city: 'Lancaster',
        stateOrProvince: 'PA',
        postalCode: '17601',
        country: 'US',
        phone: '555-987-6543',
    );

    $packageData = new PackageData(weight: 5.0, length: 12, width: 10, height: 8);

    $selectedRate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'FEDEX_INTERNATIONAL_PRIORITY',
        serviceName: 'FedEx International Priority',
        price: 12.75,
        metadata: [
            'serviceType' => 'FEDEX_INTERNATIONAL_PRIORITY',
        ],
    );

    $request = new ShipRequest(
        fromAddress: $fromAddress,
        toAddress: $toAddress,
        packageData: $packageData,
        selectedRate: $selectedRate,
        customsItems: [
            new CustomsItem(
                description: 'Dictionaries',
                quantity: 1,
                unitValue: 15,
                weight: 5,
                countryOfOrigin: 'CA',
            ),
        ],
    );

    $this->adapter->createShipment($request);

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $body = $request->body()->all();

        expect(data_get($body, 'requestedShipment.customsClearanceDetail.dutiesPayment'))->toBe(['paymentType' => 'RECIPIENT'])
            ->and(data_get($body, 'requestedShipment.customsClearanceDetail.commercialInvoice'))->toBe([
                'shipmentPurpose' => 'SOLD',
                'termsOfSale' => 'DDU',
            ])
            ->and(data_get($body, 'requestedShipment.shippingChargesPayment'))->toBe([
                'paymentType' => 'SENDER',
                'payor' => ['responsibleParty' => ['accountNumber' => ['value' => 'test_account']]],
            ]);

        return true;
    });
});

it('includes smart post info detail in create shipment requests for smart post service', function (): void {
    $location = Location::factory()->create(['fedex_hub_id' => '5983']);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => [
                                'shipmentRateDetails' => [
                                    ['totalNetCharge' => 10.50],
                                ],
                            ],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [
                                    ['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $fromAddress = new AddressData(
        firstName: 'Shipping',
        lastName: 'Center',
        streetAddress: '123 Warehouse St',
        city: 'Seattle',
        stateOrProvince: 'WA',
        postalCode: '98072',
        company: 'Test Company',
        phone: '555-123-4567',
    );

    $toAddress = new AddressData(
        firstName: 'John',
        lastName: 'Doe',
        streetAddress: '456 Main St',
        city: 'Los Angeles',
        stateOrProvince: 'CA',
        postalCode: '90210',
        phone: '555-987-6543',
    );

    $packageData = new PackageData(weight: 1.8, length: 12, width: 10, height: 8);

    $selectedRate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'SMART_POST',
        serviceName: 'FedEx Ground Economy',
        price: 10.50,
        metadata: [
            'serviceType' => 'SMART_POST',
        ],
    );

    $request = new ShipRequest(
        fromAddress: $fromAddress,
        toAddress: $toAddress,
        packageData: $packageData,
        selectedRate: $selectedRate,
        locationId: $location->id,
    );

    $this->adapter->createShipment($request);

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $body = $request->body()->all();
        $detail = $body['requestedShipment']['smartPostInfoDetail'] ?? [];

        return ($body['accountNumber']['value'] ?? null) === 'test_account'
            && ($body['labelResponseOptions'] ?? null) === 'LABEL'
            && ($body['requestedShipment']['shipper']['contact']['personName'] ?? null) === 'Shipping Center'
            && ($body['requestedShipment']['shipper']['address']['postalCode'] ?? null) === '98072'
            && ($body['requestedShipment']['recipients'][0]['contact']['personName'] ?? null) === 'John Doe'
            && ($body['requestedShipment']['recipients'][0]['address']['postalCode'] ?? null) === '90210'
            && ($body['requestedShipment']['serviceType'] ?? null) === 'SMART_POST'
            && ($body['requestedShipment']['pickupType'] ?? null) === 'USE_SCHEDULED_PICKUP'
            && ($body['requestedShipment']['labelSpecification']['imageType'] ?? null) === 'PDF'
            && ($body['requestedShipment']['requestedPackageLineItems'][0]['weight']['value'] ?? null) === 1.8
            && ($detail['hubId'] ?? null) === '5983'
            && ($detail['indicia'] ?? null) === 'PARCEL_SELECT'
            && ! array_key_exists('ancillaryEndorsement', $detail);
    });
});

it('returns failure response when shipment creation fails', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [],
            ],
        ]),
    ]);

    $fromAddress = new AddressData(
        firstName: 'Shipping',
        lastName: 'Center',
        streetAddress: '123 Warehouse St',
        city: 'Seattle',
        stateOrProvince: 'WA',
        postalCode: '98072',
    );

    $toAddress = new AddressData(
        firstName: 'John',
        lastName: 'Doe',
        streetAddress: '456 Main St',
        city: 'Los Angeles',
        stateOrProvince: 'CA',
        postalCode: '90210',
    );

    $packageData = new PackageData(weight: 5.0, length: 12, width: 10, height: 8);

    $selectedRate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'FEDEX_GROUND',
        serviceName: 'FedEx Ground',
        price: 12.75,
        metadata: ['serviceType' => 'FEDEX_GROUND'],
    );

    $request = new ShipRequest(
        fromAddress: $fromAddress,
        toAddress: $toAddress,
        packageData: $packageData,
        selectedRate: $selectedRate,
    );

    $response = $this->adapter->createShipment($request);

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toBe('FedEx answered, but the label could not be read. Check FedEx for a label before trying again.');
});

it('maps a FedEx tracking response into normalized tracking data', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        TrackShipment::class => MockResponse::make([
            'output' => [
                'completeTrackResults' => [
                    [
                        'trackResults' => [
                            [
                                'latestStatusDetail' => [
                                    'code' => 'IT',
                                    'description' => 'In transit',
                                ],
                                'estimatedDeliveryTimeWindow' => [
                                    'window' => [
                                        'ends' => '2026-04-10T18:00:00Z',
                                    ],
                                ],
                                'scanEvents' => [
                                    [
                                        'date' => '2026-04-08T12:00:00Z',
                                        'eventDescription' => 'Departed FedEx hub',
                                        'derivedStatusCode' => 'IT',
                                        'derivedStatus' => 'IN_TRANSIT',
                                        'scanLocation' => [
                                            'city' => 'Memphis',
                                            'stateOrProvinceCode' => 'TN',
                                            'countryCode' => 'US',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $package = Package::factory()->fedex()->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'),
        'tracking_number' => '794644790138',
    ]);

    $response = $this->adapter->trackShipment($package);

    expect($response->success)->toBeTrue()
        ->and($response->status)->toBe(TrackingStatus::InTransit)
        ->and($response->statusLabel)->toBe('In transit')
        ->and($response->estimatedDeliveryAt?->toIso8601String())->toBe('2026-04-10T18:00:00+00:00')
        ->and($response->events)->toHaveCount(1)
        ->and($response->events[0]->description)->toBe('Departed FedEx hub')
        ->and($response->events[0]->location)->toBe('Memphis, TN, US');
});

it('defers to the FedEx summary delivery timestamp when the delivered scan event has no timestamp', function (): void {
    // Aligns FedEx with the bug #1 fix: a delivered scan event (statusCode DL)
    // that carries no parseable timestamp must not short-circuit deliveredAt to
    // null — the shared resolveDeliveredAt template falls through to the summary
    // fallback (latestStatusDetail + dateAndTimes).
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        TrackShipment::class => MockResponse::make([
            'output' => [
                'completeTrackResults' => [
                    [
                        'trackResults' => [
                            [
                                'latestStatusDetail' => [
                                    'code' => 'DL',
                                    'description' => 'Delivered',
                                ],
                                'dateAndTimes' => [
                                    ['type' => 'ACTUAL_PICKUP', 'dateTime' => '2026-04-11T09:00:00Z'],
                                    ['type' => 'ACTUAL_DELIVERY', 'dateTime' => '2026-04-14T13:45:00Z'],
                                ],
                                // Delivered scan event, but no date -> null timestamp.
                                'scanEvents' => [
                                    [
                                        'eventDescription' => 'Delivered',
                                        'derivedStatusCode' => 'DL',
                                        'derivedStatus' => 'DELIVERED',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $package = Package::factory()->fedex()->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'),
        'tracking_number' => '794644790139',
    ]);

    $response = $this->adapter->trackShipment($package);

    expect($response->status)->toBe(TrackingStatus::Delivered)
        ->and($response->deliveredAt?->format('Y-m-d H:i:s'))->toBe('2026-04-14 13:45:00');
});

it('maps FedEx delivery exceptions and returns into tracking statuses', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        TrackShipment::class => MockResponse::make([
            'output' => [
                'completeTrackResults' => [
                    [
                        'trackResults' => [
                            [
                                'latestStatusDetail' => [
                                    'code' => 'SE',
                                    'description' => 'Shipment exception',
                                ],
                                'scanEvents' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $package = Package::factory()->fedex()->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'),
        'tracking_number' => '794644790138',
    ]);

    $response = $this->adapter->trackShipment($package);

    expect($response->status)->toBe(TrackingStatus::Exception);
});

it('maps FedEx ready for pickup statuses away from pre-transit', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        TrackShipment::class => MockResponse::make([
            'output' => [
                'completeTrackResults' => [
                    [
                        'trackResults' => [
                            [
                                'latestStatusDetail' => [
                                    'code' => 'HL',
                                    'description' => 'Ready for pickup',
                                ],
                                'scanEvents' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $package = Package::factory()->fedex()->create([
        'carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'),
        'tracking_number' => '794644790138',
    ]);

    $response = $this->adapter->trackShipment($package);

    expect($response->status)->toBe(TrackingStatus::Exception);
});

it('reads FedEx delivery-stage statuses that are not a delivery', function (string $code, string $description, TrackingStatus $expected): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        TrackShipment::class => MockResponse::make(['output' => ['completeTrackResults' => [['trackResults' => [[
            'latestStatusDetail' => ['code' => $code, 'description' => $description],
            'dateAndTimes' => [['type' => 'ACTUAL_PICKUP', 'dateTime' => '2026-04-08T09:00:00Z']],
            'scanEvents' => [],
        ]]]]]]),
    ]);

    $package = Package::factory()->fedex()->create(['carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'), 'tracking_number' => '794644790138']);
    $response = $this->adapter->trackShipment($package);

    expect($response->status)->toBe($expected)
        ->and($response->deliveredAt)->toBeNull()
        ->and($response->estimatedDeliveryAt)->toBeNull();
})->with([
    'out for delivery' => ['OD', 'On FedEx vehicle for delivery', TrackingStatus::OutForDelivery],
    'delivery exception' => ['DE', 'Delivery exception', TrackingStatus::Exception],
    'unknown code, out for delivery text' => ['ZZ', 'On FedEx vehicle for delivery', TrackingStatus::OutForDelivery],
    'unknown code, delivery exception text' => ['ZZ', 'Delivery exception', TrackingStatus::Exception],
    'unknown code, undelivered text' => ['ZZ', 'Undelivered', TrackingStatus::PreTransit],
]);

it('reads a FedEx estimated delivery date by its type, not its position', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        TrackShipment::class => MockResponse::make(['output' => ['completeTrackResults' => [['trackResults' => [[
            'latestStatusDetail' => ['code' => 'IT', 'description' => 'In transit'],
            'dateAndTimes' => [
                ['type' => 'ACTUAL_PICKUP', 'dateTime' => '2026-04-08T09:00:00Z'],
                ['type' => 'ESTIMATED_DELIVERY', 'dateTime' => '2026-04-11T20:00:00Z'],
            ],
            'scanEvents' => [],
        ]]]]]]),
    ]);

    $package = Package::factory()->fedex()->create(['carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'), 'tracking_number' => '794644790138']);
    $response = $this->adapter->trackShipment($package);

    expect($response->estimatedDeliveryAt?->toIso8601String())->toBe('2026-04-11T20:00:00+00:00');
});

it('returns a plain failure message when FedEx tracking API errors', function (?string $brokerUrl): void {
    config(['services.oauth.broker_url' => $brokerUrl]);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        TrackShipment::class => MockResponse::make([
            'errors' => [
                ['code' => 'TRACKING.TRACKINGNUMBER.NOTFOUND', 'message' => 'Raw carrier tracking error'],
            ],
        ], 404),
    ]);

    $package = Package::factory()->fedex()->create(['carrier' => 'FedEx', 'carrier_account_id' => CarrierAccount::query()->value('id'), 'tracking_number' => '794644790138']);
    $response = $this->adapter->trackShipment($package);

    expect($response->success)->toBeFalse()
        ->and($response->message)->toBe('FedEx could not return tracking right now. Try again in a moment.');
})->with(['direct' => [null], 'broker' => ['https://broker.example.test']]);

it('maps package-level special services and declared value into the ship request', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [
                                    ['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '555-123-4567',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: '456 Main St',
            city: 'Los Angeles',
            stateOrProvince: 'CA',
            postalCode: '90210',
            phone: '555-987-6543',
        ),
        packageData: new PackageData(weight: 5.0, length: 12, width: 10, height: 8),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'FEDEX_GROUND',
            serviceName: 'FedEx Ground',
            price: 12.75,
            metadata: ['serviceType' => 'FEDEX_GROUND'],
        ),
        specialServiceCodes: ['adult_signature_required', 'alcohol', 'declared_value'],
        specialServiceConfig: ['declared_value' => ['amount' => 250.00, 'currency' => 'USD']],
    );

    $response = $this->adapter->createShipment($request);

    expect($response->success)->toBeTrue()
        ->and($response->appliedServices)->toBe(['adult_signature_required', 'alcohol', 'declared_value']);

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $lineItem = $request->body()->all()['requestedShipment']['requestedPackageLineItems'][0] ?? [];
        $special = $lineItem['packageSpecialServices'] ?? [];

        return ($special['specialServiceTypes'] ?? null) === ['SIGNATURE_OPTION', 'ALCOHOL']
            && ($special['signatureOptionType'] ?? null) === 'ADULT'
            && ($special['alcoholDetail']['alcoholRecipientType'] ?? null) === 'CONSUMER'
            && ($lineItem['declaredValue'] ?? null) === ['amount' => 250.00, 'currency' => 'USD'];
    });
});

it('omits battery fields from ground ship requests', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [
                                    ['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '555-123-4567',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: '456 Main St',
            city: 'Los Angeles',
            stateOrProvince: 'CA',
            postalCode: '90210',
            phone: '555-987-6543',
        ),
        packageData: new PackageData(weight: 5.0, length: 12, width: 10, height: 8),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'FEDEX_GROUND',
            serviceName: 'FedEx Ground',
            price: 12.75,
            metadata: ['serviceType' => 'FEDEX_GROUND'],
        ),
        specialServiceCodes: ['lithium_battery_in_equipment'],
    );

    $response = $this->adapter->createShipment($request);

    // Ground network: battery declaration is an Express/IATA construct —
    // ground ships clean (package marks only, no API fields)
    expect($response->success)->toBeTrue()
        ->and($response->appliedServices)->toBe([]);

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $lineItem = $request->body()->all()['requestedShipment']['requestedPackageLineItems'][0] ?? [];

        return ! array_key_exists('packageSpecialServices', $lineItem);
    });
});

it('maps battery details into express ship requests', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [
                                    ['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '555-123-4567',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: '456 Main St',
            city: 'Los Angeles',
            stateOrProvince: 'CA',
            postalCode: '90210',
            phone: '555-987-6543',
        ),
        packageData: new PackageData(weight: 5.0, length: 12, width: 10, height: 8),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'PRIORITY_OVERNIGHT',
            serviceName: 'FedEx Priority Overnight',
            price: 42.10,
            metadata: ['serviceType' => 'PRIORITY_OVERNIGHT'],
        ),
        specialServiceCodes: ['lithium_battery_in_equipment'],
    );

    $response = $this->adapter->createShipment($request);

    expect($response->success)->toBeTrue()
        ->and($response->appliedServices)->toBe(['lithium_battery_in_equipment']);

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $special = $request->body()->all()['requestedShipment']['requestedPackageLineItems'][0]['packageSpecialServices'] ?? [];

        // Exact combination the production availability API enumerates (UN3481, PI967)
        return ($special['specialServiceTypes'] ?? null) === ['BATTERY']
            && ($special['batteryDetails'][0]['batteryPackingType'] ?? null) === 'CONTAINED_IN_EQUIPMENT'
            && ($special['batteryDetails'][0]['batteryMaterialType'] ?? null) === 'LITHIUM_ION';
    });
});

it('prints the client-selected reference on the label', function (LabelReferenceSource $source, callable $expected): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => ['shipmentRateDetails' => [['totalNetCharge' => 12.75]]],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $client = Client::factory()->create(['label_reference_source' => $source]);
    $shipment = Shipment::factory()->create([
        'client_id' => $client->id,
        'shipment_reference' => 'ORD-10042',
        'country' => 'US',
    ]);
    $package = Package::factory()->for($shipment)->create();

    $rate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'FEDEX_2_DAY',
        serviceName: 'FedEx 2Day',
        price: 12.75,
        metadata: ['serviceType' => 'FEDEX_2_DAY'],
    );

    expect($this->adapter->createShipment(ShipRequest::fromPackageAndRate($package, $rate))->success)->toBeTrue();

    Saloon::assertSent(function ($request) use ($package, $expected): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $lineItem = $request->body()->all()['requestedShipment']['requestedPackageLineItems'][0];

        return ($lineItem['customerReferences'] ?? null) === $expected($package);
    });
})->with([
    'shipment reference' => [
        LabelReferenceSource::ShipmentReference,
        fn (Package $package): array => [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => 'ORD-10042']],
    ],
    'package id' => [
        LabelReferenceSource::PackageId,
        fn (Package $package): array => [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => (string) $package->id]],
    ],
    'none' => [
        LabelReferenceSource::None,
        fn (Package $package): ?array => null,
    ],
]);

it('sends a recipient phone number stored before its area code was recognized', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => ['shipmentRateDetails' => [['totalNetCharge' => 12.75]]],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $shipment = Shipment::factory()->create([
        'country' => 'US',
        'phone' => '370-579-7375',
    ]);

    // Imported while libphonenumber rejected the 370 area code, so the row kept
    // the phone number the customer gave and nothing normalized. Written past the
    // model's saving hook, which would re-parse it now.
    Shipment::whereKey($shipment->id)->update(['phone_e164' => null]);

    $package = Package::factory()->for($shipment->refresh())->create();

    $rate = new RateResponse(
        carrier: 'FedEx',
        serviceCode: 'FEDEX_2_DAY',
        serviceName: 'FedEx 2Day',
        price: 12.75,
        metadata: ['serviceType' => 'FEDEX_2_DAY'],
    );

    $response = $this->adapter->createShipment(ShipRequest::fromPackageAndRate($package, $rate));

    expect($response->success)->toBeTrue();

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $contact = $request->body()->all()['requestedShipment']['recipients'][0]['contact'] ?? [];

        return ($contact['phoneNumber'] ?? null) === '3705797375';
    });
});

it('uses the shipper phone when the recipient has no usable phone number', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => ['shipmentRateDetails' => [['totalNetCharge' => 12.75]]],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '4255551234',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: '456 Customer Ave',
            city: 'Austin',
            stateOrProvince: 'TX',
            postalCode: '78701',
        ),
        packageData: new PackageData(weight: 0.95, length: 4, width: 6, height: 6),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'FEDEX_2_DAY',
            serviceName: 'FedEx 2Day',
            price: 12.75,
            metadata: ['serviceType' => 'FEDEX_2_DAY'],
        ),
    );

    expect($this->adapter->createShipment($request)->success)->toBeTrue();

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $contact = $request->body()->all()['requestedShipment']['recipients'][0]['contact'] ?? [];

        return ($contact['phoneNumber'] ?? null) === '4255551234';
    });
});

it('does not stand in the shipper phone when the recipient clears customs', function (array $destination): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => ['shipmentRateDetails' => [['totalNetCharge' => 12.75]]],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '4255551234',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: '456 Customer Ave',
            city: $destination['city'],
            stateOrProvince: $destination['stateOrProvince'],
            postalCode: $destination['postalCode'],
            country: $destination['country'],
        ),
        packageData: new PackageData(weight: 0.95, length: 4, width: 6, height: 6),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'FEDEX_2_DAY',
            serviceName: 'FedEx 2Day',
            price: 12.75,
            metadata: ['serviceType' => 'FEDEX_2_DAY'],
        ),
        customsItems: [
            new CustomsItem(description: 'Dictionaries', quantity: 2, unitValue: 25.235, weight: 0.4),
        ],
    );

    expect($this->adapter->createShipment($request)->success)->toBeTrue();

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $contact = $request->body()->all()['requestedShipment']['recipients'][0]['contact'] ?? [];

        return ! array_key_exists('phoneNumber', $contact);
    });
})->with([
    'us territory' => [['city' => 'San Lorenzo', 'stateOrProvince' => 'PR', 'postalCode' => '00754', 'country' => 'US']],
    'military post office' => [['city' => 'APO', 'stateOrProvince' => 'AE', 'postalCode' => '09123', 'country' => 'US']],
    'foreign country' => [['city' => 'Toronto', 'stateOrProvince' => 'ON', 'postalCode' => 'M5V 2T6', 'country' => 'CA']],
]);

it('declares customs for a Puerto Rico destination that shares the US country code', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => ['shipmentRateDetails' => [['totalNetCharge' => 12.75]]],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '5551234567',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: 'PO BOX 1686',
            city: 'San Lorenzo',
            stateOrProvince: 'PR',
            postalCode: '00754',
            country: 'US',
            phone: '7999078831',
        ),
        packageData: new PackageData(weight: 0.95, length: 4, width: 6, height: 6),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'FEDEX_2_DAY',
            serviceName: 'FedEx 2Day',
            price: 12.75,
            metadata: ['serviceType' => 'FEDEX_2_DAY'],
        ),
        customsItems: [
            new CustomsItem(description: 'Dictionaries', quantity: 2, unitValue: 25.235, weight: 0.4),
        ],
    );

    expect($this->adapter->createShipment($request)->success)->toBeTrue();

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');

        $commodity = $request->body()->all()['requestedShipment']['customsClearanceDetail']['commodities'][0] ?? [];

        return ($commodity['customsValue']['amount'] ?? null) === '50.47'
            && ($commodity['customsValue']['currency'] ?? null) === 'USD';
    });
});

it('fails before calling FedEx when customs applies but nothing can be declared', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
    ]);

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '5551234567',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: 'PO BOX 1686',
            city: 'San Lorenzo',
            stateOrProvince: 'PR',
            postalCode: '00754',
            country: 'US',
            phone: '7999078831',
        ),
        packageData: new PackageData(weight: 0.95, length: 4, width: 6, height: 6),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'FEDEX_2_DAY',
            serviceName: 'FedEx 2Day',
            price: 12.75,
            metadata: ['serviceType' => 'FEDEX_2_DAY'],
        ),
    );

    $response = $this->adapter->createShipment($request);

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('customs declaration');

    Saloon::assertNotSent(CreateShipment::class);
});

/*
|--------------------------------------------------------------------------
| Request schema conformance
|--------------------------------------------------------------------------
|
| Every CreateShipment closure above validates the whole body against our
| hand-written schema in tests/Fixtures/Schemas/fedexShip.json. These two
| exercise the branches nothing above reaches at ship level: the sub-pound
| SmartPost indicia, and a ZPL One Rate label with Saturday delivery.
|
*/

function fakeFedexShipEndpoints(): void
{
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make([
            'output' => [
                'transactionShipments' => [
                    [
                        'masterTrackingNumber' => '794644790138',
                        'completedShipmentDetail' => [
                            'shipmentRating' => ['shipmentRateDetails' => [['totalNetCharge' => 12.75]]],
                        ],
                        'pieceResponses' => [
                            [
                                'trackingNumber' => '794644790138',
                                'packageDocuments' => [['encodedLabel' => 'JVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);
}

it('builds a sub-pound SmartPost ship request that conforms to our FedEx schema', function (): void {
    $location = Location::factory()->create(['fedex_hub_id' => '5983']);

    fakeFedexShipEndpoints();

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '5551234567',
        ),
        toAddress: new AddressData(
            firstName: 'John',
            lastName: 'Doe',
            streetAddress: '456 Main St',
            city: 'Los Angeles',
            stateOrProvince: 'CA',
            postalCode: '90210',
            phone: '5559876543',
        ),
        packageData: new PackageData(weight: 0.6, length: 10, width: 8, height: 2),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'SMART_POST',
            serviceName: 'FedEx Ground Economy',
            price: 8.10,
            metadata: ['serviceType' => 'SMART_POST'],
        ),
        locationId: $location->id,
    );

    expect($this->adapter->createShipment($request)->success)->toBeTrue();

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        $body = $request->body()->all();

        assertMatchesFedexSchema($body, 'CreateShipmentRequest');

        return ($body['requestedShipment']['smartPostInfoDetail'] ?? null) === [
            'hubId' => '5983',
            'indicia' => 'PRESORTED_STANDARD',
            'ancillaryEndorsement' => 'ADDRESS_CORRECTION',
        ];
    });
});

it('builds a ZPL One Rate ship request with Saturday delivery that conforms to our FedEx schema', function (): void {
    fakeFedexShipEndpoints();

    $request = new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            streetAddress2: 'Dock 4',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            company: 'Test Company',
            phone: '5551234567',
        ),
        toAddress: new AddressData(
            firstName: '',
            lastName: '',
            streetAddress: '456 Main St',
            city: 'Los Angeles',
            stateOrProvince: 'CA',
            postalCode: '90210',
            company: 'Acme Corp',
            phone: '5559876543',
            phoneExtension: '12',
        ),
        packageData: new PackageData(weight: 2.0, length: 12, width: 10, height: 8, carrierPackaging: CarrierPackaging::FedexSmallBox),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'PRIORITY_OVERNIGHT',
            serviceName: 'FedEx Priority Overnight',
            price: 42.10,
            metadata: [
                'serviceType' => 'PRIORITY_OVERNIGHT',
                'isOneRate' => true,
                'packagingType' => 'FEDEX_SMALL_BOX',
            ],
        ),
        labelFormat: 'zpl',
        labelDpi: 300,
        specialServiceCodes: ['saturday_delivery'],
        shipDate: CarbonImmutable::parse('2026-09-11'),
        references: ['ORD-10042'],
    );

    $response = $this->adapter->createShipment($request);

    expect($response->success)->toBeTrue()
        ->and($response->appliedServices)->toBe(['saturday_delivery']);

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        $body = $request->body()->all();

        assertMatchesFedexSchema($body, 'CreateShipmentRequest');

        $shipment = $body['requestedShipment'];

        // A recipient with no person name is sent by company alone; the
        // shipper's second address line rides in streetLines.
        return $shipment['shipDateStamp'] === '2026-09-11'
            && $shipment['packagingType'] === 'FEDEX_SMALL_BOX'
            && $shipment['labelSpecification'] === [
                'labelFormatType' => 'COMMON2D',
                'imageType' => 'ZPLII',
                'labelStockType' => 'STOCK_4X6',
                'resolution' => 300,
            ]
            && $shipment['shipmentSpecialServices'] === ['specialServiceTypes' => ['FEDEX_ONE_RATE', 'SATURDAY_DELIVERY']]
            && $shipment['shipper']['address']['streetLines'] === ['123 Warehouse St', 'Dock 4']
            && ! isset($shipment['recipients'][0]['contact']['personName'])
            && $shipment['recipients'][0]['contact']['companyName'] === 'Acme Corp'
            && $shipment['recipients'][0]['contact']['phoneExtension'] === '12'
            && $shipment['requestedPackageLineItems'][0]['customerReferences'] === [
                ['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => 'ORD-10042'],
            ];
    });
});

/*
|--------------------------------------------------------------------------
| Carrier packaging — ADR-0005 decision 3: the adapter stamps what it sent
|--------------------------------------------------------------------------
*/

/**
 * Fakes the rate endpoint so the ordinary request answers Express Saver and
 * Ground, and the One Rate request answers Express Saver again.
 */
function fakeFedexRateEndpoints(): void
{
    $expressSaver = [
        'serviceType' => 'EXPRESS_SAVER',
        'serviceName' => 'FedEx Express Saver',
        'ratedShipmentDetails' => [['totalNetCharge' => 21.40]],
    ];

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => function (PendingRequest $pendingRequest) use ($expressSaver): MockResponse {
            $isOneRate = in_array('FEDEX_ONE_RATE', data_get($pendingRequest->body()->all(), 'requestedShipment.shipmentSpecialServices.specialServiceTypes', []), true);

            return MockResponse::make(['output' => ['rateReplyDetails' => $isOneRate
                ? [['ratedShipmentDetails' => [['totalNetCharge' => 14.95]]] + $expressSaver]
                : [
                    $expressSaver,
                    [
                        'serviceType' => 'FEDEX_GROUND',
                        'serviceName' => 'FedEx Ground',
                        'ratedShipmentDetails' => [['totalNetCharge' => 9.80]],
                    ],
                ],
            ]]);
        },
    ]);
}

/**
 * The `requestedShipment` of every rate request actually sent, in order.
 *
 * @return array<int, array<string, mixed>>
 */
function sentFedexRateShipments(): array
{
    return collect(Saloon::mockClient()->getRecordedResponses())
        ->map(fn ($response) => $response->getPendingRequest())
        ->filter(fn (PendingRequest $pendingRequest): bool => $pendingRequest->getRequest() instanceof Rates)
        ->map(fn (PendingRequest $pendingRequest): array => $pendingRequest->body()->all()['requestedShipment'])
        ->values()
        ->all();
}

function fedexRateRequestIn(?CarrierPackaging $packaging): RateRequest
{
    return new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(weight: 2.0, length: 12, width: 10, height: 8, carrierPackaging: $packaging)],
    );
}

it('names the packaging on every rate request and asks for One Rate only in FedEx packaging', function (?CarrierPackaging $packaging, string $expectedPackagingType, bool $expectsOneRate): void {
    fakeFedexRateEndpoints();

    $this->adapter->getRates(fedexRateRequestIn($packaging), ['EXPRESS_SAVER', 'FEDEX_GROUND']);

    $sent = sentFedexRateShipments();
    $oneRateRequests = array_filter(
        $sent,
        fn (array $shipment): bool => in_array('FEDEX_ONE_RATE', $shipment['shipmentSpecialServices']['specialServiceTypes'] ?? [], true),
    );

    expect($sent)->toHaveCount($expectsOneRate ? 2 : 1)
        ->and($oneRateRequests)->toHaveCount($expectsOneRate ? 1 : 0)
        ->and(array_column($sent, 'packagingType'))->each->toBe($expectedPackagingType);
})->with([
    'a FedEx Pak' => [CarrierPackaging::FedexPak, 'FEDEX_PAK', true],
    'a USPS Medium Flat Rate Box' => [CarrierPackaging::UspsMediumFlatRateBox, 'YOUR_PACKAGING', false],
    'the packer\'s own box' => [null, 'YOUR_PACKAGING', false],
]);

it('sends normalized dimensions on weight-based and One Rate requests', function (): void {
    fakeFedexRateEndpoints();

    $request = new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90210',
        packages: [new PackageData(
            weight: 1.0,
            length: 48.1,
            width: 20.2,
            height: 10.3,
            carrierPackaging: CarrierPackaging::FedexPak,
        )],
    );

    $this->adapter->getRates($request, ['EXPRESS_SAVER', 'FEDEX_GROUND']);

    expect(sentFedexRateShipments())->toHaveCount(2)
        ->and(array_column(array_column(sentFedexRateShipments(), 'requestedPackageLineItems'), 0))->each(
            fn ($lineItem) => $lineItem->dimensions->toBe([
                'length' => 49,
                'width' => 21,
                'height' => 11,
                'units' => 'IN',
            ]),
        );
});

it('uses the same upward dimension normalization when buying a FedEx label', function (): void {
    fakeFedexShipEndpoints();

    $response = $this->adapter->createShipment(new ShipRequest(
        fromAddress: new AddressData(firstName: 'Shipping', lastName: 'Center', streetAddress: '123 Warehouse St', city: 'Seattle', stateOrProvince: 'WA', postalCode: '98072', phone: '5551234567'),
        toAddress: new AddressData(firstName: 'Jane', lastName: 'Doe', streetAddress: '456 Main St', city: 'Los Angeles', stateOrProvince: 'CA', postalCode: '90210', phone: '5559876543'),
        packageData: new PackageData(weight: 1.0, length: 48.1, width: 20.2, height: 10.3),
        selectedRate: new RateResponse(carrier: 'FedEx', serviceCode: 'FEDEX_GROUND', serviceName: 'FedEx Ground', price: 20.00, metadata: ['serviceType' => 'FEDEX_GROUND']),
    ));

    expect($response->success)->toBeTrue();

    Saloon::assertSent(function ($sentRequest): bool {
        if (! $sentRequest instanceof CreateShipment) {
            return false;
        }

        return data_get($sentRequest->body()->all(), 'requestedShipment.requestedPackageLineItems.0.dimensions') === [
            'length' => 49,
            'width' => 21,
            'height' => 11,
            'units' => 'IN',
        ];
    });
});

it('stamps the weight-based rate and its One Rate variant alike with the FedEx packaging it sent', function (): void {
    fakeFedexRateEndpoints();

    $rates = $this->adapter->getRates(fedexRateRequestIn(CarrierPackaging::FedexPak), ['EXPRESS_SAVER', 'FEDEX_GROUND']);

    $expressSaver = $rates->where('serviceCode', 'EXPRESS_SAVER')->values();

    expect($rates)->toHaveCount(3)
        ->and($expressSaver)->toHaveCount(2)
        ->and($expressSaver->pluck('metadata.isOneRate')->map(fn ($v): bool => (bool) $v)->all())->toBe([false, true])
        ->and($rates->pluck('metadata.packagingType')->unique()->all())->toBe(['FEDEX_PAK']);

    foreach ($rates as $rate) {
        expect($rate->packagingRequirement->accepts(CarrierPackaging::FedexPak))->toBeTrue()
            ->and($rate->packagingRequirement->accepts(null))->toBeFalse()
            ->and($this->adapter->packagingRequirementFor($rate)->accepts(CarrierPackaging::FedexPak))->toBeTrue();
    }
});

it('stamps every rate for a plain box as the shipper\'s packaging', function (): void {
    fakeFedexRateEndpoints();

    $rates = $this->adapter->getRates(fedexRateRequestIn(null), ['EXPRESS_SAVER', 'FEDEX_GROUND']);

    expect($rates)->toHaveCount(2);

    foreach ($rates as $rate) {
        expect($rate->packagingRequirement->isShipperPackaging())->toBeTrue()
            ->and($this->adapter->packagingRequirementFor($rate)->isShipperPackaging())->toBeTrue();
    }
});

it('treats a rate quoted before packaging was stamped as the shipper\'s packaging', function (): void {
    $legacy = new RateResponse(carrier: 'FedEx', serviceCode: 'FEDEX_GROUND', serviceName: 'FedEx Ground', price: 9.80, metadata: ['serviceType' => 'FEDEX_GROUND']);

    expect($this->adapter->packagingRequirementFor($legacy)->isShipperPackaging())->toBeTrue();
});

it('ships a weight-based rate in the packaging the rate request named, without One Rate', function (string $selectedServiceCode, array $metadata, string $expectedPackagingType, bool $expectsOneRate): void {
    fakeFedexShipEndpoints();

    $request = new ShipRequest(
        fromAddress: new AddressData(firstName: 'Shipping', lastName: 'Center', streetAddress: '123 Warehouse St', city: 'Seattle', stateOrProvince: 'WA', postalCode: '98072', phone: '5551234567'),
        toAddress: new AddressData(firstName: 'Jane', lastName: 'Doe', streetAddress: '456 Main St', city: 'Los Angeles', stateOrProvince: 'CA', postalCode: '90210', phone: '5559876543'),
        packageData: new PackageData(weight: 2.0, length: 12, width: 10, height: 8, carrierPackaging: CarrierPackaging::FedexPak),
        selectedRate: new RateResponse(carrier: 'FedEx', serviceCode: $selectedServiceCode, serviceName: 'FedEx', price: 20.00, metadata: $metadata),
    );

    expect($this->adapter->createShipment($request)->success)->toBeTrue();

    Saloon::assertSent(function ($request) use ($expectedPackagingType, $expectsOneRate): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        $shipment = $request->body()->all()['requestedShipment'];

        return $shipment['packagingType'] === $expectedPackagingType
            && in_array('FEDEX_ONE_RATE', $shipment['shipmentSpecialServices']['specialServiceTypes'] ?? [], true) === $expectsOneRate;
    });
})->with([
    'weight-based Express Saver in a Pak' => ['EXPRESS_SAVER', ['serviceType' => 'EXPRESS_SAVER', 'packagingType' => 'FEDEX_PAK'], 'FEDEX_PAK', false],
    'One Rate Express Saver in a Pak' => ['EXPRESS_SAVER', ['serviceType' => 'EXPRESS_SAVER', 'isOneRate' => true, 'packagingType' => 'FEDEX_PAK'], 'FEDEX_PAK', true],
    'Ground quoted as the shipper\'s packaging' => ['FEDEX_GROUND', ['serviceType' => 'FEDEX_GROUND', 'packagingType' => 'YOUR_PACKAGING'], 'YOUR_PACKAGING', false],
    'a rate quoted before packaging was stamped' => ['FEDEX_GROUND', ['serviceType' => 'FEDEX_GROUND'], 'YOUR_PACKAGING', false],
]);

it('turns a ship request that got no answer into a decline that says to try again', function (): void {
    // Deliberately unlike USPS and UPS (postage-source-split/18): FedEx never
    // bills a label that was created and not tendered, and the Ship API has
    // no lookup, so the offer is settled and the packer retries — not sent to
    // look for a label that will never be charged.
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        CreateShipment::class => MockResponse::make()->throw(fn (PendingRequest $pending): FatalRequestException => new FatalRequestException(new RuntimeException('Connection timed out'), $pending)),
    ]);

    $response = $this->adapter->createShipment(new ShipRequest(
        fromAddress: new AddressData(firstName: 'Shipping', lastName: 'Center', streetAddress: '123 Warehouse St', city: 'Seattle', stateOrProvince: 'WA', postalCode: '98072', company: 'Test Company', phone: '555-123-4567'),
        toAddress: new AddressData(firstName: 'John', lastName: 'Doe', streetAddress: '456 Main St', city: 'Los Angeles', stateOrProvince: 'CA', postalCode: '90210', phone: '555-987-6543'),
        packageData: new PackageData(weight: 5.0, length: 12, width: 10, height: 8),
        selectedRate: new RateResponse(carrier: 'FedEx', serviceCode: 'FEDEX_GROUND', serviceName: 'FedEx Ground', price: 12.75, metadata: ['serviceType' => 'FEDEX_GROUND']),
    ));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toBe(FedexAdapter::NO_ANSWER_MESSAGE)
        ->and($response->errorMessage)->toContain('try again')
        ->and($response->errorMessage)->not->toContain('may');
});

/*
|--------------------------------------------------------------------------
| EU product identifiers — eu-product-identifiers/02
|--------------------------------------------------------------------------
|
| Every commodity bound for the EU carries an EU_DE_MINIMIS regulatory detail
| when it has both a merchant and a manufacturer identifier.
|
*/

/**
 * @param  array<int, CustomsItem>  $customsItems
 */
function fedexShipRequestTo(string $country, array $customsItems, string $customsCurrency = 'USD', ?ConvertedAmount $customsDollarRate = null): ShipRequest
{
    return new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Shipping',
            lastName: 'Center',
            streetAddress: '123 Warehouse St',
            city: 'Seattle',
            stateOrProvince: 'WA',
            postalCode: '98072',
            phone: '5551234567',
        ),
        toAddress: new AddressData(
            firstName: 'Anna',
            lastName: 'Schmidt',
            streetAddress: 'Hauptstrasse 1',
            city: $country === 'DE' ? 'Berlin' : 'Toronto',
            stateOrProvince: $country === 'DE' ? null : 'ON',
            postalCode: $country === 'DE' ? '10115' : 'M5H 2N2',
            country: $country,
            phone: '4930123456',
        ),
        packageData: new PackageData(weight: 2.0, length: 8, width: 6, height: 4),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'INTERNATIONAL_PRIORITY',
            serviceName: 'FedEx International Priority',
            price: 48.10,
            metadata: ['serviceType' => 'INTERNATIONAL_PRIORITY'],
        ),
        customsItems: $customsItems,
        customsCurrency: $customsCurrency,
        customsDollarRate: $customsDollarRate,
    );
}

function identifiedCustomsItem(string $sku, ?string $mpn, ?string $gtin): CustomsItem
{
    return new CustomsItem(
        description: 'Ceramic Mug',
        quantity: 1,
        unitValue: 12.0,
        weight: 0.8,
        merchantProductId: $sku,
        manufacturerProductId: $mpn,
        standardProductId: $gtin,
    );
}

/**
 * The commodities of the one CreateShipment request sent, checked against our schema.
 *
 * @return array<int, array<string, mixed>>
 */
function sentFedexCommodities(): array
{
    $commodities = null;

    Saloon::assertSent(function ($request) use (&$commodities): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');
        $commodities = $request->body()->all()['requestedShipment']['customsClearanceDetail']['commodities'];

        return true;
    });

    return $commodities;
}

it('sends the EU product identifiers on every commodity bound for the EU', function (): void {
    fakeFedexShipEndpoints();

    $this->adapter->createShipment(fedexShipRequestTo('DE', [
        identifiedCustomsItem('SKU-12345', 'MFG-67890', '01234567890128'),
        identifiedCustomsItem('SKU-22222', 'MFG-22222', '4006381333931'),
    ]));

    expect(sentFedexCommodities()[0]['regulatoryDetails'])->toBe([[
        'regulationCode' => 'EU_DE_MINIMIS',
        'productId' => 'SKU-12345',
        'productIdType' => 'SKU',
        'details' => [
            'merchantProductId' => 'SKU-12345',
            'nonStandardManufacturerProductId' => 'MFG-67890',
            'standardManufacturerProductId' => '01234567890128',
        ],
    ]])
        ->and(sentFedexCommodities()[1]['regulatoryDetails'][0]['details']['merchantProductId'])->toBe('SKU-22222');
});

it('sends NA for a product with no GTIN, from its packed product', function (): void {
    fakeFedexShipEndpoints();

    $packageItem = PackageItem::factory()->create([
        'product_id' => Product::factory()->create([
            'sku' => 'MUG-001',
            'manufacturer_part_number' => 'MFG-1',
            'gtin' => null,
            'barcode' => 'WH-000123',
        ])->id,
    ]);

    $this->adapter->createShipment(fedexShipRequestTo('DE', [CustomsItem::fromPackageItem($packageItem->fresh())]));

    expect(sentFedexCommodities()[0]['regulatoryDetails'][0]['details']['standardManufacturerProductId'])->toBe('NA');
});

it('leaves out the regulatory details of a commodity with no manufacturer part number, and only that one', function (): void {
    fakeFedexShipEndpoints();

    $this->adapter->createShipment(fedexShipRequestTo('DE', [
        identifiedCustomsItem('SKU-12345', null, '01234567890128'),
        identifiedCustomsItem('SKU-22222', 'MFG-22222', null),
    ]));

    $commodities = sentFedexCommodities();

    expect($commodities[0])->not->toHaveKey('regulatoryDetails')
        ->and($commodities[1]['regulatoryDetails'][0]['details']['standardManufacturerProductId'])->toBe('NA');
});

it('sends no regulatory details outside the EU', function (): void {
    fakeFedexShipEndpoints();

    $this->adapter->createShipment(fedexShipRequestTo('CA', [
        identifiedCustomsItem('SKU-12345', 'MFG-67890', '01234567890128'),
    ]));

    expect(sentFedexCommodities()[0])->not->toHaveKey('regulatoryDetails');
});

it('logs the EU product identifiers in the label request', function (): void {
    $handler = new TestHandler;
    Log::extend('fedex-validation-capture', fn (): MonologLogger => new MonologLogger('fedex-validation', [$handler]));
    config()->set('logging.channels.fedex-validation', ['driver' => 'fedex-validation-capture']);
    Log::forgetChannel('fedex-validation');
    fakeFedexShipEndpoints();

    $this->adapter->createShipment(fedexShipRequestTo('DE', [
        identifiedCustomsItem('SKU-12345', 'MFG-67890', '01234567890128'),
    ]));

    $labelRequest = collect($handler->getRecords())->firstWhere('message', 'LABEL REQUEST');

    expect($labelRequest->context['payload']['customsClearanceDetail']['commodities'][0]['regulatoryDetails'][0]['regulationCode'])
        ->toBe('EU_DE_MINIMIS');
});

/*
|--------------------------------------------------------------------------
| Label text sent as ASCII
|--------------------------------------------------------------------------
|
| FedEx printed `?` for the `ę` in a Polish street name on both the label
| and the waybill copy, and dropped it from the 2D barcode
| (`label-address-characters/01`). Free text goes out transliterated.
|
*/

/**
 * The `requestedShipment` of the one CreateShipment request sent, checked against our schema.
 *
 * @return array<string, mixed>
 */
function sentFedexRequestedShipment(): array
{
    $requestedShipment = null;

    Saloon::assertSent(function ($request) use (&$requestedShipment): bool {
        if (! $request instanceof CreateShipment) {
            return false;
        }

        assertMatchesFedexSchema($request->body()->all(), 'CreateShipmentRequest');
        $requestedShipment = $request->body()->all()['requestedShipment'];

        return true;
    });

    return $requestedShipment;
}

function fedexShipRequestToPoland(
    string $recipientFirstName = 'Zoë',
    string $recipientLastName = 'Ørsted',
    string $recipientStreet = 'Zwycięstwa 27B',
): ShipRequest {
    return new ShipRequest(
        fromAddress: new AddressData(
            firstName: 'Søren',
            lastName: 'Müller',
            streetAddress: 'Straße der Einheit 5',
            city: 'Malmö',
            stateOrProvince: 'WA',
            postalCode: '98072',
            company: 'Café Größe',
            phone: '5551234567',
        ),
        toAddress: new AddressData(
            firstName: $recipientFirstName,
            lastName: $recipientLastName,
            streetAddress: $recipientStreet,
            city: 'Łódź',
            stateOrProvince: null,
            postalCode: '90-001',
            country: 'PL',
            streetAddress2: 'Mieszkanie 4 – piętro 2',
            company: 'Żółw Sp. z o.o.',
            phone: '48221234567',
        ),
        packageData: new PackageData(weight: 2.0, length: 8, width: 6, height: 4),
        selectedRate: new RateResponse(
            carrier: 'FedEx',
            serviceCode: 'FEDEX_INTERNATIONAL_CONNECT_PLUS',
            serviceName: 'FedEx International Connect Plus',
            price: 38.20,
            metadata: ['serviceType' => 'FEDEX_INTERNATIONAL_CONNECT_PLUS'],
        ),
        customsItems: [
            new CustomsItem(description: 'Café crème', quantity: 1, unitValue: 12.0, weight: 0.8),
        ],
    );
}

it('sends names, address lines, cities and commodity text to FedEx as ASCII', function (): void {
    fakeFedexShipEndpoints();

    expect($this->adapter->createShipment(fedexShipRequestToPoland())->success)->toBeTrue();

    $requestedShipment = sentFedexRequestedShipment();
    $recipient = $requestedShipment['recipients'][0];
    $shipper = $requestedShipment['shipper'];
    $commodity = $requestedShipment['customsClearanceDetail']['commodities'][0];

    expect($recipient['contact']['personName'])->toBe('Zoe Orsted')
        ->and($recipient['contact']['companyName'])->toBe('Zolw Sp. z o.o.')
        ->and($recipient['address']['streetLines'])->toBe(['Zwyciestwa 27B', 'Mieszkanie 4 - pietro 2'])
        ->and($recipient['address']['city'])->toBe('Lodz')
        ->and($recipient['address']['postalCode'])->toBe('90-001')
        ->and($recipient['address']['countryCode'])->toBe('PL')
        ->and($shipper['contact']['personName'])->toBe('Soren Muller')
        ->and($shipper['contact']['companyName'])->toBe('Cafe Grosse')
        ->and($shipper['address']['streetLines'])->toBe(['Strasse der Einheit 5'])
        ->and($shipper['address']['city'])->toBe('Malmo')
        ->and($commodity['name'])->toBe('Cafe creme')
        ->and($commodity['description'])->toBe('Cafe creme');
});

it('sends a FedEx street line transliterated and whole, never cut', function (): void {
    fakeFedexShipEndpoints();

    $this->adapter->createShipment(fedexShipRequestToPoland(recipientStreet: 'ul. Księcia Józefa Poniatowskiego 1'));

    expect(sentFedexRequestedShipment()['recipients'][0]['address']['streetLines'][0])
        ->toBe('ul. Ksiecia Jozefa Poniatowskiego 1');
});

it('names the first FedEx street line or city over 35 characters', function (): void {
    $from = new AddressData('Shipping', 'Center', '123 Warehouse St', 'Seattle', 'WA', '98072');
    $fits = new AddressData('Jane', 'Doe', '12345678901234567890123456789012345', 'Los Angeles', 'CA', '90210');
    $longLine2 = new AddressData('Jane', 'Doe', '456 Main St', 'Los Angeles', 'CA', '90210', streetAddress2: 'Building C, Suite 400, Attn Receiving');
    $longCity = new AddressData('Jane', 'Doe', '456 Main St', 'Rancho Santa Margarita Heights North', 'CA', '92688');

    $tooLong = $this->adapter->addressFieldTooLong($from, $longLine2);

    expect($this->adapter->addressFieldTooLong($from, $fits))->toBeNull()
        ->and($tooLong?->field)->toBe('address line 2')
        ->and($tooLong?->length)->toBe(37)
        ->and($tooLong?->limit)->toBe(35)
        ->and($tooLong?->message())->toBe('Address line 2 is 37 characters, and FedEx takes 35. Ask a manager to shorten it on the Shipment; common abbreviations such as ST, AVE and APT usually do it.')
        ->and($this->adapter->addressFieldTooLong($from, $longCity)?->field)->toBe('city')
        ->and($this->adapter->addressFieldTooLong($longCity, $fits)?->message())->toStartWith('The ship-from city is 36 characters');
});

it('keeps a FedEx house number written in non-ASCII digits', function (): void {
    fakeFedexShipEndpoints();

    // Str::ascii() alone drops Persian digits outright.
    $this->adapter->createShipment(fedexShipRequestToPoland(recipientStreet: 'خیابان آزادی ۲۷'));

    expect(sentFedexRequestedShipment()['recipients'][0]['address']['streetLines'][0])
        ->toBe('khyaban azady 27');
});

it('sends the original text when transliterating would leave a FedEx field blank, and logs it', function (): void {
    $handler = new TestHandler;
    Log::extend('fedex-validation-capture', fn (): MonologLogger => new MonologLogger('fedex-validation', [$handler]));
    config()->set('logging.channels.fedex-validation', ['driver' => 'fedex-validation-capture']);
    Log::forgetChannel('fedex-validation');
    fakeFedexShipEndpoints();

    $this->adapter->createShipment(fedexShipRequestToPoland('山田', '太郎'));

    expect(sentFedexRequestedShipment()['recipients'][0]['contact']['personName'])->toBe('山田 太郎');

    $warning = collect($handler->getRecords())
        ->firstWhere('message', 'FedEx label text has no ASCII form; sending it as entered');

    expect($warning)->not->toBeNull()
        ->and($warning->context)->toBe(['field' => 'personName']);
});

it('sends the destination address on a rate request as ASCII', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        Rates::class => MockResponse::make(['output' => ['rateReplyDetails' => []]]),
    ]);

    $this->adapter->getRates(new RateRequest(
        originPostalCode: '98072',
        destinationPostalCode: '90-001',
        destinationCountry: 'PL',
        destinationCity: 'Łódź',
        packages: [new PackageData(weight: 2.0, length: 10, width: 8, height: 4)],
        destinationStreetAddress: 'Zwycięstwa 27B',
    ), ['FEDEX_INTERNATIONAL_CONNECT_PLUS']);

    Saloon::assertSent(function ($request): bool {
        if (! $request instanceof Rates) {
            return false;
        }

        $address = $request->body()->all()['requestedShipment']['recipient']['address'];

        return $address['city'] === 'Lodz' && $address['streetLines'] === ['Zwyciestwa 27B'];
    });
});

describe('the order\'s currency (order-currency/02)', function (): void {
    it('declares every commodity in the order\'s currency', function (): void {
        fakeFedexShipEndpoints();

        $request = fedexShipRequestTo('CA', [
            new CustomsItem(description: 'Ceramic Mug', quantity: 2, unitValue: 12.5, weight: 0.8),
            new CustomsItem(description: 'Tea Towel', quantity: 1, unitValue: 8.0, weight: 0.2),
        ], 'CAD');

        expect($this->adapter->createShipment($request)->success)->toBeTrue()
            ->and(collect(sentFedexCommodities())->map(fn (array $commodity): array => [
                $commodity['unitPrice']['currency'],
                $commodity['customsValue']['currency'],
                $commodity['customsValue']['amount'],
            ])->all())->toBe([['CAD', 'CAD', '25'], ['CAD', 'CAD', '8']])
            ->and($this->adapter->declaredCustomsTerms($request)->values?->currency)->toBe('CAD');
    });

    it('sends FedEx\'s own code where it is not ISO\'s', function (string $iso, string $fedex): void {
        fakeFedexShipEndpoints();

        $this->adapter->createShipment(fedexShipRequestTo('CA', [
            new CustomsItem(description: 'Ceramic Mug', quantity: 1, unitValue: 300.0, weight: 0.8),
        ], $iso));

        expect(sentFedexCommodities()[0]['customsValue'])->toBe(['amount' => '300', 'currency' => $fedex]);
    })->with([
        'Mexican peso' => ['MXN', 'NMP'],
        'pound sterling' => ['GBP', 'UKL'],
        'Swiss franc' => ['CHF', 'SFR'],
        'yen' => ['JPY', 'JYE'],
        'Uruguayan peso, which is ISO\'s' => ['UYU', 'UYU'],
    ]);

    it('declares US dollars at the pinned rate for a currency FedEx has no code for', function (): void {
        fakeFedexShipEndpoints();

        // One Icelandic krona is a little under a cent.
        $request = fedexShipRequestTo('CA', [
            new CustomsItem(description: 'Wool Hat', quantity: 2, unitValue: 4000.0, weight: 0.3),
        ], 'ISK', new ConvertedAmount(0.0072, 'USD', CarbonImmutable::parse('2026-10-07')));

        $this->adapter->createShipment($request);

        $declared = $this->adapter->declaredCustomsTerms($request)->values;

        expect(sentFedexCommodities()[0]['unitPrice'])->toBe(['amount' => '28.8', 'currency' => 'USD'])
            ->and([$declared?->currency, $declared?->convertedFrom, $declared?->rateDate?->toDateString()])
            ->toBe(['USD', 'ISK', '2026-10-07']);
    });

    it('refuses the label before calling FedEx when no rate converts a currency it has no code for', function (): void {
        fakeFedexShipEndpoints();

        $request = fedexShipRequestTo('CA', [
            new CustomsItem(description: 'Wool Hat', quantity: 1, unitValue: 4000.0, weight: 0.3),
        ], 'ISK');

        // The workflow asks for the declaration before claiming the offer, so
        // this is where the purchase stops; createShipment() itself never
        // reaches FedEx either.
        expect(fn () => $this->adapter->declaredCustomsTerms($request))
            ->toThrow(UnconvertibleCustomsValueException::class, 'values are in ISK')
            ->and($this->adapter->createShipment($request)->success)->toBeFalse();

        Saloon::assertNotSent(CreateShipment::class);
    });
});
