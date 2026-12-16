<?php

use App\Enums\PostageSource;
use App\Filament\Pages\EndOfDay;
use App\Models\Carrier;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Manifest;
use App\Models\Package;
use App\Models\PackageLabel;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\ShipDateService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    // A Wednesday morning: before the USPS cutoff, not a weekend or holiday.
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00'));
    $this->actingAs(User::factory()->manager()->create());
});

/**
 * A shipped USPS package on a manifest, its active Label stamped as
 * `ManifestService::markManifested()` stamps it.
 */
function manifestedUspsPackage(Manifest $manifest, string $trackingNumber): Package
{
    $package = Package::factory()->shipped()->create([
        'carrier' => Carrier::USPS,
        'tracking_number' => $trackingNumber,
        'manifest_id' => $manifest->id,
    ]);

    PackageLabel::query()->where('package_id', $package->id)->whereNull('voided_at')->update(['manifest_id' => $manifest->id]);

    return $package;
}

it('lists a Label voided after its manifest on that manifest, marked voided, with its own tracking number', function (): void {
    Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $monday = Manifest::factory()->create(['carrier' => Carrier::USPS, 'manifest_number' => 'MN-MONDAY', 'package_count' => 2]);

    manifestedUspsPackage($monday, '9400100000000000000001');
    $reshipped = manifestedUspsPackage($monday, '9400100000000000000002');

    // The void keeps the Label's pointer and clears the Package's; the
    // re-shipped Label carries a new tracking number.
    PackageLabel::query()->where('package_id', $reshipped->id)->update(['voided_at' => now()]);
    PackageLabel::factory()->active()->create([
        'package_id' => $reshipped->id,
        'carrier' => Carrier::USPS,
        'tracking_number' => '9400100000000000000003',
    ]);
    $reshipped->update(['manifest_id' => null, 'tracking_number' => '9400100000000000000003']);

    Livewire::test(EndOfDay::class)
        ->mountAction(TestAction::make('viewLabels')->table($monday))
        ->assertMountedActionModalSee('Manifest MN-MONDAY')
        ->assertMountedActionModalSee('2 labels, 1 since voided')
        ->assertMountedActionModalSee('9400100000000000000001')
        ->assertMountedActionModalSee('9400100000000000000002')
        ->assertMountedActionModalSee('Voided Mar 10')
        ->assertMountedActionModalDontSee('9400100000000000000003');
});

it('heads a placeholder for parcels already on a USPS form by what it is, not by its number', function (): void {
    Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $external = Manifest::factory()->create(['carrier' => Carrier::USPS, 'manifest_number' => Manifest::EXTERNAL_PREFIX.'20270310093000']);
    manifestedUspsPackage($external, '9400100000000000000001');

    Livewire::test(EndOfDay::class)
        ->mountAction(TestAction::make('viewLabels')->table($external))
        ->assertMountedActionModalSee('Already on a USPS form')
        ->assertMountedActionModalSee('9400100000000000000001')
        ->assertMountedActionModalDontSee('EXTERNAL-20270310093000');
});

it('lists a Package re-shipped after a void on both manifests, with a different tracking number on each', function (): void {
    Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);
    $monday = Manifest::factory()->create(['carrier' => Carrier::USPS, 'manifest_number' => 'MN-MONDAY']);
    $tuesday = Manifest::factory()->create(['carrier' => Carrier::USPS, 'manifest_number' => 'MN-TUESDAY']);

    $package = manifestedUspsPackage($monday, '9400100000000000000001');
    PackageLabel::query()->where('package_id', $package->id)->update(['voided_at' => now()]);
    PackageLabel::factory()->active()->create([
        'package_id' => $package->id,
        'carrier' => Carrier::USPS,
        'tracking_number' => '9400100000000000000002',
        'manifest_id' => $tuesday->id,
    ]);
    $package->update(['manifest_id' => $tuesday->id, 'tracking_number' => '9400100000000000000002']);

    Livewire::test(EndOfDay::class)
        ->mountAction(TestAction::make('viewLabels')->table($monday))
        ->assertMountedActionModalSee('9400100000000000000001')
        ->assertMountedActionModalDontSee('9400100000000000000002');

    Livewire::test(EndOfDay::class)
        ->mountAction(TestAction::make('viewLabels')->table($tuesday))
        ->assertMountedActionModalSee('9400100000000000000002')
        ->assertMountedActionModalDontSee('9400100000000000000001')
        ->assertMountedActionModalSee('1 label')
        ->assertMountedActionModalDontSee('since voided');
});

