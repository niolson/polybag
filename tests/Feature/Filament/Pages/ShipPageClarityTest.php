<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\Contracts\RecoversUnresolvedPurchase;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingOptions;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Filament\Pages\Pack;
use App\Filament\Pages\Ship;
use App\Filament\Resources\ShipmentResource;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\User;
use App\Notifications\LabelNotRecorded;
use App\Services\Carriers\CarrierRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

/**
 * A workflow that offers fixed options and buys nothing.
 */
function fixedOptionsWorkflow(PackageShippingOptions $options): PackageShippingWorkflow
{
    return new class($options) implements PackageShippingWorkflow
    {
        public function __construct(private PackageShippingOptions $options) {}

        public function prepareRates(Package $package): PackageShippingOptions
        {
            return $this->options;
        }

        public function ship(Package $package, PackageShippingRequest $request): PackageShippingResult
        {
            return PackageShippingResult::failed('Unused', 'Unused');
        }

        public function autoShip(Package $package, PackageAutoShippingRequest $request): PackageShippingResult
        {
            return PackageShippingResult::failed('Unused', 'Unused');
        }

        public function checkEarlierPurchases(Package $package, string $labelFormat = 'pdf', ?int $labelDpi = null, ?int $userId = null): ?PackageShippingResult
        {
            return null;
        }
    };
}

function clarityPackage(): Package
{
    $carrier = Carrier::factory()->usps()->create();
    $service = CarrierService::factory()->uspsGroundAdvantage()->create(['carrier_id' => $carrier->id]);
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service->id);

    $shipment = Shipment::factory()->create(['shipping_method_id' => $method->id]);
    $product = Product::factory()->create(['weight' => 1.0]);
    $shipmentItem = ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id, 'quantity' => 1, 'transparency' => false]);

    $package = Package::create([
        'shipment_id' => $shipment->id,
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => 2.0, 'height' => 10, 'width' => 8, 'length' => 6,
        'status' => PackageStatus::Unshipped,
    ]);
    $package->packageItems()->create(['shipment_item_id' => $shipmentItem->id, 'product_id' => $product->id, 'quantity' => 1]);

    return $package;
}

function noRatesOptions(): PackageShippingOptions
{
    return new PackageShippingOptions(rateOptions: [], rateOptionLabels: [], rateOptionDescriptions: [], deliverByDate: null, allRatesLate: false);
}

it('names the shipment and recipient in the heading, with the way back to Pack and the Shipment', function (): void {
    $package = clarityPackage();
    $package->shipment->update(['shipment_reference' => 'ORD-2000', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'city' => 'Springfield', 'state_or_province' => 'IL', 'country' => 'US']);
    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(noRatesOptions()));

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSee('Ship ORD-2000')
        ->assertSee('Ada Lovelace · Springfield, IL · Package '.$package->id)
        ->assertSee(Pack::getUrl(['shipment_id' => $package->shipment_id]), escape: false)
        ->assertSee(ShipmentResource::getUrl('view', ['record' => $package->shipment_id]), escape: false);
});

it('keeps Scan & Pack lit in the sidebar on the Ship page', function (): void {
    expect(Pack::getNavigationItemActiveRoutePattern())->toContain(Ship::getRouteName());
});

it('leads back to Manual Ship, even after a reload, when Manual Ship opened the page', function (): void {
    $package = clarityPackage();
    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(noRatesOptions()));

    session()->put('ship_return_url', '/manual-ship');

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSet('returnUrl', '/manual-ship')
        ->assertSee('Back to Manual Ship')
        ->assertDontSee('Back to Pack</a>', escape: false);

    // The one-time return URL is gone; the page still knows where it came from.
    expect(session()->has('ship_return_url'))->toBeFalse();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSet('returnUrl', '/manual-ship')
        ->assertSee('Back to Manual Ship');

    expect(Ship::openedFromManualShip($package->id))->toBeTrue()
        ->and(Ship::openedFromManualShip($package->id + 1))->toBeFalse();
});

it('lights Manual Ship, not Scan & Pack, on a Ship page Manual Ship opened', function (): void {
    $manual = clarityPackage();
    $packed = $manual->replicate();
    $packed->shipment_id = Shipment::factory()->create(['shipping_method_id' => $manual->shipment->shipping_method_id])->id;
    $packed->save();
    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(noRatesOptions()));

    $activeItem = fn (string $html): ?string => preg_match('/fi-sidebar-item fi-active.*?<span[^>]*fi-sidebar-item-label[^>]*>\s*(.*?)\s*</s', $html, $m) ? $m[1] : null;

    $first = $this->withSession(['ship_return_url' => '/manual-ship'])->get('/ship/'.$manual->id)->assertOk();
    expect($activeItem($first->getContent()))->toBe('Manual Ship')
        ->and($activeItem($this->get('/ship/'.$manual->id)->getContent()))->toBe('Manual Ship')
        ->and($activeItem($this->get('/ship/'.$packed->id)->getContent()))->toBe('Scan &amp; Pack');
});

