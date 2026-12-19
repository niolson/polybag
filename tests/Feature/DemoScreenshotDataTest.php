<?php

use App\Enums\OtdrProtectedOrders;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\DailyShippingStat;
use App\Models\DataSource;
use App\Models\LabelBatch;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\FakeCarrierAdapter;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config(['app.fake_carriers' => true]);
    Client::factory()->default()->create();
    Location::factory()->create(['is_default' => true, 'timezone' => 'UTC']);
    ShippingMethod::factory()->create(['name' => 'Standard Ground']);
});

/**
 * Write `$contents` to a temporary JSON file and return its path.
 *
 * @param  array<mixed>  $contents
 */
function screenshotJsonFile(array $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'screenshot-scene-');
    file_put_contents($path, json_encode($contents));

    return $path;
}

/**
 * A one-order scene, with `$overrides` replacing its top-level keys.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function smallScreenshotScene(array $overrides = []): array
{
    return array_merge([
        'shipping_method' => 'Standard Ground',
        'otdr_protection' => ['prime'],
        'settings' => ['require_mfa' => true, 'transparency_enabled' => true],
        'products' => [
            ['sku' => 'SHOT-MUG', 'name' => 'Stoneware Mug', 'barcode' => '204815009991', 'weight' => 0.9, 'value' => 18.00],
            ['sku' => 'SHOT-TOWEL', 'name' => 'Tea Towel', 'barcode' => '204815009984', 'weight' => 0.3, 'value' => 12.00],
        ],
        'amazon_orders' => [[
            'order_id' => '114-0000001-0000001',
            'prime' => true,
            'placed_minutes_ago' => 30,
            'ship_by_business_days' => 1,
            'recipient' => ['name' => 'Dana Whitfield', 'address1' => '418 Maple Ave', 'city' => 'Evanston', 'state' => 'IL', 'postal_code' => '60201'],
            'lines' => [
                ['sku' => 'SHOT-MUG', 'quantity' => 2, 'transparency' => true],
                ['sku' => 'SHOT-TOWEL', 'quantity' => 1],
            ],
        ]],
    ], $overrides);
}

it('loads curated products and Amazon orders, with dates counted from now', function (): void {
    // A Friday: one business day later is the Monday.
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(smallScreenshotScene())])->assertSuccessful();

    $shipment = Shipment::query()->where('shipment_reference', '114-0000001-0000001')->sole();
    $items = $shipment->shipmentItems()->with('product')->get()->keyBy(fn ($item): string => $item->product->sku);

    expect(Product::query()->where('sku', 'SHOT-MUG')->sole()->barcode)->toBe('204815009991')
        ->and($shipment->shippingMethod->name)->toBe('Standard Ground')
        ->and($shipment->metadata['amazon_programs'])->toBe(['PRIME'])
        ->and($shipment->ship_by->toDateString())->toBe('2026-12-14')
        ->and($shipment->first_name.' '.$shipment->last_name)->toBe('Dana Whitfield')
        ->and($items['SHOT-MUG']->quantity)->toBe(2)
        ->and($items['SHOT-MUG']->transparency)->toBeTrue()
        ->and($items['SHOT-TOWEL']->transparency)->toBeFalse();

    Http::assertNothingSent();
});

it('lets the scene\'s method buy Amazon postage, requiring OTDR protection on the orders it names', function (): void {
    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(smallScreenshotScene())])->assertSuccessful();

    $source = ShippingMethodPostageSource::query()
        ->where('source_kind', PostageSourceKind::Amazon)
        ->sole();

    expect($source->shippingMethod->name)->toBe('Standard Ground')
        ->and($source->otdr_protection_orders->all())->toBe([OtdrProtectedOrders::Prime]);
});

it('stores boolean settings as booleans', function (): void {
    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(smallScreenshotScene())])->assertSuccessful();

    expect(app(SettingsService::class)->get('require_mfa'))->toBeTrue()
        ->and(app(SettingsService::class)->get('transparency_enabled'))->toBeTrue();
});

it('updates the same products and orders when loaded again', function (): void {
    $path = screenshotJsonFile(smallScreenshotScene());

    $this->artisan('demo:screenshot-data', ['scene' => $path])->assertSuccessful();
    $this->artisan('demo:screenshot-data', ['scene' => $path])->assertSuccessful();

    expect(Product::query()->count())->toBe(2)
        ->and(Shipment::query()->count())->toBe(1)
        ->and(DataSource::query()->count())->toBe(1);
});

it('loads the Amazon screenshot scene the skill ships with', function (): void {
    $this->artisan('demo:screenshot-data', ['scene' => base_path('.claude/skills/screenshots/scenes/amazon.json')])->assertSuccessful();

    expect(Shipment::query()->count())->toBe(10)
        ->and(Shipment::query()->whereNull('shipping_method_id')->exists())->toBeFalse();
});

it('refuses to load a scene while fake carriers are off', function (): void {
    config(['app.fake_carriers' => false]);

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(smallScreenshotScene())])->assertFailed();

    expect(Product::query()->exists())->toBeFalse();
});

it('refuses orders naming a SKU the scene has no product for', function (): void {
    $scene = smallScreenshotScene(['products' => [smallScreenshotScene()['products'][0]]]);

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile($scene)])
        ->expectsOutputToContain('SHOT-TOWEL')
        ->assertFailed();

    expect(Product::query()->exists())->toBeFalse();
});

it('refuses a scene naming a shipping method that does not exist', function (): void {
    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(smallScreenshotScene(['shipping_method' => 'Teleport']))])
        ->assertFailed();

    expect(Product::query()->exists())->toBeFalse();
});

it('adds the catalog services a scene names to a method\'s list, keeping the ones it has', function (): void {
    $method = ShippingMethod::factory()->create(['name' => '2 Day']);
    $fedex2Day = CarrierService::factory()->create(['carrier_id' => Carrier::factory()->fedex()->create()->id, 'service_code' => 'FEDEX_2_DAY']);
    $method->carrierServices()->attach($fedex2Day->id);
    $ups2ndDayAir = CarrierService::factory()->create(['carrier_id' => Carrier::factory()->ups()->create()->id, 'service_code' => '02']);
    // The same code under another carrier is not the one the scene names.
    CarrierService::factory()->create(['carrier_id' => Carrier::factory()->create(['name' => 'OnTrac'])->id, 'service_code' => '02']);

    $scene = smallScreenshotScene(['method_services' => ['2 Day' => [['carrier' => 'UPS', 'service_code' => '02']]]]);
    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile($scene)])->assertSuccessful();
    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile($scene)])->assertSuccessful();

    expect($method->carrierServices()->pluck('carrier_services.id')->sort()->values()->all())
        ->toBe(collect([$fedex2Day->id, $ups2ndDayAir->id])->sort()->values()->all());
});

it('refuses method services naming a method or a service that does not exist', function (array $methodServices): void {
    ShippingMethod::factory()->create(['name' => '2 Day']);
    CarrierService::factory()->create(['carrier_id' => Carrier::factory()->ups()->create()->id, 'service_code' => '02']);

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(smallScreenshotScene(['method_services' => $methodServices]))])
        ->assertFailed();

    expect(ShippingMethod::query()->where('name', '2 Day')->sole()->carrierServices()->exists())->toBeFalse();
})->with([
    'unknown method' => [['Teleport' => [['carrier' => 'UPS', 'service_code' => '02']]]],
    'unknown service' => [['2 Day' => [['carrier' => 'UPS', 'service_code' => '99']]]],
    'code under another carrier' => [['2 Day' => [['carrier' => 'FedEx', 'service_code' => '02']]]],
]);

it('gives fixture orders the shipping method named on demo:amazon-fixture', function (): void {
    app(SettingsService::class)->set('require_mfa', true, 'boolean');
    $method = ShippingMethod::query()->where('name', 'Standard Ground')->sole();
    $path = screenshotJsonFile([[
        'orderId' => '113-0000001-0000001',
        'createdTime' => now()->subHour()->toIso8601ZuluString(),
        'lastUpdatedTime' => now()->subHour()->toIso8601ZuluString(),
        'programs' => [],
        'salesChannel' => ['channelName' => 'AMAZON', 'marketplaceId' => 'ATVPDKIKX0DER'],
        'fulfillment' => ['fulfillmentStatus' => 'UNSHIPPED', 'fulfilledBy' => 'MERCHANT', 'fulfillmentServiceLevel' => 'STANDARD'],
        'recipient' => ['deliveryAddress' => ['name' => 'Pat Example', 'addressLine1' => '456 Oak Ave', 'city' => 'Seattle', 'stateOrRegion' => 'WA', 'postalCode' => '98101', 'countryCode' => 'US']],
        'orderItems' => [[
            'orderItemId' => 'ITEM-1',
            'quantityOrdered' => 1,
            'programs' => [],
            'product' => ['sellerSku' => 'FIXTURE-1', 'title' => 'Product FIXTURE-1'],
            'fulfillment' => ['quantityFulfilled' => 0],
            'proceeds' => ['breakdowns' => [['type' => 'ITEM', 'subtotal' => ['amount' => '19.99', 'currencyCode' => 'USD']]]],
        ]],
    ]]);

    $this->artisan('demo:amazon-fixture', ['orders' => $path, '--shipping-method' => 'Standard Ground', '--import' => true])->assertSuccessful();

    expect(DataSource::query()->sole()->settings['shipping_method'])->toBe($method->id)
        ->and(Shipment::query()->sole()->shipping_method_id)->toBe($method->id);

    $this->artisan('demo:amazon-fixture', ['orders' => $path, '--shipping-method' => 'Teleport'])->assertFailed();
});

/**
 * A scene of open Shipments from the scene's own channels, with
 * `$overrides` replacing its top-level keys.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function directScreenshotScene(array $overrides = []): array
{
    return array_merge([
        'shipping_method' => 'Standard Ground',
        'products' => smallScreenshotScene()['products'],
        'shipments' => [[
            'reference' => 'SO-1001',
            'channel' => 'Wholesale',
            'placed_minutes_ago' => 90,
            'ship_by_business_days' => 1,
            'deliver_by_business_days' => 2,
            'recipient' => ['name' => 'Erin Walsh', 'company' => 'Cedar Pass Outfitters', 'address1' => '118 Main St', 'city' => 'Leavenworth', 'state' => 'WA', 'postal_code' => '98826', 'residential' => false],
            'lines' => [
                ['sku' => 'SHOT-MUG', 'quantity' => 3],
                ['sku' => 'SHOT-TOWEL', 'quantity' => 1],
            ],
        ]],
    ], $overrides);
}

it('loads open shipments from the scene\'s own channels, with dates counted from now', function (): void {
    // A Friday: one business day later is the Monday, two the Tuesday.
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(directScreenshotScene())])->assertSuccessful();

    $shipment = Shipment::query()->where('shipment_reference', 'SO-1001')->sole();
    $items = $shipment->shipmentItems()->with('product')->get()->keyBy(fn ($item): string => $item->product->sku);

    expect($shipment->status)->toBe(ShipmentStatus::Open)
        ->and($shipment->channel->name)->toBe('Wholesale')
        ->and($shipment->shippingMethod->name)->toBe('Standard Ground')
        ->and($shipment->company)->toBe('Cedar Pass Outfitters')
        ->and($shipment->first_name.' '.$shipment->last_name)->toBe('Erin Walsh')
        ->and($shipment->residential)->toBeFalse()
        ->and($shipment->ordered_at->toDateTimeString())->toBe('2026-12-11 13:30:00')
        ->and($shipment->ship_by->toDateString())->toBe('2026-12-14')
        ->and($shipment->deliver_by->toDateString())->toBe('2026-12-16')
        ->and((float) $shipment->value)->toBe(66.0)
        ->and($items['SHOT-MUG']->quantity)->toBe(3)
        ->and((float) $items['SHOT-MUG']->value)->toBe(18.0)
        ->and(DataSource::query()->exists())->toBeFalse();

    Http::assertNothingSent();
});

it('updates open shipments in place when loaded again', function (): void {
    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile(directScreenshotScene())])->assertSuccessful();

    $scene = directScreenshotScene();
    $scene['shipments'][0]['lines'] = [['sku' => 'SHOT-TOWEL', 'quantity' => 2]];
    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile($scene)])->assertSuccessful();

    $shipment = Shipment::query()->sole();

    expect($shipment->shipmentItems()->count())->toBe(1)
        ->and($shipment->shipmentItems()->sole()->quantity)->toBe(2)
        ->and((float) $shipment->value)->toBe(24.0);
});

it('refuses shipments naming a shipping method that does not exist', function (): void {
    $scene = directScreenshotScene();
    $scene['shipments'][0]['shipping_method'] = 'Teleport';

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile($scene)])
        ->expectsOutputToContain('Teleport')
        ->assertFailed();

    expect(Product::query()->exists())->toBeFalse();
});

it('buys shipped history through Batch Ship, dated back to each weekday, once', function (): void {
    // A Wednesday afternoon: the three days back are Wednesday, Tuesday and Monday.
    $this->travelTo(CarbonImmutable::parse('2026-12-09 20:00:00', 'UTC'));

    $usps = Carrier::factory()->usps()->create(['active' => true]);
    $groundAdvantage = CarrierService::factory()->create([
        'carrier_id' => $usps->id,
        'name' => 'Ground Advantage',
        'service_code' => 'USPS_GROUND_ADVANTAGE',
        'active' => true,
    ]);
    ShippingMethod::query()->where('name', 'Standard Ground')->sole()->carrierServices()->attach($groundAdvantage->id);
    app(CarrierRegistry::class)->registerInstance(Carrier::USPS, new FakeCarrierAdapter(Carrier::USPS));
    BoxSize::factory()->create(['label' => '12x12x12']);
    $admin = User::factory()->create(['role' => Role::Admin]);

    $path = screenshotJsonFile(directScreenshotScene([
        'shipments' => [],
        'history' => [
            'days' => 3,
            'box' => '12x12x12',
            'reference_prefix' => 'H-',
            'reference_start' => 1,
            'packages_per_weekday' => [2, 1],
            'orders' => [['channel' => 'Web Store', 'deliver_by_business_days' => 5, 'lines' => [['sku' => 'SHOT-MUG', 'quantity' => 1]]]],
            'recipients' => [['name' => 'Clara Benson', 'address1' => '1418 Elm St', 'city' => 'Dallas', 'state' => 'TX', 'postal_code' => '75201']],
        ],
    ]));

    $this->artisan('demo:screenshot-data', ['scene' => $path])->assertSuccessful();

    $shipDates = Package::query()
        ->where('status', PackageStatus::Shipped)
        ->orderBy('shipped_at')
        ->get()
        ->map(fn (Package $package): string => $package->shipped_at->toDateString())
        ->all();

    expect($shipDates)->toBe(['2026-12-07', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-09'])
        ->and(Shipment::query()->where('status', ShipmentStatus::Shipped)->orderBy('id')->pluck('shipment_reference')->all())->toBe(['H-1', 'H-2', 'H-3', 'H-4', 'H-5'])
        ->and(LabelBatch::query()->count())->toBe(3)
        ->and(DailyShippingStat::query()->sum('package_count'))->toEqual(5)
        ->and($admin->unreadNotifications()->count())->toBe(0)
        ->and(Package::query()->orderBy('shipped_at')->pluck('tracking_status')->map->value->all())
        ->each->toBe('in_transit')
        ->and(now()->toDateTimeString())->toBe('2026-12-09 20:00:00');

    $this->artisan('demo:screenshot-data', ['scene' => $path])
        ->expectsOutputToContain('already loaded')
        ->assertSuccessful();

    expect(LabelBatch::query()->count())->toBe(3);
});

it('loads the generic screenshot scene the skill ships with', function (): void {
    ShippingMethod::factory()->create(['name' => '2 Day']);
    ShippingMethod::factory()->create(['name' => 'Overnight']);
    CarrierService::factory()->create(['carrier_id' => Carrier::factory()->ups()->create()->id, 'service_code' => '02']);

    // History is checked like the rest, but buying weeks of it belongs to the instance.
    $scene = json_decode((string) file_get_contents(base_path('.claude/skills/screenshots/scenes/generic.json')), true);
    $scene['history']['days'] = 0;

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile($scene)])->assertSuccessful();

    expect(Shipment::query()->where('status', ShipmentStatus::Open)->count())->toBe(count($scene['shipments']))
        ->and(DataSource::query()->exists())->toBeFalse();
});

it('refuses history whose references another shipment already has', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-09 20:00:00', 'UTC'));
    BoxSize::factory()->create(['label' => '12x12x12']);
    User::factory()->create(['role' => Role::Admin]);

    $scene = directScreenshotScene([
        'history' => [
            'days' => 1,
            'box' => '12x12x12',
            'reference_prefix' => 'SO-',
            'reference_start' => 1000,
            'packages_per_weekday' => [2],
            'orders' => [['lines' => [['sku' => 'SHOT-MUG', 'quantity' => 1]]]],
            'recipients' => [['name' => 'Clara Benson', 'address1' => '1418 Elm St', 'city' => 'Dallas', 'state' => 'TX', 'postal_code' => '75201']],
        ],
    ]);

    $this->artisan('demo:screenshot-data', ['scene' => screenshotJsonFile($scene)])
        ->expectsOutputToContain('SO-1001')
        ->assertFailed();

    expect(Shipment::query()->sole()->status)->toBe(ShipmentStatus::Open)
        ->and(LabelBatch::query()->exists())->toBeFalse();
});