it('lists the labels a manifest would take, including today\'s after End Shipping Day, and not channel-bought ones', function (): void {
    $usps = Carrier::factory()->create(['name' => Carrier::USPS, 'active' => true]);

    Package::factory()->shipped()->create(['carrier' => Carrier::USPS, 'tracking_number' => '9400100000000000000011']);
    Package::factory()->shipped()->create([
        'carrier' => Carrier::USPS,
        'tracking_number' => '9400100000000000000012',
        'carrier_account_id' => null,
        'postage_source' => PostageSource::PostageDataSource,
        'postage_data_source_id' => DataSource::factory(),
    ]);
    Package::factory()->shipped()->create([
        'carrier' => Carrier::USPS,
        'tracking_number' => '9400100000000000000013',
        'manifest_id' => Manifest::factory(),
    ]);
    Package::factory()->shipped()->create([
        'carrier' => Carrier::USPS,
        'tracking_number' => '9400100000000000000014',
        'ship_date' => today()->subDay(),
    ]);

    app(ShipDateService::class)->endShippingDay($usps);

    Livewire::test(EndOfDay::class)
        ->assertSee('1 unmanifested')
        ->mountAction('viewUnmanifested', ['carrier' => $usps->id])
        ->assertMountedActionModalSee('Not on a Manifest')
        ->assertMountedActionModalSee('9400100000000000000011')
        ->assertMountedActionModalDontSee('9400100000000000000012')
        ->assertMountedActionModalDontSee('9400100000000000000013')
        ->assertMountedActionModalDontSee('9400100000000000000014');
});

it('finds a manifest by number', function (): void {
    $wanted = Manifest::factory()->create(['manifest_number' => 'MN-WANTED']);
    $other = Manifest::factory()->create(['manifest_number' => 'MN-OTHER']);

    Livewire::test(EndOfDay::class)
        ->searchTable('WANTED')
        ->assertCanSeeTableRecords([$wanted])
        ->assertCanNotSeeTableRecords([$other]);
});

it('narrows manifests by mailing date', function (): void {
    $monday = Manifest::factory()->create(['manifest_date' => '2027-03-08']);
    $tuesday = Manifest::factory()->create(['manifest_date' => '2027-03-09']);
    $wednesday = Manifest::factory()->create(['manifest_date' => '2027-03-10']);

    Livewire::test(EndOfDay::class)
        ->filterTable('manifest_date', ['mailing_date_from' => '2027-03-09', 'mailing_date_until' => '2027-03-09'])
        ->assertCanSeeTableRecords([$tuesday])
        ->assertCanNotSeeTableRecords([$monday, $wednesday]);
});

it('lists only the selected Location\'s manifests when multi-location is on', function (): void {
    config()->set('features.multi_location_enabled', true);
    app(SettingsService::class)->clearCache();

    $here = Location::factory()->create();
    $there = Location::factory()->create();
    $ours = Manifest::factory()->create(['location_id' => $here->id]);
    $theirs = Manifest::factory()->create(['location_id' => $there->id]);

    Livewire::test(EndOfDay::class)
        ->set('locationId', $here->id)
        ->assertCanSeeTableRecords([$ours])
        ->assertCanNotSeeTableRecords([$theirs])
        ->set('locationId', $there->id)
        ->assertCanSeeTableRecords([$theirs])
        ->assertCanNotSeeTableRecords([$ours]);
});
