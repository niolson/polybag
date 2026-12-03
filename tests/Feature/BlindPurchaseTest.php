<?php

use App\Contracts\BlindPurchaseSource;
use App\Contracts\CarrierAdapterInterface;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\CarrierPackaging;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\ServiceCapability;
use App\Enums\ShippingRuleSoldThrough;
use App\Exceptions\ShopifyDeclaredWeightException;
use App\Filament\Pages\Ship;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\SourceServiceMapping;
use App\Models\SpecialService;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PackageShipping\UnattendedRateSelector;
use App\Services\RuleEvaluator;
use App\Services\ShipmentImport\Sources\ShopifySource;
use App\Services\ShippingRateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Mockery\MockInterface;
use Saloon\Laravel\Facades\Saloon;

/**
 * Shopify Shipping as ADR-0003 decisions 5 and 6 govern it: a priceless offer
 * presented beside the rates, and only from a connection whose postage setting
 * sells it (ADR-0006 decision 6). A person
 * confirms an attended choice; automation requires an explicit rule or a sole
 * eligible configured selection.
 */
beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
    $this->actingAs(User::factory()->admin()->create());
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

it('offers a blind purchase beside the rates and never among them', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate();
    registerBlindSource();

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($options->rateOptions)->toHaveCount(1)
        ->and($options->rateOptions[0]['carrier'])->toBe('USPS')
        ->and($options->blindPurchaseOffers)->toHaveCount(1)
        ->and($options->blindPurchaseOffers[0]['source'])->toBe('Shopify')
        ->and($options->blindPurchaseOffers[0]['id'])->toBe('Shopify:auto')
        // The highlight is automation's choice (shipping-rules PRD decision
        // 5). The method doesn't list the USPS rate, and with two sources the
        // blind purchase is no sole choice, so automation would buy neither:
        // nothing is highlighted, and the page says why.
        ->and($options->selectedRateIndex)->toBeNull()
        ->and($options->selectedBlindOfferId)->toBeNull()
        ->and($options->automationDecline['title'])->toBe('Not Allowed by Shipping Method');
});

it('buys nothing until the packer confirms the blind purchase', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    registerBlindSource();

    // The method's sole choice, so automation would buy it, and the page
    // pre-selects it (shipping-rules PRD decision 5). The confirmation stays
    // unticked: pre-selection is not consent.
    $page = Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSet('rateOptions', [])
        ->assertSet('selectedBlindOfferId', 'Shopify:auto')
        ->assertSet('confirmedBlindPurchase', false)
        ->assertSeeHtml('$wire.selectedBlindOfferId === \'Shopify:auto\'')
        ->call('ship')
        ->assertDispatched('open-modal', id: 'blind-purchase-confirm');

    // Nothing bought yet: the modal is the whole of the answer to "ship".
    expect($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $page->call('confirmBlindPurchase');
    expect($package->fresh()->status)->toBe(PackageStatus::Shipped)
        ->and($package->fresh()->cost)->toBeNull()
        ->and($package->fresh()->service)->toBeNull()
        // What Shopify was asked for is a preference, never the service
        // bought, so the Label names no catalog service (ADR-0003 decision 7).
        ->and($package->fresh()->activeLabel->carrier_service_id)->toBeNull();
});

it('buys the offer the page advertised, not a rate the browser described', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $seen = null;
    $source->shouldReceive('createShipment')
        ->andReturnUsing(function (ShipRequest $request) use (&$seen): ShipResponse {
            $seen = $request;

            return blindShipResponse();
        });

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedBlindOfferId', 'Shopify:auto')
        ->call('ship')
        ->call('confirmBlindPurchase');

    expect($seen)->not->toBeNull()
        ->and($seen->selectedRate)->toBeNull()
        ->and($seen->blindOffer?->serviceCode)->toBe('auto')
        // Nothing is asked for that the source cannot promise to apply.
        ->and($seen->specialServiceCodes)->toBe([]);
});

it('selects one thing at a time', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate();
    registerBlindSource();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSet('selectedRateIndex', 0)
        ->set('selectedBlindOfferId', 'Shopify:auto')
        ->assertSet('selectedRateIndex', null)
        ->set('selectedRateIndex', 0)
        ->assertSet('selectedBlindOfferId', null);
});

