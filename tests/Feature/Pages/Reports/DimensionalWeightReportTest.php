<?php

use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\PostageSource;
use App\Enums\Role;
use App\Filament\Pages\Reports\DimensionalWeightReport;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\LabelBatch;
use App\Models\Location;
use App\Models\Package;
use App\Models\PackageLabel;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->location = Location::factory()->default()->create(['timezone' => 'America/Los_Angeles', 'country' => 'US']);
    Location::clearDefaultCache();
    $this->manager = User::factory()->create(['role' => Role::Manager, 'name' => 'Morgan Manager']);
    $this->actingAs($this->manager);
});

afterEach(function (): void {
    Location::clearDefaultCache();
    app(SettingsService::class)->clearCache();
    Carbon::setTestNow();
});

/**
 * Create a package with an active Label at a given UTC purchase timestamp.
 *
 * @param  array<string, mixed>  $package
 * @param  array<string, mixed>  $label
 * @param  array<string, mixed>  $shipment
 */
function dimLabel(
    float $actualWeight,
    ?float $billableWeight,
    string $purchasedAt = '2026-10-15 18:00:00',
    array $package = [],
    array $label = [],
    array $shipment = [],
): PackageLabel {
    $shipmentModel = Shipment::factory()->create($shipment);
    $packageModel = Package::factory()->create($package + [
        'shipment_id' => $shipmentModel->id,
        'location_id' => Location::query()->value('id'),
        'weight' => $actualWeight,
    ]);

    return PackageLabel::factory()->active()->create($label + [
        'package_id' => $packageModel->id,
        'carrier' => 'FedEx',
        'service' => 'FedEx Ground',
        'cost' => 15.00,
        'billable_weight' => $billableWeight,
        'purchased_at' => $purchasedAt,
        'purchased_by_user_id' => auth()->id(),
    ]);
}

function dimReport(string $groupBy = 'box_size', string $viewMode = DimensionalWeightReport::VIEW_BREAKDOWN): DimensionalWeightReport
{
    $test = Livewire::test(DimensionalWeightReport::class)
        ->set('viewMode', $viewMode)
        ->set('groupBy', $groupBy)
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31']);

    $page = $test->instance();
    assert($page instanceof DimensionalWeightReport);

    return $page;
}

/**
 * @return list<array<string, mixed>>
 */
function breakdownRows(DimensionalWeightReport $page): array
{
    return (fn (): array => $this->sortedBreakdownRows(null, null)->values()->all())->call($page);
}

it('restricts access to managers and above', function (): void {
    expect(DimensionalWeightReport::canAccess())->toBeTrue();

    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
    expect(DimensionalWeightReport::canAccess())->toBeTrue();

    $this->actingAs(User::factory()->create(['role' => Role::Packer]));
    expect(DimensionalWeightReport::canAccess())->toBeFalse();
});

it('applies one consistent DIM definition and excludes labels without billable weight from the denominator', function (): void {
    // 2.1 lb actual -> ceil is 3 lb. Billed 3 lb is normal whole-pound rounding, NOT DIM.
    dimLabel(2.10, 3.00, label: ['cost' => 10.00]);
    // 2.0 lb actual -> ceil is 2 lb. Billed 2 lb is NOT DIM.
    dimLabel(2.00, 2.00, label: ['cost' => 9.00]);
    // 2.1 lb actual -> ceil is 3 lb. Billed 5 lb IS DIM (+2 lb excess).
    dimLabel(2.10, 5.00, label: ['cost' => 18.50]);
    // 2.1 lb actual -> ceil is 3 lb. Billed 4.5 lb IS DIM (+1.5 lb excess).
    dimLabel(2.10, 4.50, label: ['cost' => 16.00]);
    // Active label with no recorded billable weight (Shopify blind / One Rate / pre-01): excluded from denominator.
    dimLabel(1.50, null, label: ['cost' => 12.00]);
    // Active label with zero weight: excluded so carrier 1 lb minimum does not trigger false DIM.
    dimLabel(0.00, 1.00, label: ['cost' => 8.00]);
    // Voided DIM label: ignored completely.
    $voidedPackage = Package::factory()->create(['weight' => 1.00]);
    PackageLabel::factory()->voided()->create([
        'package_id' => $voidedPackage->id,
        'billable_weight' => 10.00,
        'cost' => 40.00,
        'purchased_at' => '2026-10-15 18:00:00',
    ]);

    $summary = dimReport()->getSummary();

    expect($summary['active_labels'])->toBe(6)
        ->and($summary['total_labels'])->toBe(4)
        ->and($summary['excluded_labels'])->toBe(2)
        ->and($summary['dim_labels'])->toBe(2)
        ->and($summary['dim_rate'])->toBe(50.0)
        ->and($summary['excess_lbs'])->toBe(3.5)
        ->and($summary['dim_spend'])->toBe(34.50)
        ->and($summary['unpriced_dim_labels'])->toBe(0);
});

