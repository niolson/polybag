<?php

use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\Customs\RecipientTaxId;
use App\DataTransferObjects\Customs\ResolvedCustomsTerms;
use App\DataTransferObjects\Customs\SellerTaxRegistration;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\CustomsItem;
use App\DataTransferObjects\Shipping\PackageData;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\Enums\CustomsTermsOrigin;
use App\Enums\DutiesTerms;
use App\Enums\PackageStatus;
use App\Enums\RecipientTaxIdType;
use App\Enums\TaxRegistrationRegime;
use App\Exceptions\Carriers\UnreadablePurchaseResponseException;
use App\Http\Integrations\USPS\Requests\InternationalLabel;
use App\Http\Integrations\USPS\Requests\InternationalLabelReprint;
use App\Http\Integrations\USPS\Requests\PaymentAuthorization;
use App\Logging\PiiRedactor;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\UspsAdapter;
use App\Services\Customs\CustomsTermsSnapshot;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Saloon\Exceptions\Request\ServerException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Request;
use Saloon\Laravel\Facades\Saloon;

/**
 * `international-customs-terms/08`: USPS prepays duties on DDP, declares the
 * seller registration and the recipient tax ID in the customs form's
 * references, and never sends a registration together with the prepayment.
 */
beforeEach(function (): void {
    $this->adapter = new UspsAdapter;
    $this->account = createUspsAccount();
    $this->account->recordDdpTermsAcceptance(User::factory()->create());
});

function uspsTermsAddress(string $country = 'DE', ?string $company = null): AddressData
{
    return new AddressData(firstName: 'Anna', lastName: 'Schmidt', streetAddress: 'Hauptstrasse 1', city: 'Berlin', stateOrProvince: null, postalCode: '10115', country: $country, company: $company);
}

function uspsTermsFor(string $country, ?DutiesTerms $term, ?SellerTaxRegistration $registration = null): ResolvedCustomsTerms
{
    return new ResolvedCustomsTerms(
        applies: true,
        destinationCountry: $country,
        dutiesTerms: $term,
        dutiesTermsOrigin: $term === null ? null : CustomsTermsOrigin::Order,
        registration: $registration,
        applicableRegistration: $registration,
    );
}

function uspsIoss(string $number = 'IM2760000742'): SellerTaxRegistration
{
    return new SellerTaxRegistration(TaxRegistrationRegime::Ioss, $number, CustomsTermsOrigin::Client);
}

function uspsTermsRequest(?ResolvedCustomsTerms $terms, ?AddressData $to = null, ?RecipientTaxId $taxId = null, ?string $itn = null, ?ShippingOffer $offer = null, ?AddressData $from = null, ?string $ein = null): ShipRequest
{
    return new ShipRequest(
        fromAddress: $from ?? new AddressData(firstName: 'Shipping', lastName: 'Center', streetAddress: '123 Warehouse St', city: 'Seattle', stateOrProvince: 'WA', postalCode: '98072'),
        toAddress: $to ?? uspsTermsAddress(),
        packageData: new PackageData(weight: 2.5, length: 10, width: 8, height: 6),
        selectedRate: new RateResponse(
            carrier: 'USPS',
            serviceCode: 'PRIORITY_MAIL_INTERNATIONAL',
            serviceName: 'Priority Mail International',
            price: 42.50,
            metadata: ['mailClass' => 'PRIORITY_MAIL_INTERNATIONAL', 'processingCategory' => 'MACHINABLE', 'rateIndicator' => 'SP'],
        ),
        customsItems: [new CustomsItem(description: 'Blue Widget', quantity: 2, unitValue: 19.99, weight: 0.5, countryOfOrigin: 'US')],
        exportItn: $itn,
        customsTerms: $terms,
        recipientTaxId: $taxId,
        exporterEin: $ein,
        offer: $offer,
    );
}

/**
 * @param  array<string, mixed>  $metadata  what the label's JSON part adds to the tracking number and postage
 */
function fakeUspsTermsLabel(array $metadata = []): void
{
    $json = json_encode(['trackingNumber' => 'LN123456789US', 'internationalTrackingNumber' => 'LN123456789US', 'postage' => 42.50, ...$metadata]);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
        InternationalLabel::class => MockResponse::make(
            body: "--boundary\r\nContent-Type: application/json\r\n\r\n{$json}\r\n--boundary\r\nContent-Type: application/pdf\r\n\r\nJVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh\r\n--boundary--",
            headers: ['Content-Type' => 'multipart/mixed; boundary=boundary'],
        ),
    ]);
}

