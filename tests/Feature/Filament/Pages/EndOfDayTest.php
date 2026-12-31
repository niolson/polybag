<?php

use App\Enums\PostageSource;
use App\Enums\Role;
use App\Filament\Pages\EndOfDay;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Manifest;
use App\Models\Package;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Tables\Columns\TextColumn;
use Livewire\Livewire;

beforeEach(function (): void {
    // Freeze time to a Wednesday at 10 AM to avoid the USPS 8 PM cutoff, weekends and holidays
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00'));
    $this->actingAs(User::factory()->admin()->create());
});

it('shows the carriers with an account, with ship dates', function (): void {
    CarrierAccount::factory()->create(['carrier_id' => Carrier::factory()->create(['name' => 'USPS', 'active' => true])->id]);
    CarrierAccount::factory()->create(['carrier_id' => Carrier::factory()->create(['name' => 'FedEx', 'active' => true])->id]);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', function ($value): bool {
            $byCarrier = collect($value)->keyBy('carrier');

            return $byCarrier->has('USPS')
                && $byCarrier->has('FedEx')
                && ! empty($byCarrier['USPS']['ship_date'])
                && ! empty($byCarrier['FedEx']['ship_date']);
        });
});

it('shows unmanifested count for USPS packages shipped today', function (): void {
    Carrier::factory()->create(['name' => 'USPS', 'active' => true]);

    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111']);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400222']);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', function ($value): bool {
            $usps = collect($value)->firstWhere('carrier', 'USPS');

            return $usps['unmanifested_count'] === 2;
        });
});

it('counts a USPS package bought through Shopify, but not as one to manifest', function (): void {
    Carrier::factory()->create(['name' => 'USPS', 'active' => true]);

    Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'carrier_account_id' => null,
        'postage_source' => PostageSource::PostageDataSource,
        'postage_data_source_id' => DataSource::factory(),
    ]);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', function ($value): bool {
            $usps = collect($value)->firstWhere('carrier', 'USPS');

            return $usps['package_count'] === 1
                && $usps['unmanifested_count'] === 0;
        });
});

it('excludes already-manifested USPS packages from count', function (): void {
    Carrier::factory()->create(['name' => 'USPS', 'active' => true]);

    $manifest = Manifest::factory()->create();
    Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111',
        'manifest_id' => $manifest->id,
    ]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400222']);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', function ($value): bool {
            $usps = collect($value)->firstWhere('carrier', 'USPS');

            return $usps['unmanifested_count'] === 1;
        });
});

it('shows zero unmanifested count for non-USPS carriers', function (): void {
    Carrier::factory()->create(['name' => 'FedEx', 'active' => true]);
    Package::factory()->shipped()->create(['carrier' => 'FedEx', 'tracking_number' => '7890001']);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', function ($value): bool {
            $fedex = collect($value)->firstWhere('carrier', 'FedEx');

            return $fedex['unmanifested_count'] === 0;
        });
});

it('does not show inactive carriers', function (): void {
    CarrierAccount::factory()->create(['carrier_id' => Carrier::factory()->create(['name' => 'USPS', 'active' => true])->id]);
    $dhl = Carrier::factory()->create(['name' => 'DHL', 'active' => false]);
    Package::factory()->shipped()->create(['carrier' => 'DHL', 'normalized_carrier_id' => $dhl->id]);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', function ($value): bool {
            $carriers = collect($value)->pluck('carrier');

            return $carriers->contains('USPS') && ! $carriers->contains('DHL');
        });
});

it('displays manifests', function (): void {
    Manifest::factory()->create([
        'carrier' => 'USPS',
        'manifest_number' => 'MN999',
        'package_count' => 5,
        'manifest_date' => today(),
    ]);

    Livewire::test(EndOfDay::class)
        ->assertSee('MN999');
});

it('shows manifests from all dates sorted newest first', function (): void {
    Manifest::factory()->create([
        'manifest_number' => 'MN001',
        'manifest_date' => today()->subDay(),
        'created_at' => now()->subDay(),
    ]);
    Manifest::factory()->create([
        'manifest_number' => 'MN002',
        'manifest_date' => today(),
        'created_at' => now(),
    ]);

    Livewire::test(EndOfDay::class)
        ->assertSeeInOrder(['MN002', 'MN001']);
});