it('filters the date range in the default Location timezone', function (): void {
    // 2026-10-01 01:00:00 UTC is 2026-09-30 18:00 in America/Los_Angeles (outside Oct 1–31).
    dimLabel(1.00, 5.00, purchasedAt: '2026-10-01 01:00:00');
    // 2026-11-01 06:30:00 UTC is 2026-10-31 23:30 in America/Los_Angeles (inside Oct 1–31).
    dimLabel(1.00, 4.00, purchasedAt: '2026-11-01 06:30:00');

    $summary = dimReport()->getSummary();

    expect($summary['total_labels'])->toBe(1)
        ->and($summary['dim_labels'])->toBe(1)
        ->and($summary['excess_lbs'])->toBe(3.0);
});

it('groups by Box Size including a Custom box bucket for packages without a box_size_id', function (): void {
    $largeBox = BoxSize::factory()->create(['label' => 'Large 16x12x10', 'length' => 16, 'width' => 12, 'height' => 10]);
    $smallBox = BoxSize::factory()->create(['label' => 'Small 8x6x4', 'length' => 8, 'width' => 6, 'height' => 4]);

    dimLabel(2.00, 8.00, package: ['box_size_id' => $largeBox->id], label: ['cost' => 20.00]);
    dimLabel(3.00, 8.00, package: ['box_size_id' => $largeBox->id], label: ['cost' => 22.00]);
    dimLabel(2.00, 2.00, package: ['box_size_id' => $smallBox->id], label: ['cost' => 8.00]);
    dimLabel(1.50, 5.00, package: ['box_size_id' => null], label: ['cost' => 14.00]);

    $rows = collect(breakdownRows(dimReport('box_size')))->keyBy('group');

    expect($rows['Large 16x12x10']['total_labels'])->toBe(2)
        ->and($rows['Large 16x12x10']['dim_labels'])->toBe(2)
        ->and($rows['Large 16x12x10']['dim_rate'])->toBe(100.0)
        ->and($rows['Large 16x12x10']['avg_actual_weight'])->toBe(2.5)
        ->and($rows['Large 16x12x10']['avg_billable_weight'])->toBe(8.0)
        ->and($rows['Large 16x12x10']['excess_lbs'])->toBe(11.0)
        ->and($rows['Large 16x12x10']['dim_spend'])->toBe(42.0)
        ->and($rows['Large 16x12x10']['description'])->toBe('16" × 12" × 10"')
        ->and($rows['Custom box']['dim_labels'])->toBe(1)
        ->and($rows['Custom box']['excess_lbs'])->toBe(3.0)
        ->and($rows['Small 8x6x4']['dim_labels'])->toBe(0);
});

it('groups by User (label buyer) using purchased_by_user_id', function (): void {
    $alice = User::factory()->create(['name' => 'Alice Buyer']);
    $bob = User::factory()->create(['name' => 'Bob Buyer']);

    dimLabel(1.00, 5.00, label: ['purchased_by_user_id' => $alice->id, 'cost' => 15.00]);
    dimLabel(1.00, 1.00, label: ['purchased_by_user_id' => $bob->id, 'cost' => 8.00]);
    dimLabel(1.00, 4.00, label: ['purchased_by_user_id' => null, 'cost' => 12.00]);

    $rows = collect(breakdownRows(dimReport('user')))->keyBy('group');

    expect($rows['Alice Buyer']['dim_labels'])->toBe(1)
        ->and($rows['Alice Buyer']['excess_lbs'])->toBe(4.0)
        ->and($rows['Bob Buyer']['dim_labels'])->toBe(0)
        ->and($rows['Unknown user']['dim_labels'])->toBe(1)
        ->and($rows['Unknown user']['excess_lbs'])->toBe(3.0);
});