/**
 * The reply to a reprint by idempotency key: the label's metadata and the PDF,
 * which on a DDP label carries the prepaid-duties service but not the
 * `prepaidDutiesTaxesFees` breakdown (checked against TEM, 2026-10-09).
 *
 * @param  array<string, mixed>  $metadata
 */
function fakeUspsTermsReprint(array $metadata = []): void
{
    $json = json_encode(['internationalTrackingNumber' => 'LN123456789US', 'postage' => 42.50, ...$metadata]);

    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
        InternationalLabelReprint::class => MockResponse::make(
            body: "--boundary\r\nContent-Type: application/json\r\n\r\n{$json}\r\n--boundary\r\nContent-Type: application/pdf\r\n\r\nJVBERi0xLjQKYmFzZTY0bGFiZWxkYXRh\r\n--boundary--",
            headers: ['Content-Type' => 'multipart/form-data; boundary=boundary'],
        ),
    ]);
}

/**
 * @return array<string, mixed> the international label body USPS was sent
 */
function sentUspsTermsBody(): array
{
    $body = null;

    Saloon::assertSent(function (Request $sent) use (&$body): bool {
        if (! $sent instanceof InternationalLabel) {
            return false;
        }

        $body = $sent->body()->all();
        assertMatchesUspsSchema($body, 'InternationalLabelRequest');

        return true;
    });

    return $body;
}

it('asks USPS to prepay duties on a DDP label and stores the prepaid total', function (): void {
    fakeUspsTermsLabel(['prepaidDutiesTaxesFees' => [
        'packageFee' => 2.5,
        'itemCosts' => [
            ['dutyPrice' => 5.0, 'taxPrice' => 0.0, 'itemDescription' => 'Hats'],
            ['dutyPrice' => 0.0, 'taxPrice' => 10.25, 'itemDescription' => 'Shoes'],
        ],
    ]]);

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->success)->toBeTrue()
        ->and($response->cost)->toBe(42.5)
        ->and($response->dutiesCost)->toBe(17.75)
        ->and($response->dutiesBreakdown?->packageFee)->toBe(2.5)
        ->and($response->dutiesBreakdown?->duty)->toBe(5.0)
        ->and($response->dutiesBreakdown?->tax)->toBe(10.25);

    $body = sentUspsTermsBody();

    expect($body['packageDescription']['prepayDutiesTaxesFees'])->toBeTrue()
        ->and($body['customsForm'])->not->toHaveKey('exportersReference');
});

it('does not send the prepayment flag on a DDU label and stores no duties cost', function (): void {
    fakeUspsTermsLabel();

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('PL', DutiesTerms::Ddu)));

    expect($response->success)->toBeTrue()
        ->and($response->dutiesCost)->toBeNull()
        ->and(sentUspsTermsBody()['packageDescription'])->not->toHaveKey('prepayDutiesTaxesFees');
});

it('sends no flag when the request resolved no terms', function (): void {
    fakeUspsTermsLabel();

    $this->adapter->createShipment(uspsTermsRequest(null));

    expect(sentUspsTermsBody()['packageDescription'])->not->toHaveKey('prepayDutiesTaxesFees');
});

it('stores a null duties cost when a DDP label comes back without prepaid duties', function (): void {
    fakeUspsTermsLabel();

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->success)->toBeTrue()
        ->and($response->dutiesCost)->toBeNull();
});

it('sums the package fee alone when no item carries a cost', function (): void {
    fakeUspsTermsLabel(['prepaidDutiesTaxesFees' => ['packageFee' => 1.25]]);

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->dutiesCost)->toBe(1.25);
});

it('takes the prepaid total from the prepaid-duties service, which the breakdown can miss by a cent', function (): void {
    // TEM, package 243: the parts add to 286.06, the service reads 286.08.
    fakeUspsTermsLabel([
        'extraServices' => [
            ['serviceID' => '370', 'serviceName' => 'USPS Delivery Duties Paid Fee', 'price' => 0],
            ['serviceID' => '371', 'serviceName' => 'Prepaid Duties, Taxes, and Fees', 'price' => 286.08],
        ],
        'prepaidDutiesTaxesFees' => [
            'packageFee' => 39.14,
            'itemCosts' => [
                ['dutyPrice' => 40.78, 'taxPrice' => 162.69, 'itemDescription' => 'Snowboard'],
                ['dutyPrice' => 8.71, 'taxPrice' => 34.74, 'itemDescription' => 'Mug'],
            ],
        ],
    ]);

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->dutiesCost)->toBe(286.08);
});

