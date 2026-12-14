<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PostageSources\ObservedServiceIdentity;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\OtdrProtectedOrders;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Filament\Resources\DataSources\Pages\EditDataSource;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\PostageSourcesRelationManager;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\SettingsService;
use Carbon\Carbon;
use Database\Seeders\ShippingMethodSeeder;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| amazon-buy-shipping/16, 17 — on-time and OTDR-protection requirements
|--------------------------------------------------------------------------
|
| The shipping method decides what automation insists on: the due-by date for
| every order on it, OTDR protection for the kinds of Amazon order ticked.
|
*/

beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

function requirementsRate(float $price, ?string $deliveryDate, ?bool $otdrProtected = null, array $reasonCodes = []): RateResponse
{
    return new RateResponse(
        carrier: 'MockCarrier',
        serviceCode: 'GROUND',
        serviceName: 'Ground',
        price: $price,
        deliveryDate: $deliveryDate,
        metadata: $otdrProtected === null ? [] : ['benefits' => [
            'includedBenefits' => $otdrProtected ? ['OTDR_PROTECTED'] : [],
            'excludedBenefits' => $otdrProtected ? [] : [['benefit' => 'OTDR_PROTECTED', 'reasonCodes' => $reasonCodes]],
        ]],
        // The method's listed service, so the allowance passes it.
        carrierServiceId: requirementsService()->id,
    );
}

/**
 * The one service every method here lists.
 */
function requirementsService(): CarrierService
{
    $carrier = Carrier::firstOrCreate(['name' => 'MockCarrier'], Carrier::factory()->raw(['name' => 'MockCarrier', 'active' => true]));

    return CarrierService::firstOrCreate(
        ['carrier_id' => $carrier->id, 'service_code' => 'GROUND'],
        CarrierService::factory()->raw(['carrier_id' => $carrier->id, 'name' => 'Ground', 'service_code' => 'GROUND', 'active' => true]),
    );
}

/**
 * @param  array<int, RateResponse>  $rates
 */
function registerRequirementsAdapter(array $rates): void
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect($rates));
    $adapter->shouldReceive('createShipment')->andReturnUsing(fn ($request): ShipResponse => ShipResponse::success(
        trackingNumber: 'REQ123',
        cost: 5.00,
        carrier: 'MockCarrier',
        service: 'Ground',
        labelData: base64_encode('label'),
    ));

    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);
}

/**
 * @param  array<string, mixed>  $method  Shipping method attributes
 * @param  list<string>|null  $programs  The Amazon order's `amazon_programs`
 * @param  list<OtdrProtectedOrders>|null  $otdr  Give the method an Amazon Buy Shipping row requiring protection for these
 */
function packageForOrderFrom(
    ?DataSource $connection,
    ?Carbon $deliverBy = new Carbon('tomorrow'),
    array $method = [],
    ?array $programs = null,
    ?array $otdr = null,
): Package {
    $carrierService = requirementsService();
    $shippingMethod = ShippingMethod::factory()->create(['name' => 'Standard', 'commitment_days' => null, ...$method]);
    $shippingMethod->carrierServices()->attach($carrierService->id);

    if ($otdr !== null) {
        ShippingMethodPostageSource::factory()->amazon()->for($shippingMethod)->create(['otdr_protection_orders' => $otdr]);
    }

    $product = Product::factory()->create(['weight' => 1.5]);
    $shipment = Shipment::factory()->create([
        'shipping_method_id' => $shippingMethod->id,
        'data_source_id' => $connection?->id,
        'deliver_by' => $deliverBy,
        'metadata' => $programs === null ? null : ['amazon_programs' => $programs],
    ]);
    $shipmentItem = ShipmentItem::factory()->create([
        'shipment_id' => $shipment->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $package = Package::factory()->for($shipment)->create([
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => 2.0,
        'height' => 10,
        'width' => 8,
        'length' => 6,
        'status' => PackageStatus::Unshipped,
    ]);

    $package->packageItems()->create([
        'shipment_item_id' => $shipmentItem->id,
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    return $package;
}

function autoShipForRequirements(Package $package): mixed
{
    return app(PackageShippingWorkflow::class)->autoShip(
        $package,
        new PackageAutoShippingRequest(userId: test()->user->id, cleanupOnFailure: false),
    );
}

beforeEach(function (): void {
    $this->actingAs($this->user = User::factory()->create());
});

it('buys nothing for an Amazon order whose rates are all late, and names the shipping method', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create(), method: ['name' => 'Two Day']);
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::parse('+5 days')->toDateString()),
        requirementsRate(4.00, null),
    ]);

    $result = autoShipForRequirements($package);

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('No On-Time Rates')
        ->and($result->message)->toContain('The shipping method "Two Day" requires a rate that arrives by the due-by date')
        ->and($result->message)->toContain('change the requirement on the shipping method')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('leads with the missing on-time rate, and names a price limit that also withheld a rate once', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create(), method: ['name' => 'Two Day']);
    ShippingRule::factory()->priceLimit(5)->create(['name' => 'Price limit']);
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::parse('+5 days')->toDateString()),
        requirementsRate(4.00, Carbon::parse('+5 days')->toDateString()),
    ]);

    $result = autoShipForRequirements($package);

    expect($result->title)->toBe('No On-Time Rates')
        ->and($result->message)->toStartWith('The shipping method "Two Day" requires a rate that arrives by the due-by date')
        ->and(substr_count($result->message, '“Price limit”'))->toBe(1)
        ->and($result->message)->not->toContain('Not bought automatically');
});

