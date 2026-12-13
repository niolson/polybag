<?php

use App\Enums\DutiesTerms;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Filament\Pages\Reports\ClientBillingReport;
use App\Filament\Pages\Reports\DeliveryPerformanceReport;
use App\Filament\Pages\Reports\FulfillmentSpeedReport;
use App\Filament\Pages\Reports\PrepaidDutiesReport;
use App\Filament\Pages\Reports\UserShipmentsReport;
use App\Filament\Pages\Reports\VoidedLabelsReport;
use App\Filament\Pages\Reports\VolumeReport;
use App\Filament\Support\LocalDateRange;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DailyShippingStat;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\PackageLabel;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Capture a StreamedResponse into parsed CSV rows.
 *
 * @return list<list<?string>>
 */
function parseCsvResponse(StreamedResponse $response): array
{
    ob_start();
    $response->sendContent();
    $csv = (string) ob_get_clean();

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $csv);
    rewind($stream);

    $rows = [];
    while (($row = fgetcsv($stream, escape: '')) !== false) {
        $rows[] = $row;
    }

    fclose($stream);

    return $rows;
}

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
});

it('neutralizes formula payloads in ClientBillingReport summary and detail CSVs', function (): void {
    if (DB::getDriverName() === 'sqlite') {
        DB::connection()->getPdo()->sqliteCreateFunction(
            'GREATEST',
            fn (): mixed => max(func_get_args()),
            -1,
        );
    }

    config()->set('features.multi_client_enabled', true);
    app(SettingsService::class)->clearCache();

    $client = Client::factory()->create(['name' => '=CMD|\' /C calc\'!A0']);
    $shippedAt = Carbon::instance(LocalDateRange::now()->subMonthNoOverflow()->startOfMonth()->addDay()->setTime(12, 0))
        ->setTimezone(config('app.timezone'));

    $shipment = Shipment::factory()->create([
        'client_id' => $client->id,
        'shipment_reference' => '+SUM(1,2)',
    ]);
    Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'shipped_at' => $shippedAt,
        'cost' => 10.00,
    ]);

    $summaryPage = Livewire::test(ClientBillingReport::class)->instance();
    assert($summaryPage instanceof ClientBillingReport);
    $summaryRows = parseCsvResponse($summaryPage->exportCsv());

    $evilSummary = collect($summaryRows)->first(fn (array $row): bool => str_contains((string) ($row[0] ?? ''), 'CMD'));
    expect($evilSummary)->not->toBeNull()
        ->and($evilSummary[0])->toBe("'=CMD|' /C calc'!A0");

    $detailPage = Livewire::test(ClientBillingReport::class)
        ->set('viewMode', 'detail')
        ->set('clientId', $client->id)
        ->instance();
    assert($detailPage instanceof ClientBillingReport);
    $detailRows = parseCsvResponse($detailPage->exportCsv());

    expect($detailRows[1][0])->toBe("'+SUM(1,2)");
});

it('neutralizes formula payloads in VoidedLabelsReport CSV', function (): void {
    $voidedBy = User::factory()->create(['name' => '@SUM(A1)']);
    $shipment = Shipment::factory()->create(['shipment_reference' => '=1+1']);
    $package = Package::factory()->create(['shipment_id' => $shipment->id]);

    PackageLabel::factory()->voided()->create([
        'package_id' => $package->id,
        'tracking_number' => '-2+3',
        'service' => '+Service',
        'voided_by_user_id' => $voidedBy->id,
    ]);

    $page = Livewire::test(VoidedLabelsReport::class)->instance();
    assert($page instanceof VoidedLabelsReport);

    $rows = parseCsvResponse($page->exportCsv());

    expect($rows[1][1])->toBe("'=1+1")
        ->and($rows[1][2])->toBe("'-2+3")
        ->and($rows[1][4])->toBe("'+Service")
        ->and($rows[1][7])->toBe("'@SUM(A1)");
});

it('neutralizes formula payloads in UserShipmentsReport CSV', function (): void {
    $packer = User::factory()->create(['name' => '=HYPERLINK("https://evil.example")']);
    Package::factory()->shipped()->create([
        'shipped_by_user_id' => $packer->id,
        'ship_date' => today(),
    ]);

    $page = Livewire::test(UserShipmentsReport::class)->instance();
    assert($page instanceof UserShipmentsReport);

    $rows = parseCsvResponse($page->exportCsv());

    expect($rows[1][0])->toBe('\'=HYPERLINK("https://evil.example")');
});