it('ignores a prepaid-duties service priced at zero and falls back to the breakdown', function (): void {
    fakeUspsTermsLabel([
        'extraServices' => [['serviceID' => '371', 'serviceName' => 'Prepaid Duties, Taxes, and Fees', 'price' => 0]],
        'prepaidDutiesTaxesFees' => ['packageFee' => 1.25],
    ]);

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->dutiesCost)->toBe(1.25);
});

it('records the prepaid total on a purchase recovered by its key, whose reply has no breakdown', function (): void {
    fakeUspsTermsReprint(['extraServices' => [
        ['serviceID' => '370', 'serviceName' => 'USPS Delivery Duties Paid Fee', 'price' => 0],
        ['serviceID' => '371', 'serviceName' => 'Prepaid Duties, Taxes, and Fees', 'price' => 31.16],
    ]]);
    $offer = ShippingOffer::factory()->direct()->state(['carrier_account_id' => CarrierAccount::query()->value('id')])->awaitingConfirmation()->create([
        'purchase_context' => [UspsAdapter::PURCHASE_CONTEXT_KEY => '3a2befe8-4475-48c7-a327-fe53439b355b'],
    ]);

    $response = $this->adapter->recoverPurchase(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp), offer: $offer));

    expect($response)->not->toBeNull()
        ->and($response->success)->toBeTrue()
        ->and($response->dutiesCost)->toBe(31.16)
        ->and($response->dutiesBreakdown)->toBeNull();

    Saloon::assertSent(fn (Request $sent): bool => $sent instanceof InternationalLabelReprint);
});

it('still records no duties cost on a recovered DDU purchase', function (): void {
    fakeUspsTermsReprint();
    $offer = ShippingOffer::factory()->direct()->state(['carrier_account_id' => CarrierAccount::query()->value('id')])->awaitingConfirmation()->create([
        'purchase_context' => [UspsAdapter::PURCHASE_CONTEXT_KEY => '3a2befe8-4475-48c7-a327-fe53439b355b'],
    ]);

    $response = $this->adapter->recoverPurchase(uspsTermsRequest(uspsTermsFor('PL', DutiesTerms::Ddu), offer: $offer));

    expect($response?->success)->toBeTrue()
        ->and($response->dutiesCost)->toBeNull();
});

it('declares a registration as the exporter reference on a DDU label', function (): void {
    fakeUspsTermsLabel();

    $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('PL', DutiesTerms::Ddu, uspsIoss())));

    $body = sentUspsTermsBody();

    expect($body['customsForm']['exportersReference'])->toBe(['referenceType' => 'VAT_NUMBER', 'reference' => 'IM2760000742'])
        ->and($body['packageDescription'])->not->toHaveKey('prepayDutiesTaxesFees');
});

it('declares any registration regime as a VAT number', function (TaxRegistrationRegime $regime): void {
    fakeUspsTermsLabel();

    $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('NO', DutiesTerms::Ddu, new SellerTaxRegistration($regime, '123456789', CustomsTermsOrigin::Order))));

    expect(sentUspsTermsBody()['customsForm']['exportersReference']['referenceType'])->toBe('VAT_NUMBER');
})->with([TaxRegistrationRegime::Ioss, TaxRegistrationRegime::UkVat, TaxRegistrationRegime::Voec, TaxRegistrationRegime::Arn]);

it('refuses a registration with DDP before any request reaches USPS', function (): void {
    fakeUspsTermsLabel();

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp, uspsIoss())));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('exporter reference')
        ->and($response->errorMessage)->toContain('Nothing was bought')
        ->and($response->errorMessage)->toContain('Germany');

    Saloon::assertNothingSent();
});

it('refuses a registration with DDP to Northern Ireland, which the country table cannot express', function (): void {
    fakeUspsTermsLabel();

    $to = new AddressData(firstName: 'Aoife', lastName: 'Byrne', streetAddress: '1 High St', city: 'Belfast', stateOrProvince: 'NIR', postalCode: 'BT1 1AA', country: 'GB');
    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('GB', DutiesTerms::Ddp, uspsIoss()), $to));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('exporter reference');

    Saloon::assertNothingSent();
});

