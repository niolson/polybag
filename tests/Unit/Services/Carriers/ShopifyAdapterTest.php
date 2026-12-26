<?php

use App\Contracts\BlindPurchaseSource;
use App\Contracts\CarrierAdapterInterface;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ServiceInference;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\Enums\AuditAction;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\PostageSourceKind;
use App\Enums\Role;
use App\Enums\VoidReason;
use App\Exceptions\Carriers\ShopifyLabelPurchaseException;
use App\Exceptions\LabelNotRecoverableException;
use App\Exceptions\PurchaseNotResolvableException;
use App\Exceptions\ShopifyDeclaredWeightException;
use App\Http\Integrations\Shopify\Requests\GraphQL;
use App\Models\AuditLog;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingOffer;
use App\Models\SourceServiceMapping;
use App\Models\User;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PackageShipping\PurchaseLock;
use App\Services\PostageSources\OfferStore;
use App\Services\PostageSources\UnresolvedPurchaseResolver;
use App\Services\ServiceInference\ServiceInferrer;
use App\Services\ShopifyGoodsFingerprint;
use App\Services\ShopifyShippingLabelService;
use Illuminate\Support\Facades\Http;
use Saloon\Exceptions\Request\ServerException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

/**
 * Synthetic IMpbs, built the way `ServiceInferenceTest` builds them. Named apart
 * from that file's constants deliberately: these are globals, and Paratest puts
 * two test files in one worker process often enough that a shared name is a
 * redeclaration error rather than a rare one.
 * a real
 * application identifier and service type code over an all-nines Mailer ID, with
 * a genuine mod-10 check digit so the validation rung actually runs. STC 001 is
 * USPS Ground Advantage in the June 2026 appendix; 999 names no product.
 *
 * `SHOPIFY_IMPB_UPS_GROUND_SAVER` is not synthetic -- it is the number off a real
 * Shopify-bought UPS Ground Saver label, kept because the consolidator case
 * arrives on Shopify's default selection rather than as an edge case.
 */
const SHOPIFY_IMPB_GROUND_ADVANTAGE = '9300199999999900000011';
const SHOPIFY_IMPB_STC_NAMING_NO_PRODUCT = '9299999999999900000036';
const SHOPIFY_IMPB_UPS_GROUND_SAVER = '92612903368162541515909494';
const SHOPIFY_UPS_1Z_GROUND_SAVER = '1Z28X87GYW27798425';

beforeEach(function (): void {
    $this->adapter = new ShopifyAdapter;
});

it('is configured only while an active Shopify data source exists', function (): void {
    expect($this->adapter->isConfigured())->toBeFalse();

    $source = createShopifyDataSource();

    expect($this->adapter->isConfigured())->toBeTrue();

    $source->update(['active' => false]);

    expect($this->adapter->isConfigured())->toBeFalse();
});

it('does not quote at all', function (): void {
    // ADR-0003 decision 6: a source that cannot state a carrier, a service or a
    // price has no business returning something shaped like a rate.
    expect($this->adapter)->not->toBeInstanceOf(CarrierAdapterInterface::class)
        ->and($this->adapter)->toBeInstanceOf(BlindPurchaseSource::class)
        ->and(method_exists($this->adapter, 'getRates'))->toBeFalse()
        ->and(method_exists($this->adapter, 'resolvePreSelectedRate'))->toBeFalse();
});

it('advertises cataloged selections as priceless offers for a Shopify-sourced package', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);

    $offers = $this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto', 'usps:GroundAdvantage', 'usps:NotMapped']);
    $groundAdvantage = CarrierService::where('service_code', 'USPS_GROUND_ADVANTAGE')->sole();

    // A code with no mapping is no offer: Shopify sells catalog services.
    expect($offers)->toHaveCount(2)
        ->and($offers->pluck('serviceCode')->all())->toBe(['auto', 'usps:GroundAdvantage'])
        ->and($offers->every(fn (BlindPurchaseOffer $offer): bool => $offer->source === 'Shopify'))->toBeTrue()
        ->and($offers->first()->sourceLabel)->toBe('Shopify Shipping')
        ->and($offers->first()->selectionLabel)->toBe("Shopify's choice")
        ->and($offers->first()->isSourceChoice())->toBeTrue()
        ->and($offers->first()->postageDataSourceId)->toBe($package->shipment->data_source_id)
        // The requested service is the catalog's, with its carrier.
        ->and($offers->last()->carrierServiceId)->toBe($groundAdvantage->id)
        ->and($offers->last()->carrierId)->toBe($groundAdvantage->carrier_id)
        ->and($offers->last()->selectionLabel)->toBe('USPS Ground Advantage');
});

it('advertises nothing from a connection that does not sell postage', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toBeEmpty();
});

it('advertises from a connection that sells postage', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    setSellsPostage($package, true);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toHaveCount(1);
});

it('advertises nothing for a package that has no Shopify fulfillment order', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage(['metadata' => []]);
    allowBlindPurchase($package);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toBeEmpty();
});

it('advertises nothing once the Shopify data source is deactivated', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);
    $package->shipment->dataSource->update(['active' => false]);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package->fresh()), ['auto']))->toBeEmpty();
});

it('advertises nothing once another package on the shipment has shipped', function (): void {
    // One fulfillment order buys one label, and the fulfillment order is
    // recorded on the shipment — so the second package would ask Shopify to
    // fulfill what it has already fulfilled.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);
    Package::factory()->shipped()->create(['shipment_id' => $package->shipment_id]);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toBeEmpty();
});

it('still advertises when the shipment\'s other label was voided', function (): void {
    // Voiding reopens the fulfillment order, so there is a label to buy again.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);
    Package::factory()->shipped()->create([
        'shipment_id' => $package->shipment_id,
        'status' => PackageStatus::Void,
    ]);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toHaveCount(1);
});

it('advertises nothing while a sibling package holds a label bought by an earlier attempt', function (): void {
    // The dangerous case, and the one status alone misses: Shopify has sold the
    // label and the shop has been charged, but the download failed, so the
    // sibling is still `Unshipped`. The unaccounted offer is the evidence.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);
    $sibling = Package::factory()->create([
        'shipment_id' => $package->shipment_id,
        'status' => PackageStatus::Unshipped,
    ]);
    ShippingOffer::factory()->priceless()->consumed()->create([
        'package_id' => $sibling->id,
        'postage_data_source_id' => $package->shipment->data_source_id,
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
    ]);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toBeEmpty();
});

it('advertises nothing while a sibling package has a purchase still in flight', function (): void {
    // Persisted the moment Shopify accepts the mutation, before any label
    // exists. A purchase nobody has resolved yet is still a purchase.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);
    $sibling = Package::factory()->create([
        'shipment_id' => $package->shipment_id,
        'status' => PackageStatus::Unshipped,
    ]);
    ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
        'package_id' => $sibling->id,
        'postage_data_source_id' => $package->shipment->data_source_id,
        'purchase_context' => [ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY => 'gid://shopify/ShippingLabelPurchaseResult/1'],
    ]);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toBeEmpty();
});

it('advertises again once a voided sibling has had its purchase markers cleared', function (): void {
    // What `ShopifyFulfillmentSynchronizer::applyVoid()` leaves behind: void
    // status, no markers, fulfillment order reopened at Shopify.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);
    Package::factory()->shipped()->create([
        'shipment_id' => $package->shipment_id,
        'status' => PackageStatus::Void,
        'metadata' => ['shopify_tracking_company' => 'USPS'],
    ]);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toHaveCount(1);
});

it('still advertises when the shipment\'s other package is an open draft', function (): void {
    // Two drafts is a packing state, not a purchase collision.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    allowBlindPurchase($package);
    Package::factory()->create([
        'shipment_id' => $package->shipment_id,
        'status' => PackageStatus::Unshipped,
    ]);

    expect($this->adapter->blindPurchaseOffers(RateRequest::fromPackage($package), ['auto']))->toHaveCount(1);
});

it('refuses to buy from a request that carries a rate instead of a blind purchase', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    $response = $this->adapter->createShipment(ShipRequest::fromPackageAndRate($package, new RateResponse(
        carrier: 'Shopify',
        serviceCode: 'auto',
        serviceName: "Shopify's choice",
        price: 0.0,
        priceUnknown: true,
    )));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('blind purchase');
});

it('offers only the Ground Saver tier that matches the package weight', function (float $weight, array $expected): void {
    // UPS quotes exactly one of 92/93 for a parcel, by weight. A blind offer has
    // no rate to filter, so advertising both would show the packer two lines
    // with nothing to choose between them, one certain to fail after the
    // purchase is confirmed.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $package->update(['weight' => $weight]);
    allowBlindPurchase($package);

    $offers = $this->adapter->blindPurchaseOffers(
        RateRequest::fromPackage($package->fresh()),
        ['ups_shipping:92', 'ups_shipping:93', 'usps:GroundAdvantage'],
    );

    expect($offers->pluck('serviceCode')->all())->toBe($expected);
})->with([
    'under a pound' => [0.3, ['ups_shipping:92', 'usps:GroundAdvantage']],
    'exactly a pound goes to the upper tier' => [1.0, ['ups_shipping:93', 'usps:GroundAdvantage']],
    'over a pound' => [5.0, ['ups_shipping:93', 'usps:GroundAdvantage']],
]);

it('withdraws both Ground Saver tiers when the package has no weight', function (): void {
    // Nothing can be bought without a weight — Shopify answers TOTAL_WEIGHT_ZERO
    // — so guessing a tier would only move the failure later.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $package->update(['weight' => 0]);
    allowBlindPurchase($package);

    $offers = $this->adapter->blindPurchaseOffers(
        RateRequest::fromPackage($package->fresh()),
        ['ups_shipping:92', 'ups_shipping:93', 'usps:GroundAdvantage'],
    );

    expect($offers->pluck('serviceCode')->all())->toBe(['usps:GroundAdvantage']);
});