it('shows the price apart, the delivery in words, and lateness as a badge', function (): void {
    $package = clarityPackage();
    $rate = fn (string $code, float $price, array $extra = []): array => [
        ...(new RateResponse('USPS', $code, $code, $price, deliveryCommitment: 'MILITARY'))->toArray(),
        ...$extra,
    ];

    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(new PackageShippingOptions(
        rateOptions: [
            0 => $rate('PRIORITY', 8.62, ['delivery' => 'late']),
            1 => $rate('GROUND', 6.10, ['delivery' => 'unknown']),
        ],
        rateOptionLabels: [0 => '[USPS] PRIORITY', 1 => '[USPS] GROUND'],
        rateOptionDescriptions: [0 => 'Delivers Mon, Oct 26', 1 => 'Military mail, no date'],
        deliverByDate: 'Fri, Oct 23',
        allRatesLate: false,
        unratedSources: ['UPS', 'FedEx'],
    )));

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSeeHtml('data-testid="rate-price"')
        ->assertSee('$8.62')
        ->assertSee('$6.10')
        ->assertSee('Delivers Mon, Oct 26')
        ->assertSee('Military mail, no date')
        ->assertSee('Late')
        ->assertSee('No delivery estimate')
        ->assertDontSee('LATE')
        ->assertSee('No rate from UPS or FedEx for this package.');
});

it('counts the items in a package, not its lines', function (): void {
    $package = clarityPackage();
    $line = $package->packageItems()->first();
    $line->shipmentItem->update(['quantity' => 2]);
    $line->update(['quantity' => 2]);
    $other = ShipmentItem::factory()->create(['shipment_id' => $package->shipment_id, 'product_id' => Product::factory()->create()->id, 'quantity' => 1]);
    $package->packageItems()->create(['shipment_item_id' => $other->id, 'product_id' => $other->product_id, 'quantity' => 1]);
    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(noRatesOptions()));

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSee('2 lines, 3 items');
});

it('says a manual shipment has no items instead of an empty card', function (): void {
    $package = Package::create([
        'shipment_id' => Shipment::factory()->create()->id,
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => 2.0, 'height' => 10, 'width' => 8, 'length' => 6,
        'status' => PackageStatus::Unshipped,
    ]);

    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(noRatesOptions()));

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSee('No items: manual shipment.')
        ->assertSee('0 items');
});