it('dispatches print-report event when printing manifest with image', function (): void {
    $manifest = Manifest::factory()->withImage()->create([
        'manifest_date' => today(),
    ]);

    Livewire::test(EndOfDay::class)
        ->call('printManifest', $manifest->id)
        ->assertDispatched('print-report');
});

it('shows error when printing manifest without image', function (): void {
    $manifest = Manifest::factory()->create([
        'image' => null,
        'manifest_date' => today(),
    ]);

    Livewire::test(EndOfDay::class)
        ->call('printManifest', $manifest->id)
        ->assertNotified();
});

it('hides a carrier with no account and no label today', function (): void {
    CarrierAccount::factory()->create(['carrier_id' => Carrier::factory()->create(['name' => 'USPS', 'active' => true])->id]);
    Carrier::factory()->create(['name' => 'DHL Express', 'active' => true]);
    Carrier::factory()->create(['name' => 'OnTrac', 'active' => true]);
    CarrierAccount::factory()->inactive()->create(['carrier_id' => Carrier::factory()->create(['name' => 'FedEx', 'active' => true])->id]);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', fn (array $value): bool => collect($value)->pluck('carrier')->all() === ['USPS']);
});

it('shows a carrier with no account once it has a label today, and a zero count as 0', function (): void {
    CarrierAccount::factory()->create(['carrier_id' => Carrier::factory()->create(['name' => 'USPS', 'active' => true])->id]);
    $ontrac = Carrier::factory()->create(['name' => 'OnTrac', 'active' => true]);
    Package::factory()->shipped()->create(['carrier' => 'OnTrac', 'normalized_carrier_id' => $ontrac->id]);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary', fn (array $value): bool => collect($value)->pluck('package_count', 'carrier')->all() === ['OnTrac' => 1, 'USPS' => 0])
        ->assertDontSeeHtml('&mdash;')
        ->assertSee('Generate a manifest for today');
});

it('shows the carrier a Shopify connection that sells postage dates its labels by', function (): void {
    $usps = Carrier::factory()->create(['name' => 'USPS', 'active' => true]);
    $listed = fn (): array => collect(Livewire::test(EndOfDay::class)->get('carrierSummary'))->pluck('carrier')->all();
    $shopify = createShopifyDataSource();
    $shopify->update(['sells_postage' => false]);

    expect($listed())->toBe([]);

    $shopify->update(['sells_postage' => true]);

    expect($listed())->toBe(['USPS'])
        ->and($shopify->shipDateCarrier()->is($usps))->toBeTrue();
});

it('ends a shipping day through a confirmation modal', function (): void {
    $fedex = Carrier::factory()->create(['name' => 'FedEx', 'active' => true]);
    CarrierAccount::factory()->create(['carrier_id' => $fedex->id]);

    $component = Livewire::test(EndOfDay::class);
    $summary = collect($component->get('carrierSummary'))->firstWhere('carrier', 'FedEx');

    $component->mountAction('endShippingDay', ['carrier' => $fedex->id])
        ->assertActionMounted('endShippingDay')
        ->assertMountedActionModalSee("New FedEx labels will be dated {$summary['next_ship_date']} instead of {$summary['ship_date']}.")
        ->callMountedAction()
        ->assertNotified();

    expect(collect($component->get('carrierSummary'))->firstWhere('carrier', 'FedEx')['ship_date'])->toBe($summary['next_ship_date']);
});