it('names a requested service by its carrier without saying the carrier twice', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $package->update(['weight' => 0.5]);
    allowBlindPurchase($package);

    $offers = $this->adapter->blindPurchaseOffers(
        RateRequest::fromPackage($package->fresh()),
        ['usps:GroundAdvantage', 'ups_shipping:92'],
    );

    expect($offers->pluck('selectionLabel')->all())->toBe(['USPS Ground Advantage', 'UPS Ground Saver']);
});

it('splits a service code into the parts Shopify selects a rate with', function (): void {
    // Confirmed pairs, not invented ones: Shopify finds no rate for
    // `usps_ground_advantage` and one for `GroundAdvantage`, and reads UPS's
    // numeric codes as they stand.
    expect($this->adapter->splitServiceCode('usps:GroundAdvantage'))->toBe(['usps', 'GroundAdvantage'])
        ->and($this->adapter->splitServiceCode('ups_shipping:92'))->toBe(['ups_shipping', '92'])
        ->and($this->adapter->splitServiceCode('auto'))->toBe([null, null])
        ->and($this->adapter->splitServiceCode('usps:'))->toBe([null, null]);
});

it('buys a label and reports the format Shopify chose', function (string $shopifyFormat, string $expectedFormat): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased($shopifyFormat)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->success)->toBeTrue()
        ->and($response->trackingNumber)->toBe('9400111899223197428490')
        ->and($response->labelFormat)->toBe($expectedFormat)
        ->and(base64_decode($response->labelData))->toBe('LABEL-BYTES')
        ->and($response->carrier)->toBe('USPS')
        ->and($response->sourceLabelReference)->toBe($response->metadata['shopify_shipping_label_id']);
})->with([
    'PDF' => ['PDF', 'pdf'],
    'ZPL' => ['ZPL', 'zpl'],
]);

it('downloads the customs form an international purchase returns as a second document', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased(withCustomsForm: true)),
    ]);
    Http::fake([
        '*/customs/*' => Http::response('COMMERCIAL-INVOICE'),
        '*' => Http::response('LABEL-BYTES'),
    ]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    // The document, not just a link to it: printing it must not depend on a
    // Shopify-hosted URL staying fetchable.
    expect(base64_decode($response->customsFormData))->toBe('COMMERCIAL-INVOICE')
        ->and($response->metadata['shopify_customs_form_url'])->toBe('https://cdn.shopify.test/customs/1.pdf');

    $package->markShipped($response, $response->postageSource);

    expect(base64_decode($package->refresh()->customs_form_data))->toBe('COMMERCIAL-INVOICE');
});

it('keeps a purchase whose customs form could not be downloaded', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased(withCustomsForm: true)),
    ]);
    Http::fake([
        '*/customs/*' => Http::response('gone', 500),
        '*' => Http::response('LABEL-BYTES'),
    ]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    // Unlike the label, the paper half is not worth failing a purchase Shopify
    // has already charged for — the URL stays recorded so the form can be
    // printed from the Shopify admin instead.
    expect($response->success)->toBeTrue()
        ->and($response->customsFormData)->toBeNull()
        ->and($response->metadata['shopify_customs_form_url'])->toBe('https://cdn.shopify.test/customs/1.pdf');
});

it('leaves the customs form empty for a purchase that returned no second document', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->success)->toBeTrue()
        ->and($response->customsFormData)->toBeNull();
});

it('records no cost, because Shopify never reports what a label cost', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->cost)->toBeNull();

    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->cost)->toBeNull();
});

it('records the postage as bought through the shipment\'s Shopify data source', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->postageSource)->toBe(PostageSource::PostageDataSource)
        ->and($response->postageDataSourceId)->toBe($package->shipment->data_source_id)
        ->and($response->carrierAccountId)->toBeNull();

    $package->markShipped($response, $response->postageSource);
    $package->refresh();

    expect($package->postage_source)->toBe(PostageSource::PostageDataSource)
        ->and($package->postage_data_source_id)->toBe($package->shipment->data_source_id)
        ->and($package->carrier_account_id)->toBeNull();
});

it('sends the chosen carrier and service as a preferred rate selection', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $this->adapter->createShipment(shopifyShipRequest($package, 'usps:usps_ground_advantage'));

    Saloon::assertSent(function (GraphQL $request): bool {
        $selection = $request->body()->all()['variables']['input']['preferredRateSelection'] ?? null;

        return $selection === ['carrierCode' => 'usps', 'serviceCode' => 'usps_ground_advantage'];
    });
});

it('leaves the rate to Shopify when the auto service is chosen', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $this->adapter->createShipment(shopifyShipRequest($package));

    Saloon::assertSent(function (GraphQL $request): bool {
        $body = $request->body()->all();

        return ! isset($body['variables']['input']) || ! array_key_exists('preferredRateSelection', $body['variables']['input']);
    });
});

it('reports the validation error when Shopify rejects the purchase', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make([
            'data' => [
                'shippingLabelPurchase' => [
                    'shippingLabelPurchaseResult' => null,
                    'userErrors' => [[
                        'field' => null,
                        'code' => 'TERMS_OF_SERVICE_NOT_ACCEPTED',
                        'message' => 'Shopify Shipping terms of service have not been accepted.',
                    ]],
                ],
            ],
        ]),
    ]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('terms of service');
});

it('reports the carrier failure when the purchase job fails', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make([
            'data' => [
                'node' => [
                    'id' => 'gid://shopify/ShippingLabelPurchaseResult/1',
                    'status' => 'PURCHASE_FAILED',
                    'done' => true,
                    'errors' => [['code' => 'CARRIER_NOT_AVAILABLE', 'message' => 'The carrier is not available for this label.']],
                    'shippingLabels' => [],
                ],
            ],
        ]),
    ]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('carrier is not available');
});

it('refuses to buy a label for a shipment that did not come from Shopify', function (): void {
    seedShopifyCarrierServices();
    $package = Package::factory()->create(['shipment_id' => Shipment::factory()->create()]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('active Shopify connection');
});

it('records the carrier Shopify actually picked, not the one that was asked for', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // Asked for USPS; Shopify bought DHL eCommerce, a carrier PolyBag has
        // no account with and no cataloged service for.
        MockResponse::make(purchasePurchased('PDF', 'DHL eCommerce')),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:usps_ground_advantage'));

    expect($response->carrier)->toBe('DHL eCommerce')
        ->and($response->metadata['shopify_tracking_company'])->toBe('DHL eCommerce')
        ->and($response->metadata['shopify_requested_service_code'])->toBe('usps:usps_ground_advantage');

    $package->markShipped($response, $response->postageSource);
    $package->refresh();

    expect($package->carrier)->toBe('DHL eCommerce')
        ->and($package->isShopifyShipped())->toBeTrue()
        ->and($package->metadata['shopify_shipping_label_id'])->toBe('gid://shopify/ShippingLabel/1');
});

it('translates the carrier code Shopify reports into a carrier name', function (): void {
    seedShopifyCarrierServices();
    $ups = Carrier::where('name', Carrier::UPS)->sole();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // `trackingInfo.company` on a ShippingLabel is Shopify's own carrier
        // code, not a carrier name. Recorded raw it reached a shipped package as
        // `ups_shipping` and normalized to nothing, leaving a UPS parcel with no
        // carrier of record.
        MockResponse::make(purchasePurchased('PDF', 'ups_shipping')),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->carrier)->toBe('UPS')
        // The raw string stays in metadata: it is the record of what Shopify said.
        ->and($response->metadata['shopify_tracking_company'])->toBe('ups_shipping');

    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->normalizedCarrier?->is($ups))->toBeTrue();
});

it('leaves a carrier Shopify names rather than codes alone', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased('PDF', 'DHL eCommerce')),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    expect($this->adapter->createShipment(shopifyShipRequest($package))->carrier)->toBe('DHL eCommerce');
});

it('leaves the service unknown and keeps the selection as a requested preference', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // A service type code naming no product, over label bytes with no text
        // in them: both rungs run and neither concludes.
        MockResponse::make(purchasePurchased(trackingNumber: SHOPIFY_IMPB_STC_NAMING_NO_PRODUCT)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:usps_ground_advantage'));

    expect($response->service)->toBeNull()
        ->and($response->serviceInferred)->toBeFalse()
        ->and($response->requestedService)->toBe('USPS Ground Advantage');

    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->service)->toBeNull()
        ->and($package->requested_service)->toBe('USPS Ground Advantage')
        // Nothing to publish outward: a preference is not a purchase.
        ->and($package->confirmedService())->toBeNull();
});

it('infers the service from the label at purchase time, and records how it was inferred', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased(trackingNumber: SHOPIFY_IMPB_GROUND_ADVANTAGE)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:usps_ground_advantage'));

    // Shopify reported no service; the IMpb's service type code did.
    expect($response->service)->toBe('USPS Ground Advantage')
        ->and($response->serviceInferred)->toBeTrue()
        // The preference survives beside the inference rather than being
        // replaced by it: what was asked for and what was derived are different
        // facts, and a selection Shopify ignored has to stay visible.
        ->and($response->requestedService)->toBe('USPS Ground Advantage');

    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->service)->toBe('USPS Ground Advantage')
        ->and($package->serviceIsInferred())->toBeTrue()
        // ADR-0003 decision 7: however good the inference, it is ours and never
        // the postage source's, so nothing publishes it outward.
        ->and($package->confirmedService())->toBeNull();
});