it('says a price limit withheld the on-time rates, rather than that none arrive on time', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create(), method: ['name' => 'Two Day']);
    ShippingRule::factory()->priceLimit(5)->create(['name' => 'Over $5']);
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::tomorrow()->toDateString()),
        requirementsRate(4.00, Carbon::parse('+5 days')->toDateString()),
    ]);

    $result = autoShipForRequirements($package);

    expect($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('On-Time Rates Over Price Limit')
        ->and($result->message)->toStartWith('MockCarrier Ground ($6.00) arrives by the due-by date, as the shipping method "Two Day" requires, but it is over a price limit set by a shipping rule.')
        ->and($result->message)->toContain('raise the limit on the rule')
        ->and($result->message)->not->toContain("none of this package's rates")
        ->and(substr_count($result->message, '“Over $5”'))->toBe(1)
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('buys the cheapest late rate when the method does not exclude late rates', function (DataSource $connection): void {
    $package = packageForOrderFrom($connection, method: ['excludes_late_rates' => false]);
    registerRequirementsAdapter([requirementsRate(6.00, Carbon::parse('+5 days')->toDateString())]);

    expect(autoShipForRequirements($package)->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
})->with([
    'Amazon order' => fn (): DataSource => DataSource::factory()->amazon()->create(),
    'Shopify order' => fn (): DataSource => DataSource::factory()->shopify()->create(),
]);

it('leaves a Shopify order for a person when every rate arrives after its method\'s commitment', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create(), deliverBy: null, method: ['name' => 'Overnight', 'commitment_days' => 1]);
    registerRequirementsAdapter([requirementsRate(6.00, Carbon::today()->addWeekdays(3)->toDateString())]);

    $result = autoShipForRequirements($package);

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('No On-Time Rates')
        ->and($result->message)->toContain('"Overnight"')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('still buys the cheapest rate for a Shopify order with no due-by date', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create(), deliverBy: null);
    registerRequirementsAdapter([requirementsRate(6.00, Carbon::today()->toDateString()), requirementsRate(4.00, null)]);

    $result = autoShipForRequirements($package);

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('requires protection only for the kinds of Amazon order the method ticks', function (?array $programs, bool $refused): void {
    $package = packageForOrderFrom(
        DataSource::factory()->amazon()->create(),
        programs: $programs,
        otdr: [OtdrProtectedOrders::Prime],
    );
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::today()->toDateString(), otdrProtected: false, reasonCodes: ['NON_SSA_ORDER']),
    ]);

    $result = autoShipForRequirements($package);

    expect($result->success)->toBe(! $refused)
        ->and($result->title)->toBe($refused ? 'No OTDR-Protected Rates' : $result->title);
})->with([
    'Prime order' => [['PRIME'], true],
    'Prime and Premium order' => [['PRIME', 'PREMIUM'], true],
    'Premium order' => [['PREMIUM'], false],
    'ordinary Amazon order' => [null, false],
    'Ship Plus order' => [['FBM_SHIP_PLUS'], false],
]);

it('refuses unprotected rates for every Amazon order with all three ticked, and leaves a Shopify order alone', function (): void {
    $everything = OtdrProtectedOrders::cases();
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::today()->toDateString(), otdrProtected: false, reasonCodes: ['NON_SSA_ORDER']),
        requirementsRate(3.00, Carbon::today()->toDateString()),
    ]);

    foreach ([['PRIME'], ['PREMIUM'], null] as $programs) {
        $result = autoShipForRequirements(packageForOrderFrom(DataSource::factory()->amazon()->create(), programs: $programs, otdr: $everything));

        expect($result->success)->toBeFalse()
            ->and($result->title)->toBe('No OTDR-Protected Rates')
            ->and($result->message)->toContain('is OTDR-protected');
    }

    expect(autoShipForRequirements(packageForOrderFrom(DataSource::factory()->shopify()->create(), otdr: $everything))->success)->toBeTrue();
});