it('offers End Shipping Day only while labels are dated today', function (): void {
    $fedex = Carrier::factory()->create(['name' => 'FedEx', 'active' => true]);
    CarrierAccount::factory()->create(['carrier_id' => $fedex->id]);
    $canEndDay = fn ($component): bool => collect($component->get('carrierSummary'))->firstWhere('carrier', 'FedEx')['can_end_day'];

    $weekday = Livewire::test(EndOfDay::class);
    expect($canEndDay($weekday))->toBeTrue();
    $weekday->assertSee('End Shipping Day');

    // On a Saturday, labels are already dated for Monday: ending the day
    // would date them Monday "instead of" Monday.
    $this->travelTo(now()->next('Saturday')->setTime(10, 0));

    $saturday = Livewire::test(EndOfDay::class);
    expect($canEndDay($saturday))->toBeFalse();
    $saturday->assertDontSee('End Shipping Day');

    // Once ended on a weekday, the next pickup is already the date.
    $this->travelTo(now()->next('Wednesday')->setTime(10, 0));
    $ended = Livewire::test(EndOfDay::class)->call('endShippingDay', $fedex->id);
    expect($canEndDay($ended))->toBeFalse();
});

it('endShippingDay advances the ship date', function (): void {
    CarrierAccount::factory()->create(['carrier_id' => Carrier::factory()->create(['name' => 'FedEx', 'active' => true])->id]);

    $component = Livewire::test(EndOfDay::class);

    $initialDate = collect($component->get('carrierSummary'))->firstWhere('carrier', 'FedEx')['ship_date'];

    $component->call('endShippingDay', Carrier::where('name', 'FedEx')->value('id'))
        ->assertNotified();

    $newDate = collect($component->get('carrierSummary'))->firstWhere('carrier', 'FedEx')['ship_date'];

    expect($newDate)->not->toBe($initialDate);
});

it('denies access to users with User role', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Packer]));

    Livewire::test(EndOfDay::class)->assertForbidden();
});

it('allows access to managers', function (): void {
    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(EndOfDay::class)->assertSuccessful();
});

it('allows access to admins', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(EndOfDay::class)->assertSuccessful();
});

it('still offers a SCAN form for labels dated today once the USPS cutoff has passed', function (): void {
    Carrier::factory()->usps()->create(['active' => true, 'pickup_cutoff_hour' => 20]);
    $today = now('America/New_York')->toDateString();
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'ship_date' => $today]);

    // 8:30 PM at the default timezone: the ship date has moved to the next pickup.
    $this->travelTo(now('America/New_York')->setTime(20, 30));

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary.0.unmanifested_count', 1);
});

it('still offers a SCAN form for the day just ended, and warns that it is missing', function (): void {
    $usps = Carrier::factory()->usps()->create(['active' => true]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'ship_date' => now('America/New_York')->toDateString()]);

    Livewire::test(EndOfDay::class)
        ->call('endShippingDay', $usps->id)
        ->assertNotified('Shipping Day Ended')
        ->assertSet('carrierSummary.0.unmanifested_count', 1);
});

it('leaves labels from an earlier day off the manifest', function (): void {
    Carrier::factory()->usps()->create(['active' => true]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'ship_date' => now('America/New_York')->subDays(2)->toDateString()]);

    Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary.0.unmanifested_count', 0);
});

it('names the unmanifested labels in the End Shipping Day confirmation', function (): void {
    $usps = Carrier::factory()->usps()->create(['active' => true]);
    $today = now('America/New_York')->toDateString();
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'ship_date' => $today]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400222', 'ship_date' => $today]);

    Livewire::test(EndOfDay::class)
        ->mountAction('endShippingDay', ['carrier' => $usps->id])
        ->assertMountedActionModalSee('2 labels are not on a manifest yet. Generate the manifest before midnight.');
});

it('says nothing about manifests in the End Shipping Day confirmation when every label is on one', function (): void {
    $usps = Carrier::factory()->usps()->create(['active' => true]);
    CarrierAccount::factory()->create(['carrier_id' => $usps->id]);

    Livewire::test(EndOfDay::class)
        ->mountAction('endShippingDay', ['carrier' => $usps->id])
        ->assertMountedActionModalSee('New USPS labels will be dated')
        ->assertMountedActionModalDontSee('not on a manifest');
});

it('counts the unmanifested labels when the confirmation opens, not when the page loaded', function (): void {
    $usps = Carrier::factory()->usps()->create(['active' => true]);
    CarrierAccount::factory()->create(['carrier_id' => $usps->id]);

    $component = Livewire::test(EndOfDay::class)
        ->assertSet('carrierSummary.0.unmanifested_count', 0);

    // A packer buys a label while the page sits open.
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'ship_date' => now('America/New_York')->toDateString()]);

    $component->mountAction('endShippingDay', ['carrier' => $usps->id])
        ->assertMountedActionModalSee('1 label is not on a manifest yet. Generate the manifest before midnight.');
});

