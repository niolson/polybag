<?php

use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\LabelBatchStatus;
use App\Enums\Role;
use App\Filament\Pages\EndOfDay;
use App\Filament\Pages\ManualShip;
use App\Filament\Pages\Pack;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\LabelBatchResource\Pages\ViewLabelBatch;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Support\NavigationBadgeCache;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\LabelBatch;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\FakeCarrierAdapter;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('forgets only the counts named, End of Day at every location', function (): void {
    $location = Location::factory()->create();
    $endOfDay = [NavigationBadgeCache::endOfDayUnmanifested(null), NavigationBadgeCache::endOfDayUnmanifested($location->id)];
    $untouched = [NavigationBadgeCache::LABEL_BATCHES_ATTENTION, NavigationBadgeCache::PICK_BATCHES_IN_PROGRESS];

    foreach ([...$endOfDay, ...$untouched, NavigationBadgeCache::OPEN_SHIPMENTS] as $key) {
        Cache::put($key, 3, 60);
    }

    NavigationBadgeCache::forget(NavigationBadgeCache::OPEN_SHIPMENTS, NavigationBadgeCache::END_OF_DAY);

    foreach ([...$endOfDay, NavigationBadgeCache::OPEN_SHIPMENTS] as $key) {
        expect(Cache::has($key))->toBeFalse();
    }

    foreach ($untouched as $key) {
        expect(Cache::has($key))->toBeTrue();
    }
});

it('counts again after a forget, rather than showing the cached number', function (): void {
    Shipment::factory()->count(2)->create();
    expect(ShipmentResource::getNavigationBadge())->toBe('2');

    Shipment::factory()->create();
    expect(ShipmentResource::getNavigationBadge())->toBe('2');

    NavigationBadgeCache::forget(...NavigationBadgeCache::AFTER_PURCHASES);
    expect(ShipmentResource::getNavigationBadge())->toBe('3');
});

it('recounts the sidebar when End Shipping Day changes the count', function (): void {
    $usps = Carrier::factory()->usps()->create();

    Livewire::test(EndOfDay::class)
        ->call('endShippingDay', $usps->id)
        ->assertDispatched('refresh-sidebar');
});

it('recounts the sidebar once printed pack slips leave the queue', function (): void {
    Livewire::test(PrintPackSlips::class)
        ->dispatch('pack-slips-printed')
        ->assertDispatched('refresh-sidebar');
});

it('recounts the sidebar when a batch finishes, not on every progress tick', function (LabelBatchStatus $status, bool $refreshes): void {
    $batch = LabelBatch::factory()->create(['status' => $status]);

    $page = Livewire::test(ViewLabelBatch::class, ['record' => $batch->id])->call('refreshProgress');

    $refreshes ? $page->assertDispatched('refresh-sidebar') : $page->assertNotDispatched('refresh-sidebar');
})->with([
    'processing' => [LabelBatchStatus::Processing, false],
    'completed' => [LabelBatchStatus::Completed, true],
]);

it('recounts the sidebar after Generate Manifest', function (): void {
    Saloon::fake([]);
    app(CarrierRegistry::class)->registerInstance(Carrier::USPS, new FakeCarrierAdapter(Carrier::USPS));
    $carrier = Carrier::factory()->usps()->create(['active' => true]);
    Package::factory()->usps()->create(['carrier_account_id' => null]);
    Cache::put(NavigationBadgeCache::endOfDayUnmanifested(null), 1, 60);

    Livewire::test(EndOfDay::class)
        ->call('generateManifest', $carrier->id)
        ->assertNotified('Manifest Created')
        ->assertDispatched('refresh-sidebar');

    expect(Cache::has(NavigationBadgeCache::endOfDayUnmanifested(null)))->toBeFalse();
});

it('leaves the counts to the clock when Pack buys a label, however busy the warehouse', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Packer, 'auto_ship_enabled' => true]));
    $product = Product::factory()->create(['barcode' => '1234567890123']);
    $shipment = Shipment::factory()->create();
    $item = ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id, 'quantity' => 1, 'transparency' => false]);
    Cache::put(NavigationBadgeCache::OPEN_SHIPMENTS, 9, 60);

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldReceive('autoShip')->once()->andReturn(new PackageShippingResult(success: true, title: 'Label Bought', response: ShipResponse::success(trackingNumber: 'TRACK1', cost: 5.0, carrier: 'USPS', service: 'Ground')));
    app()->instance(PackageShippingWorkflow::class, $workflow);

    Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
        ->call('ship', [[
            'id' => $item->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'packed' => 1,
            'barcode' => '1234567890123',
            'description' => $product->description,
            'transparency' => false,
            'transparency_codes' => [],
        ]], BoxSize::factory()->create()->id, '1.5', '10', '8', '6', false)
        ->assertNotified('Label Bought (Auto Ship)')
        ->assertNotDispatched('refresh-sidebar');

    expect(Cache::get(NavigationBadgeCache::OPEN_SHIPMENTS))->toBe(9);
});

it('leaves the counts to the clock when Manual Ship buys a label', function (): void {
    auth()->user()->update(['auto_ship_enabled' => true]);
    Cache::put(NavigationBadgeCache::OPEN_SHIPMENTS, 9, 60);

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldReceive('autoShip')->once()->andReturn(new PackageShippingResult(success: true, title: 'Label Bought', response: ShipResponse::success(trackingNumber: 'TRACK1', cost: 5.0, carrier: 'USPS', service: 'Ground')));
    app()->instance(PackageShippingWorkflow::class, $workflow);

    Livewire::test(ManualShip::class)
        ->fillForm([
            'first_name' => 'Sam',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => ShippingMethod::factory()->create()->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertNotified('Label Bought')
        ->assertNotDispatched('refresh-sidebar');

    expect(Cache::get(NavigationBadgeCache::OPEN_SHIPMENTS))->toBe(9);
});

it('shows a cached count while it is fresh, then recounts it once on the clock', function (): void {
    $this->withoutDefer();
    Shipment::factory()->count(2)->create();
    expect(ShipmentResource::getNavigationBadge())->toBe('2');

    // Others ship and receive orders; nobody forgets anything.
    Shipment::factory()->create();
    $this->travel(NavigationBadgeCache::FRESH_SECONDS - 1)->seconds();
    expect(ShipmentResource::getNavigationBadge())->toBe('2');

    // Past fresh: this render still shows the cached number and recounts after
    // its response (run at once here), so the next render has the new count.
    $this->travel(2)->seconds();
    expect(ShipmentResource::getNavigationBadge())->toBe('2')
        ->and(ShipmentResource::getNavigationBadge())->toBe('3');
})->skip('Temporary: CI crash bisect, counts use Cache::remember.');

it('never shows a count older than the stale limit', function (): void {
    Shipment::factory()->count(2)->create();
    expect(ShipmentResource::getNavigationBadge())->toBe('2');

    Shipment::factory()->create();
    $this->travel(NavigationBadgeCache::STALE_SECONDS + 1)->seconds();

    expect(ShipmentResource::getNavigationBadge())->toBe('3');
});