it('falls back to the honored selection when the number and the label both decline', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // A service type code naming no product, over label bytes with no text:
        // both artifact rungs decline, and the pair Shopify honored is what is
        // left. Shopify names the carrier, which is what vouches for the pair.
        MockResponse::make(purchasePurchased(trackingNumber: SHOPIFY_IMPB_STC_NAMING_NO_PRODUCT)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:GroundAdvantage'));

    expect($response->service)->toBe('USPS Ground Advantage')
        ->and($response->serviceInferred)->toBeTrue()
        ->and($response->requestedService)->toBe('USPS Ground Advantage');

    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->service)->toBe('USPS Ground Advantage')
        ->and($package->serviceIsInferred())->toBeTrue()
        // Still ours, still not published.
        ->and($package->confirmedService())->toBeNull();
});

it('does not let the selection vouch for itself when Shopify omits the tracking company', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // No company: the carrier of record is filled in from the request, so
        // the selection's carrier check would be checking the request against
        // itself. The ladder does not get the pair.
        MockResponse::make(purchasePurchased(company: null, trackingNumber: SHOPIFY_IMPB_STC_NAMING_NO_PRODUCT)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:GroundAdvantage'));

    expect($response->carrier)->toBe('USPS')
        ->and($response->service)->toBeNull()
        ->and($response->serviceInferred)->toBeFalse();
});

it('does not let a voided label\'s carrier vouch for the selection on the label bought after it', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    // First label: Shopify names the carrier, so the selection is honored and
    // the purchase says so.
    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased(trackingNumber: SHOPIFY_IMPB_STC_NAMING_NO_PRODUCT)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:GroundAdvantage'));
    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->metadata['shopify_honored_selection'])->toBe('usps:GroundAdvantage');

    // Void it the way `ShopifyFulfillmentSynchronizer::applyVoid()` does: the
    // label identifiers go, so the next purchase cannot recover this label, and
    // the rest of the metadata -- the tracking company included -- survives.
    $package->metadata = collect($package->metadata)
        ->except(['shopify_shipping_label_id', 'shopify_purchase_result_id', 'shopify_label_document_url', 'shopify_customs_form_url'])
        ->all();
    $package->save();
    $package->clearShipping(VoidReason::VoidedUpstream);

    expect($package->refresh()->metadata['shopify_tracking_company'])->toBe('USPS');

    // Second label, same selection, but this time Shopify omits the carrier.
    // The stale `shopify_tracking_company` from the first label is still in
    // metadata; it must not stand in for this purchase's.
    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased(company: null, trackingNumber: SHOPIFY_IMPB_STC_NAMING_NO_PRODUCT)),
    ]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:GroundAdvantage'));
    $package->markShipped($response, $response->postageSource);
    $package->refresh();

    expect($package->service)->toBeNull()
        ->and($package->metadata['shopify_honored_selection'])->toBeNull()
        // And the historical re-run path reads the same answer off the row.
        ->and(app(ServiceInferrer::class)->infer($package)->isResolved())->toBeFalse();
});

it('reads the label bytes at purchase time, before the retention period can null them', function (): void {
    seedShopifyCarrierServices();
    Carrier::firstOrCreate(['name' => 'DHL eCommerce'], ['active' => true]);
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // A tracking number the first rung cannot read, so the label is the
        // only thing left that can answer. The fixture stands in for label
        // bytes carrying readable text -- what is under test is that the hook
        // reads `label_data` during the purchase, not the label's format.
        MockResponse::make(purchasePurchased(company: 'DHL eCommerce', trackingNumber: SHOPIFY_IMPB_STC_NAMING_NO_PRODUCT)),
    ]);
    Http::fake(['*' => Http::response(file_get_contents(__DIR__.'/../../../Fixtures/Labels/dhl-ecommerce-ground.zpl'))]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->service)->toBe('DHL SmartMail Parcel Ground')
        ->and($response->serviceInferred)->toBeTrue();
});

it('declines the IMpb on a Shopify UPS label rather than decoding the last mile', function (): void {
    seedShopifyCarrierServices();
    Carrier::firstOrCreate(['name' => 'UPS'], ['active' => true]);
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // The real Ground Saver label Shopify's `auto` selection bought: a
        // genuine 26-digit IMpb whose service type code names the USPS last
        // mile, not the UPS service the customer bought. Decoding it would be a
        // validated wrong answer, so the consolidator guard stops rung 1.
        MockResponse::make(purchasePurchased(company: 'UPS', trackingNumber: SHOPIFY_IMPB_UPS_GROUND_SAVER)),
    ]);
    // And rung 2 has nothing to read: UPS's API produces GIF or ZPL and never
    // PDF, so a Shopify UPS label is a wrapped raster with no text layer at all.
    Http::fake(['*' => Http::response('%PDF-1.4 no text layer')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->success)->toBeTrue()
        ->and($response->service)->toBeNull()
        ->and($response->serviceInferred)->toBeFalse();
});

it('still returns the bought label when inference itself throws', function (): void {
    // Shopify has already bought and charged for the label by the time the
    // ladder runs. Losing the ShipResponse here would leave the package unshipped
    // against postage the merchant has paid for, so a broken ruleset has to cost
    // the service value and nothing else.
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    app()->bind(ServiceInferrer::class, fn (): ServiceInferrer => new class extends ServiceInferrer
    {
        public function __construct() {}

        public function inferFrom(?string $carrierName, ?string $trackingNumber, ?string $labelData, ?string $requestedSelection = null): ServiceInference
        {
            throw new RuntimeException('ruleset table is missing');
        }
    });

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased(trackingNumber: SHOPIFY_IMPB_GROUND_ADVANTAGE)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->success)->toBeTrue()
        ->and($response->trackingNumber)->toBe(SHOPIFY_IMPB_GROUND_ADVANTAGE)
        ->and($response->service)->toBeNull()
        ->and($response->serviceInferred)->toBeFalse();

    // And the package still ships, which is the outcome that actually matters.
    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->status)->toBe(PackageStatus::Shipped)
        ->and($package->tracking_number)->toBe(SHOPIFY_IMPB_GROUND_ADVANTAGE);
});

it('infers Ground Saver from the 1Z Shopify actually reports for a UPS label', function (): void {
    seedShopifyCarrierServices();
    Carrier::firstOrCreate(['name' => 'UPS'], ['active' => true]);
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // `trackingInfo.number` carries the 1Z, not the IMpb also printed on the
        // label -- so the rung that can answer is the one that gets the number.
        MockResponse::make(purchasePurchased(company: 'UPS', trackingNumber: SHOPIFY_UPS_1Z_GROUND_SAVER)),
    ]);
    // Still a raster with no text in it. Rung 1 is the whole ladder here.
    Http::fake(['*' => Http::response('%PDF-1.4 no text layer')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->service)->toBe('UPS Ground Saver')
        ->and($response->serviceInferred)->toBeTrue();
});

it('never lets an inference overwrite a service the postage source confirmed', function (): void {
    // The ladder only ever runs where Shopify reported nothing. A package that
    // already carries a confirmed service is one our own carrier account sold,
    // and `Package::recordInferredService()` refuses it -- asserted here so the
    // purchase-time hook cannot become a second way in.
    $package = Package::factory()->create([
        'service' => 'Priority Mail',
    ]);

    $changed = $package->recordInferredService(
        ServiceInference::resolved('USPS Ground Advantage', 'usps-impb-stc')
    );

    expect($changed)->toBeFalse()
        ->and($package->refresh()->service)->toBe('Priority Mail')
        ->and($package->serviceIsInferred())->toBeFalse();
});

it('records no requested preference when the rate was left to Shopify', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->requestedService)->toBeNull()
        ->and($response->serviceInferred)->toBeFalse();
});

it('uses the requested carrier code when Shopify omits the tracking company', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased('PDF', null)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package, 'usps:usps_ground_advantage'));

    expect($response->carrier)->toBe('USPS');
});

it('leaves the carrier unknown when Shopify omits it for an automatic purchase', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased('PDF', null)),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));

    expect($response->carrier)->toBeNull();
});

it('keeps the metadata a package already carried when recording a Shopify label', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $package->update(['metadata' => ['packed_by_station' => 'bench-3']]);

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->createShipment(shopifyShipRequest($package));
    $package->markShipped($response, $response->postageSource);

    expect($package->refresh()->metadata)
        ->toHaveKey('packed_by_station', 'bench-3')
        ->toHaveKey('shopify_shipping_label_id');
});

it('keeps a purchase that Shopify completed when the label download fails', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package);

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('gone', 500)]);

    expect(fn () => $this->adapter->createShipment(shopifyShipRequest($package, offer: $offer)))
        ->toThrow(fn (ShopifyLabelPurchaseException $e): bool => $e->purchaseMayExist);

    // Shopify charged for this label and created the fulfillment. Keeping its
    // ID on the offer ensures the next attempt recovers it rather than paying twice.
    $offer->refresh();
    expect($offer->purchase_reference)->toBe('gid://shopify/ShippingLabel/1')
        ->and($offer->purchase_context[ShopifyShippingLabelService::LABEL_DOCUMENT_URL_KEY] ?? null)->not->toBeNull()
        ->and($offer->purchase_context)->not->toHaveKey(ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY)
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package))->toBeTrue();
});

it('records the purchase before polling, so a timeout leaves something to resume', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package);
    config(['services.shopify.label_poll_attempts' => 1, 'services.shopify.label_poll_interval_ms' => 0]);

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        // Still pending when the attempts run out.
        MockResponse::make(['data' => ['node' => [
            'id' => 'gid://shopify/ShippingLabelPurchaseResult/1',
            'status' => 'PENDING_PURCHASE', 'done' => false, 'errors' => [], 'shippingLabels' => [],
        ]]]),
    ]);

    expect(fn () => $this->adapter->createShipment(shopifyShipRequest($package, offer: $offer)))
        ->toThrow(fn (ShopifyLabelPurchaseException $e): bool => $e->purchaseMayExist);

    // Shopify is buying a label right now. Without this on the offer, a retry
    // would send a second purchase mutation.
    expect($offer->refresh()->purchase_context[ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY] ?? null)
        ->toBe('gid://shopify/ShippingLabelPurchaseResult/1')
        ->and($offer->purchase_context[ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY] ?? null)
        ->toBe('gid://shopify/FulfillmentOrder/12345')
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package))->toBeTrue();
});