it('buys a protected rate that is late when only protection is required', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create(), method: ['excludes_late_rates' => false], otdr: [OtdrProtectedOrders::Other]);
    registerRequirementsAdapter([requirementsRate(6.00, Carbon::parse('+5 days')->toDateString(), otdrProtected: true)]);

    expect(autoShipForRequirements($package)->success)->toBeTrue();
});

it('names both requirements when rates fail each of them', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create(), otdr: [OtdrProtectedOrders::Other]);
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::parse('+5 days')->toDateString(), otdrProtected: true),
        requirementsRate(7.00, Carbon::today()->toDateString(), otdrProtected: false, reasonCodes: ['NON_AHT_ORDER']),
    ]);

    $result = autoShipForRequirements($package);

    expect($result->title)->toBe('No On-Time, Protected Rates')
        ->and($result->message)->toContain('arrives on time and is OTDR-protected');
});

it('marks OTDR protection on the Ship page, with Amazon\'s reasons, whatever the method requires', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create());
    registerRequirementsAdapter([
        requirementsRate(5.00, Carbon::today()->toDateString(), otdrProtected: false, reasonCodes: ['LATE_DELIVERY_RISK']),
        requirementsRate(9.00, Carbon::parse('+5 days')->toDateString(), otdrProtected: true),
        requirementsRate(4.00, Carbon::today()->toDateString()),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    $byPrice = collect($options->rateOptions)->keyBy(fn (array $rate): string => (string) $rate['price']);

    expect($options->rateOptions)->toHaveCount(3)
        ->and($byPrice['5']['otdrProtection'])->toBe(['protected' => false, 'reasons' => ['late-delivery risk']])
        ->and($byPrice['9']['otdrProtection'])->toBe(['protected' => true, 'reasons' => []])
        ->and($byPrice['4'])->not->toHaveKey('otdrProtection');

    $lateIndex = collect($options->rateOptions)->search(fn (array $rate): bool => $rate['price'] === 9.00);
    expect($options->rateOptions[$lateIndex]['delivery'])->toBe('late');
});

it('shows a rate with no delivery date, or one already past, as no estimate rather than late', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create());
    registerRequirementsAdapter([
        requirementsRate(4.00, null),
        requirementsRate(5.00, Carbon::parse('-80 days')->toDateString()),
        requirementsRate(6.00, Carbon::parse('+5 days')->toDateString()),
    ]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    $indexFor = fn (float $price): int => collect($options->rateOptions)->search(fn (array $rate): bool => $rate['price'] === $price);

    expect($options->rateOptions[$indexFor(4.00)]['delivery'])->toBe('unknown')
        ->and($options->rateOptions[$indexFor(5.00)]['delivery'])->toBe('unknown')
        // A past date is no estimate, so it is not shown as one.
        ->and($options->rateOptionDescriptions[$indexFor(5.00)])->not->toContain('Delivers')
        ->and($options->rateOptions[$indexFor(6.00)]['delivery'])->toBe('late')
        // An unknown date may yet arrive in time, so not every option misses it.
        ->and($options->allRatesLate)->toBeFalse();
});

it('names a carrier that was asked and returned no rate', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create());
    registerRequirementsAdapter([]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($options->rateOptions)->toBe([])
        ->and($options->unratedSources)->toBe(['MockCarrier']);

    registerRequirementsAdapter([requirementsRate(4.00, null)]);

    expect(app(PackageShippingWorkflow::class)->prepareRates($package)->unratedSources)->toBe([]);
});

it('says no option meets the deliver-by date only when every rate is dated and late', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create());
    registerRequirementsAdapter([
        requirementsRate(5.00, Carbon::parse('+4 days')->toDateString()),
        requirementsRate(6.00, Carbon::parse('+5 days')->toDateString()),
    ]);

    expect(app(PackageShippingWorkflow::class)->prepareRates($package)->allRatesLate)->toBeTrue();
});

it('marks nothing late or unestimated for an order with no due-by date', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create(), deliverBy: null);
    registerRequirementsAdapter([requirementsRate(4.00, null)]);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($options->rateOptionDescriptions)->toBe([0 => ''])
        ->and($options->rateOptions[0])->not->toHaveKey('delivery')
        ->and($options->allRatesLate)->toBeFalse();
});