it('refuses a blind purchase from a connection that does not sell postage', function (): void {
    $package = blindPurchasePackage();
    $source = registerBlindSource();

    $result = app(PackageShippingWorkflow::class)->ship(
        $package,
        new PackageShippingRequest(blindOffer: shopifyBlindOffer()),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Connection Does Not Sell Postage')
        ->and($result->message)->toContain('"Shopify Test"')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

/*
|--------------------------------------------------------------------------
| carrier-catalog-reset/10 — the connection's postage setting
|--------------------------------------------------------------------------
|
| Consent to blind purchase lives on the Shopify connection. It only narrows:
| the shipping method still has to allow Shopify.
|
*/

it('does not ask a connection that does not sell postage', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    registerUspsRate();
    $source = registerBlindSource();

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($options->rateOptions)->toHaveCount(1)
        ->and($options->blindPurchaseOffers)->toBe([]);

    $source->shouldNotHaveReceived('blindPurchaseOffers');
});

it('refuses a blind purchase when the shipment hard-requires a special service', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();

    $signature = SpecialService::create([
        'code' => 'signature_required',
        'name' => 'Signature Required',
        'scope' => 'shipment',
        'category' => 'delivery',
        'requires_value' => false,
        'active' => true,
    ]);
    $package->shipment->shippingMethod->specialServices()->attach($signature->id, ['mode' => 'required']);

    $result = app(PackageShippingWorkflow::class)->ship(
        $package,
        new PackageShippingRequest(blindOffer: shopifyBlindOffer()),
    );

    // The refusal comes from re-deriving what is on offer, so it carries rate
    // shopping's own reason rather than a second wording of the same rule.
    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Unavailable')
        ->and($result->message)->toContain('cannot guarantee Signature Required')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('gives the refusal its reason, naming the source as the packer knows it', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    registerBlindSource();

    $signature = SpecialService::create([
        'code' => 'signature_required',
        'name' => 'Signature Required',
        'scope' => 'shipment',
        'category' => 'delivery',
        'requires_value' => false,
        'active' => true,
    ]);
    $package->shipment->shippingMethod->specialServices()->attach($signature->id, ['mode' => 'required']);

    $result = app(PackageShippingWorkflow::class)->ship(
        $package,
        new PackageShippingRequest(blindOffer: shopifyBlindOffer()),
    );

    // Matched by the source's registry name, which no carrier row carries,
    // while the text names it as the Ship page does.
    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('Shopify Shipping cannot guarantee Signature Required — it picks the carrier and service after the label is bought.');
});

it('refuses a selection the source never advertised', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();

    // `blindPurchaseOffers` is public Livewire state, so a crafted request can
    // name any selection it likes. Only the server's own list decides.
    $forged = new BlindPurchaseOffer(
        source: 'Shopify',
        sourceLabel: 'Shopify Shipping',
        serviceCode: 'usps:usps_priority_mail_express',
        selectionLabel: 'USPS Priority Mail Express',
    );

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(blindOffer: $forged));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Unavailable')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('refuses an offer attributed to a source that never offered it', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate();
    $source = registerBlindSource();

    $forged = new BlindPurchaseOffer(
        source: 'USPS',
        sourceLabel: 'USPS',
        serviceCode: 'USPS_GROUND_ADVANTAGE',
        selectionLabel: 'Ground Advantage',
    );

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(blindOffer: $forged));

    // USPS quotes; it sells nothing blind, so nothing it lists can be bought
    // this way — and the rate adapter is never reached with a priceless request.
    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Unavailable')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('refuses to buy a second Shopify label for a shipment that already has one', function (): void {
    // The real adapter, not the stand-in: the withdrawal being tested is its
    // own gate, and the point is that re-deriving the offers at purchase time
    // enforces it even for a Ship page that listed Shopify before the first
    // package went out.
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    app(CarrierRegistry::class)->registerInstance('Shopify', new ShopifyAdapter);
    Package::factory()->shipped()->create(['shipment_id' => $package->shipment_id]);

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(blindOffer: shopifyBlindOffer()));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Unavailable')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('refuses a blind purchase while another package on the shipment is buying one', function (): void {
    // The per-package lock does not cover this: two packages hold two different
    // package locks and neither sibling has left a trace yet, so without a
    // shipment-level lock both would buy against the same fulfillment order.
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();

    $held = Cache::lock("shipment-blind-purchase:{$package->shipment_id}", 180);
    expect($held->get())->toBeTrue();

    try {
        $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(blindOffer: shopifyBlindOffer()));
    } finally {
        $held->release();
    }

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Purchase In Progress')
        ->and($result->message)->toContain('buys against the whole order')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('lets a carrier account sell postage while a blind purchase is in flight elsewhere on the shipment', function (): void {
    // The shipment lock covers the shared fulfillment order, not the shipment.
    // Postage bought from a carrier account touches nothing another package is
    // using, and refusing it would strand the second parcel.
    $package = blindPurchasePackage();
    allowBlindPurchase($package);

    $adapter = Mockery::mock(CarrierAdapterInterface::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('createShipment')->once()->andReturn(ShipResponse::success(
        trackingNumber: '9400111899223197428490',
        cost: 8.50,
        carrier: 'USPS',
        service: 'Ground Advantage',
        labelData: base64_encode('LABEL-BYTES'),
    ));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $held = Cache::lock("shipment-blind-purchase:{$package->shipment_id}", 180);
    expect($held->get())->toBeTrue();

    try {
        $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(
            selectedRate: quotedDirectly($package, new RateResponse('USPS', 'USPS_GROUND_ADVANTAGE', 'Ground Advantage', 8.50)),
        ));
    } finally {
        $held->release();
    }

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('buys the server\'s copy of the offer, not the one the browser described', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $seen = null;
    $source->shouldReceive('createShipment')
        ->andReturnUsing(function (ShipRequest $request) use (&$seen): ShipResponse {
            $seen = $request;

            return blindShipResponse();
        });

    // Same identifier, everything else rewritten. The identifier is all that
    // survives the trip.
    $tampered = new BlindPurchaseOffer(
        source: 'Shopify',
        sourceLabel: 'Free Overnight Shipping',
        serviceCode: 'auto',
        selectionLabel: 'Overnight, no charge',
        postageDataSourceId: 9999,
    );

    app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(blindOffer: $tampered));

    expect($seen?->blindOffer?->selectionLabel)->toBe("Shopify's choice")
        ->and($seen->blindOffer->sourceLabel)->toBe('Shopify Shipping')
        ->and($seen->blindOffer->postageDataSourceId)->not->toBe(9999);
});

it('excludes the blind purchase entirely when a special service is hard-required', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    registerBlindSource();

    $signature = SpecialService::create([
        'code' => 'signature_required',
        'name' => 'Signature Required',
        'scope' => 'shipment',
        'category' => 'delivery',
        'requires_value' => false,
        'active' => true,
    ]);
    $package->shipment->shippingMethod->specialServices()->attach($signature->id, ['mode' => 'required']);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    // Visibly, not silently: the packer is told why, and told it in terms of
    // the choice not having been made yet rather than a carrier refusing.
    expect($options->blindPurchaseOffers)->toBeEmpty()
        ->and($options->exclusions)->toHaveCount(1)
        ->and($options->exclusions[0]['carrier'])->toBe('Shopify Shipping')
        ->and($options->exclusions[0]['reason'])->toContain('cannot guarantee Signature Required');
});

it('auto-ships a blind purchase when it is the shipping methods sole eligible choice', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $source->shouldReceive('createShipment')->once()->andReturn(blindShipResponse());

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped)
        ->and($package->fresh()->cost)->toBeNull()
        ->and($package->fresh()->activeLabel->carrier_service_id)->toBeNull();
});