it('resumes an in-flight purchase rather than buying a second label', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package, [
        'purchase_context' => [ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY => 'gid://shopify/ShippingLabelPurchaseResult/1'],
    ]);

    Saloon::fake([
        MockResponse::make(purchasePurchased()),
        MockResponse::make(fulfillmentLookup([unrecordedShopifyFulfillment()])),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer));

    expect($response)->not->toBeNull()
        ->and($response->success)->toBeTrue()
        ->and($response->trackingNumber)->toBe('9400111899223197428490');

    Saloon::assertSentCount(2);
    Saloon::assertSent(fn (GraphQL $request): bool => ! str_contains($request->body()->all()['query'], 'shippingLabelPurchase'));

    // Superseded by the label ID, so it can never be resumed a second time.
    $offer->refresh();
    expect($offer->purchase_reference)->toBe('gid://shopify/ShippingLabel/1')
        ->and($offer->purchase_context ?? [])->not->toHaveKey(ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY);
});

it('allows a fresh purchase after Shopify reports the job failed', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package, [
        'purchase_context' => [ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY => 'gid://shopify/ShippingLabelPurchaseResult/1'],
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['node' => [
            'id' => 'gid://shopify/ShippingLabelPurchaseResult/1',
            'status' => 'PURCHASE_FAILED', 'done' => true,
            'errors' => [['code' => 'CARRIER_NOT_AVAILABLE', 'message' => 'The carrier is not available for this label.']],
            'shippingLabels' => [],
        ]]]),
    ]);

    $response = $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer));

    // Terminal failure returned as a failed ShipResponse so the workflow settles the offer.
    expect($response)->not->toBeNull()
        ->and($response->success)->toBeFalse()
        ->and($response->errorMessage)->toContain('The carrier is not available');
});

it('recovers the label already bought instead of buying a second one', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['shippingLabel' => purchasePurchased()['data']['node']['shippingLabels'][0]]]),
        MockResponse::make(fulfillmentLookup([unrecordedShopifyFulfillment()])),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer));

    expect($response)->not->toBeNull()
        ->and($response->success)->toBeTrue()
        ->and($response->trackingNumber)->toBe('9400111899223197428490')
        ->and(base64_decode($response->labelData))->toBe('LABEL-BYTES');

    // One label read and one fulfillment void check, no purchase.
    Saloon::assertSentCount(2);
    Saloon::assertSent(function (GraphQL $request): bool {
        return ! str_contains($request->body()->all()['query'], 'shippingLabelPurchase');
    });
});

it('refuses to buy again when a bought label can no longer be read', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
    ]);

    Saloon::fake([MockResponse::make(['data' => ['shippingLabel' => null]])]);

    expect(fn () => $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer)))
        ->toThrow(LabelNotRecoverableException::class, 'already bought');
});

/**
 * Shopify builds the customs declaration from its own catalog and refuses a
 * label whose `totalWeight` falls below the sum of it, reporting the refusal as
 * `UNKNOWN_ERROR` after the box is taped shut. The numbers throughout are the
 * ones from package 207: a 0.15 lb box against 1.76 + 0.53 lb of declared goods.
 */
it('withholds an international purchase whose box weighs less than Shopify declares', function (): void {
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(0.15);

    Saloon::fake([MockResponse::make(declaredItemWeights([[1.76, 1], [0.53, 1]]))]);

    $withheld = withheldPurchase(fn () => $this->adapter->createShipment(shopifyShipRequest($package)));

    expect($withheld->declaredWeight)->toBe(2.29)
        ->and($withheld->packageWeight)->toBe(0.15)
        ->and($withheld->getMessage())->toContain('2.29 lb')
        ->and($withheld->getMessage())->toContain('0.15 lb')
        // The fix is somewhere else, and the message has to say where.
        ->and($withheld->getMessage())->toContain('Shopify admin')
        ->and($withheld->getMessage())->toContain('not from the scale');

    // Withheld, not attempted: a purchase that fails closes the fulfillment
    // order and forces a repoint (issue `18`), which is the cost of finding
    // this out from Shopify instead.
    Saloon::assertSent(fn (GraphQL $request): bool => ! str_contains($request->body()->all()['query'], 'shippingLabelPurchase'));
});