it('separates Single Ship from Batch Ship using package_labels.label_batch_id even after void and re-buy', function (): void {
    $batch = LabelBatch::factory()->create();

    // Active Batch Ship label.
    dimLabel(1.50, 6.00, label: ['label_batch_id' => $batch->id, 'cost' => 19.00]);

    // Voided Batch Ship label on a Package that was later re-bought on Single Ship.
    $reboughtPackage = Package::factory()->create([
        'location_id' => $this->location->id,
        'weight' => 1.50,
    ]);
    PackageLabel::factory()->voided()->create([
        'package_id' => $reboughtPackage->id,
        'label_batch_id' => $batch->id,
        'billable_weight' => 6.00,
        'purchased_at' => '2026-10-15 17:00:00',
    ]);
    $reboughtPackage->markShipped(
        ShipResponse::success('REBUY-123', 14.00, 'FedEx', 'FedEx Ground'),
        PostageSource::CarrierAccount,
        $this->manager->id,
        billableWeight: 5.00,
    );
    PackageLabel::query()
        ->where('package_id', $reboughtPackage->id)
        ->whereNull('voided_at')
        ->update(['purchased_at' => '2026-10-15 18:00:00']);

    $rows = collect(breakdownRows(dimReport('source')))->keyBy('group');

    expect($rows['Batch Ship']['dim_labels'])->toBe(1)
        ->and($rows['Batch Ship']['excess_lbs'])->toBe(4.0)
        ->and($rows['Single Ship']['dim_labels'])->toBe(1)
        ->and($rows['Single Ship']['excess_lbs'])->toBe(3.0);
});

it('groups by Carrier / Service using display names without duplicating carrier prefixes', function (): void {
    Carrier::query()->updateOrCreate(['name' => 'USPS'], ['display_name' => 'Postal Service']);
    $groundAdvantage = CarrierService::factory()->create(['name' => 'Ground Advantage']);
    $fedexGround = CarrierService::factory()->create(['name' => 'FedEx Ground']);

    dimLabel(1.00, 4.00, label: ['carrier' => 'USPS', 'carrier_service_id' => $groundAdvantage->id]);
    dimLabel(1.00, 6.00, label: ['carrier' => 'FedEx', 'carrier_service_id' => $fedexGround->id]);
    dimLabel(1.00, 3.00, label: ['carrier' => 'USPS', 'carrier_service_id' => null]);

    $labels = array_column(breakdownRows(dimReport('carrier_service')), 'group');
    sort($labels);

    expect($labels)->toBe([
        'FedEx Ground',
        'Postal Service (not a catalog service)',
        'Postal Service Ground Advantage',
    ]);
});

it('shows the Client grouping and filter only when multi-client is enabled', function (): void {
    config()->set('features.multi_client_enabled', false);
    app(SettingsService::class)->clearCache();

    expect(array_key_exists('client', dimReport()->groupings()))->toBeFalse();

    config()->set('features.multi_client_enabled', true);
    app(SettingsService::class)->clearCache();

    $acme = Client::factory()->create(['name' => 'Acme Co']);
    $beta = Client::factory()->create(['name' => 'Beta LLC']);

    dimLabel(1.00, 5.00, shipment: ['client_id' => $acme->id], label: ['cost' => 18.00]);
    dimLabel(2.00, 2.00, shipment: ['client_id' => $beta->id], label: ['cost' => 9.00]);

    $page = dimReport('client');
    expect(array_key_exists('client', $page->groupings()))->toBeTrue();

    $rows = collect(breakdownRows($page))->keyBy('group');

    expect($rows['Acme Co']['dim_labels'])->toBe(1)
        ->and($rows['Beta LLC']['dim_labels'])->toBe(0);
});