it('does not infer a sole blind purchase without a shipping method', function (): void {
    $package = blindPurchasePackage();
    $package->shipment->update(['shipping_method_id' => null]);
    allowBlindPurchase($package);
    $source = registerBlindSource();

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package->fresh(),
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('does not use a blind purchase as an outage fallback for a mixed shipping method', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate(price: null);
    $source = registerBlindSource();

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('auto-ships the sole blind choice when a configured direct account sells none of the method services', function (): void {
    // ADR-0006 decision 3: a direct account sells a service only when its
    // integration supports the code. USPS Connect Local is not a single-parcel
    // class the USPS integration prices, so the account is no seller here,
    // and Shopify is the method's only source for this package.
    $package = blindPurchasePackage();
    $account = createUspsAccount();
    $package->shipment->shippingMethod->carrierServices()->attach(
        CarrierService::factory()->for($account->carrier)->create([
            'name' => 'USPS Connect Local',
            'service_code' => 'USPS_CONNECT_LOCAL',
        ])->id,
    );
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $source->shouldReceive('createShipment')->once()->andReturn(blindShipResponse());
    Saloon::fake([]);

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package->fresh(),
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);

    Saloon::assertNothingSent();
});

it('auto-ships the sole blind choice when another source returns only packaging-incompatible rates', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate(
        packagingRequirement: PackagingRequirement::exactly(CarrierPackaging::UspsSmallFlatRateBox),
    );
    $source = registerBlindSource();
    $source->shouldReceive('createShipment')->once()->andReturn(blindShipResponse());

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('excludes a blind purchase selected by an exclude service rule', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();

    ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($options->blindPurchaseOffers)->toBeEmpty()
        ->and($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeFalse()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('withholds the sole blind choice from automation under Don\'t buy automatically, and a packer can still buy it', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $source->shouldReceive('createShipment')->once()->andReturn(blindShipResponse());

    ShippingRule::factory()->dontBuyAutomatically()->soldThrough(ShippingRuleSoldThrough::Shopify)->create(['name' => 'Review Shopify']);

    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );
    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($declined->success)->toBeFalse()
        ->and($declined->requiresAttendedSelection)->toBeTrue()
        ->and($declined->message)->toContain('Not bought automatically: rule “Review Shopify”.')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        // Don't buy automatically reaches neither the Ship page's list nor the
        // purchase's re-check of the advertised offers.
        ->and($options->blindPurchaseOffers)->toHaveCount(1);

    $bought = app(PackageShippingWorkflow::class)->ship(
        $package,
        new PackageShippingRequest(blindOffer: shopifyBlindOffer()),
    );

    expect($bought->success)->toBeTrue("{$bought->title}: {$bought->message}")
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('lets Don\'t buy automatically beat a Try first rule naming Shopify\'s own choice', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();

    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create(['priority' => 0]);
    ShippingRule::factory()->dontBuyAutomatically()->soldThrough(ShippingRuleSoldThrough::Shopify)->create(['name' => 'Review Shopify', 'priority' => 10]);

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->message)->toContain('Not bought automatically: rule “Review Shopify”.')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('applies package weight conditions when excluding an attended blind purchase', function (): void {
    $package = blindPurchasePackage();
    $package->update(['weight' => 20]);
    allowBlindPurchase($package);
    registerBlindSource();

    ShippingRule::factory()->neverUse()->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
    ])->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create();

    $options = app(PackageShippingWorkflow::class)->prepareRates($package->fresh());

    expect($options->blindPurchaseOffers)->toBeEmpty();
});

it('refuses a forged purchase request for a rule-excluded blind offer', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();

    ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create();

    $result = app(PackageShippingWorkflow::class)->ship(
        $package,
        new PackageShippingRequest(blindOffer: shopifyBlindOffer()),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Unavailable')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('refuses a blind purchase for a shipment with no shipping method', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $package->shipment->update(['shipping_method_id' => null]);

    expect(app(PackageShippingWorkflow::class)->prepareRates($package->fresh())->blindPurchaseOffers)->toBeEmpty();

    $result = app(PackageShippingWorkflow::class)->ship(
        $package->fresh(),
        new PackageShippingRequest(blindOffer: shopifyBlindOffer()),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Shipping Method Required')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('reuses the advertised blind offer snapshot when checking sole-choice automation', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $offerRequests = 0;
    registerBlindSource(offerResolver: function () use (&$offerRequests): Collection {
        $offerRequests++;

        return $offerRequests === 1
            ? collect([shopifyBlindOffer()])
            : collect();
    });

    $rateService = app(ShippingRateService::class);
    $rateService->getShippingRates($package->id);
    $selected = $rateService->soleBlindPurchaseOfferForAutomation($package->id);

    expect($selected?->id())->toBe('Shopify:auto')
        ->and($rateService->getBlindPurchaseOffers())->toHaveCount(1)
        ->and($offerRequests)->toBe(1);
});

it('rejects a sole-offer snapshot belonging to another package', function (): void {
    $firstPackage = blindPurchasePackage();
    allowBlindPurchase($firstPackage);
    registerBlindSource();

    $rateService = app(ShippingRateService::class);
    $rateService->getShippingRates($firstPackage->id);

    $uspsCarrier = Carrier::factory()->usps()->create();
    $uspsService = CarrierService::factory()->uspsGroundAdvantage()->for($uspsCarrier)->create();
    $firstPackage->shipment->shippingMethod->carrierServices()->attach($uspsService);
    registerUspsRate();

    $secondPackage = Package::factory()->for($firstPackage->shipment)->create([
        'status' => PackageStatus::Unshipped,
    ]);
    $rateService->blindPurchaseOffersFor($secondPackage);

    expect(fn () => $rateService->soleBlindPurchaseOfferForAutomation($secondPackage->id))
        ->toThrow(LogicException::class, 'getShippingRates');
});

it('revalidates a sole blind offer at the purchase boundary', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $offerRequests = 0;
    $source = registerBlindSource(offerResolver: function () use (&$offerRequests): Collection {
        $offerRequests++;

        return $offerRequests === 1
            ? collect([shopifyBlindOffer()])
            : collect();
    });

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Rate Unavailable')
        ->and($offerRequests)->toBe(2)
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('requires attended selection when a shipping method has multiple blind choices', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);

    $priority = CarrierService::factory()->for(Carrier::factory()->usps())->create([
        'name' => 'Priority Mail',
        'service_code' => 'PRIORITY_MAIL',
    ]);
    SourceServiceMapping::factory()->shopify()->create([
        'external_carrier_id' => 'usps',
        'external_service_id' => 'Priority',
        'carrier_service_id' => $priority->id,
    ]);
    // Shopify may sell the method's Priority Mail, but not directly.
    $package->shipment->shippingMethod->carrierServices()->attach($priority);
    $package->shipment->shippingMethod->postageSources()->where('source_kind', 'direct')->delete();

    $source = registerBlindSource(collect([
        shopifyBlindOffer(),
        new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'usps:Priority',
            selectionLabel: 'USPS Priority Mail',
            carrierServiceId: $priority->id,
            carrierId: $priority->carrier_id,
        ),
    ]));

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue();

    $source->shouldNotHaveReceived('createShipment');
});

it('represents a shipping rule that pre-selects a blind purchase', function (): void {
    $package = blindPurchasePackage();
    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create();

    $result = app(RuleEvaluator::class)->evaluate($package->shipment->fresh(), $package);

    expect($result->preference?->isBlind())->toBeTrue()
        ->and($result->preference->blindPurchaseId())->toBe('Shopify:auto');
});

/**
 * `project-review/20`: the explicit choice wins over the method's on-time
 * requirement. A blind purchase has no delivery date, and is bought anyway.
 */
it('auto-ships a blind purchase for an order with a due-by date on a method that excludes late rates', function (bool $byRule): void {
    $package = blindPurchasePackage(withUspsRate: $byRule);
    allowBlindPurchase($package);
    $package->shipment->shippingMethod->update(['excludes_late_rates' => true, 'commitment_days' => 2]);
    $package->shipment->update(['deliver_by' => now()->addDays(2)]);
    $source = registerBlindSource();
    $source->shouldReceive('createShipment')->once()->andReturn(blindShipResponse());
    if ($byRule) {
        ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create();
    }

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
})->with(['sole choice' => false, 'rule' => true]);

it('auto-ships a blind purchase selected by a rule on a mixed shipping method', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $source->shouldReceive('createShipment')->once()->andReturn(blindShipResponse());

    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create();

    $result = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

/**
 * Shopify's version of the customs-weight problem runs the opposite way to
 * PolyBag's own, and the withholding is the whole remedy — issue `19`.
 */
it('turns a withheld Shopify purchase into a prompt rather than a shipping error', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    registerBlindSource()->shouldReceive('createShipment')->once()
        ->andThrow(new ShopifyDeclaredWeightException(2.29, 0.15));

    $result = app(PackageShippingWorkflow::class)->ship(
        $package,
        new PackageShippingRequest(blindOffer: shopifyBlindOffer()),
    );

    expect($result->success)->toBeFalse()
        ->and($result->requiresDeclaredWeightOverride)->toBeTrue()
        ->and($result->message)->toContain('2.29 lb')
        ->and($result->message)->toContain('0.15 lb')
        // Nothing was bought, and the fix is a product weight in somebody
        // else's catalog. Dissolving the packed box while they go and correct
        // it would be the worst possible answer.
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('asks the packer before insisting, then buys at the scale weight', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);

    $source = registerBlindSource();
    $source->shouldReceive('createShipment')->once()
        ->andThrow(new ShopifyDeclaredWeightException(2.29, 0.15))
        ->ordered();
    $source->shouldReceive('createShipment')->once()
        ->andReturnUsing(function (ShipRequest $request): ShipResponse {
            expect($request->overrideDeclaredWeight)->toBeTrue();

            return blindShipResponse();
        })
        ->ordered();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedBlindOfferId', 'Shopify:auto')
        ->call('confirmBlindPurchase')
        ->assertDispatched('open-modal', id: 'declared-weight-override')
        ->assertSet('overrideDeclaredWeight', false)
        ->call('confirmDeclaredWeightOverride');

    expect($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('never offers to scale customs weights for a blind purchase', function (): void {
    // The remedy behind that prompt rewrites the customs items PolyBag sends,
    // and a blind purchase sends none: the seller builds the declaration from
    // its own catalog. Asking would put a confirmation in front of the packer
    // that changes nothing, then fail for the reason they thought they had
    // resolved.
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $package->shipment->update(['country' => 'CA']);
    packHeavyProduct($package);

    registerBlindSource();

    $result = app(PackageShippingWorkflow::class)->ship(
        $package->fresh(),
        new PackageShippingRequest(blindOffer: shopifyBlindOffer(), hasReportPrinter: true),
    );

    expect($result->requiresCustomsWeightOverride)->toBeFalse()
        ->and($result->success)->toBeTrue();
});

it('refuses an international blind purchase when no report printer is configured', function (): void {
    // shopify-shipping-carrier/07 constraint 3 on the path that opened it: an
    // international Shopify purchase returns a separate CUSTOMS_FORM, and a
    // blind offer has no rate, so the gate asks the source about the lane.
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $package->shipment->update(['country' => 'CA']);

    $source = registerBlindSource();
    $source->shouldNotReceive('createShipment');

    $result = app(PackageShippingWorkflow::class)->ship(
        $package->fresh(),
        new PackageShippingRequest(blindOffer: shopifyBlindOffer(), hasReportPrinter: false),
    );

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Document Printer Required')
        ->and($result->message)->toContain('Shopify')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

/** A packed item whose product weighs far more than the box was weighed at. */
function packHeavyProduct(Package $package): void
{
    $product = Product::factory()->create(['weight' => 9.0]);

    $shipmentItem = ShipmentItem::factory()->create([
        'shipment_id' => $package->shipment_id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    PackageItem::factory()->create([
        'package_id' => $package->id,
        'product_id' => $product->id,
        'shipment_item_id' => $shipmentItem->id,
        'quantity' => 1,
    ]);

    $package->update(['weight' => 0.5]);
}

function blindPurchasePackage(bool $withUspsRate = false): Package
{
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);

    // Shopify may sell for the method and choose for itself (`auto`). The
    // method lists no service Shopify has a mapping for.
    $shippingMethod = ShippingMethod::factory()->create();
    ShippingMethodPostageSource::factory()->shopify()->any()->for($shippingMethod)->create();

    if ($withUspsRate) {
        $uspsService = CarrierService::factory()->uspsGroundAdvantage()->create([
            'carrier_id' => Carrier::factory()->usps()->create()->id,
        ]);
        $shippingMethod->carrierServices()->attach($uspsService->id);
    }

    $shipment = Shipment::factory()->for($shippingMethod)->create([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    return Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
}

function shopifyBlindOffer(): BlindPurchaseOffer
{
    return new BlindPurchaseOffer(
        source: 'Shopify',
        sourceLabel: 'Shopify Shipping',
        serviceCode: 'auto',
        selectionLabel: "Shopify's choice",
    );
}

/**
 * A stand-in for `ShopifyAdapter` that advertises without quoting. Registered
 * under the same name, so everything routes to it exactly as it would to the
 * real one — which is the point: what is under test is the path, not Shopify.
 */
/**
 * @param  Collection<int, BlindPurchaseOffer>|null  $offers
 */
function registerBlindSource(?Collection $offers = null, ?Closure $offerResolver = null): MockInterface
{
    $source = Mockery::mock(BlindPurchaseSource::class);
    $source->shouldReceive('getCarrierName')->andReturn('Shopify');
    $source->shouldReceive('isConfigured')->andReturnTrue();
    $source->shouldReceive('offerCapability')->andReturn(ServiceCapability::Unguaranteed);
    $source->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    // As Shopify answers: an international purchase returns its commercial
    // invoice as a separate document for the report printer.
    $source->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::Separate);
    $blindPurchaseOffers = $source->shouldReceive('blindPurchaseOffers');
    if ($offerResolver) {
        $blindPurchaseOffers->andReturnUsing($offerResolver);
    } else {
        $blindPurchaseOffers->andReturn($offers ?? collect([shopifyBlindOffer()]));
    }
    $source->shouldReceive('createShipment')->andReturnUsing(fn (): ShipResponse => blindShipResponse())->byDefault();

    app(CarrierRegistry::class)->registerInstance('Shopify', $source);

    return $source;
}

function registerUspsRate(
    ?float $price = 8.50,
    ?PackagingRequirement $packagingRequirement = null,
): void {
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('getCarrierName')->andReturn('USPS');
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('serviceCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn($price === null
        ? collect()
        : collect([new RateResponse(
            'USPS',
            'USPS_GROUND_ADVANTAGE',
            'Ground Advantage',
            $price,
            packagingRequirement: $packagingRequirement ?? PackagingRequirement::shipperPackaging(),
        )]));

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);
}

/**
 * What a blind purchase can report back: a tracking number, the carrier the
 * seller turned out to use, and nothing else.
 */
function blindShipResponse(): ShipResponse
{
    return new ShipResponse(
        success: true,
        trackingNumber: '9400111899223197428490',
        cost: null,
        carrier: 'USPS',
        service: null,
        labelData: base64_encode('LABEL-BYTES'),
        labelFormat: 'pdf',
        postageSource: PostageSource::PostageDataSource,
        postageDataSourceId: DataSource::where('source_type', ShopifySource::class)->value('id'),
    );
}

/*
|--------------------------------------------------------------------------
| Exclude from rate shopping — `shipping-rules/04`
|--------------------------------------------------------------------------
|
| The flag belongs to the catalog service, so a sole-choice blind purchase
| requesting it is skipped like a rate for it. Shopify's own choice names no
| service and is never skipped. A Try first rule naming the service still buys it.
|
*/

/**
 * A method Shopify alone sells for, listing Priority Mail excluded from rate
 * shopping. With `$auto`, Shopify may also choose for itself.
 *
 * @param  list<BlindPurchaseOffer>  $otherOffers  More offers Shopify makes beside it
 * @return array{0: Package, 1: CarrierService, 2: BlindPurchaseOffer}
 */
function reservedShopifyServicePackage(bool $auto, array $otherOffers = []): array
{
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $method = $package->shipment->shippingMethod;

    $priority = CarrierService::factory()->for(Carrier::factory()->usps())->create([
        'name' => 'Priority Mail',
        'service_code' => 'PRIORITY_MAIL',
    ]);
    SourceServiceMapping::factory()->shopify()->create([
        'external_carrier_id' => 'usps',
        'external_service_id' => 'Priority',
        'carrier_service_id' => $priority->id,
    ]);
    $method->carrierServices()->attach($priority, ['excluded_from_rate_shopping' => true]);
    $method->postageSources()->where('source_kind', 'direct')->delete();

    $priorityOffer = new BlindPurchaseOffer(
        source: 'Shopify',
        sourceLabel: 'Shopify Shipping',
        serviceCode: 'usps:Priority',
        selectionLabel: 'USPS Priority Mail',
        carrierServiceId: $priority->id,
        carrierId: $priority->carrier_id,
    );

    registerBlindSource(collect([...($auto ? [shopifyBlindOffer()] : []), $priorityOffer, ...$otherOffers]));

    return [$package, $priority, $priorityOffer];
}

it('never buys a sole-choice blind purchase requesting a service excluded from rate shopping', function (): void {
    [$package, , $priorityOffer] = reservedShopifyServicePackage(auto: false);

    $selection = app(UnattendedRateSelector::class)->select($package);
    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($selection->blindOffer)->toBeNull()
        ->and($selection->attendedAlternativeAvailable)->toBeTrue()
        ->and($declined->success)->toBeFalse()
        ->and($declined->requiresAttendedSelection)->toBeTrue()
        ->and($declined->title)->toBe('Reserved for Shipping Rules')
        ->and($declined->message)->toContain('Shopify Shipping USPS Priority Mail')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    // A packer still sees it and can buy it.
    expect(app(PackageShippingWorkflow::class)->prepareRates($package)->blindPurchaseOffers)->toHaveCount(1);

    $bought = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(blindOffer: $priorityOffer));

    expect($bought->success)->toBeTrue("{$bought->title}: {$bought->message}")
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('leaves Shopify\'s own choice as the sole choice when the other offer is excluded from rate shopping', function (): void {
    [$package] = reservedShopifyServicePackage(auto: true);

    $selection = app(UnattendedRateSelector::class)->select($package);

    expect($selection->blindOffer?->id())->toBe('Shopify:auto');
});

it('buys a blind purchase excluded from rate shopping when a Try first rule names it', function (): void {
    [$package, $priority] = reservedShopifyServicePackage(auto: true);
    ShippingRule::factory()->tryFirst($priority)->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create();

    $selection = app(UnattendedRateSelector::class)->select($package);

    expect($selection->blindOffer?->id())->toBe('Shopify:usps:Priority');
});

/**
 * An offer requesting another USPS service the method lists, not excluded
 * from rate shopping.
 */
function unreservedShopifyServiceOffer(Package $package, string $code, string $name): BlindPurchaseOffer
{
    $usps = Carrier::query()->where('name', Carrier::USPS)->firstOrFail();
    $service = CarrierService::factory()->for($usps)->create(['name' => $name, 'service_code' => strtoupper($code)]);
    SourceServiceMapping::factory()->shopify()->create([
        'external_carrier_id' => 'usps',
        'external_service_id' => $code,
        'carrier_service_id' => $service->id,
    ]);
    $package->shipment->shippingMethod->carrierServices()->attach($service);

    return new BlindPurchaseOffer(
        source: 'Shopify',
        sourceLabel: 'Shopify Shipping',
        serviceCode: "usps:{$code}",
        selectionLabel: "USPS {$name}",
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    );
}

it('holds a reserved sole blind choice for unverified duties terms, rather than calling it reserved for rules', function (): void {
    [$package] = reservedShopifyServicePackage(auto: false);
    $package->shipment->update(['country' => 'GB', 'city' => 'London', 'state_or_province' => null, 'postal_code' => 'SW1A 1AA']);

    $selection = app(UnattendedRateSelector::class)->select($package->fresh());
    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package->fresh(),
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    // A Try first rule could not buy it there either, so the destination is the reason.
    expect($selection->reservedForRulesAnything())->toBeFalse()
        ->and($selection->heldForSourceTermsAnything())->toBeTrue()
        ->and($declined->title)->toBe('Source Decides Duties Terms')
        ->and($declined->message)->not->toContain('rate shopping');
});

it('does not blame the flag when there was no sole blind choice to begin with', function (): void {
    [$package, , $priorityOffer] = reservedShopifyServicePackage(auto: false);
    $others = [
        unreservedShopifyServiceOffer($package, 'GroundAdvantage', 'Ground Advantage'),
        unreservedShopifyServiceOffer($package, 'Express', 'Priority Mail Express'),
    ];
    registerBlindSource(collect([$priorityOffer, ...$others]));

    $selection = app(UnattendedRateSelector::class)->select($package);
    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    // Two choices are left either way, so un-flagging Priority would not let
    // automation buy.
    expect($selection->blindOffer)->toBeNull()
        ->and($selection->reservedForRulesAnything())->toBeFalse()
        ->and($declined->success)->toBeFalse()
        ->and($declined->requiresAttendedSelection)->toBeTrue()
        ->and($declined->title)->not->toBe('Reserved for Shipping Rules');
});

it('buys the one unflagged blind choice left beside a reserved one', function (): void {
    [$package, , $priorityOffer] = reservedShopifyServicePackage(auto: false);
    $ground = unreservedShopifyServiceOffer($package, 'GroundAdvantage', 'Ground Advantage');
    registerBlindSource(collect([$priorityOffer, $ground]));

    expect(app(UnattendedRateSelector::class)->select($package)->blindOffer?->id())->toBe($ground->id());
});

it('names the Don\'t buy automatically rule, not the flag, when both stop a sole blind choice', function (): void {
    [$package] = reservedShopifyServicePackage(auto: false);
    ShippingRule::factory()->dontBuyAutomatically()->soldThrough(ShippingRuleSoldThrough::Shopify)->create(['name' => 'Review Shopify']);

    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($declined->success)->toBeFalse()
        ->and($declined->message)->toContain('Not bought automatically: rule “Review Shopify”.');
});

/*
|--------------------------------------------------------------------------
| Price limits — `shipping-rules/05`
|--------------------------------------------------------------------------
|
| A blind purchase has no price, so while a price-limit rule matches,
| automation buys none, whether a Try first rule chose it or it was the method's
| sole choice (PRD decision 4). A packer still can.
|
*/

it('withholds a sole-choice blind purchase under a price limit, and a packer can still buy it', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $selection = app(UnattendedRateSelector::class)->select($package);
    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($selection->blindOffer)->toBeNull()
        ->and($selection->attendedAlternativeAvailable)->toBeTrue()
        ->and($declined->success)->toBeFalse()
        ->and($declined->requiresAttendedSelection)->toBeTrue()
        ->and($declined->title)->toBe('Not Bought Automatically')
        ->and($declined->message)->toStartWith('Not bought automatically: rule “Over $40”. Shopify Shipping skipped: rule “Over $40” sets a price limit')
        ->and($declined->message)->toContain('A person can still buy it from the Ship page.')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');

    // Attended paths never read the limit.
    expect(app(PackageShippingWorkflow::class)->prepareRates($package)->blindPurchaseOffers)->toHaveCount(1);

    $bought = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(blindOffer: shopifyBlindOffer()));

    expect($bought->success)->toBeTrue("{$bought->title}: {$bought->message}")
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('withholds a blind purchase a Try first rule chose under a price limit', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create(['priority' => 0]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40', 'priority' => 10]);

    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($declined->success)->toBeFalse()
        ->and($declined->requiresAttendedSelection)->toBeTrue()
        ->and($declined->message)->toContain('Shopify Shipping skipped: rule “Over $40” sets a price limit')
        // Said once, though both the Prefer path and the sole choice met it.
        ->and(substr_count($declined->message, 'Shopify Shipping skipped'))->toBe(1)
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $source->shouldNotHaveReceived('createShipment');
});

it('rate shops when a price limit withholds the preferred blind purchase, and names both reasons', function (): void {
    // The USPS rate names no catalog service, so the method doesn't allow it:
    // rate shopping runs, and refuses it for a reason of its own.
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate(price: 8.50);
    $source = registerBlindSource();
    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->forMethods($package->shipment->shippingMethod)->create(['priority' => 0]);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40', 'priority' => 10]);

    $selection = app(UnattendedRateSelector::class)->select($package);
    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($selection->blindOffer)->toBeNull()
        ->and($selection->notAllowed)->toHaveCount(1)
        ->and($declined->title)->toBe('Not Allowed by Shipping Method')
        ->and($declined->message)->toStartWith('Not bought automatically: rule “Over $40”. Shopify Shipping skipped: rule “Over $40” sets a price limit')
        ->and($declined->message)->toContain('does not allow automation to buy any service it was offered: USPS Ground Advantage');

    $source->shouldNotHaveReceived('createShipment');
});

it('stops Shopify\'s own choice under "Don\'t buy automatically UPS over $30"', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    $ups = Carrier::factory()->create(['name' => 'Some UPS']);
    ShippingRule::factory()->dontBuyAutomatically(over: 30)->targetingCarriers($ups)->create(['name' => 'Expensive UPS']);

    $selection = app(UnattendedRateSelector::class)->select($package);
    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    // It names no carrier until bought, so it could be UPS over $30.
    expect($selection->blindOffer)->toBeNull()
        ->and($declined->success)->toBeFalse()
        ->and($declined->message)->toStartWith('Not bought automatically: rule “Expensive UPS”. Shopify Shipping skipped: rule “Expensive UPS” sets a price limit');

    $source->shouldNotHaveReceived('createShipment');
});

it('buys Shopify\'s own choice under a price rule sold through Amazon Buy Shipping', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    registerBlindSource();
    ShippingRule::factory()->dontBuyAutomatically(over: 30)->soldThrough(ShippingRuleSoldThrough::Amazon)->create(['name' => 'Expensive Amazon']);

    expect(app(UnattendedRateSelector::class)->select($package)->blindOffer?->id())->toBe(shopifyBlindOffer()->id());
});

it('buys a Shopify blind purchase for a USPS service under "Don\'t buy automatically UPS over $30"', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    Carrier::factory()->usps()->create();
    $offer = unreservedShopifyServiceOffer($package, 'GroundAdvantage', 'Ground Advantage');
    registerBlindSource(collect([$offer]));
    $ups = Carrier::factory()->create(['name' => 'Some UPS']);
    ShippingRule::factory()->dontBuyAutomatically(over: 30)->targetingCarriers($ups)->create(['name' => 'Expensive UPS']);

    expect(app(UnattendedRateSelector::class)->select($package)->blindOffer?->id())->toBe($offer->id());
});

it('does not withhold a blind purchase under a price rule whose conditions do not match', function (): void {
    $package = blindPurchasePackage();
    $package->update(['weight' => 1]);
    allowBlindPurchase($package);
    registerBlindSource();
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->withConditions([
        ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 10]],
    ])->create();

    expect(app(UnattendedRateSelector::class)->select($package->fresh())->blindOffer?->id())->toBe('Shopify:auto');
});

it('names the price limit, not the flag, when both stop a sole blind choice', function (): void {
    [$package] = reservedShopifyServicePackage(auto: false);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    expect($declined->success)->toBeFalse()
        ->and($declined->title)->toBe('Not Bought Automatically')
        ->and($declined->message)->toStartWith('Not bought automatically: rule “Over $40”. Shopify Shipping skipped: rule “Over $40” sets a price limit')
        ->and($declined->message)->not->toContain('rate shopping');
});

it('does not say a price limit skipped a blind purchase a Never use rule already removed', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $source = registerBlindSource();
    ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Shopify)->create(['name' => 'No Shopify']);
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    // Nobody can buy it, so nothing was withheld from automation.
    expect($declined->success)->toBeFalse()
        ->and($declined->message)->not->toContain('Shopify Shipping skipped')
        ->and($declined->message)->not->toContain('Over $40');

    $source->shouldNotHaveReceived('createShipment');
});

it('names the price limit, not the duties-terms hold, when both stop a sole blind choice', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $package->shipment->update(['country' => 'GB', 'city' => 'London', 'state_or_province' => null, 'postal_code' => 'SW1A 1AA']);
    $source = registerBlindSource();
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $selection = app(UnattendedRateSelector::class)->select($package->fresh());
    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package->fresh(),
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    // Don't buy automatically is applied before the hold (shipping-rules/03 and 04),
    // so the rule is the reason given.
    expect($selection->heldForSourceTermsAnything())->toBeFalse()
        ->and($declined->success)->toBeFalse()
        ->and($declined->requiresAttendedSelection)->toBeTrue()
        ->and($declined->message)->toStartWith('Not bought automatically: rule “Over $40”. Shopify Shipping skipped: rule “Over $40” sets a price limit');

    $source->shouldNotHaveReceived('createShipment');
});

it('does not say a price limit skipped a blind purchase when there was no sole choice', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);

    $priority = CarrierService::factory()->for(Carrier::factory()->usps())->create([
        'name' => 'Priority Mail',
        'service_code' => 'PRIORITY_MAIL',
    ]);
    SourceServiceMapping::factory()->shopify()->create([
        'external_carrier_id' => 'usps',
        'external_service_id' => 'Priority',
        'carrier_service_id' => $priority->id,
    ]);
    $package->shipment->shippingMethod->carrierServices()->attach($priority);
    $package->shipment->shippingMethod->postageSources()->where('source_kind', 'direct')->delete();

    $source = registerBlindSource(collect([
        shopifyBlindOffer(),
        new BlindPurchaseOffer(
            source: 'Shopify',
            sourceLabel: 'Shopify Shipping',
            serviceCode: 'usps:Priority',
            selectionLabel: 'USPS Priority Mail',
            carrierServiceId: $priority->id,
            carrierId: $priority->carrier_id,
        ),
    ]));
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $declined = app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(cleanupOnFailure: false),
    );

    // Two choices: automation would not have bought either, rule or no rule.
    expect($declined->success)->toBeFalse()
        ->and($declined->requiresAttendedSelection)->toBeTrue()
        ->and($declined->message)->not->toContain('Shopify Shipping skipped');

    $source->shouldNotHaveReceived('createShipment');
});