it('buys at the declared weight when the box falls short by less than the tolerance', function (): void {
    // Physically a packed box outweighs its contents, so a hundredth of a pound
    // the wrong way is the scale, not the catalog — and Shopify will not take
    // the reading either way.
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(2.28);

    Saloon::fake([
        MockResponse::make(declaredItemWeights([[1.76, 1], [0.53, 1]])),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    expect($this->adapter->createShipment(shopifyShipRequest($package))->success)->toBeTrue();

    Saloon::assertSent(fn (GraphQL $request): bool => sentTotalWeight($request) === 2.29);
});

it('sends the scale weight when the box outweighs what Shopify declares', function (): void {
    // The relation is `>=`, not `==`, and it had to be — fragile goods carry a
    // lot of packaging. Confirmed by purchase on shipment 6763: 6.11 lb of
    // declared goods in an 8.5 lb box bought `PURCHASED` on the first attempt.
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(3.4);

    Saloon::fake([
        MockResponse::make(declaredItemWeights([[1.76, 1], [0.53, 1]])),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $this->adapter->createShipment(shopifyShipRequest($package));

    Saloon::assertSent(fn (GraphQL $request): bool => sentTotalWeight($request) === 3.4);
});

it('multiplies the declared unit weight by the quantity being fulfilled', function (): void {
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(1.0);

    Saloon::fake([MockResponse::make(declaredItemWeights([[0.5, 3]]))]);

    expect(withheldPurchase(fn () => $this->adapter->createShipment(shopifyShipRequest($package)))->declaredWeight)
        ->toBe(1.5);
});

it('sends the scale weight unchanged once the operator has insisted', function (): void {
    // Nothing is over-declared by insisting. What it buys is the case PolyBag
    // cannot see: a catalog corrected between the refusal and the retry.
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(0.15);

    Saloon::fake([
        MockResponse::make(declaredItemWeights([[1.76, 1], [0.53, 1]])),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $request = shopifyShipRequest($package)->withDeclaredWeightOverride();

    expect($this->adapter->createShipment($request)->success)->toBeTrue();

    Saloon::assertSent(fn (GraphQL $r): bool => sentTotalWeight($r) === 0.15);
});

it('never asks what Shopify will declare for a domestic purchase', function (): void {
    // No customs declaration, no item weights to contradict — which is why this
    // went unseen until the first international label.
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $package->update(['weight' => 0.15]);

    Saloon::fake([
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    expect($this->adapter->createShipment(shopifyShipRequest($package->fresh()))->success)->toBeTrue();

    Saloon::assertNotSent(fn (GraphQL $request): bool => str_contains($request->body()->all()['query'], 'ShopifyDeclaredItemWeight'));
});

it('does not withhold a purchase on the strength of a line-item page it could not finish reading', function (): void {
    // A truncated page is no answer rather than a smaller sum. Grounding
    // shipments over a paging limit would be a worse failure than the one this
    // check exists to prevent.
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(0.15);

    Saloon::fake([
        MockResponse::make(declaredItemWeights([[1.76, 1]], hasNextPage: true)),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    expect($this->adapter->createShipment(shopifyShipRequest($package))->success)->toBeTrue();

    Saloon::assertSent(fn (GraphQL $r): bool => sentTotalWeight($r) === 0.15);
});

it('falls back to the order-time weight when the live catalog is denied', function (): void {
    // A token without `read_products` cannot traverse `lineItem.variant`, and
    // Shopify nulls the field rather than the response. The snapshot rides on
    // the same request precisely so the check survives that, degraded rather
    // than gone.
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(0.15);

    Saloon::fake([
        MockResponse::make(declaredItemWeights([[1.76, 1], [0.53, 1]], deniedLive: true)),
    ]);

    expect(withheldPurchase(fn () => $this->adapter->createShipment(shopifyShipRequest($package)))->declaredWeight)
        ->toBe(2.29);
});

it('never fails a purchase because it could not read what Shopify will declare', function (): void {
    // This read decides whether to *withhold*, so a failure to make it must
    // cost the check and nothing else. Throwing would turn a missing scope into
    // a failed purchase on every international label — the same failure, in the
    // same place, as the defect the check exists to prevent.
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(0.15);

    Saloon::fake([
        MockResponse::make(['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]]]),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    expect($this->adapter->createShipment(shopifyShipRequest($package))->success)->toBeTrue();

    Saloon::assertSent(fn (GraphQL $r): bool => sentTotalWeight($r) === 0.15);
});

it('prefers the live catalog weight over the order-time snapshot', function (): void {
    // The reason both are asked for. A merchant who corrects a product weight
    // after a refusal has to be able to retry successfully, and the snapshot
    // still names the weight the order was placed at.
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(3.0);

    Saloon::fake([
        // Catalog corrected down to 1.0; the order still remembers 9.0.
        MockResponse::make(declaredItemWeights([[1.0, 1]], snapshot: [9.0])),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    expect($this->adapter->createShipment(shopifyShipRequest($package))->success)->toBeTrue();

    Saloon::assertSent(fn (GraphQL $r): bool => sentTotalWeight($r) === 3.0);
});

it('counts a variant with no measured weight as declaring nothing', function (): void {
    seedShopifyCarrierServices();
    $package = internationalShopifyPackage(0.15);

    Saloon::fake([
        MockResponse::make(declaredItemWeights([[null, 1], [null, 2]])),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    expect($this->adapter->createShipment(shopifyShipRequest($package))->success)->toBeTrue();
});

/**
 * The catalog services these tests ask Shopify for, and the Shopify mapping
 * each is sold under (`carrier-catalog-reset/09`). `auto` needs neither.
 */
// A purchase mutation carries no idempotency key, and its reply is the only
// place the purchase result ID appears. So it is sent once, an attempt is
// marked before it leaves, and an attempt with no answer is settled against
// the fulfillment order before another is sent.

/** @return array<string, mixed> */
function fulfillmentLookup(array $fulfillments = []): array
{
    return ['data' => ['nodes' => [[
        'id' => 'gid://shopify/FulfillmentOrder/12345',
        'fulfillments' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => $fulfillments],
    ]]]];
}

function purchaseMutationsSent(): int
{
    return collect(Saloon::mockClient()->getRecordedResponses())
        ->filter(fn ($response): bool => str_contains((string) ($response->getPendingRequest()->body()?->all()['query'] ?? ''), 'mutation PurchaseShippingLabel'))
        ->count();
}

function packageWithUnansweredAttempt(int $secondsAgo): array
{
    $method = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    $package = shopifyPackage(['shipping_method_id' => $method->id]);
    allowBlindPurchase($package);

    $offer = ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $package->shipment->data_source_id,
        'service_code' => 'auto',
        'service_name' => ShopifyAdapter::AUTO_SELECTION_LABEL,
        'consumed_at' => now()->subSeconds($secondsAgo),
    ]);

    return [$package, $offer];
}

it('sends the purchase once, and keeps a record of an attempt Shopify never answered', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package);

    // Were the mutation retried, the second reply would buy a second label.
    Saloon::fake([
        MockResponse::make(['errors' => 'Service Unavailable'], 503),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);

    expect(fn () => $this->adapter->createShipment(shopifyShipRequest($package, offer: $offer)))
        ->toThrow(ServerException::class);

    expect(purchaseMutationsSent())->toBe(1)
        ->and($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue()
        // So no cleanup path deletes the package.
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeTrue();
});

it('keeps no attempt once Shopify answers, with a purchase or with a refusal', function (array $replies, bool $bought): void {
    seedShopifyCarrierServices();
    $method = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    $package = shopifyPackage(['shipping_method_id' => $method->id]);
    allowBlindPurchase($package);

    Saloon::fake($replies);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(
        blindOffer: new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'auto',
            selectionLabel: ShopifyAdapter::AUTO_SELECTION_LABEL,
            postageDataSourceId: $package->shipment->data_source_id,
        ),
    ));

    expect($result->success)->toBe($bought)
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeFalse();
})->with([
    'bought' => fn (): array => [[MockResponse::make(purchaseAccepted()), MockResponse::make(purchasePurchased())], true],
    'validation error' => fn (): array => [[MockResponse::make(['data' => ['shippingLabelPurchase' => [
        'shippingLabelPurchaseResult' => null,
        'userErrors' => [['field' => null, 'code' => 'INVALID', 'message' => 'Not allowed.']],
    ]]])], false],
    'throttled' => fn (): array => [[MockResponse::make(['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]]])], false],
]);

it('keeps the attempt when Shopify fails internally, which may be after it started buying', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package);

    Saloon::fake([MockResponse::make(['errors' => [['message' => 'Internal error', 'extensions' => ['code' => 'INTERNAL_SERVER_ERROR']]]])]);

    expect(fn () => $this->adapter->createShipment(shopifyShipRequest($package, offer: $offer)))
        ->toThrow(fn (ShopifyLabelPurchaseException $e): bool => $e->purchaseMayExist);

    expect($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package))->toBeTrue();
});

it('does not buy again after an unanswered attempt, however old, while Shopify shows no label', function (int $secondsAgo, array $fulfillments): void {
    seedShopifyCarrierServices();
    [$package, $offer] = packageWithUnansweredAttempt($secondsAgo);

    // Shopify promises no time by which a pending purchase ends, so an empty
    // lookup settles nothing at any age.
    Saloon::fake([MockResponse::make(fulfillmentLookup($fulfillments))]);

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(
        blindOffer: new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'auto',
            selectionLabel: ShopifyAdapter::AUTO_SELECTION_LABEL,
            postageDataSourceId: $package->shipment->data_source_id,
        ),
    ));

    expect($result->success)->toBeFalse()
        ->and($result->message)->toContain('never heard back from Shopify')
        ->and(purchaseMutationsSent())->toBe(0)
        ->and($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
})->with([
    'seconds old' => [20, []],
    'a day old' => [86400, []],
    'a day old, with only a voided fulfillment' => [86400, [[
        'id' => 'gid://shopify/Fulfillment/8',
        'status' => 'CANCELLED',
        'displayStatus' => 'LABEL_VOIDED',
        'trackingInfo' => [['number' => '9400100000000000000000', 'company' => 'USPS', 'url' => null]],
    ]]],
]);

it('does not buy again when Shopify shows a label the unanswered attempt bought', function (): void {
    seedShopifyCarrierServices();
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);

    Saloon::fake([MockResponse::make(fulfillmentLookup([unrecordedShopifyFulfillment()]))]);

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(
        blindOffer: new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'auto',
            selectionLabel: ShopifyAdapter::AUTO_SELECTION_LABEL,
            postageDataSourceId: $package->shipment->data_source_id,
        ),
    ));

    expect($result->success)->toBeFalse()
        ->and($result->message)->toContain('9400111899223197428490')
        ->and(purchaseMutationsSent())->toBe(0)
        ->and($offer->refresh()->isKnownSold())->toBeTrue();
});

it('does not buy again when Shopify cannot be asked about an unanswered attempt', function (): void {
    seedShopifyCarrierServices();
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);

    // The fulfillment order is no longer returned.
    Saloon::fake([MockResponse::make(['data' => ['nodes' => [null]]])]);

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(
        blindOffer: new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'auto',
            selectionLabel: ShopifyAdapter::AUTO_SELECTION_LABEL,
            postageDataSourceId: $package->shipment->data_source_id,
        ),
    ));

    expect($result->success)->toBeFalse()
        ->and(purchaseMutationsSent())->toBe(0)
        ->and($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

it('buys again once a person has recorded that the unanswered attempt bought nothing', function (): void {
    seedShopifyCarrierServices();
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);
    $manager = User::factory()->create(['role' => Role::Manager]);

    Saloon::fake([
        MockResponse::make(fulfillmentLookup()),
        MockResponse::make(purchaseAccepted()),
        MockResponse::make(purchasePurchased()),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager, 'Checked the order: unfulfilled.');

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();

    $audit = AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->latest('id')->first();

    expect($audit->user_id)->toBe($manager->id)
        ->and($audit->new_values['outcome'])->toBe('nothing_bought')
        ->and($audit->metadata['note'])->toBe('Checked the order: unfulfilled.');

    $result = app(PackageShippingWorkflow::class)->ship($package->fresh(), new PackageShippingRequest(
        blindOffer: new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'auto',
            selectionLabel: ShopifyAdapter::AUTO_SELECTION_LABEL,
            postageDataSourceId: $package->shipment->data_source_id,
        ),
    ));

    expect($result->success)->toBeTrue()
        ->and(purchaseMutationsSent())->toBe(1);
});

it('refuses to record nothing bought while Shopify shows a label nothing records', function (): void {
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);

    Saloon::fake([MockResponse::make(fulfillmentLookup([unrecordedShopifyFulfillment()]))]);

    expect(fn () => app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->create()))
        ->toThrow(PurchaseNotResolvableException::class, '9400111899223197428490');

    expect($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

it('takes a person\'s word that nothing was bought when Shopify cannot be asked', function (): void {
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);

    Saloon::fake([MockResponse::make(['data' => ['nodes' => [null]]])]);

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->create());

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();
});

it('does not settle an unanswered attempt while a purchase holds the package', function (): void {
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);
    $lock = PurchaseLock::for($package);
    $lock->get();

    try {
        expect(fn () => app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->create()))
            ->toThrow(PurchaseNotResolvableException::class);
    } finally {
        $lock->release();
    }

    expect($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

it('leaves nothing unresolved when buying fails before the purchase is sent', function (Closure $arrange): void {
    seedShopifyCarrierServices();
    $method = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($method)->create();
    $package = $arrange();
    $package->shipment->update(['shipping_method_id' => $method->id]);
    allowBlindPurchase($package);

    $result = app(PackageShippingWorkflow::class)->ship($package->fresh(), new PackageShippingRequest(
        blindOffer: new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'auto',
            selectionLabel: ShopifyAdapter::AUTO_SELECTION_LABEL,
            postageDataSourceId: $package->shipment->data_source_id,
        ),
        hasReportPrinter: true,
    ));

    // An unsettled offer would block every carrier until a manager cleared it.
    expect($result->success)->toBeFalse()
        ->and(purchaseMutationsSent())->toBe(0)
        ->and(ShippingOffer::query()->sole()->purchase_failed_at)->not->toBeNull()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeFalse();
})->with([
    'declared weight cannot be read' => [function (): Package {
        Saloon::fake([MockResponse::make(['errors' => 'Unauthorized'], 401)]);

        return internationalShopifyPackage(5.0);
    }],
    'no access token' => [function (): Package {
        Saloon::fake([MockResponse::make(purchaseAccepted())]);
        Http::fake(['*' => Http::response('Unavailable', 503)]);

        $package = shopifyPackage();
        $source = $package->shipment->dataSource;
        $source->update(['secret_settings' => collect($source->secret_settings)->except('oauth_access_token')->all()]);

        return $package;
    }],
]);

it('refuses to record nothing bought while Shopify may still finish, or has finished, the purchase', function (array $replies, string $message): void {
    [$package, $offer] = packageWithAcceptedPurchase();

    Saloon::fake($replies);

    expect(fn () => app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->create()))
        ->toThrow(PurchaseNotResolvableException::class, $message);

    expect($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
})->with([
    'still buying' => fn (): array => [[MockResponse::make(purchaseStatus('PENDING_PURCHASE')), MockResponse::make(fulfillmentLookup())], 'still buying'],
    'bought, fulfillment not visible' => fn (): array => [[MockResponse::make(purchasePurchased()), MockResponse::make(fulfillmentLookup())], '9400111899223197428490'],
    'bought and live' => fn (): array => [[MockResponse::make(purchasePurchased()), MockResponse::make(fulfillmentLookup([unrecordedShopifyFulfillment()]))], '9400111899223197428490'],
    'cannot be asked' => fn (): array => [[GraphQL::class => MockResponse::make(['errors' => 'Unavailable'], 503)], 'cannot say right now'],
]);

it('records nothing bought once Shopify says the accepted purchase left no label', function (array $replies): void {
    [$package, $offer] = packageWithAcceptedPurchase();

    // An import after a void has already moved the shipment to the replacement.
    $package->shipment->update(['metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/99999']]);

    Saloon::fake($replies);

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->create());

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeFalse();
})->with([
    'purchase failed' => fn (): array => [MockResponse::make(purchaseStatus('PURCHASE_FAILED'))],
    'label voided in Shopify' => fn (): array => [
        MockResponse::make(purchasePurchased()),
        MockResponse::make(fulfillmentLookup([[...unrecordedShopifyFulfillment(), 'status' => 'CANCELLED', 'displayStatus' => 'LABEL_VOIDED']])),
    ],
]);

it('does not take a fulfillment made before the attempt for the label it bought', function (): void {
    seedShopifyCarrierServices();
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);
    $earlier = [...unrecordedShopifyFulfillment(), 'createdAt' => now()->subDay()->toIso8601ZuluString()];

    Saloon::fake([
        MockResponse::make(fulfillmentLookup([$earlier])),
        MockResponse::make(fulfillmentLookup([$earlier])),
    ]);

    expect($this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer)))->toBeNull()
        ->and($offer->refresh()->isKnownSold())->toBeFalse();

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->create());

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();
});

it('takes a fulfillment made after the attempt, or just before it by Shopify\'s clock, for its label', function (int $secondsAgo): void {
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);

    Saloon::fake([MockResponse::make(fulfillmentLookup([
        [...unrecordedShopifyFulfillment(), 'createdAt' => now()->subSeconds($secondsAgo)->toIso8601ZuluString()],
    ]))]);

    expect(fn () => $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer)))
        ->toThrow(LabelNotRecoverableException::class, '9400111899223197428490');
})->with(['after' => 590, 'clocks a minute apart' => 660]);