it('shows only DIM-billed active labels in the packages drilldown and applies filters', function (): void {
    $largeBox = BoxSize::factory()->create(['label' => 'Oversized 18x14x12', 'length' => 18, 'width' => 14, 'height' => 12]);
    $batch = LabelBatch::factory()->create();
    $otherUser = User::factory()->create(['name' => 'Other Buyer']);

    $batchDim = dimLabel(
        2.10,
        7.00,
        package: ['box_size_id' => $largeBox->id],
        label: ['carrier' => 'UPS', 'label_batch_id' => $batch->id, 'purchased_by_user_id' => $otherUser->id, 'cost' => 24.50],
        shipment: ['shipment_reference' => 'ORD-BATCH-DIM'],
    );
    $customSingleDim = dimLabel(
        1.20,
        4.00,
        package: ['box_size_id' => null],
        label: ['carrier' => 'FedEx', 'label_batch_id' => null, 'purchased_by_user_id' => $this->manager->id, 'cost' => 14.00],
        shipment: ['shipment_reference' => 'ORD-CUSTOM-DIM'],
    );
    // Not DIM-billed (2.1 -> ceil 3, billed 3): must not appear in drilldown.
    $notDim = dimLabel(2.10, 3.00, shipment: ['shipment_reference' => 'ORD-NOT-DIM']);

    Livewire::test(DimensionalWeightReport::class)
        ->set('viewMode', DimensionalWeightReport::VIEW_PACKAGES)
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->assertCanSeeTableRecords([$batchDim, $customSingleDim])
        ->assertCanNotSeeTableRecords([$notDim])
        ->filterTable('source', DimensionalWeightReport::SOURCE_BATCH)
        ->assertCanSeeTableRecords([$batchDim])
        ->assertCanNotSeeTableRecords([$customSingleDim])
        ->resetTableFilters()
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->filterTable('box_size', DimensionalWeightReport::CUSTOM_BOX)
        ->assertCanSeeTableRecords([$customSingleDim])
        ->assertCanNotSeeTableRecords([$batchDim])
        ->filterTable('carrier', 'FedEx')
        ->assertCanSeeTableRecords([$customSingleDim])
        ->filterTable('user', (string) $otherUser->id)
        ->assertCanNotSeeTableRecords([$customSingleDim]);
});

it('drills down from a Breakdown row action into DIM-Billed Packages while preserving the date range', function (): void {
    $largeBox = BoxSize::factory()->create(['label' => 'Big Box', 'length' => 16, 'width' => 12, 'height' => 10]);
    $smallBox = BoxSize::factory()->create(['label' => 'Small Box', 'length' => 8, 'width' => 6, 'height' => 4]);

    $bigLabel = dimLabel(1.00, 6.00, package: ['box_size_id' => $largeBox->id], shipment: ['shipment_reference' => 'ORD-BIG']);
    $smallLabel = dimLabel(1.00, 4.00, package: ['box_size_id' => $smallBox->id], shipment: ['shipment_reference' => 'ORD-SMALL']);

    Livewire::test(DimensionalWeightReport::class)
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->callAction(TestAction::make('view_dim_labels')->table('box:'.$largeBox->id))
        ->assertSet('viewMode', DimensionalWeightReport::VIEW_PACKAGES)
        ->assertCanSeeTableRecords([$bigLabel])
        ->assertCanNotSeeTableRecords([$smallLabel])
        ->assertSee('ORD-BIG');
});

it('drills down from a Carrier / Service row to that carrier and service only', function (): void {
    $fedexGround = CarrierService::factory()->create(['name' => 'FedEx Ground']);
    $fedex2Day = CarrierService::factory()->create(['name' => 'FedEx 2Day']);

    $groundLabel = dimLabel(1.00, 6.00, label: ['carrier' => 'FedEx', 'carrier_service_id' => $fedexGround->id]);
    $twoDayLabel = dimLabel(1.00, 5.00, label: ['carrier' => 'FedEx', 'carrier_service_id' => $fedex2Day->id]);
    $uncatalogedLabel = dimLabel(1.00, 4.00, label: ['carrier' => 'FedEx', 'carrier_service_id' => null]);

    Livewire::test(DimensionalWeightReport::class)
        ->set('groupBy', 'carrier_service')
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->callAction(TestAction::make('view_dim_labels')->table('carrier_service:FedEx|'.$fedexGround->id))
        ->assertSet('viewMode', DimensionalWeightReport::VIEW_PACKAGES)
        ->assertCanSeeTableRecords([$groundLabel])
        ->assertCanNotSeeTableRecords([$twoDayLabel, $uncatalogedLabel]);

    Livewire::test(DimensionalWeightReport::class)
        ->set('groupBy', 'carrier_service')
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->callAction(TestAction::make('view_dim_labels')->table('carrier_service:FedEx|'))
        ->assertCanSeeTableRecords([$uncatalogedLabel])
        ->assertCanNotSeeTableRecords([$groundLabel, $twoDayLabel]);
});