/*
|--------------------------------------------------------------------------
| Pre-selection — `shipping-rules/06`
|--------------------------------------------------------------------------
|
| When automation would buy a blind purchase, the Ship page pre-selects it.
| The confirmation stays unticked and required: that is the packer's consent
| (ADR-0003 decision 6).
|
*/

it('pre-selects the blind purchase automation would buy, as its sole choice or a Try first rule\'s', function (bool $byRule): void {
    $package = blindPurchasePackage(withUspsRate: $byRule);
    allowBlindPurchase($package);
    registerBlindSource();

    if ($byRule) {
        // With a USPS rate beside it, Shopify is no sole choice: the rule picks it.
        registerUspsRate();
        ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create(['name' => 'Ship via Shopify']);
    }

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    $selection = app(UnattendedRateSelector::class)->select($package->fresh());

    expect($selection->blindOffer?->id())->toBe('Shopify:auto')
        ->and($options->selectedBlindOfferId)->toBe($selection->blindOffer?->id())
        ->and($options->selectedRateIndex)->toBeNull()
        ->and($options->automationDecline)->toBeNull();

    if ($byRule) {
        expect(collect($options->ruleTrace)->firstWhere('ruleName', 'Ship via Shopify')['summary'])->toBe('picked its target');
    }
})->with([
    'the sole choice' => [false],
    'a Try first rule sold through Shopify' => [true],
]);

