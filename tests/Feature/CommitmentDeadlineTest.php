<?php

use App\Contracts\AsyncRateQuoting;
use App\Contracts\CarrierAdapterInterface;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\PackageStatus;
use App\Enums\ServiceCapability;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\Carriers\CarrierRegistry;
use App\Services\PackageShipping\UnattendedRateSelector;
use App\Services\ShipDateService;
use App\Services\ShippingRateService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * `carrier-aware-deadlines/01`: a shipping method's commitment is one
 * deadline for every rate, counted from the soonest any rated carrier can
 * ship, and the Ship page and automation read the same one.
 *
 * Every test runs on Friday 2026-04-03 at 3 PM in the default location's
 * timezone. USPS has its seeded 8 PM cutoff; UPS has a 2 PM one, already
 * past.
 */
beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
    Cache::flush();

    Location::getDefault()->update(['timezone' => 'America/New_York']);

    $this->usps = Carrier::factory()->usps()->create();
    $this->ups = Carrier::factory()->create(['name' => Carrier::UPS, 'pickup_cutoff_hour' => 14]);
    $this->groundAdvantage = CarrierService::factory()->create([
        'carrier_id' => $this->usps->id,
        'name' => 'Ground Advantage',
        'service_code' => 'USPS_GROUND_ADVANTAGE',
        'active' => true,
    ]);
    $this->upsGround = CarrierService::factory()->create([
        'carrier_id' => $this->ups->id,
        'name' => 'UPS Ground',
        'service_code' => '03',
        'active' => true,
    ]);

    // Two business days, and automation never buys a late rate.
    $this->method = ShippingMethod::factory()->create(['commitment_days' => 2, 'excludes_late_rates' => true]);
    $this->method->carrierServices()->attach([$this->groundAdvantage->id, $this->upsGround->id]);

    $now = CarbonImmutable::parse('2026-04-03 15:00', 'America/New_York');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

/**
 * A direct adapter that answers with one rate, or none.
 */
function commitmentDeadlineAdapter(string $carrierName, ?CarrierService $service, float $price = 0.0, ?string $deliveryDate = null): void
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('customsDocumentDelivery')->andReturn(CustomsDocumentDelivery::FusedIntoLabel);
    $adapter->shouldReceive('getCarrierName')->andReturn($carrierName);
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturnUsing(fn (): Collection => collect($service === null ? [] : [new RateResponse(
        carrier: $carrierName,
        serviceCode: $service->service_code,
        serviceName: $service->name,
        price: $price,
        deliveryDate: $deliveryDate,
        carrierServiceId: $service->id,
        carrierId: $service->carrier_id,
    )]));

    app(CarrierRegistry::class)->registerInstance($carrierName, $adapter);
}

function commitmentDeadlinePackage(ShippingMethod $method, array $shipmentAttributes = []): Package
{
    return Package::factory()
        ->for(Shipment::factory()->for($method)->create(['postal_code' => '43004', ...$shipmentAttributes]))
        ->create([
            'location_id' => Location::getDefault()->id,
            'box_size_id' => BoxSize::factory()->create()->id,
            'weight' => 2.0,
            'height' => 6,
            'width' => 8,
            'length' => 10,
            'status' => PackageStatus::Unshipped,
        ]);
}

it('counts from Monday when every carrier has ended its Friday', function (): void {
    $shipDates = app(ShipDateService::class);
    $shipDates->endShippingDay($this->usps, Location::getDefault()->id);
    $shipDates->endShippingDay($this->ups, Location::getDefault()->id);

    // Counted from Friday the deadline would be Tuesday, and both would be late.
    commitmentDeadlineAdapter(Carrier::USPS, $this->groundAdvantage, 5.00, '2026-04-08');
    commitmentDeadlineAdapter(Carrier::UPS, $this->upsGround, 9.00, '2026-04-08');
    $package = commitmentDeadlinePackage($this->method);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    $rateService = app(ShippingRateService::class);

    expect($rateService->soonestShipDateFor($package->id)?->toDateString())->toBe('2026-04-06')
        ->and($rateService->deadlineFor($package)?->toDateString())->toBe('2026-04-08')
        ->and($options->deliverByDate)->toBe('Wed, Apr 8')
        ->and($options->allRatesLate)->toBeFalse()
        ->and(collect($options->rateOptions)->pluck('delivery')->filter()->all())->toBe([])
        ->and($options->rateOptions[$options->selectedRateIndex]['carrier'])->toBe(Carrier::USPS);

    $selection = app(UnattendedRateSelector::class)->select($package->fresh());

    expect($selection->rate?->carrier)->toBe(Carrier::USPS)
        ->and($rateService->deadlineFor($package)?->toDateString())->toBe('2026-04-08');
});