it('still skips a rate with no delivery date when the method excludes late rates', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->shopify()->create());
    registerRequirementsAdapter([requirementsRate(4.00, null)]);

    $result = autoShipForRequirements($package);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('No On-Time Rates')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('saves the on-time requirement from the shipping method form, which no longer offers OTDR protection', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    DataSource::factory()->amazon()->create(['active' => true]);
    $method = ShippingMethod::factory()->create()->refresh();
    ShippingMethodPostageSource::factory()->amazon()->for($method)->create();

    Livewire::test(EditShippingMethod::class, ['record' => $method->id])
        ->assertFormSet(['excludes_late_rates' => true])
        ->assertFormFieldDoesNotExist('otdr_protection_orders')
        ->assertFormFieldDoesNotExist('is_expedited')
        ->assertSeeText('Delivery Deadline')
        ->assertSeeText('If no rate arrives on time (automation)')
        ->assertSeeText('Buy the cheapest late rate')
        ->fillForm(['excludes_late_rates' => 0])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($method->refresh()->excludes_late_rates)->toBeFalse()
        ->and(Schema::hasColumn('shipping_methods', 'otdr_protection_orders'))->toBeFalse()
        ->and(Schema::hasColumn('shipping_methods', 'is_expedited'))->toBeFalse();
});

it('offers OTDR protection on the Amazon Buy Shipping row only, and saves it there', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $method = ShippingMethod::factory()->create();

    Livewire::test(PostageSourcesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->mountAction(TestAction::make(CreateAction::class)->table())
        ->fillForm(['source_kind' => PostageSourceKind::Shopify->value])
        ->assertFormFieldHidden('otdr_protection_orders')
        ->fillForm(['source_kind' => PostageSourceKind::Amazon->value])
        ->assertFormFieldVisible('otdr_protection_orders')
        ->fillForm(['otdr_protection_orders' => ['prime', 'other']])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $row = $method->fresh()->postageSourceFor(PostageSourceKind::Amazon);

    expect($row->otdr_protection_orders->all())->toBe([OtdrProtectedOrders::Prime, OtdrProtectedOrders::Other]);

    Livewire::test(PostageSourcesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('otdr_protection_orders', 'Prime orders, Other Amazon orders', $row)
        ->mountAction(TestAction::make(EditAction::class)->table($row))
        ->assertSchemaStateSet(['otdr_protection_orders' => [OtdrProtectedOrders::Prime, OtdrProtectedOrders::Other]])
        ->fillForm(['otdr_protection_orders' => []])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($row->refresh()->otdr_protection_orders->all())->toBe([]);
});

it('drops ticked boxes when the source is switched away from Amazon Buy Shipping before saving', function (PostageSourceKind $kind): void {
    $this->actingAs(User::factory()->admin()->create());
    $method = ShippingMethod::factory()->create();
    $method->postageSources()->delete();

    Livewire::test(PostageSourcesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->mountAction(TestAction::make(CreateAction::class)->table())
        ->fillForm(['source_kind' => PostageSourceKind::Amazon->value, 'otdr_protection_orders' => ['prime']])
        ->fillForm(['source_kind' => $kind->value])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($method->fresh()->postageSourceFor($kind)->otdr_protection_orders)->toBeNull();
})->with([PostageSourceKind::Shopify, PostageSourceKind::Direct]);

it('requires nothing of an Amazon row saved with no boxes ticked', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create(), programs: ['PRIME'], otdr: []);

    expect($package->shipment->shippingMethod->requiresOtdrProtectionFor($package->shipment))->toBeFalse();
});

it('shows a Manager the OTDR choice but does not let them change it', function (): void {
    $this->actingAs(User::factory()->manager()->create());
    $method = ShippingMethod::factory()->create();
    $amazon = ShippingMethodPostageSource::factory()->amazon()->for($method)->create(['otdr_protection_orders' => [OtdrProtectedOrders::Prime]]);

    Livewire::test(PostageSourcesRelationManager::class, ['ownerRecord' => $method, 'pageClass' => EditShippingMethod::class])
        ->assertTableColumnStateSet('otdr_protection_orders', 'Prime orders', $amazon)
        ->assertActionHidden(TestAction::make(EditAction::class)->table($amazon));
});

it('stops requiring protection once the method no longer lets Amazon Buy Shipping sell', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create(), otdr: OtdrProtectedOrders::cases());
    $method = $package->shipment->shippingMethod;

    expect($method->requiresOtdrProtectionFor($package->shipment))->toBeTrue();

    $method->postageSourceFor(PostageSourceKind::Amazon)->delete();
    registerRequirementsAdapter([requirementsRate(3.00, Carbon::today()->toDateString())]);

    expect($method->fresh()->requiresOtdrProtectionFor($package->shipment))->toBeFalse()
        ->and(autoShipForRequirements($package->fresh())->success)->toBeTrue();
});