it('sends DDP without any exporter reference when there is no registration', function (): void {
    fakeUspsTermsLabel();

    $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect(sentUspsTermsBody()['customsForm'])->not->toHaveKey('exportersReference');
});

it('buys DDP when a registration is too long to send, because none is declared', function (): void {
    fakeUspsTermsLabel();

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp, uspsIoss(str_repeat('9', 29)))));

    expect($response->success)->toBeTrue()
        ->and($this->adapter->declaredCustomsTerms(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp, uspsIoss(str_repeat('9', 29)))))->registration)->toBeNull();

    $body = sentUspsTermsBody();

    expect($body['packageDescription']['prepayDutiesTaxesFees'])->toBeTrue()
        ->and($body['customsForm'])->not->toHaveKey('exportersReference');
});

it('sends a Brazilian CPF as the importer reference without disturbing DDP', function (): void {
    fakeUspsTermsLabel();

    $this->adapter->createShipment(uspsTermsRequest(
        uspsTermsFor('BR', DutiesTerms::Ddp),
        uspsTermsAddress('BR'),
        new RecipientTaxId(RecipientTaxIdType::Cpf, '12345678909'),
    ));

    $body = sentUspsTermsBody();

    expect($body['customsForm']['importersReference'])->toBe(['referenceType' => 'TAX_CODE', 'reference' => '12345678909'])
        ->and($body['packageDescription']['prepayDutiesTaxesFees'])->toBeTrue();
});

it('sends a recipient VAT number as a VAT number and leaves out one too long for the field', function (): void {
    fakeUspsTermsLabel();
    $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddu), null, new RecipientTaxId(RecipientTaxIdType::Vat, 'DE123456789')));

    expect(sentUspsTermsBody()['customsForm']['importersReference'])->toBe(['referenceType' => 'VAT_NUMBER', 'reference' => 'DE123456789']);

    fakeUspsTermsLabel();
    $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddu), null, new RecipientTaxId(RecipientTaxIdType::Other, str_repeat('7', 29))));

    expect(sentUspsTermsBody()['customsForm'])->not->toHaveKey('importersReference');
});

it('refuses a DDP label on an account that has not accepted the terms, before any request', function (): void {
    CarrierAccount::query()->update(['ddp_terms_accepted_at' => null, 'ddp_terms_accepted_by' => null]);
    fakeUspsTermsLabel();

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('USPS DDP: account terms not accepted');

    Saloon::assertNothingSent();
});

it('still buys a DDU label on an account that has not accepted the terms', function (): void {
    CarrierAccount::query()->update(['ddp_terms_accepted_at' => null, 'ddp_terms_accepted_by' => null]);
    fakeUspsTermsLabel();

    expect($this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('PL', DutiesTerms::Ddu)))->success)->toBeTrue();
});

it('reports USPS refusing to prepay as a decline naming the destination', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
        InternationalLabel::class => MockResponse::make([
            'apiVersion' => '3.3.11',
            'error' => [
                'code' => '400',
                'message' => 'Bad Request',
                'errors' => [['code' => '030031', 'detail' => 'DDP is not available for the provided country and product options.']],
            ],
        ], 400),
    ]);

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('cannot prepay duties and taxes to Germany')
        ->and($response->errorMessage)->toContain('Nothing was bought');
});

it('leaves other USPS errors on a DDP label to the ordinary description', function (): void {
    Saloon::fake([
        '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
        InternationalLabel::class => MockResponse::make([
            'error' => ['code' => '400', 'message' => 'Bad Request', 'errors' => [['code' => '160138', 'detail' => 'ZIP out of service']]],
        ], 400),
    ]);

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($response->errorMessage)->toContain('no longer in service');
});