it('counts from Friday while one carrier can still ship, so a carrier past its cutoff is late', function (): void {
    // UPS is dated Monday and meets the commitment from Monday, but the
    // customer gets it a day after the USPS parcel shipped today.
    commitmentDeadlineAdapter(Carrier::USPS, $this->groundAdvantage, 12.00, '2026-04-07');
    commitmentDeadlineAdapter(Carrier::UPS, $this->upsGround, 9.00, '2026-04-08');
    $package = commitmentDeadlinePackage($this->method);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);
    $rateService = app(ShippingRateService::class);

    expect($rateService->soonestShipDateFor($package->id)?->toDateString())->toBe('2026-04-03')
        ->and($options->deliverByDate)->toBe('Tue, Apr 7')
        ->and(collect($options->rateOptions)->firstWhere('carrier', Carrier::UPS)['delivery'] ?? null)->toBe('late')
        ->and(collect($options->rateOptions)->firstWhere('carrier', Carrier::USPS)['delivery'] ?? null)->toBeNull()
        ->and($options->rateOptions[$options->selectedRateIndex]['carrier'])->toBe(Carrier::USPS);

    $selection = app(UnattendedRateSelector::class)->select($package->fresh());

    expect($selection->rate?->carrier)->toBe(Carrier::USPS);
});

it('takes the soonest ship date from a carrier that quoted nothing', function (): void {
    commitmentDeadlineAdapter(Carrier::USPS, null);
    commitmentDeadlineAdapter(Carrier::UPS, $this->upsGround, 9.00, '2026-04-08');
    $package = commitmentDeadlinePackage($this->method);

    $selection = app(UnattendedRateSelector::class)->select($package);
    $rateService = app(ShippingRateService::class);

    expect($rateService->soonestShipDateFor($package->id)?->toDateString())->toBe('2026-04-03')
        ->and($rateService->deadlineFor($package)?->toDateString())->toBe('2026-04-07')
        ->and($selection->rate)->toBeNull();
});

it('counts from the location\'s next weekday when only Amazon Buy Shipping is asked', function (): void {
    $method = ShippingMethod::factory()->create(['commitment_days' => 2]);
    ShippingMethodPostageSource::factory()->amazon()->for($method)->create();
    $origin = DataSource::factory()->amazon()->sellingPostage()->create(['active' => true]);

    $amazon = Mockery::mock(CarrierAdapterInterface::class.', '.AsyncRateQuoting::class);
    $amazon->shouldReceive('isConfigured')->andReturnTrue();
    $amazon->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $amazon->shouldReceive('offerDeclaredValueCap')->andReturnNull();
    $amazon->shouldReceive('prepareRateRequest')->andReturnNull();
    $amazon->shouldReceive('getRates')->once()->andReturn(collect());
    app(CarrierRegistry::class)->registerInstance(AmazonBuyShippingAdapter::SOURCE_NAME, $amazon);

    $package = commitmentDeadlinePackage($method, [
        'data_source_id' => $origin->id,
        'metadata' => ['amazon_order_id' => '111-2222222-3333333'],
    ]);

    $rateService = app(ShippingRateService::class);
    $rateService->getShippingRates($package->id);

    expect($rateService->soonestShipDateFor($package->id))->toBeNull()
        ->and($rateService->deadlineFor($package)?->toDateString())->toBe('2026-04-07');
});

it('keeps an explicit deliver_by whatever the carriers\' ship dates', function (): void {
    $shipDates = app(ShipDateService::class);
    $shipDates->endShippingDay($this->usps, Location::getDefault()->id);
    $shipDates->endShippingDay($this->ups, Location::getDefault()->id);

    commitmentDeadlineAdapter(Carrier::USPS, $this->groundAdvantage, 5.00, '2026-04-08');
    commitmentDeadlineAdapter(Carrier::UPS, $this->upsGround, 9.00, '2026-04-08');
    $package = commitmentDeadlinePackage($this->method, ['deliver_by' => '2026-04-07']);

    $options = app(PackageShippingWorkflow::class)->prepareRates($package);

    expect($options->deliverByDate)->toBe('Tue, Apr 7')
        ->and($options->allRatesLate)->toBeTrue();
});

it('reads no soonest ship date for a Package the last quote did not rate', function (): void {
    commitmentDeadlineAdapter(Carrier::USPS, $this->groundAdvantage, 5.00, '2026-04-07');
    commitmentDeadlineAdapter(Carrier::UPS, $this->upsGround, 9.00, '2026-04-08');
    $rated = commitmentDeadlinePackage($this->method);
    $other = commitmentDeadlinePackage($this->method);

    $rateService = app(ShippingRateService::class);
    $rateService->getShippingRates($rated->id);

    expect($rateService->soonestShipDateFor($other->id))->toBeNull()
        ->and($rateService->deadlineFor($other)?->toDateString())->toBe('2026-04-07');
});