describe('a label sold but not recorded', function (): void {
    beforeEach(function (): void {
        // The carrier sells the label, then saving it fails: the column the
        // Label insert writes is missing.
        Schema::table('package_labels', fn (Blueprint $table) => $table->dropColumn('carrier_account_fingerprint'));

        $this->sold = ShipResponse::success(
            trackingNumber: 'TRACK123',
            cost: 8.50,
            carrier: 'USPS',
            service: 'USPS_GROUND_ADVANTAGE',
            labelData: base64_encode('label'),
        );

        $adapter = Mockery::mock(DirectCarrierAdapter::class, RecoversUnresolvedPurchase::class);
        $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
        $adapter->shouldReceive('getCarrierName')->andReturn('USPS');
        $adapter->shouldReceive('isConfigured')->andReturn(true);
        $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
        $adapter->shouldReceive('getRates')->andReturn(collect());
        $adapter->shouldReceive('createShipment')->once()->andReturn($this->sold);
        $adapter->shouldReceive('recoverPurchase')->andReturn($this->sold);
        app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

        $this->package = clarityPackage();
    });

    function selectQuotedRate($component, Package $package): void
    {
        $component->set('rateOptions', [
            0 => quotedDirectly($package, new RateResponse('USPS', 'USPS_GROUND_ADVANTAGE', 'USPS Ground Advantage', 8.50))->toArray(),
        ]);
        $component->set('selectedRateIndex', 0);
    }

    it('shows the failure on the page, with Buy still there to recover it', function (): void {
        $component = Livewire::test(Ship::class, ['package_id' => $this->package->id]);
        selectQuotedRate($component, $this->package);

        $component->call('ship')
            ->assertSet('purchaseError.title', 'Label Bought but Not Recorded')
            ->assertSeeHtml('data-testid="purchase-error"')
            ->assertSee('USPS sold label TRACK123, but PolyBag could not save it.')
            ->assertActionVisible('Ship');

        expect($this->package->fresh()->status)->toBe(PackageStatus::Unshipped);
    });

    it('says on reload that a sold label is waiting, and fetches it without a rate', function (): void {
        $component = Livewire::test(Ship::class, ['package_id' => $this->package->id]);
        selectQuotedRate($component, $this->package);
        $component->call('ship');

        // No fresh rate comes back, so Buy stays disabled: the label is
        // fetched by its own action.
        $reloaded = Livewire::test(Ship::class, ['package_id' => $this->package->id])
            ->assertSet('purchaseError', null)
            ->assertSet('rateOptions', [])
            ->assertActionDisabled('Ship')
            ->assertSeeHtml('data-testid="unfinished-purchase"')
            ->assertSee('USPS sold label TRACK123 for this package that PolyBag did not save.')
            ->assertSee('Use Check Earlier Purchase to fetch it from USPS')
            ->assertActionVisible('checkEarlierPurchase')
            ->assertActionEnabled('checkEarlierPurchase');

        // Saving works again, so the label USPS hands back is recorded.
        Schema::table('package_labels', fn (Blueprint $table) => $table->string('carrier_account_fingerprint', 64)->nullable());

        $reloaded->callAction('checkEarlierPurchase')
            ->assertNotified('Label Found');

        expect($this->package->fresh()->status)->toBe(PackageStatus::Shipped)
            ->and($this->package->fresh()->tracking_number)->toBe('TRACK123');
    });

    it('sends the bell notification once, however often recording fails', function (): void {
        $component = Livewire::test(Ship::class, ['package_id' => $this->package->id]);
        selectQuotedRate($component, $this->package);
        $component->call('ship');

        // The retry asks USPS for the same label, and saving fails again.
        $component->call('ship')
            ->assertSet('purchaseError.title', 'Label Bought but Not Recorded');

        expect(auth()->user()->notifications()->where('type', LabelNotRecorded::class)->count())->toBe(1);
    });
});

it('frees the package when the source says the earlier purchase bought nothing', function (): void {
    $package = clarityPackage();
    $adapter = Mockery::mock(DirectCarrierAdapter::class, RecoversUnresolvedPurchase::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('getCarrierName')->andReturn('USPS');
    $adapter->shouldReceive('isConfigured')->andReturn(true);
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect());
    $adapter->shouldReceive('recoverPurchase')->once()->andReturn(ShipResponse::failure('No label for this key.'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    // Spent, and nobody heard back.
    $rate = quotedDirectly($package, new RateResponse('USPS', 'USPS_GROUND_ADVANTAGE', 'USPS Ground Advantage', 8.50));
    ShippingOffer::query()->where('public_id', $rate->offerId)->firstOrFail()->forceFill(['consumed_at' => now()])->save();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSee('never heard back from USPS')
        ->callAction('checkEarlierPurchase')
        ->assertNotified('Nothing Was Bought')
        ->assertActionHidden('checkEarlierPurchase')
        ->assertDontSeeHtml('data-testid="unfinished-purchase"');
});

describe('an unfinished Shopify purchase', function (): void {
    it('offers Check Earlier Purchase when Shopify returned a purchase result to poll', function (): void {
        $package = clarityPackage();
        $source = createShopifyDataSource();
        ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
            'package_id' => $package->id,
            'postage_data_source_id' => $source->id,
            'purchase_context' => ['shopify_purchase_result_id' => 'gid://shopify/ShippingLabelPurchaseResult/1'],
        ]);

        app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(noRatesOptions()));

        Livewire::test(Ship::class, ['package_id' => $package->id])
            ->assertSeeHtml('data-testid="unfinished-purchase"')
            ->assertSee('A Shopify label purchase was started for this package')
            ->assertSee('Use Check Earlier Purchase')
            ->assertActionVisible('checkEarlierPurchase');
    });

    it('tells the packer not to buy another when a Shopify purchase got no reply', function (): void {
        $package = clarityPackage();
        $source = createShopifyDataSource();
        ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
            'package_id' => $package->id,
            'postage_data_source_id' => $source->id,
        ]);

        app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(noRatesOptions()));

        Livewire::test(Ship::class, ['package_id' => $package->id])
            ->assertSeeHtml('data-testid="unfinished-purchase"')
            ->assertSee('never got a reply')
            ->assertSee('Do not buy another label')
            ->assertActionHidden('checkEarlierPurchase');
    });
});