it('reports what it sent so the snapshot records the wire, never the recipient tax ID', function (): void {
    $request = uspsTermsRequest(
        uspsTermsFor('BR', DutiesTerms::Ddu, new SellerTaxRegistration(TaxRegistrationRegime::Ioss, 'IM2760000742', CustomsTermsOrigin::Client)),
        uspsTermsAddress('BR'),
        new RecipientTaxId(RecipientTaxIdType::Cpf, '12345678909'),
        'X20261008123456',
    );

    $declared = $this->adapter->declaredCustomsTerms($request);
    $snapshot = app(CustomsTermsSnapshot::class)->forRequest($request, $this->adapter);

    expect($declared->dutiesTerms)->toBe(DutiesTerms::Ddu)
        ->and($declared->registration?->number)->toBe('IM2760000742')
        ->and($declared->recipientTaxIdType)->toBe(RecipientTaxIdType::Cpf)
        ->and($declared->exportItn)->toBe('X20261008123456')
        ->and($snapshot)->toMatchArray([
            'duties_terms' => 'ddu',
            'duties_terms_source' => 'order',
            'registration' => ['regime' => 'ioss', 'number' => 'IM2760000742', 'source' => 'client'],
            'recipient_tax_id' => ['type' => 'cpf'],
            'export_itn' => 'X20261008123456',
        ])
        ->and(json_encode($snapshot))->not->toContain('12345678909');
});