it('narrows the breakdown to one service with the Service filter', function (): void {
    $fedexGround = CarrierService::factory()->create(['name' => 'FedEx Ground']);

    dimLabel(1.00, 6.00, label: ['carrier' => 'FedEx', 'carrier_service_id' => $fedexGround->id]);
    dimLabel(1.00, 5.00, label: ['carrier' => 'FedEx', 'carrier_service_id' => null]);

    $test = Livewire::test(DimensionalWeightReport::class)
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->filterTable('service', (string) $fedexGround->id);
    $page = $test->instance();
    assert($page instanceof DimensionalWeightReport);

    expect($page->getSummary()['dim_labels'])->toBe(1);

    $test->filterTable('service', DimensionalWeightReport::NO_CATALOG_SERVICE);
    $page = $test->instance();
    assert($page instanceof DimensionalWeightReport);

    expect($page->getSummary()['dim_labels'])->toBe(1)
        ->and($page->getSummary()['excess_lbs'])->toBe(4.0);
});

it('supports sorting and searching in the DIM-Billed Packages drilldown', function (): void {
    $boxA = BoxSize::factory()->create(['label' => 'Alpha Box', 'length' => 12, 'width' => 10, 'height' => 8]);
    $boxB = BoxSize::factory()->create(['label' => 'Zeta Box', 'length' => 18, 'width' => 14, 'height' => 12]);

    $smallExcess = dimLabel(
        2.00,
        4.00,
        package: ['box_size_id' => $boxA->id],
        label: ['tracking_number' => 'TRK-ALPHA-1', 'cost' => 10.00],
        shipment: ['shipment_reference' => 'ORD-ALPHA'],
    );
    $bigExcess = dimLabel(
        1.00,
        9.00,
        package: ['box_size_id' => $boxB->id],
        label: ['tracking_number' => 'TRK-ZETA-2', 'cost' => 30.00],
        shipment: ['shipment_reference' => 'ORD-ZETA'],
    );

    Livewire::test(DimensionalWeightReport::class)
        ->set('viewMode', DimensionalWeightReport::VIEW_PACKAGES)
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->sortTable('excess_lbs', 'desc')
        ->assertCanSeeTableRecords([$bigExcess, $smallExcess], inOrder: true)
        ->sortTable('box_size_label', 'asc')
        ->assertCanSeeTableRecords([$smallExcess, $bigExcess], inOrder: true)
        ->sortTable('carrier_service', 'asc')
        ->sortTable('workflow_source', 'desc')
        ->sortTable('purchasedBy.name', 'asc')
        ->sortTable('cost', 'desc')
        ->assertCanSeeTableRecords([$bigExcess, $smallExcess], inOrder: true)
        ->searchTable('ORD-ZETA')
        ->assertCanSeeTableRecords([$bigExcess])
        ->assertCanNotSeeTableRecords([$smallExcess])
        ->searchTable('TRK-ALPHA-1')
        ->assertCanSeeTableRecords([$smallExcess])
        ->assertCanNotSeeTableRecords([$bigExcess]);
});

it('includes Client in packages CSV when multi-client is enabled and honors Location filter', function (): void {
    config()->set('features.multi_client_enabled', true);
    config()->set('features.multi_location_enabled', true);
    app(SettingsService::class)->clearCache();

    $client = Client::factory()->create(['name' => 'Delta Brands']);
    $otherLocation = Location::factory()->create(['name' => 'East Warehouse']);

    dimLabel(
        1.00,
        5.00,
        package: ['location_id' => $this->location->id],
        shipment: ['client_id' => $client->id, 'shipment_reference' => 'ORD-WEST'],
    );
    dimLabel(
        1.00,
        6.00,
        package: ['location_id' => $otherLocation->id],
        shipment: ['client_id' => $client->id, 'shipment_reference' => 'ORD-EAST'],
    );

    $test = Livewire::test(DimensionalWeightReport::class)
        ->set('viewMode', DimensionalWeightReport::VIEW_PACKAGES)
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->filterTable('location', (string) $otherLocation->id);

    $page = $test->instance();
    assert($page instanceof DimensionalWeightReport);

    ob_start();
    $page->exportCsv()->sendContent();
    $lines = array_map(str_getcsv(...), explode("\n", trim((string) ob_get_clean())));

    expect($lines)->toHaveCount(2)
        ->and($lines[0][4])->toBe('Client')
        ->and($lines[1][1])->toBe('ORD-EAST')
        ->and($lines[1][4])->toBe('Delta Brands');
});