it('shows the next pickup in place of End Shipping Day once labels are dated for it', function (): void {
    $usps = Carrier::factory()->usps()->create(['active' => true]);
    $fedex = Carrier::factory()->create(['name' => 'FedEx', 'active' => true]);
    CarrierAccount::factory()->create(['carrier_id' => $usps->id]);
    CarrierAccount::factory()->create(['carrier_id' => $fedex->id]);
    $summaryFor = fn ($component, string $carrier): array => collect($component->get('carrierSummary'))->firstWhere('carrier', $carrier);

    // Wednesday morning: the button, no note.
    Livewire::test(EndOfDay::class)
        ->assertSee('End Shipping Day')
        ->assertDontSee('Next pickup');

    // After End Shipping Day, beside the Generate buttons for labels still dated today.
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'ship_date' => now('America/New_York')->toDateString()]);
    $ended = Livewire::test(EndOfDay::class)->call('endShippingDay', $usps->id);
    $endedUsps = $summaryFor($ended, 'USPS');
    expect($endedUsps['can_end_day'])->toBeFalse()
        ->and($endedUsps['next_ship_date'])->toBe($endedUsps['ship_date']);
    $ended->assertSee('Generate Manifest')->assertSee("Next pickup {$endedUsps['next_ship_date']}");

    // After the cutoff.
    $this->travelTo(now('America/New_York')->next('Thursday')->setTime(20, 30));
    $afterCutoff = Livewire::test(EndOfDay::class);
    $lateUsps = $summaryFor($afterCutoff, 'USPS');
    expect($lateUsps['can_end_day'])->toBeFalse()
        ->and($lateUsps['next_ship_date'])->toBe($lateUsps['ship_date']);
    $afterCutoff->assertSee("Next pickup {$lateUsps['next_ship_date']}");

    // On a non-pickup day.
    $this->travelTo(now()->next('Saturday')->setTime(10, 0));
    $saturday = Livewire::test(EndOfDay::class);
    $weekendFedex = $summaryFor($saturday, 'FedEx');
    expect($weekendFedex['can_end_day'])->toBeFalse()
        ->and($weekendFedex['next_ship_date'])->toBe($weekendFedex['ship_date']);
    $saturday->assertSee("Next pickup {$weekendFedex['next_ship_date']}");
});

it('offers a manifest number to copy, but describes a placeholder for parcels already on a USPS form', function (): void {
    $real = Manifest::factory()->create(['carrier' => 'USPS', 'manifest_number' => '9475711201080305412345']);
    $external = Manifest::factory()->create(['carrier' => 'USPS', 'manifest_number' => Manifest::EXTERNAL_PREFIX.'20270310093000']);

    expect($real->isExternal())->toBeFalse()
        ->and($external->isExternal())->toBeTrue();

    Livewire::test(EndOfDay::class)
        ->assertTableColumnFormattedStateSet('manifest_number', '9475711201080305412345', $real)
        ->assertTableColumnExists('manifest_number', fn (TextColumn $column): bool => $column->isCopyable($real->manifest_number), $real)
        ->assertTableColumnFormattedStateSet('manifest_number', 'Already on a USPS form', $external)
        ->assertTableColumnExists('manifest_number', fn (TextColumn $column): bool => ! $column->isCopyable($external->manifest_number), $external)
        ->assertSee('Already on a USPS form')
        ->assertDontSee('EXTERNAL-20270310093000');
});