it('warns that a rule cannot be checked, above the rates', function (): void {
    $package = clarityPackage();

    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(new PackageShippingOptions(
        rateOptions: [0 => (new RateResponse('USPS', 'GROUND', 'Ground Advantage', 6.10))->toArray()],
        rateOptionLabels: [0 => '[USPS] Ground Advantage'],
        rateOptionDescriptions: [0 => ''],
        deliverByDate: null,
        allRatesLate: false,
        automationDecline: [
            'title' => "Shipping Rule Can't Be Checked",
            'message' => "Rule “Hold oversize” has a condition that can't be checked.",
        ],
    )));

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSeeHtml('data-testid="automation-decline"')
        ->assertSee("Automation wouldn't buy a label for this package", false)
        ->assertSee("Rule “Hold oversize” has a condition that can't be checked.")
        ->assertSet('selectedRateIndex', null)
        ->assertSee('$6.10');
});

it('shows matched shipping rules by default and reveals non-matching rules on toggle, linked to the rules for whoever may read them', function (bool $isManager): void {
    $this->actingAs($isManager ? User::factory()->manager()->create() : User::factory()->create(['role' => Role::Packer]));
    $package = clarityPackage();

    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(new PackageShippingOptions(
        rateOptions: [0 => (new RateResponse('USPS', 'GROUND', 'Ground Advantage', 6.10))->toArray()],
        rateOptionLabels: [0 => '[USPS] Ground Advantage'],
        rateOptionDescriptions: [0 => ''],
        deliverByDate: null,
        allRatesLate: false,
        selectedRateIndex: 0,
        ruleTrace: [
            ['ruleId' => 1, 'ruleName' => 'Hawaii Priority', 'action' => 'Try first', 'outcome' => 'not_matched', 'conditionLabel' => 'Destination', 'summary' => "didn't match (Destination)", 'sentence' => 'When the destination is in US (AK, HI), try USPS Priority Mail first.'],
            ['ruleId' => 2, 'ruleName' => 'Over $40', 'action' => "Don't buy automatically", 'outcome' => 'matched', 'conditionLabel' => null, 'summary' => 'kept 0 offers over $40.00 from automatic purchase', 'sentence' => "For every shipment, don't buy any rate over \$40.00 automatically."],
        ],
    )));

    $page = Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSeeHtml('data-testid="shipping-rules-panel"')
        ->assertSee('Over $40')
        ->assertSee('Kept 0 offers over $40.00 from automatic purchase.')
        ->assertSee('Show 1 non-matching rule')
        ->assertDontSee('Hawaii Priority')
        ->assertDontSeeHtml('data-testid="automation-decline"')
        ->assertSet('selectedRateIndex', 0);

    $isManager
        ? $page->assertSee('Open Shipping Rules')
        : $page->assertDontSee('Open Shipping Rules');

    $page->call('toggleNonMatchingRules')
        ->assertSee('Hide 1 non-matching rule')
        ->assertSee('Hawaii Priority')
        ->assertSee("Didn't match (Destination).")
        ->assertSee('When the destination is in US (AK, HI), try USPS Priority Mail first.');
})->with([
    'a Manager' => [true],
    'a packer' => [false],
]);

it('wraps a long service name and keeps a rule outcome badge whole', function (): void {
    $package = clarityPackage();
    $name = 'Ground Advantage Machinable Cubic Non-Soft Pack Tier 2';

    app()->instance(PackageShippingWorkflow::class, fixedOptionsWorkflow(new PackageShippingOptions(
        rateOptions: [0 => (new RateResponse('USPS', 'GROUND', $name, 12.39))->toArray()],
        rateOptionLabels: [0 => "[USPS] {$name}"],
        rateOptionDescriptions: [0 => ''],
        deliverByDate: null,
        allRatesLate: false,
        selectedRateIndex: 0,
        ruleTrace: [
            ['ruleId' => 2, 'ruleName' => 'Over $40', 'action' => "Don't buy automatically", 'outcome' => 'matched', 'conditionLabel' => null, 'summary' => 'kept 0 offers over $40.00 from automatic purchase', 'sentence' => "For every shipment, don't buy any rate over \$40.00 automatically."],
        ],
    )));

    $html = Livewire::test(Ship::class, ['package_id' => $package->id])->html();

    expect($html)->toMatch('/<span class="[^"]*\bbreak-words\b[^"]*">\s*'.preg_quote($name, '/').'/')
        ->and($html)->toMatch('/fi-badge[^"]*shrink-0|shrink-0[^"]*fi-badge/');
});