it('neutralizes formula payloads in FulfillmentSpeedReport CSV', function (): void {
    $channel = Channel::factory()->create(['name' => '+EvilChannel']);
    $order = Shipment::factory()->create([
        'channel_id' => $channel->id,
        'data_source_id' => DataSource::factory(),
        'status' => ShipmentStatus::Shipped,
        'created_at' => '2026-10-12 10:00:00',
    ]);
    Package::factory()->shipped()->create([
        'shipment_id' => $order->id,
        'shipped_at' => '2026-10-12 12:00:00',
        'ship_date' => '2026-10-12',
    ]);

    $page = Livewire::test(FulfillmentSpeedReport::class)
        ->set('groupBy', 'channel')
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->instance();
    assert($page instanceof FulfillmentSpeedReport);

    $rows = parseCsvResponse($page->exportCsv());

    expect($rows[1][0])->toBe("'+EvilChannel");
});

it('neutralizes formula payloads in DeliveryPerformanceReport CSV', function (): void {
    Package::factory()->shipped()->create([
        'location_id' => Location::query()->value('id'),
        'carrier' => '=BADCARRIER',
        'shipped_at' => '2026-10-12 12:00:00',
        'delivered_at' => '2026-10-14 12:00:00',
    ]);

    $page = Livewire::test(DeliveryPerformanceReport::class)
        ->set('groupBy', 'carrier')
        ->filterTable('date_range', ['from' => '2026-10-01', 'until' => '2026-10-31'])
        ->instance();
    assert($page instanceof DeliveryPerformanceReport);

    $rows = parseCsvResponse($page->exportCsv());

    expect($rows[1][0])->toBe("'=BADCARRIER");
});

it('neutralizes formula payloads in VolumeReport and PrepaidDutiesReport CSVs', function (): void {
    DailyShippingStat::create([
        'date' => today()->toDateString(),
        'carrier' => '=VOLCARRIER',
        'package_count' => 2,
        'total_cost' => 15.00,
        'costed_package_count' => 2,
        'total_weight' => 4.00,
    ]);

    $volumePage = Livewire::test(VolumeReport::class)
        ->set('groupBy', 'carrier')
        ->instance();
    assert($volumePage instanceof VolumeReport);

    $volumeRows = parseCsvResponse($volumePage->exportCsv());
    expect($volumeRows[1][0])->toBe("'=VOLCARRIER");

    $shipment = Shipment::factory()->create(['shipment_reference' => '@DDP-ORD']);
    $package = Package::factory()->create(['shipment_id' => $shipment->id]);
    PackageLabel::factory()->active()->create([
        'package_id' => $package->id,
        'ship_date' => today(),
        'carrier' => '+USPS',
        'tracking_number' => '=TRK',
        'customs_terms' => ['duties_terms' => DutiesTerms::Ddp->value],
        'duties_cost' => 5.00,
    ]);

    $dutiesPage = Livewire::test(PrepaidDutiesReport::class)->instance();
    assert($dutiesPage instanceof PrepaidDutiesReport);

    $dutiesRows = parseCsvResponse($dutiesPage->exportCsv());
    expect($dutiesRows[1][1])->toBe("'@DDP-ORD")
        ->and($dutiesRows[1][4])->toBe("'=TRK")
        ->and($dutiesRows[1][5])->toBe("'+USPS");
});

it('neutralizes formula payloads in ArchiveShipments CSVs', function (): void {
    Storage::fake('local');

    $shipment = Shipment::factory()->create([
        'shipment_reference' => '=ORD-ARCHIVE',
        'first_name' => '+Alice',
        'last_name' => '-Smith',
        'address1' => '@123 Main',
        'phone' => '+1 (425) 555-0199',
        'country' => 'US',
        'status' => ShipmentStatus::Shipped,
    ]);
    Package::factory()->shipped()->create([
        'shipment_id' => $shipment->id,
        'tracking_number' => '=TRACK123',
        'service' => "\tGround",
        'shipped_at' => now()->subDays(400),
    ]);

    $date = now()->format('Y-m-d');

    $this->artisan('shipments:archive', ['--days' => 365])
        ->assertSuccessful();

    $shipmentCsv = fopen(Storage::path("archives/shipments-{$date}.csv"), 'r');
    $shipmentHeader = fgetcsv($shipmentCsv, escape: '');
    $shipmentRow = array_combine($shipmentHeader, fgetcsv($shipmentCsv, escape: ''));
    fclose($shipmentCsv);

    expect($shipmentRow['shipment_reference'])->toBe("'=ORD-ARCHIVE")
        ->and($shipmentRow['first_name'])->toBe("'+Alice")
        ->and($shipmentRow['last_name'])->toBe("'-Smith")
        ->and($shipmentRow['address1'])->toBe("'@123 Main")
        ->and($shipmentRow['phone'])->toBe("'+1 (425) 555-0199")
        ->and($shipmentRow['phone_e164'])->toBe("'+14255550199");

    $packageCsv = fopen(Storage::path("archives/packages-{$date}.csv"), 'r');
    $packageHeader = fgetcsv($packageCsv, escape: '');
    $packageRow = array_combine($packageHeader, fgetcsv($packageCsv, escape: ''));
    fclose($packageCsv);

    expect($packageRow['tracking_number'])->toBe("'=TRACK123")
        ->and($packageRow['service'])->toBe("'\tGround");
});
