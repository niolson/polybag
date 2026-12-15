<?php

use App\Enums\DutiesTerms;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Enums\TrackingStatus;
use App\Filament\Pages\Reports\ClientBillingReport;
use App\Filament\Pages\Reports\DeliveryPerformanceReport;
use App\Filament\Pages\Reports\DimensionalWeightReport;
use App\Filament\Pages\Reports\FulfillmentSpeedReport;
use App\Filament\Pages\Reports\PrepaidDutiesReport;
use App\Filament\Pages\Reports\UserShipmentsReport;
use App\Filament\Pages\Reports\VoidedLabelsReport;
use App\Filament\Pages\Reports\VolumeReport;
use App\Filament\Support\LocalDateRange;
use App\Models\BoxSize;
use App\Models\CarrierService;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DailyShippingStat;
use App\Models\DataSource;
use App\Models\LabelBatch;
use App\Models\Location;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\PackageLabel;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    // CI's MySQL job does not build Vite assets.
    $this->withoutVite();

    if (DB::getDriverName() === 'sqlite') {
        DB::connection()->getPdo()->sqliteCreateFunction(
            'GREATEST',
            fn (): mixed => max(func_get_args()),
            -1,
        );
    }

    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
});

afterEach(function (): void {
    app(SettingsService::class)->clearCache();
});

it('runs VolumeReport period and dimension SQL cleanly on MySQL and SQLite', function (string $groupBy, string $expectedGroupName): void {
    config()->set('features.multi_client_enabled', true);
    app(SettingsService::class)->clearCache();

    $client = Client::factory()->create(['name' => 'Acme Co']);
    $channel = Channel::factory()->create(['name' => 'Shopify Store']);
    $method = ShippingMethod::factory()->create(['name' => 'Standard Ground']);
    $service = CarrierService::factory()->create(['name' => 'USPS Ground Advantage']);

    DailyShippingStat::create([
        'date' => today()->toDateString(),
        'carrier' => 'USPS',
        'service' => 'Ground Advantage',
        'carrier_service_id' => $service->id,
        'channel_id' => $channel->id,
        'shipping_method_id' => $method->id,
        'client_id' => $client->id,
        'package_count' => 3,
        'costed_package_count' => 2,
        'total_cost' => 18.50,
        'total_weight' => 6.00,
    ]);

    $page = Livewire::test(VolumeReport::class)
        ->set('groupBy', $groupBy)
        ->instance();
    assert($page instanceof VolumeReport);

    $rows = $page->getFilteredSortedTableQuery()?->get();

    expect($page->groupBy)->toBe($groupBy)
        ->and($rows)->not->toBeNull()
        ->and($rows)->toHaveCount(1)
        ->and((string) $rows->first()->getAttribute('group_name'))->toBe($expectedGroupName)
        ->and((int) $rows->first()->getAttribute('package_count'))->toBe(3)
        ->and((int) $rows->first()->getAttribute('uncosted_package_count'))->toBe(1);
})->with(fn (): array => [
    'day' => ['day', today()->toDateString()],
    'week' => ['week', today()->startOfWeek()->toDateString()],
    'month' => ['month', today()->format('Y-m')],
    'carrier' => ['carrier', 'USPS'],
    'service' => ['service', 'USPS Ground Advantage'],
    'client' => ['client', 'Acme Co'],
    'channel' => ['channel', 'Shopify Store'],
    'shipping_method' => ['shipping_method', 'Standard Ground'],
])->group('mysql');

it('runs UserShipmentsReport user and period SQL cleanly on MySQL and SQLite', function (string $groupBy): void {
    $packer = User::factory()->create(['name' => 'Taylor Packer']);
    $shipment = Shipment::factory()->create();
    $package = Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'shipped_by_user_id' => $packer->id,
        'ship_date' => today()->toDateString(),
    ]);
    PackageItem::factory()->create([
        'package_id' => $package->id,
        'quantity' => 4,
    ]);
    PackageLabel::factory()->voided()->create([
        'voided_by_user_id' => $packer->id,
        'voided_at' => now(),
    ]);

    $page = Livewire::test(UserShipmentsReport::class)
        ->set('groupBy', $groupBy)
        ->instance();
    assert($page instanceof UserShipmentsReport);

    $rows = $page->getFilteredSortedTableQuery()?->get();

    expect($rows)->not->toBeNull()
        ->and($rows)->toHaveCount(1)
        ->and((int) $rows->first()->getAttribute('package_count'))->toBe(1)
        ->and((int) $rows->first()->getAttribute('item_count'))->toBe(4);
})->with(['user', 'day', 'week', 'month'])->group('mysql');