it('records the fulfillment order before sending and checks it even after the shipment moves off it', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package);

    Saloon::fake([
        MockResponse::make(['errors' => 'Service Unavailable'], 503),
        MockResponse::make(fulfillmentLookup([unrecordedShopifyFulfillment()])),
    ]);

    expect(fn () => $this->adapter->createShipment(shopifyShipRequest($package, offer: $offer)))
        ->toThrow(ServerException::class);

    expect($offer->refresh()->purchase_context[ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY] ?? null)
        ->toBe('gid://shopify/FulfillmentOrder/12345');

    // Clear the shipment's fulfillment order ID, as repoint() does when no replacement exists.
    $package->shipment->update(['metadata' => []]);

    expect(fn () => app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->create()))
        ->toThrow(PurchaseNotResolvableException::class, '9400111899223197428490');
});

// --- Issue 28: void check during recovery ---------------------------------------

it('settles a purchased Shopify label instead of shipping on it when it was voided in the admin', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackageWithReplacementOrder();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['shippingLabel' => purchasePurchased()['data']['node']['shippingLabels'][0]]]),
        MockResponse::make(fulfillmentLookup([[...unrecordedShopifyFulfillment(), 'status' => 'CANCELLED', 'displayStatus' => 'LABEL_VOIDED']])),
        MockResponse::make(replacementOrderFulfillmentOrders('gid://shopify/FulfillmentOrder/54321')),
    ]);
    Http::fake(['*' => Http::response('should-not-be-downloaded', 500)]);

    $response = $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer));

    expect($response)->not->toBeNull()
        ->and($response->success)->toBeFalse()
        ->and($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeFalse()
        ->and($package->shipment->refresh()->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/54321')
        ->and($package->shipment->source_record_id)->toBe('gid://shopify/FulfillmentOrder/54321');

    Http::assertNothingSent();
});

it('settles a resumed in-flight purchase instead of shipping when its label was already voided', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackageWithReplacementOrder();
    $offer = redeemedShopifyOffer($package, [
        'purchase_context' => [
            ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY => 'gid://shopify/ShippingLabelPurchaseResult/1',
            ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345',
        ],
    ]);

    Saloon::fake([
        MockResponse::make(purchasePurchased()),
        MockResponse::make(fulfillmentLookup([[...unrecordedShopifyFulfillment(), 'status' => 'CANCELLED', 'displayStatus' => 'LABEL_VOIDED']])),
        MockResponse::make(replacementOrderFulfillmentOrders('gid://shopify/FulfillmentOrder/54321')),
    ]);
    Http::fake(['*' => Http::response('should-not-be-downloaded', 500)]);

    $response = $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer));

    expect($response)->not->toBeNull()
        ->and($response->success)->toBeFalse()
        ->and($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeFalse()
        ->and($package->shipment->refresh()->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/54321');

    Http::assertNothingSent();
});

it('checks void status on the offer\'s original fulfillment order even after an import re-pointed the shipment', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    // An import already moved the shipment to the replacement fulfillment order.
    $package->shipment->update(['metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/99999']]);

    Saloon::fake([
        MockResponse::make(['data' => ['shippingLabel' => purchasePurchased()['data']['node']['shippingLabels'][0]]]),
        MockResponse::make(fulfillmentLookup([[...unrecordedShopifyFulfillment(), 'status' => 'CANCELLED', 'displayStatus' => 'LABEL_VOIDED']])),
    ]);
    Http::fake(['*' => Http::response('should-not-be-downloaded', 500)]);

    $response = $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer));

    expect($response)->not->toBeNull()
        ->and($response->success)->toBeFalse()
        ->and($offer->refresh()->purchase_failed_at)->not->toBeNull();

    Saloon::assertSent(function (GraphQL $request): bool {
        $body = $request->body()->all();

        return str_contains($body['query'], 'ShopifyFulfillmentStates')
            && $body['variables'] === ['ids' => ['gid://shopify/FulfillmentOrder/12345']];
    });
});

it('refuses to ship a recovered Shopify label when Shopify cannot confirm whether it was voided', function (): void {
    seedShopifyCarrierServices();
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['shippingLabel' => purchasePurchased()['data']['node']['shippingLabels'][0]]]),
        MockResponse::make(['errors' => 'Service Unavailable'], 503),
    ]);
    Http::fake(['*' => Http::response('LABEL-BYTES')]);

    $response = $this->adapter->recoverPurchase(shopifyShipRequest($package, offer: $offer));

    expect($response)->toBeNull()
        ->and($offer->refresh()->purchase_failed_at)->toBeNull()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    Http::assertNothingSent();
});

// --- Issue 29: confirmed Shopify sale when Shopify cannot be asked --------------

it('requires explicit manager confirmation to clear a confirmed Shopify sale when Shopify cannot be asked', function (string $expectedReason, Closure $arrange): void {
    [$package, $offer] = $arrange();
    $manager = User::factory()->manager()->create();

    try {
        app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager);
        $this->fail('Expected PurchaseNotResolvableException');
    } catch (PurchaseNotResolvableException $e) {
        expect($e->requiresAdminConfirmation)->toBeTrue()
            ->and($e->getMessage())->not->toContain('Void or keep the label instead')
            ->and($e->getMessage())->toContain('Shopify admin');
    }

    expect($offer->refresh()->purchase_failed_at)->toBeNull();

    // Retry with explicit confirmation.
    if ($expectedReason === 'order_not_found') {
        Saloon::fake([MockResponse::make(['data' => ['nodes' => [null]]])]);
    }

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager, 'Verified in Shopify admin', confirmAdminChecked: true);

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();

    $audit = AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->latest('id')->first();
    expect($audit->new_values['override'])->toBe('shopify_unreachable')
        ->and($audit->new_values['override_reason'])->toBe($expectedReason);
})->with([
    'inactive connection' => ['connection_inactive', function (): array {
        $package = shopifyPackage();
        $offer = redeemedShopifyOffer($package, ['purchase_reference' => 'gid://shopify/ShippingLabel/1']);
        $package->shipment->dataSource->update(['active' => false]);

        return [$package, $offer];
    }],
    'no fulfillment order ID' => ['no_fulfillment_order', function (): array {
        $package = shopifyPackage(['metadata' => []]);
        $offer = redeemedShopifyOffer($package, ['purchase_reference' => 'gid://shopify/ShippingLabel/1']);

        return [$package, $offer];
    }],
    'deleted order in Shopify' => ['order_not_found', function (): array {
        $package = shopifyPackage();
        $offer = redeemedShopifyOffer($package, [
            'purchase_reference' => 'gid://shopify/ShippingLabel/1',
            'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
        ]);
        Saloon::fake([MockResponse::make(['data' => ['nodes' => [null]]])]);

        return [$package, $offer];
    }],
]);

it('still refuses a confirmed Shopify sale on a passing network failure even with admin confirmation', function (): void {
    $package = shopifyPackage();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    Saloon::fake([MockResponse::make(['errors' => 'Service Unavailable'], 503)]);

    try {
        app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->manager()->create(), confirmAdminChecked: true);
        $this->fail('Expected PurchaseNotResolvableException');
    } catch (PurchaseNotResolvableException $e) {
        expect($e->requiresAdminConfirmation)->toBeFalse()
            ->and($e->getMessage())->toContain('Try again in a few minutes')
            ->and($e->getMessage())->not->toContain('Void or keep the label instead');
    }

    expect($offer->refresh()->purchase_failed_at)->toBeNull();
});