it('still buys a pre-selected blind purchase only once the packer confirms it', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate();
    $source = registerBlindSource();
    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create();

    $page = Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSet('selectedBlindOfferId', 'Shopify:auto')
        ->assertSet('selectedRateIndex', null)
        ->assertSet('confirmedBlindPurchase', false)
        ->call('ship')
        ->assertDispatched('open-modal', id: 'blind-purchase-confirm');

    expect($package->fresh()->status)->toBe(PackageStatus::Unshipped);
    $source->shouldNotHaveReceived('createShipment');

    $page->call('confirmBlindPurchase');

    expect($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('does not pre-select a blind purchase held for unverified duties terms', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    $package->shipment->update(['country' => 'GB', 'city' => 'London', 'state_or_province' => null, 'postal_code' => 'SW1A 1AA']);
    registerBlindSource();

    $options = app(PackageShippingWorkflow::class)->prepareRates($package->fresh());

    // A hold is a decline, not a pre-selection: a person still can buy it.
    expect($options->blindPurchaseOffers)->toHaveCount(1)
        ->and($options->selectedBlindOfferId)->toBeNull()
        ->and($options->automationDecline['title'])->toBe('Source Decides Duties Terms');
});

it('does not pre-select a blind purchase a price limit withholds', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    registerBlindSource();
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($options->selectedBlindOfferId)->toBeNull()
        ->and($options->automationDecline['message'])->toContain('Shopify Shipping skipped: rule “Over $40” sets a price limit')
        ->and($options->automationDecline['message'])->toContain('Rules: “Over $40” kept 1 offer over $40.00 from automatic purchase.');
});