it('runs ClientBillingReport summary and detail SQL with GREATEST and DDP JSON extraction', function (): void {
    config()->set('features.multi_client_enabled', true);
    app(SettingsService::class)->clearCache();

    $client = Client::factory()->create([
        'name' => 'Beta Logistics',
        'label_fee_per_package' => 1.50,
        'pick_fee_first_item' => 2.00,
        'pick_fee_additional_item' => 0.50,
    ]);

    $shippedAt = Carbon::instance(LocalDateRange::now()->subMonthNoOverflow()->startOfMonth()->addDay()->setTime(12, 0))
        ->setTimezone(config('app.timezone'));

    $product = Product::factory()->create(['client_id' => $client->id, 'handling_surcharge' => 0.25]);

    $recordedShipment = Shipment::factory()->create(['client_id' => $client->id]);
    ShipmentItem::factory()->create([
        'shipment_id' => $recordedShipment->id,
        'product_id' => $product->id,
        'quantity' => 3,
    ]);
    $recordedPackage = Package::factory()->shipped()->create([
        'shipment_id' => $recordedShipment->id,
        'shipped_at' => $shippedAt,
        'cost' => 10.00,
    ]);
    PackageLabel::query()
        ->where('active_package_id', $recordedPackage->id)
        ->update([
            'customs_terms' => json_encode(['duties_terms' => DutiesTerms::Ddp->value]),
            'duties_cost' => 4.50,
        ]);

    $unrecordedShipment = Shipment::factory()->create(['client_id' => $client->id]);
    $unrecordedPackage = Package::factory()->shipped()->create([
        'shipment_id' => $unrecordedShipment->id,
        'shipped_at' => $shippedAt,
        'cost' => 8.00,
    ]);
    PackageLabel::query()
        ->where('active_package_id', $unrecordedPackage->id)
        ->update([
            'customs_terms' => json_encode(['duties_terms' => DutiesTerms::Ddp->value]),
            'duties_cost' => null,
        ]);

    $summaryPage = Livewire::test(ClientBillingReport::class)->instance();
    assert($summaryPage instanceof ClientBillingReport);
    $summaryRow = $summaryPage->getFilteredSortedTableQuery()?->where('clients.id', $client->id)->first();

    expect($summaryRow)->not->toBeNull()
        ->and((int) $summaryRow->getAttribute('package_count'))->toBe(2)
        ->and((float) $summaryRow->getAttribute('total_duties'))->toBe(4.50)
        ->and((int) $summaryRow->getAttribute('unrecorded_duties_count'))->toBe(1)
        ->and((float) $summaryRow->getAttribute('pick_fees'))->toBe(5.00);

    $detailPage = Livewire::test(ClientBillingReport::class)
        ->set('viewMode', 'detail')
        ->set('clientId', $client->id)
        ->instance();
    assert($detailPage instanceof ClientBillingReport);
    $detailRows = $detailPage->getFilteredSortedTableQuery()?->get();

    expect($detailRows)->not->toBeNull()
        ->and($detailRows)->toHaveCount(2);
})->group('mysql');

