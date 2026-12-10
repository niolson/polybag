<?php

use App\Contracts\DirectCarrierAdapter;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\PackageStatus;
use App\Enums\ServiceCapability;
use App\Filament\Pages\Ship;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Package;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\PackageLabels\SessionLastLabel;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
    $this->actingAs(User::factory()->admin()->create());
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

/**
 * A USPS adapter that quotes two rates and sells one label, counting how many
 * it sold — the whole point of these tests is that the count stays at one.
 */
function registerCountingUspsAdapter(int &$purchases, string $reportedService = 'Ground Advantage'): void
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('getCarrierName')->andReturn('USPS');
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('serviceCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    // Named as the catalog rows, as a direct adapter's rates are; looked up
    // when quoted, since the rows are created after the adapter is registered.
    $adapter->shouldReceive('getRates')->andReturnUsing(fn () => collect([
        new RateResponse('USPS', 'USPS_GROUND_ADVANTAGE', 'Ground Advantage', 8.50),
        new RateResponse('USPS', 'PRIORITY_MAIL', 'Priority Mail', 12.10),
    ])->map(fn (RateResponse $rate): RateResponse => $rate->withCatalogIdentity(
        Carrier::where('name', 'USPS')->value('id'),
        CarrierService::where('service_code', $rate->serviceCode)->value('id'),
    )));
    $adapter->shouldReceive('createShipment')->andReturnUsing(function () use (&$purchases, $reportedService): ShipResponse {
        $purchases++;

        return ShipResponse::success(
            trackingNumber: '9400111899223197428490',
            cost: 8.50,
            carrier: 'USPS',
            service: $reportedService,
            labelData: base64_encode('LABEL-BYTES'),
            labelFormat: 'zpl',
        );
    });

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);
}

function uspsPackage(): Package
{
    $usps = Carrier::factory()->usps()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach(CarrierService::factory()->uspsGroundAdvantage()->create(['carrier_id' => $usps->id])->id);
    $method->carrierServices()->attach(CarrierService::factory()->create(['carrier_id' => $usps->id, 'service_code' => 'PRIORITY_MAIL', 'name' => 'Priority Mail'])->id);

    $shipment = Shipment::factory()->for($method)->create();

    return Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
}

it('shows the bought label instead of the rate list once the purchase is made', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    // The print is dispatched to the browser and may fail there, in which
    // case the page stays open — so what it renders after `ship` is what a
    // packer with a misconfigured printer sees.
    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertActionVisible('Ship')
        ->assertActionHidden('Print again')
        ->set('selectedRateIndex', 0)
        ->call('ship')
        ->assertDispatched('print-label')
        ->assertSee('Label Purchased')
        ->assertSee('9400111899223197428490')
        ->assertDontSee('Select Shipping Rate')
        ->assertActionHidden('Ship')
        ->assertActionVisible('Print again');

    expect($purchases)->toBe(1)
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('names the bought service as the catalog does, not as the carrier described the rate', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases, 'USPS Ground Advantage Machinable Cubic Non-Soft Pack Tier 2');
    $package = uspsPackage();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedRateIndex', 0)
        ->call('ship')
        ->assertSee('Label Purchased')
        ->assertSee('USPS Ground Advantage')
        ->assertDontSee('Cubic Non-Soft Pack Tier 2');
});

it('does not buy a second label when ship is called again on the open page', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedRateIndex', 0)
        ->call('ship')
        // A different rate, chosen from a page that never left: the request
        // the hidden action would have made if it were still on screen.
        ->set('selectedRateIndex', 1)
        ->call('ship')
        ->assertNotified('Already Shipped');

    expect($purchases)->toBe(1)
        ->and($package->fresh()->tracking_number)->toBe('9400111899223197428490');
});

it('prints the stored label again from the shipped page', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedRateIndex', 0)
        ->call('ship')
        ->callAction('Print again')
        ->assertDispatched('print-label');

    expect($purchases)->toBe(1);
});

it('points the VOID and REPRINT commands at the label just bought here, not an earlier one', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);

    // Auto-shipped at Pack earlier this session, and already on the truck.
    $earlier = Package::factory()->shipped()->create(['carrier' => 'USPS', 'tracking_number' => '9400100000000000000111']);
    app(SessionLastLabel::class)->remember($earlier);

    $package = uspsPackage();
    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedRateIndex', 0)
        ->call('ship')
        ->assertDispatched('print-label');

    $last = app(SessionLastLabel::class)->package();

    expect($last)->toBeInstanceOf(Package::class)
        ->and($last instanceof Package ? $last->id : null)->toBe($package->id);
});

it('names the box scanned at Pack', function (): void {
    $package = uspsPackage();
    $package->update(['box_size_id' => BoxSize::factory()->create(['label' => '10x8x6'])->id]);

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertSeeHtml('<dd class="mt-1">10x8x6</dd>')
        ->assertDontSeeHtml('<dd class="mt-1">Custom</dd>');
});

it('offers Get Rates Again until the label is bought', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->assertActionVisible('getRatesAgain')
        ->callAction('getRatesAgain')
        ->assertSet('rateOptions', fn (array $rates): bool => count($rates) === 2)
        ->set('selectedRateIndex', 0)
        ->call('ship')
        ->assertActionHidden('getRatesAgain');
});

it('buys nothing while the label printer is reported offline, then buys once it is back', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    $page = Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedRateIndex', 0)
        ->set('labelPrinterProblem', 'Zebra ZP 450 is offline')
        ->call('ship')
        ->assertNotified('Label printer is offline')
        ->assertNotDispatched('print-label');

    expect($purchases)->toBe(0)
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    $page->set('labelPrinterProblem', null)
        ->call('ship')
        ->assertDispatched('print-label');

    expect($purchases)->toBe(1);
});

it('buys with the label printer offline when printing is suppressed', function (): void {
    Setting::create(['key' => 'suppress_printing', 'value' => '1', 'type' => 'boolean', 'group' => 'testing']);
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedRateIndex', 0)
        ->set('labelPrinterProblem', 'Zebra ZP 450 is offline')
        ->call('ship');

    expect($purchases)->toBe(1);
});

it('has the browser hand back to the page after printing, instead of leaving on its own', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    $component = Livewire::test(Ship::class, ['package_id' => $package->id]);

    $component->set('selectedRateIndex', 0)
        ->call('ship')
        ->assertDispatched('print-label', fn (string $event, array $params): bool => $params['redirectTo'] === '/pack'
            && $params['afterPrint'] === ['component' => $component->id(), 'method' => 'returnAfterPrint'])
        ->assertNoRedirect();
});

it('raises the label-bought toast again with the redirect, so it reaches the page returned to', function (): void {
    $purchases = 0;
    registerCountingUspsAdapter($purchases);
    $package = uspsPackage();

    // Filament holds a toast raised with a server redirect for the next page;
    // the one raised at purchase is shown, and lost, on this one.
    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('selectedRateIndex', 0)
        ->call('ship')
        ->assertNotified('Label Bought')
        ->call('returnAfterPrint')
        ->assertNotified('Label Bought')
        ->assertRedirect('/pack');
});

it('only leaves when asked to return before this page bought a label', function (): void {
    $package = uspsPackage();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->call('returnAfterPrint')
        ->assertNotNotified('Label Bought')
        ->assertRedirect('/pack');
});

it('does not let the browser set the toast title', function (): void {
    $package = uspsPackage();

    Livewire::test(Ship::class, ['package_id' => $package->id])
        ->set('labelBoughtTitle', 'Anything');
})->throws(CannotUpdateLockedPropertyException::class);