it('counts against a price limit only the blind purchases automation would have bought', function (): void {
    // Two sources, so Shopify is no sole choice: automation would never have
    // bought it, and the limit stood in nobody's way. The USPS rate is under it.
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate(price: 8.50);
    registerBlindSource();
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $selection = app(UnattendedRateSelector::class)->select($package->fresh());
    $entry = collect($selection->trace->entries)->firstWhere('ruleName', 'Over $40');
    $declined = app(UnattendedRateSelector::class)->refusal($package->fresh(), $selection);

    expect($entry->offerCount)->toBe(0)
        ->and($entry->summary())->toBe('kept 0 offers over $40.00 from automatic purchase')
        ->and($declined->message)->not->toContain('Over $40');
});

it('counts a sole-choice blind purchase a price limit withheld', function (): void {
    $package = blindPurchasePackage();
    allowBlindPurchase($package);
    registerBlindSource();
    ShippingRule::factory()->dontBuyAutomatically(over: 40)->create(['name' => 'Over $40']);

    $selection = app(UnattendedRateSelector::class)->select($package->fresh());

    expect(collect($selection->trace->entries)->firstWhere('ruleName', 'Over $40')->offerCount)->toBe(1);
});

it('counts what exclusions did on the Ship page when a Try first rule\'s blind purchase settles it', function (): void {
    $package = blindPurchasePackage(withUspsRate: true);
    allowBlindPurchase($package);
    registerUspsRate();
    registerBlindSource();
    ShippingRule::factory()->tryFirst()->soldThrough(ShippingRuleSoldThrough::Shopify)->create(['name' => 'Ship via Shopify', 'priority' => 0]);
    ShippingRule::factory()->neverUse()->soldThrough(ShippingRuleSoldThrough::Direct)->create(['name' => 'No direct', 'priority' => 10]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    $auto = app(UnattendedRateSelector::class)->select($package->fresh());

    // The page quoted anyway, so it counts.
    expect($options->selectedBlindOfferId)->toBe('Shopify:auto')
        ->and(collect($options->ruleTrace)->pluck('summary', 'ruleName')->all())->toBe([
            'Ship via Shopify' => 'picked its target',
            'No direct' => 'hid 1 offer from packers and automation',
        ])
        // Automation buys it without quoting, so it can't.
        ->and($auto->blindOffer?->id())->toBe('Shopify:auto')
        ->and(collect($auto->trace->entries)->firstWhere('ruleName', 'No direct')->summary())->toBe('matched');
});