it('runs PrepaidDutiesReport, VoidedLabelsReport, FulfillmentSpeedReport, and DeliveryPerformanceReport SQL cleanly', function (): void {
    PrepaidDutiesReport::forgetDdpInUse();

    $ddpPackage = Package::factory()->create();
    PackageLabel::factory()->active()->create([
        'package_id' => $ddpPackage->id,
        'ship_date' => today(),
        'customs_terms' => ['duties_terms' => DutiesTerms::Ddp->value],
        'duties_cost' => 6.25,
    ]);

    expect(PrepaidDutiesReport::ddpInUse())->toBeTrue();

    $prepaidPage = Livewire::test(PrepaidDutiesReport::class)->instance();
    assert($prepaidPage instanceof PrepaidDutiesReport);
    expect($prepaidPage->getFilteredSortedTableQuery()?->get())->toHaveCount(1);

    $voidedPackage = Package::factory()->create();
    PackageLabel::factory()->voided()->create([
        'package_id' => $voidedPackage->id,
        'voided_at' => now(),
    ]);

    $voidedPage = Livewire::test(VoidedLabelsReport::class)->instance();
    assert($voidedPage instanceof VoidedLabelsReport);
    expect($voidedPage->getFilteredSortedTableQuery()?->get())->toHaveCount(1);

    $shipment = Shipment::factory()->create([
        'data_source_id' => DataSource::factory(),
        'status' => ShipmentStatus::Shipped,
        'created_at' => '2026-10-12 10:00:00',
        'ship_by' => '2026-10-13',
        'deliver_by' => '2026-10-16',
    ]);
    Package::factory()->shipped()->create([
        'location_id' => Location::query()->value('id'),
        'shipment_id' => $shipment->id,
        'carrier' => 'USPS',
        'shipped_at' => '2026-10-12 14:00:00',
        'ship_date' => '2026-10-12',
        'delivered_at' => '2026-10-15 14:00:00',
        'tracking_status' => TrackingStatus::Delivered,
    ]);

    $speedPage = Livewire::test(FulfillmentSpeedReport::class)
        ->set('groupBy', 'week')
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->instance();
    assert($speedPage instanceof FulfillmentSpeedReport);
    expect($speedPage->getSummary()['orders'])->toBe(1);

    $deliveryPage = Livewire::test(DeliveryPerformanceReport::class)
        ->set('groupBy', 'carrier')
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->instance();
    assert($deliveryPage instanceof DeliveryPerformanceReport);
    expect($deliveryPage->getSummary()['delivered'])->toBe(1);
})->group('mysql');

it('runs DimensionalWeightReport summary, groupings, and drilldown SQL cleanly on MySQL and SQLite', function (string $groupBy): void {
    config()->set('features.multi_client_enabled', true);
    app(SettingsService::class)->clearCache();

    $client = Client::factory()->create(['name' => 'Gamma Goods']);
    $box = BoxSize::factory()->create(['label' => 'Large Box', 'length' => 16, 'width' => 12, 'height' => 10]);
    $service = CarrierService::factory()->create(['name' => 'FedEx Ground']);
    $batch = LabelBatch::factory()->create();
    $shipment = Shipment::factory()->create(['client_id' => $client->id]);
    $package = Package::factory()->create([
        'shipment_id' => $shipment->id,
        'box_size_id' => $box->id,
        'weight' => 2.50,
    ]);
    PackageLabel::factory()->active()->create([
        'package_id' => $package->id,
        'carrier' => 'FedEx',
        'carrier_service_id' => $service->id,
        'billable_weight' => 8.00,
        'cost' => 19.25,
        'label_batch_id' => $batch->id,
        'purchased_at' => now(),
        'purchased_by_user_id' => auth()->id(),
    ]);

    $breakdownTest = Livewire::test(DimensionalWeightReport::class)
        ->set('groupBy', $groupBy)
        ->assertOk();
    $breakdownPage = $breakdownTest->instance();
    assert($breakdownPage instanceof DimensionalWeightReport);

    $summary = $breakdownPage->getSummary();
    expect($summary['total_labels'])->toBe(1)
        ->and($summary['dim_labels'])->toBe(1)
        ->and($summary['excess_lbs'])->toBe(5.0)
        ->and($summary['dim_spend'])->toBe(19.25);

    $packagesPage = Livewire::test(DimensionalWeightReport::class)
        ->set('viewMode', DimensionalWeightReport::VIEW_PACKAGES)
        ->instance();
    assert($packagesPage instanceof DimensionalWeightReport);

    $rows = $packagesPage->getFilteredSortedTableQuery()?->get();
    expect($rows)->not->toBeNull()
        ->and($rows)->toHaveCount(1)
        ->and((float) $rows->first()->getAttribute('excess_lbs'))->toBe(5.0);
})->with(['box_size', 'user', 'source', 'carrier_service', 'client'])->group('mysql');