it('declares nothing for a domestic label, and no ITN when an exemption was sent', function (): void {
    $domestic = uspsTermsRequest(uspsTermsFor('US', DutiesTerms::Ddu), new AddressData(firstName: 'John', lastName: 'Doe', streetAddress: '456 Main St', city: 'Los Angeles', stateOrProvince: 'CA', postalCode: '90210'));
    $withoutItn = $this->adapter->declaredCustomsTerms(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($this->adapter->declaredCustomsTerms($domestic)->isEmpty())->toBeTrue()
        ->and($withoutItn->dutiesTerms)->toBe(DutiesTerms::Ddp)
        ->and($withoutItn->exportItn)->toBeNull();
});

it('redacts the importer and exporter references from a logged payload', function (): void {
    $redacted = PiiRedactor::redact([
        'customsForm' => [
            'importersReference' => ['referenceType' => 'TAX_CODE', 'reference' => '12345678909'],
            'exportersReference' => ['referenceType' => 'VAT_NUMBER', 'reference' => 'IM2760000742'],
            'customsContentType' => 'MERCHANDISE',
        ],
    ]);

    expect($redacted)->toBe([
        'customsForm' => [
            'importersReference' => '[REDACTED]',
            'exportersReference' => '[REDACTED]',
            'customsContentType' => 'MERCHANDISE',
        ],
    ]);
});

it('refuses DDP and drops the rate once the CRID changes after acceptance', function (): void {
    $this->account->update(['credentials' => [...$this->account->fresh()->credentials, 'crid' => '11111111']]);
    fakeUspsTermsLabel();

    $response = $this->adapter->createShipment(uspsTermsRequest(uspsTermsFor('DE', DutiesTerms::Ddp)));

    expect($this->account->fresh()->hasAcceptedDdpTerms())->toBeFalse()
        ->and($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('USPS DDP: account terms not accepted');

    Saloon::assertNothingSent();
});

describe('contact details for destination customs', function (): void {
    it('sends the sender phone and email and the recipient phone', function (): void {
        fakeUspsTermsLabel();

        $request = uspsTermsRequest(uspsTermsFor('NO', DutiesTerms::Ddu), to: new AddressData(
            firstName: 'Ola', lastName: 'Nordmann', streetAddress: 'Karl Johans gate 1', city: 'Oslo',
            stateOrProvince: null, postalCode: '0150', country: 'NO', phone: '41234567', email: 'ola@example.no',
        ), from: new AddressData(
            firstName: 'Shipping', lastName: 'Center', streetAddress: '123 Warehouse St', city: 'Seattle',
            stateOrProvince: 'WA', postalCode: '98072', phone: '2065550100', email: 'ship@example.com',
        ));

        expect($this->adapter->createShipment($request)->success)->toBeTrue();

        $body = sentUspsTermsBody();

        expect($body['fromAddress'])->toMatchArray(['phone' => '2065550100', 'email' => 'ship@example.com'])
            ->and($body['toAddress']['phone'])->toBe('41234567')
            ->and($body['toAddress'])->not->toHaveKey('email');
    });

    it('leaves out a phone or email that USPS would refuse', function (): void {
        fakeUspsTermsLabel();

        $request = uspsTermsRequest(uspsTermsFor('NO', DutiesTerms::Ddu), to: new AddressData(
            firstName: 'Ola', lastName: 'Nordmann', streetAddress: 'Karl Johans gate 1', city: 'Oslo',
            stateOrProvince: null, postalCode: '0150', country: 'NO', phone: '+47 412 34 567',
        ), from: new AddressData(
            firstName: 'Shipping', lastName: 'Center', streetAddress: '123 Warehouse St', city: 'Seattle',
            stateOrProvince: 'WA', postalCode: '98072', phone: '12345', email: 'shipping.desk@'.str_repeat('a', 40).'.com',
        ));

        expect($this->adapter->createShipment($request)->success)->toBeTrue();

        $body = sentUspsTermsBody();

        expect($body['fromAddress'])->not->toHaveKeys(['phone', 'email'])
            ->and($body['toAddress'])->not->toHaveKey('phone');
    });
});

describe('scrubbing echoed customs IDs from USPS errors (pii-retention/06)', function (): void {
    it('scrubs the recipient tax ID and EIN from a USPS 400 error detail and validation log', function (): void {
        Saloon::fake([
            '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
            InternationalLabel::class => MockResponse::make([
                'error' => [
                    'code' => '400',
                    'message' => 'Bad Request',
                    'errors' => [[
                        'code' => '160999',
                        'detail' => 'Invalid importersReference 98765432100 for Brazil; EIN 123456789 rejected',
                    ]],
                ],
            ], 400),
        ]);
        $handler = new TestHandler;
        Log::extend('usps-validation-scrub', fn (): MonologLogger => new MonologLogger('usps-validation', [$handler]));
        config()->set('logging.channels.usps-validation', ['driver' => 'usps-validation-scrub']);
        Log::forgetChannel('usps-validation');

        $response = $this->adapter->createShipment(uspsTermsRequest(
            uspsTermsFor('BR', DutiesTerms::Ddu),
            uspsTermsAddress('BR'),
            new RecipientTaxId(RecipientTaxIdType::Cpf, '98765432100'),
            ein: '123456789',
        ));

        $logged = json_encode(
            collect($handler->getRecords())
                ->filter(fn ($record): bool => $record->message !== 'LABEL REQUEST')
                ->map(fn ($record): array => [$record->message, $record->context])
                ->all(),
        );

        expect($response->success)->toBeFalse()
            ->and($response->errorMessage)->toBe('Invalid importersReference [REDACTED] for Brazil; EIN [REDACTED] rejected')
            ->and($response->errorMessage)->not->toContain('98765432100')
            ->and($response->errorMessage)->not->toContain('123456789')
            ->and($logged)->toContain('USPS createInternationalShipment API error')
            ->and($logged)->toContain('[REDACTED]')
            ->and($logged)->not->toContain('98765432100')
            ->and($logged)->not->toContain('123456789');
    });

    it('scrubs the recipient tax ID from a USPS 400 fallback message when no errors array is present', function (): void {
        Saloon::fake([
            '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
            InternationalLabel::class => MockResponse::make([
                'error' => [
                    'code' => '400',
                    'message' => 'Rejected tax ID 98765432100 on customs form',
                ],
            ], 400),
        ]);

        $response = $this->adapter->createShipment(uspsTermsRequest(
            uspsTermsFor('BR', DutiesTerms::Ddu),
            uspsTermsAddress('BR'),
            new RecipientTaxId(RecipientTaxIdType::Cpf, '98765432100'),
        ));

        expect($response->success)->toBeFalse()
            ->and($response->errorMessage)->toBe('Rejected tax ID [REDACTED] on customs form')
            ->and($response->errorMessage)->not->toContain('98765432100');
    });

    it('keeps the recipient tax ID and EIN out of the log when a 5xx echoes them', function (): void {
        Saloon::fake([
            '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
            InternationalLabel::class => MockResponse::make('Gateway failure for tax ID 98765432100 and EIN 123456789', 500),
        ]);
        $handler = new TestHandler;
        Log::extend('usps-validation-scrub', fn (): MonologLogger => new MonologLogger('usps-validation', [$handler]));
        config()->set('logging.channels.usps-validation', ['driver' => 'usps-validation-scrub']);
        Log::forgetChannel('usps-validation');

        $thrown = null;

        try {
            $this->adapter->createShipment(uspsTermsRequest(
                uspsTermsFor('BR', DutiesTerms::Ddu),
                uspsTermsAddress('BR'),
                new RecipientTaxId(RecipientTaxIdType::Cpf, '98765432100'),
                ein: '123456789',
            ));
        } catch (ServerException $e) {
            $thrown = $e;
        }

        $logged = json_encode(
            collect($handler->getRecords())
                ->filter(fn ($record): bool => $record->message !== 'LABEL REQUEST')
                ->map(fn ($record): array => [$record->message, $record->context])
                ->all(),
        );

        expect($thrown)->not->toBeNull()
            ->and($logged)->toContain('got no answer')
            ->and($logged)->toContain('[REDACTED]')
            ->and($logged)->not->toContain('98765432100')
            ->and($logged)->not->toContain('123456789');
    });

    it('keeps the recipient tax ID and EIN out of the log and exception when a 200 reply cannot be read', function (): void {
        Saloon::fake([
            '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
            InternationalLabel::class => MockResponse::make(
                body: json_encode(['error' => ['message' => 'Accepted tax ID 98765432100 and EIN 123456789']]),
                status: 200,
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);
        $handler = new TestHandler;
        Log::extend('usps-validation-scrub', fn (): MonologLogger => new MonologLogger('usps-validation', [$handler]));
        config()->set('logging.channels.usps-validation', ['driver' => 'usps-validation-scrub']);
        Log::forgetChannel('usps-validation');

        $thrown = null;

        try {
            $this->adapter->createShipment(uspsTermsRequest(
                uspsTermsFor('BR', DutiesTerms::Ddu),
                uspsTermsAddress('BR'),
                new RecipientTaxId(RecipientTaxIdType::Cpf, '98765432100'),
                ein: '123456789',
            ));
        } catch (UnreadablePurchaseResponseException $e) {
            $thrown = $e;
        }

        $logged = json_encode(
            collect($handler->getRecords())
                ->filter(fn ($record): bool => $record->message !== 'LABEL REQUEST')
                ->map(fn ($record): array => [$record->message, $record->context])
                ->all(),
        );

        expect($thrown)->not->toBeNull()
            ->and($thrown->getMessage())->toContain('[REDACTED]')
            ->and($thrown->getMessage())->not->toContain('98765432100')
            ->and($thrown->getMessage())->not->toContain('123456789')
            ->and($logged)->toContain('could not be read')
            ->and($logged)->toContain('[REDACTED]')
            ->and($logged)->not->toContain('98765432100')
            ->and($logged)->not->toContain('123456789');
    });

    it('keeps the reply out of the default log when a 200 reply cannot be read', function (string $contentType, string $body): void {
        Saloon::fake([
            '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
            InternationalLabel::class => MockResponse::make(body: $body, status: 200, headers: ['Content-Type' => $contentType]),
        ]);
        $handler = new TestHandler;
        Log::extend('default-capture', fn (): MonologLogger => new MonologLogger('default', [$handler]));
        config()->set('logging.channels.default-capture', ['driver' => 'default-capture']);
        config()->set('logging.default', 'default-capture');

        expect(fn () => $this->adapter->createShipment(uspsTermsRequest(
            uspsTermsFor('BR', DutiesTerms::Ddu),
            uspsTermsAddress('BR'),
            new RecipientTaxId(RecipientTaxIdType::Cpf, '98765432100'),
            ein: '123456789',
        )))->toThrow(UnreadablePurchaseResponseException::class);

        $logged = json_encode(collect($handler->getRecords())->map(fn ($record): array => [$record->message, $record->context])->all());

        expect($logged)->toContain('USPS Label')
            ->and($logged)->not->toContain('98765432100')
            ->and($logged)->not->toContain('123456789');
    })->with([
        'JSON error' => ['application/json', json_encode(['error' => ['code' => '400', 'message' => 'Accepted tax ID 98765432100 and EIN 123456789']])],
        'multipart without a label part' => ['multipart/form-data; boundary=cut', "--cut\r\nContent-Type: application/json\r\n\r\n{\"importersReference\":\"98765432100\",\"ein\":\"123456789\"}\r\n--cut--"],
    ]);

    it('scrubs only whole tokens, so a number inside a longer identifier survives', function (): void {
        Saloon::fake([
            '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
            InternationalLabel::class => MockResponse::make([
                'error' => [
                    'code' => '400',
                    'message' => 'Bad Request',
                    'errors' => [[
                        'code' => '160999',
                        'detail' => 'Bad 030388962 for label LN030388962US',
                    ]],
                ],
            ], 400),
        ]);

        $response = $this->adapter->createShipment(uspsTermsRequest(
            uspsTermsFor('DE', DutiesTerms::Ddu),
            ein: '030388962',
        ));

        expect($response->success)->toBeFalse()
            ->and($response->errorMessage)->toBe('Bad [REDACTED] for label LN030388962US');
    });

    it('keeps a rejected Brazil CPF out of the Offer purchase_failure_reason and the configured usps-validation log', function (): void {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);

        $carrier = Carrier::query()->where('name', Carrier::USPS)->first()
            ?? Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
        $service = CarrierService::query()->where('service_code', 'PRIORITY_MAIL_INTERNATIONAL')->first()
            ?? CarrierService::factory()->create([
                'carrier_id' => $carrier->id,
                'name' => 'Priority Mail International',
                'service_code' => 'PRIORITY_MAIL_INTERNATIONAL',
                'active' => true,
            ]);
        $method = ShippingMethod::factory()->create();
        $method->carrierServices()->attach($service->id);

        $client = Client::factory()->create(['exporter_ein' => '123456789']);
        $shipment = Shipment::factory()->create([
            'client_id' => $client->id,
            'company' => null,
            'city' => 'Sao Paulo',
            'state_or_province' => 'SP',
            'postal_code' => '01310-100',
            'country' => 'BR',
            'duties_terms' => DutiesTerms::Ddu->value,
            'recipient_tax_id_type' => RecipientTaxIdType::Cpf,
            'recipient_tax_id' => '98765432100',
            'shipping_method_id' => $method->id,
        ]);
        $package = Package::factory()->for($shipment)->create([
            'box_size_id' => BoxSize::factory()->create()->id,
            'weight' => 2.0,
            'status' => PackageStatus::Unshipped,
        ]);
        $product = Product::factory()->create(['weight' => 0.2, 'client_id' => $client->id]);
        $shipmentItem = ShipmentItem::factory()->create([
            'shipment_id' => $shipment->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'value' => 20.0,
            'transparency' => false,
        ]);
        $package->packageItems()->create([
            'shipment_item_id' => $shipmentItem->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        app(CarrierRegistry::class)->registerInstance(Carrier::USPS, $this->adapter);

        Saloon::fake([
            '*oauth*' => MockResponse::make(['access_token' => 'test_token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            PaymentAuthorization::class => MockResponse::make(['paymentAuthorizationToken' => 'test_payment_token']),
            InternationalLabel::class => MockResponse::make([
                'error' => [
                    'code' => '400',
                    'message' => 'Bad Request',
                    'errors' => [[
                        'code' => '160999',
                        'detail' => 'Invalid importersReference 98765432100 for Brazil; EIN 123456789 rejected',
                    ]],
                ],
            ], 400),
        ]);

        $quoted = quotedDirectly($package, new RateResponse(
            carrier: Carrier::USPS,
            serviceCode: 'PRIORITY_MAIL_INTERNATIONAL',
            serviceName: 'Priority Mail International',
            price: 42.50,
            metadata: ['mailClass' => 'PRIORITY_MAIL_INTERNATIONAL', 'processingCategory' => 'MACHINABLE', 'rateIndicator' => 'SP'],
            carrierAccountId: $this->account->id,
            carrierServiceId: $service->id,
        ));

        Log::forgetChannel('usps-validation');
        $log = storage_path('logs/testing.log');
        $before = is_file($log) ? filesize($log) : 0;

        try {
            $result = app(PackageShippingWorkflow::class)->ship(
                $package,
                new PackageShippingRequest(selectedRate: $quoted, userId: $user->id),
            );
        } finally {
            app(CarrierRegistry::class)->reset();
        }

        clearstatcache();
        $written = (string) file_get_contents($log, offset: $before);
        $offer = ShippingOffer::query()->where('public_id', $quoted->offerId)->firstOrFail();

        expect($result->success)->toBeFalse()
            ->and($result->message)->toContain('Invalid importersReference [REDACTED] for Brazil')
            ->and($result->message)->not->toContain('98765432100')
            ->and($result->message)->not->toContain('123456789')
            ->and($offer->purchase_failure_reason)->toBe('Invalid importersReference [REDACTED] for Brazil; EIN [REDACTED] rejected')
            ->and($offer->purchase_failure_reason)->not->toContain('98765432100')
            ->and($offer->purchase_failure_reason)->not->toContain('123456789')
            ->and($written)->toContain('USPS createInternationalShipment API error')
            ->and($written)->not->toContain('98765432100')
            ->and($written)->not->toContain('123456789');
    });
});