it('lets a manager confirm past a connection Shopify refuses', function (int $status, bool $accepted): void {
    if ($accepted) {
        [$package, $offer] = packageWithAcceptedPurchase();
    } else {
        $package = shopifyPackage();
        $offer = redeemedShopifyOffer($package, ['purchase_reference' => 'gid://shopify/ShippingLabel/1']);
    }

    $manager = User::factory()->manager()->create();
    Saloon::fake([GraphQL::class => MockResponse::make(['errors' => 'Refused'], $status)]);

    try {
        app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager);
        $this->fail('Expected PurchaseNotResolvableException');
    } catch (PurchaseNotResolvableException $e) {
        expect($e->requiresAdminConfirmation)->toBeTrue()
            ->and($e->getMessage())->toContain('Shopify refused the connection')
            ->and($e->getMessage())->not->toContain('Try again');
    }

    expect($offer->refresh()->purchase_failed_at)->toBeNull();

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager, confirmAdminChecked: true);

    $audit = AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->latest('id')->first();

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and($audit->new_values['override_reason'])->toBe('connection_refused');
})->with([401, 402, 403, 404])->with(['confirmed sale' => false, 'accepted purchase' => true]);

it('tells a refused access token from an outage when clearing a confirmed Shopify sale', function (int $status, bool $mayConfirm): void {
    $package = shopifyPackage();
    $package->shipment->dataSource->update([
        'secret_settings' => ['client_id' => 'test-client-id', 'client_secret' => 'test-client-secret'],
    ]);
    $offer = redeemedShopifyOffer($package, ['purchase_reference' => 'gid://shopify/ShippingLabel/1']);

    Saloon::fake([GraphQL::class => MockResponse::make(fulfillmentLookup())]);
    Http::fake(['*/admin/oauth/access_token' => Http::response(['error' => 'app_not_installed'], $status)]);

    try {
        app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->manager()->create());
        $this->fail('Expected PurchaseNotResolvableException');
    } catch (PurchaseNotResolvableException $e) {
        expect($e->requiresAdminConfirmation)->toBe($mayConfirm);
    }

    expect($offer->refresh()->purchase_failed_at)->toBeNull();
})->with([
    'app not installed' => [400, true],
    'store gone' => [404, true],
    'rate limited' => [429, false],
    'outage' => [503, false],
]);

it('does not tell a manager to retry recording a label through a connection Shopify refuses', function (): void {
    [, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);
    Saloon::fake([GraphQL::class => MockResponse::make(['errors' => 'Refused'], 401)]);

    expect(fn () => app(UnresolvedPurchaseResolver::class)->recordShopifyLabel($offer, User::factory()->manager()->create()))
        ->toThrow(PurchaseNotResolvableException::class, 'Restore the connection before recording the label');
});

it('allows clearing a stuck-pending Shopify purchase after 24 hours behind manager confirmation, but not before', function (): void {
    [$package, $offer] = packageWithAcceptedPurchase();
    $manager = User::factory()->manager()->create();

    // Under 24 hours: refused even with confirmation.
    Saloon::fake([MockResponse::make(purchaseStatus('PENDING_PURCHASE'))]);

    try {
        app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager, confirmAdminChecked: true);
        $this->fail('Expected PurchaseNotResolvableException');
    } catch (PurchaseNotResolvableException $e) {
        expect($e->requiresAdminConfirmation)->toBeFalse()
            ->and($e->getMessage())->toContain('still buying');
    }

    // Past 24 hours: requires confirmation when no live fulfillment exists.
    $offer->forceFill(['consumed_at' => now()->subHours(25)])->save();

    Saloon::fake([
        MockResponse::make(purchaseStatus('PENDING_PURCHASE')),
        MockResponse::make(fulfillmentLookup()),
    ]);

    try {
        app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager);
        $this->fail('Expected PurchaseNotResolvableException');
    } catch (PurchaseNotResolvableException $e) {
        expect($e->requiresAdminConfirmation)->toBeTrue()
            ->and($e->getMessage())->toContain('24 hours');
    }

    // Past 24 hours, with a live fulfillment: still refused even with confirmation.
    Saloon::fake([
        MockResponse::make(purchaseStatus('PENDING_PURCHASE')),
        MockResponse::make(fulfillmentLookup([unrecordedShopifyFulfillment()])),
    ]);

    expect(fn () => app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager, confirmAdminChecked: true))
        ->toThrow(PurchaseNotResolvableException::class, '9400111899223197428490');

    // Past 24 hours, no live fulfillment, confirmed by manager: settles and audit-logs.
    Saloon::fake([
        MockResponse::make(purchaseStatus('PENDING_PURCHASE')),
        MockResponse::make(fulfillmentLookup()),
    ]);

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, $manager, 'Stuck for a day, nothing in admin', confirmAdminChecked: true);

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();

    $audit = AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->latest('id')->first();
    expect($audit->new_values['override'])->toBe('stuck_pending_purchase')
        ->and($audit->new_values['override_reason'])->toBe('pending_over_24h');
});

// --- Issue 30: recording a printed Shopify label from Shopify's fulfillment -----

it('records a Shopify label from Shopify\'s live fulfillment with inferred service, null cost, and no label image', function (): void {
    seedShopifyCarrierServices();
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);
    $offer->update([
        'service_code' => 'usps:GroundAdvantage',
        'service_name' => 'USPS Ground Advantage',
    ]);
    $manager = User::factory()->manager()->create();

    Saloon::fake([MockResponse::make(fulfillmentLookup([[
        'id' => 'gid://shopify/Fulfillment/99',
        'status' => 'SUCCESS',
        'displayStatus' => 'LABEL_PURCHASED',
        'createdAt' => now()->subMinutes(5)->toIso8601ZuluString(),
        'trackingInfo' => [['number' => SHOPIFY_IMPB_GROUND_ADVANTAGE, 'company' => 'usps', 'url' => null]],
    ]]))]);

    $shipped = app(UnresolvedPurchaseResolver::class)->recordShopifyLabel($offer, $manager, 'Printed directly from Shopify admin');

    expect($shipped->status)->toBe(PackageStatus::Shipped)
        ->and($shipped->tracking_number)->toBe(SHOPIFY_IMPB_GROUND_ADVANTAGE)
        ->and($shipped->carrier)->toBe('USPS')
        ->and($shipped->service)->toBe('USPS Ground Advantage')
        ->and($shipped->requested_service)->toBe('USPS Ground Advantage')
        ->and($shipped->serviceIsInferred())->toBeTrue()
        ->and($shipped->confirmedService())->toBeNull()
        ->and($shipped->cost)->toBeNull()
        ->and($shipped->label_data)->toBeNull()
        ->and($shipped->postage_source)->toBe(PostageSource::PostageDataSource)
        ->and($shipped->postage_data_source_id)->toBe($package->shipment->data_source_id)
        ->and($shipped->isShopifyShipped())->toBeTrue()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($shipped))->toBeFalse();

    $audit = AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->latest('id')->first();
    expect($audit->user_id)->toBe($manager->id)
        ->and($audit->new_values['outcome'])->toBe('label_recorded')
        ->and($audit->new_values['tracking_number'])->toBe(SHOPIFY_IMPB_GROUND_ADVANTAGE)
        ->and($audit->new_values['fulfillment_id'])->toBe('gid://shopify/Fulfillment/99');
});