it('falls back to the first active location when the user location is inactive', function (): void {
    Location::query()->delete();
    config()->set('features.multi_location_enabled', true);

    $inactive = Location::factory()->create(['name' => 'Closed Warehouse', 'active' => false]);
    $warehouseB = Location::factory()->create(['name' => 'Warehouse B', 'active' => true]);
    $warehouseA = Location::factory()->create(['name' => 'Warehouse A', 'active' => true]);

    $this->actingAs(User::factory()->admin()->create(['location_id' => $inactive->id]));

    Carrier::factory()->usps()->create(['active' => true]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400222', 'location_id' => $warehouseA->id]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400333', 'location_id' => $warehouseA->id]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400444', 'location_id' => $warehouseB->id]);

    Livewire::test(EndOfDay::class)
        ->assertSet('locationId', $warehouseA->id)
        ->assertSet('carrierSummary', function (array $value): bool {
            $usps = collect($value)->firstWhere('carrier', 'USPS');

            return $usps['package_count'] === 2
                && $usps['unmanifested_count'] === 2;
        });

    expect(EndOfDay::getNavigationBadge())->toBe('2');
});

it('falls back to the first active location when no user or default location is set', function (): void {
    Location::query()->delete();
    config()->set('features.multi_location_enabled', true);

    $warehouseB = Location::factory()->create(['name' => 'Warehouse B', 'active' => true, 'is_default' => false]);
    $warehouseA = Location::factory()->create(['name' => 'Warehouse A', 'active' => true, 'is_default' => false]);

    $this->actingAs(User::factory()->admin()->create(['location_id' => null]));

    Carrier::factory()->usps()->create(['active' => true]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'location_id' => $warehouseA->id]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400222', 'location_id' => $warehouseB->id]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400333', 'location_id' => $warehouseB->id]);

    Livewire::test(EndOfDay::class)
        ->assertSet('locationId', $warehouseA->id)
        ->assertSet('carrierSummary', function (array $value): bool {
            $usps = collect($value)->firstWhere('carrier', 'USPS');

            return $usps['package_count'] === 1
                && $usps['unmanifested_count'] === 1;
        });

    expect(EndOfDay::getNavigationBadge())->toBe('1');
});

it('offers an inactive location while it has labels to manifest, and keeps it selected after', function (): void {
    Location::query()->delete();
    config()->set('features.multi_location_enabled', true);

    $closed = Location::factory()->create(['name' => 'Closed Warehouse', 'active' => false]);
    $emptyClosed = Location::factory()->create(['name' => 'Empty Closed Warehouse', 'active' => false]);
    $open = Location::factory()->create(['name' => 'Open Warehouse', 'active' => true]);

    $this->actingAs(User::factory()->admin()->create(['location_id' => $closed->id]));

    Carrier::factory()->usps()->create(['active' => true]);
    $package = Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'location_id' => $closed->id]);

    $page = Livewire::test(EndOfDay::class)
        ->assertSet('locationId', $closed->id)
        ->assertSet('carrierSummary', fn (array $value): bool => collect($value)->firstWhere('carrier', 'USPS')['unmanifested_count'] === 1)
        ->assertDontSee($emptyClosed->name);

    $page->assertSeeInOrder(['Closed Warehouse (inactive)', 'Open Warehouse']);

    expect(EndOfDay::getNavigationBadge())->toBe('1');

    $package->update(['manifest_id' => Manifest::factory()->create()->id]);

    $page->call('loadData')->assertSee('Closed Warehouse (inactive)');

    $page->set('locationId', $open->id)->assertDontSee('Closed Warehouse');

    Livewire::test(EndOfDay::class)->assertSet('locationId', $open->id);
});

it('offers another inactive location with labels to someone at an active one', function (): void {
    Location::query()->delete();
    config()->set('features.multi_location_enabled', true);

    $closed = Location::factory()->create(['name' => 'Closed Warehouse', 'active' => false]);
    $open = Location::factory()->create(['name' => 'Open Warehouse', 'active' => true]);

    $this->actingAs(User::factory()->admin()->create(['location_id' => $open->id]));

    Carrier::factory()->usps()->create(['active' => true]);
    Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400111', 'location_id' => $closed->id]);

    Livewire::test(EndOfDay::class)
        ->assertSet('locationId', $open->id)
        ->assertSee('Closed Warehouse (inactive)')
        ->set('locationId', $closed->id)
        ->assertSet('carrierSummary', fn (array $value): bool => collect($value)->firstWhere('carrier', 'USPS')['unmanifested_count'] === 1);
});
