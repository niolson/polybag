<?php

use App\Enums\OtdrProtectedOrders;
use App\Enums\PostageSourceKind;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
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