it('refuses OTDR protection on a source other than Amazon Buy Shipping', function (): void {
    ShippingMethodPostageSource::factory()->shopify()->create(['otdr_protection_orders' => [OtdrProtectedOrders::Prime]]);
})->throws(DomainException::class, 'Only Amazon Buy Shipping offers can be OTDR-protected');

it('warns that Shopify Shipping has no delivery date when the method allows it and orders can have a due-by date', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $method = ShippingMethod::factory()->create(['commitment_days' => null, 'excludes_late_rates' => true]);
    ShippingMethodPostageSource::factory()->shopify()->for($method)->create();

    Livewire::test(EditShippingMethod::class, ['record' => $method->id])
        ->assertSeeText('Shopify Shipping has no delivery date')
        ->assertSeeText('Shopify may pick a service that arrives late')
        ->fillForm(['excludes_late_rates' => 0])
        ->assertDontSeeText('Shopify Shipping has no delivery date')
        ->fillForm(['commitment_days' => 3])
        ->assertSeeText('Shopify Shipping has no delivery date');
});

it('does not warn about Shopify Shipping on a method that does not allow it', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $method = ShippingMethod::factory()->create(['commitment_days' => 3, 'excludes_late_rates' => true]);

    Livewire::test(EditShippingMethod::class, ['record' => $method->id])
        ->assertDontSeeText('Shopify Shipping has no delivery date');
});

it('no longer keeps the requirements on the Amazon connection', function (): void {
    app(SettingsService::class)->set('require_mfa', true, 'boolean');
    Location::factory()->create(['is_default' => true]);
    $this->actingAs(User::factory()->admin()->create());

    $connection = DataSource::factory()->amazon()->importDisabled()->create([
        'secret_settings' => ['refresh_token' => 'form-refresh-token'],
    ]);

    Livewire::test(EditDataSource::class, ['record' => $connection->id])
        ->assertDontSee('Automated Label Purchase')
        ->assertDontSee('Require On-Time Delivery Rate (OTDR) Protection');

    expect(Schema::hasColumn('data_sources', 'requires_on_time_offers'))->toBeFalse()
        ->and(Schema::hasColumn('data_sources', 'requires_otdr_protected_offers'))->toBeFalse();
});

it('claims only allowed rates fail when the method does not allow a service', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->sellingPostage()->create());
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::parse('+5 days')->toDateString()),
        new RateResponse(
            carrier: 'MockCarrier',
            serviceCode: 'GROUND',
            serviceName: 'Ground',
            price: 8.00,
            deliveryDate: Carbon::today()->toDateString(),
            observedService: new ObservedServiceIdentity(
                source: 'amazon',
                externalCarrierId: 'UPS',
                externalServiceId: 'UPS_PTP_GND',
            ),
        ),
    ]);

    $result = autoShipForRequirements($package);

    expect($result->title)->toBe('No Allowed On-Time Rates')
        ->and($result->message)->toContain('none of the rates it allows automation to buy does')
        ->and($result->message)->toContain('Not allowed: MockCarrier Ground (via Amazon Buy Shipping)')
        ->and($result->message)->not->toContain("none of this package's rates");
});

it('leaves an Amazon order with no due-by date for a person when late rates are excluded', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create(), deliverBy: null, method: ['name' => 'Standard']);
    registerRequirementsAdapter([
        requirementsRate(6.00, Carbon::today()->toDateString()),
        requirementsRate(4.00, null),
    ]);

    expect($package->shipment->getDeliverByDate())->toBeNull();

    $result = autoShipForRequirements($package);

    expect($result->success)->toBeFalse()
        ->and($result->requiresAttendedSelection)->toBeTrue()
        ->and($result->title)->toBe('No Due-By Date')
        ->and($result->message)->toContain('"Standard" requires on-time delivery')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('still buys for an Amazon order with no due-by date when late rates are not excluded', function (): void {
    $package = packageForOrderFrom(DataSource::factory()->amazon()->create(), deliverBy: null, method: ['excludes_late_rates' => false]);
    registerRequirementsAdapter([requirementsRate(4.00, null)]);

    expect(autoShipForRequirements($package)->success)->toBeTrue();
});

it('seeds Standard Ground to buy a late rate, and 2 Day and Overnight to leave one for a person', function (): void {
    $this->seed(ShippingMethodSeeder::class);

    expect(ShippingMethod::query()->pluck('excludes_late_rates', 'name')->all())
        ->toMatchArray([
            'Standard Ground' => false,
            '2 Day' => true,
            'Overnight' => true,
        ]);
});