it('refuses to record a Shopify label when Shopify shows no active unrecorded fulfillment', function (): void {
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);

    Saloon::fake([MockResponse::make(fulfillmentLookup())]);

    expect(fn () => app(UnresolvedPurchaseResolver::class)->recordShopifyLabel($offer, User::factory()->manager()->create()))
        ->toThrow(PurchaseNotResolvableException::class, 'does not show an active unrecorded fulfillment');

    expect($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($offer->refresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

// --- Issue 31: repointing the fulfillment order after clearing a voided purchase -

it('re-points the shipment onto the replacement fulfillment order when clearing a voided unsaved purchase', function (): void {
    $package = shopifyPackageWithReplacementOrder();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
        'consumed_at' => now()->subMinutes(10),
    ]);

    Saloon::fake([
        MockResponse::make(fulfillmentLookup([[
            ...unrecordedShopifyFulfillment(),
            'status' => 'CANCELLED',
            'displayStatus' => 'LABEL_VOIDED',
            'createdAt' => now()->subMinutes(9)->toIso8601ZuluString(),
        ]])),
        MockResponse::make(replacementOrderFulfillmentOrders('gid://shopify/FulfillmentOrder/54321')),
    ]);

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->manager()->create(), 'Voided in Shopify');

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and($package->shipment->refresh()->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/54321')
        ->and($package->shipment->source_record_id)->toBe('gid://shopify/FulfillmentOrder/54321');
});

it('does not re-point the shipment when clearing an unanswered purchase where nothing was bought', function (): void {
    $package = shopifyPackageWithReplacementOrder();
    $offer = redeemedShopifyOffer($package, [
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
        'consumed_at' => now()->subMinutes(10),
    ]);

    Saloon::fake([MockResponse::make(fulfillmentLookup())]);

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->manager()->create());

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and($package->shipment->refresh()->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/12345');

    Saloon::assertNotSent(fn (GraphQL $request): bool => str_contains($request->body()->all()['query'], 'ShopifyOrderFulfillmentOrders'));
});

it('keeps the settlement when re-pointing the fulfillment order fails', function (): void {
    $package = shopifyPackageWithReplacementOrder();
    $offer = redeemedShopifyOffer($package, [
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
        'consumed_at' => now()->subMinutes(10),
    ]);

    Saloon::fake([
        MockResponse::make(fulfillmentLookup([[
            ...unrecordedShopifyFulfillment(),
            'status' => 'CANCELLED',
            'displayStatus' => 'LABEL_VOIDED',
            'createdAt' => now()->subMinutes(9)->toIso8601ZuluString(),
        ]])),
        MockResponse::make(['errors' => 'Service Unavailable'], 503),
    ]);

    app(UnresolvedPurchaseResolver::class)->recordNothingBought($offer, User::factory()->manager()->create());

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and($package->shipment->refresh()->metadata['shopify_fulfillment_order_id'])->toBe('gid://shopify/FulfillmentOrder/12345');
});

function shopifyPackageWithReplacementOrder(): Package
{
    return shopifyPackage([
        'source_record_id' => 'gid://shopify/FulfillmentOrder/12345',
        'metadata' => [
            'shopify_order_id' => 'gid://shopify/Order/9001',
            'shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345',
            'shopify_location_id' => 'gid://shopify/Location/1',
            ShopifyGoodsFingerprint::METADATA_KEY => app(ShopifyGoodsFingerprint::class)
                ->forLineItems([['sku' => 'WIDGET-1', 'quantity' => 1]]),
        ],
    ]);
}

/** @return array<string, mixed> */
function replacementOrderFulfillmentOrders(string $replacementId): array
{
    return [
        'data' => [
            'order' => [
                'id' => 'gid://shopify/Order/9001',
                'fulfillmentOrders' => [
                    'pageInfo' => ['hasNextPage' => false],
                    'nodes' => [
                        [
                            'id' => 'gid://shopify/FulfillmentOrder/12345',
                            'status' => 'CLOSED',
                            'supportedActions' => [],
                            'assignedLocation' => ['location' => ['id' => 'gid://shopify/Location/1']],
                            'lineItems' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => []],
                        ],
                        [
                            'id' => $replacementId,
                            'status' => 'OPEN',
                            'supportedActions' => [['action' => 'CREATE_FULFILLMENT']],
                            'assignedLocation' => ['location' => ['id' => 'gid://shopify/Location/1']],
                            'lineItems' => [
                                'pageInfo' => ['hasNextPage' => false],
                                'nodes' => [[
                                    'sku' => 'WIDGET-1',
                                    'remainingQuantity' => 1,
                                    'requiresShipping' => true,
                                    'variant' => null,
                                ]],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

/** @return array{Package, ShippingOffer} */
function packageWithAcceptedPurchase(): array
{
    [$package, $offer] = packageWithUnansweredAttempt(secondsAgo: 600);
    $offer->update(['purchase_context' => [
        ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY => 'gid://shopify/ShippingLabelPurchaseResult/1',
        ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345',
    ]]);

    return [$package, $offer];
}

/** @return array<string, mixed> */
function purchaseStatus(string $status): array
{
    return ['data' => ['node' => [
        'id' => 'gid://shopify/ShippingLabelPurchaseResult/1',
        'status' => $status,
        'done' => $status !== 'PENDING_PURCHASE',
        'errors' => [],
        'shippingLabels' => [],
    ]]];
}

/** @return array<string, mixed> */
function unrecordedShopifyFulfillment(): array
{
    return [
        'id' => 'gid://shopify/Fulfillment/9',
        'status' => 'SUCCESS',
        'displayStatus' => 'LABEL_PURCHASED',
        'trackingInfo' => [['number' => '9400111899223197428490', 'company' => 'USPS', 'url' => null]],
    ];
}

function seedShopifyCarrierServices(): void
{
    $usps = Carrier::seedSystem(Carrier::USPS);
    $ups = Carrier::seedSystem(Carrier::UPS);

    foreach ([
        'usps:GroundAdvantage' => [$usps, 'USPS_GROUND_ADVANTAGE', 'Ground Advantage'],
        'ups_shipping:92' => [$ups, '92', 'UPS Ground Saver'],
        'ups_shipping:93' => [$ups, '93', 'UPS Ground Saver'],
    ] as $code => [$carrier, $serviceCode, $name]) {
        $service = $carrier->carrierServices()->firstOrCreate(['service_code' => $serviceCode], ['name' => $name]);
        [$externalCarrierId, $externalServiceId] = explode(':', $code, 2);

        SourceServiceMapping::map(PostageSourceKind::Shopify, $externalCarrierId, $externalServiceId, $service->id);
    }
}

function shopifyPackage(array $shipmentAttributes = []): Package
{
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);

    $shipment = Shipment::factory()->create(array_merge([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ], $shipmentAttributes));

    return Package::factory()->create(['shipment_id' => $shipment->id]);
}

function redeemedShopifyOffer(Package $package, array $attributes = []): ShippingOffer
{
    return ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $package->shipment->data_source_id,
        'service_code' => 'auto',
        'service_name' => ShopifyAdapter::AUTO_SELECTION_LABEL,
        ...$attributes,
    ]);
}

function shopifyShipRequest(Package $package, string $serviceCode = 'auto', ?ShippingOffer $offer = null): ShipRequest
{
    return ShipRequest::fromPackageAndBlindOffer($package, new BlindPurchaseOffer(
        source: 'Shopify',
        sourceLabel: 'Shopify Shipping',
        serviceCode: $serviceCode,
        selectionLabel: $serviceCode === 'auto' ? "Shopify's choice" : 'USPS Ground Advantage',
        postageDataSourceId: $package->shipment->data_source_id,
    ), shippingOffer: $offer);
}

/** @return array<string, mixed> */
function purchaseAccepted(): array
{
    return [
        'data' => [
            'shippingLabelPurchase' => [
                'shippingLabelPurchaseResult' => [
                    'id' => 'gid://shopify/ShippingLabelPurchaseResult/1',
                    'status' => 'PENDING_PURCHASE',
                    'done' => false,
                    'errors' => [],
                ],
                'userErrors' => [],
            ],
        ],
    ];
}

/** @return array<string, mixed> */
function purchasePurchased(
    string $format = 'PDF',
    ?string $company = 'USPS',
    string $trackingNumber = '9400111899223197428490',
    bool $withCustomsForm = false,
): array {
    $labelDocument = [
        'documentType' => 'LABEL',
        'format' => $format,
        'url' => 'https://cdn.shopify.test/labels/1.'.strtolower($format),
    ];

    // An international purchase returns the customs form as a document of its
    // own: a Letter-sized commercial invoice, not pages appended to the label.
    $customsDocument = [
        'documentType' => 'CUSTOMS_FORM',
        'format' => 'PDF',
        'url' => 'https://cdn.shopify.test/customs/1.pdf',
    ];

    return [
        'data' => [
            'node' => [
                'id' => 'gid://shopify/ShippingLabelPurchaseResult/1',
                'status' => 'PURCHASED',
                'done' => true,
                'errors' => [],
                'shippingLabels' => [[
                    'id' => 'gid://shopify/ShippingLabel/1',
                    'trackingInfo' => [
                        'company' => $company,
                        'number' => $trackingNumber,
                        'url' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels='.$trackingNumber,
                    ],
                    'shippingDocuments' => $withCustomsForm
                        ? [$labelDocument, $customsDocument]
                        : [$labelDocument],
                ]],
            ],
        ],
    ];
}

/**
 * Run a purchase that should be withheld, and hand back the refusal so its
 * numbers can be read. Fails loudly if the purchase went ahead.
 */
function withheldPurchase(Closure $attempt): ShopifyDeclaredWeightException
{
    try {
        $attempt();
    } catch (ShopifyDeclaredWeightException $e) {
        return $e;
    }

    throw new RuntimeException('The purchase was not withheld.');
}

function internationalShopifyPackage(float $weight): Package
{
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);

    $shipment = Shipment::factory()->international()->create([
        'data_source_id' => $source->id,
        'country' => 'CA',
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    return Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => $weight]);
}

/**
 * What Shopify will declare for a fulfillment order, as `[unit weight in
 * pounds, quantity]` pairs. A null weight is a variant Shopify has never been
 * told the weight of.
 *
 * `$snapshot` is the order-time `FulfillmentOrderLineItem.weight` for the same
 * items, defaulting to whatever the live catalog says. `$deniedLive` drops
 * the `lineItem.variant` traversal the way a token without `read_products`
 * does — nulled data beside an errors array, not a dead response.
 *
 * @param  list<array{0: float|null, 1: int}>  $items
 * @param  list<float|null>|null  $snapshot
 * @return array<string, mixed>
 */
function declaredItemWeights(
    array $items,
    bool $hasNextPage = false,
    ?array $snapshot = null,
    bool $deniedLive = false,
): array {
    $pounds = fn (?float $value): ?array => $value === null ? null : ['value' => $value, 'unit' => 'POUNDS'];

    $payload = [
        'data' => [
            'fulfillmentOrder' => [
                'id' => 'gid://shopify/FulfillmentOrder/12345',
                'lineItems' => [
                    'pageInfo' => ['hasNextPage' => $hasNextPage],
                    'nodes' => array_map(fn (array $item, int $index): array => [
                        'remainingQuantity' => $item[1],
                        'weight' => $pounds($snapshot === null ? $item[0] : ($snapshot[$index] ?? null)),
                        'lineItem' => $deniedLive ? null : [
                            'variant' => [
                                'inventoryItem' => [
                                    'measurement' => ['weight' => $pounds($item[0])],
                                ],
                            ],
                        ],
                    ], $items, array_keys($items)),
                ],
            ],
        ],
    ];

    if ($deniedLive) {
        $payload['errors'] = [[
            'message' => 'Access denied for variant field. Required access: `read_products` access scope.',
            'extensions' => ['code' => 'ACCESS_DENIED'],
        ]];
    }

    return $payload;
}

/** The `totalWeight` a purchase mutation carried, or null for any other request. */
function sentTotalWeight(GraphQL $request): ?float
{
    $body = $request->body()->all();

    if (! str_contains($body['query'], 'shippingLabelPurchase')) {
        return null;
    }

    return $body['variables']['input']['totalWeight']['value'] ?? null;
}