it('exports Breakdown and DIM-Billed Packages views to CSV', function (): void {
    $box = BoxSize::factory()->create(['label' => 'Large 16x12x10', 'length' => 16, 'width' => 12, 'height' => 10]);
    $batch = LabelBatch::factory()->create();
    $service = CarrierService::factory()->create(['name' => 'Ground Advantage']);

    dimLabel(
        2.10,
        6.00,
        purchasedAt: '2026-10-15 18:00:00',
        package: ['box_size_id' => $box->id],
        label: [
            'carrier' => 'USPS',
            'carrier_service_id' => $service->id,
            'tracking_number' => '9400111899223',
            'label_batch_id' => $batch->id,
            'cost' => 18.75,
        ],
        shipment: ['shipment_reference' => 'ORD-CSV-1'],
    );
    dimLabel(
        2.00,
        2.00,
        purchasedAt: '2026-10-15 19:00:00',
        package: ['box_size_id' => $box->id],
        label: ['carrier' => 'USPS', 'carrier_service_id' => $service->id, 'cost' => 8.00],
        shipment: ['shipment_reference' => 'ORD-CSV-2'],
    );

    // Breakdown CSV
    ob_start();
    dimReport('box_size', DimensionalWeightReport::VIEW_BREAKDOWN)->exportCsv()->sendContent();
    $breakdownLines = array_map(str_getcsv(...), explode("\n", trim((string) ob_get_clean())));

    expect($breakdownLines[0])->toBe([
        'Box Size',
        'Rated Labels',
        'DIM-Billed Labels',
        'DIM %',
        'Avg Actual Weight (lb)',
        'Avg Billed Weight (lb)',
        'Excess Billed Weight (lb)',
        'DIM Postage',
        'Unpriced DIM Labels',
    ])->and($breakdownLines[1])->toBe([
        'Large 16x12x10',
        '2',
        '1',
        '50.0',
        '2.05',
        '4.00',
        '3.00',
        '18.75',
        '0',
    ]);

    // Drilldown packages CSV (only DIM-billed labels)
    ob_start();
    dimReport('box_size', DimensionalWeightReport::VIEW_PACKAGES)->exportCsv()->sendContent();
    $packageLines = array_map(str_getcsv(...), explode("\n", trim((string) ob_get_clean())));

    expect($packageLines)->toHaveCount(2)
        ->and($packageLines[0])->toBe([
            'Shipped',
            'Order',
            'Package ID',
            'Tracking',
            'Box Size',
            'Actual Weight (lb)',
            'Billable Weight (lb)',
            'Excess Weight (lb)',
            'Carrier',
            'Service',
            'Workflow Source',
            'Label Batch ID',
            'User',
            'Cost',
        ])
        ->and($packageLines[1][1])->toBe('ORD-CSV-1')
        ->and($packageLines[1][3])->toBe('9400111899223')
        ->and($packageLines[1][4])->toBe('Large 16x12x10')
        ->and($packageLines[1][5])->toBe('2.10')
        ->and($packageLines[1][6])->toBe('6.00')
        ->and($packageLines[1][7])->toBe('3.00')
        ->and($packageLines[1][8])->toBe('USPS')
        ->and($packageLines[1][9])->toBe('Ground Advantage')
        ->and($packageLines[1][10])->toBe('Batch Ship')
        ->and($packageLines[1][11])->toBe((string) $batch->id)
        ->and($packageLines[1][12])->toBe('Morgan Manager')
        ->and($packageLines[1][13])->toBe('18.75');
});

it('renders both Breakdown and DIM-Billed Packages views', function (): void {
    $box = BoxSize::factory()->create(['label' => 'Tall Box', 'length' => 14, 'width' => 12, 'height' => 10]);
    dimLabel(1.50, 6.00, package: ['box_size_id' => $box->id], label: ['cost' => 17.25], shipment: ['shipment_reference' => 'ORD-RENDER']);

    Livewire::test(DimensionalWeightReport::class)
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->assertOk()
        ->assertSee('Dimensional Weight')
        ->assertSee('Tall Box')
        ->assertSee('100.0%')
        ->assertSee('+4 lb')
        ->assertSee('$17.25')
        ->set('viewMode', DimensionalWeightReport::VIEW_PACKAGES)
        ->assertOk()
        ->assertSee('ORD-RENDER')
        ->assertSee('Single Ship');
});
