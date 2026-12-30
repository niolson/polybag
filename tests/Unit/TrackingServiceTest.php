<?php

use App\Contracts\DirectCarrierAdapter;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\CancelResponse;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\PreparedRateRequest;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\DataTransferObjects\Tracking\TrackingEventData;
use App\DataTransferObjects\Tracking\TrackShipmentResponse;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\Role;
use App\Enums\ServiceCapability;
use App\Enums\TrackingStatus;
use App\Enums\VoidReason;
use App\Events\TrackingStatusUpdated;
use App\Exceptions\Carriers\CarrierUnavailableException;
use App\Models\Package;
use App\Models\User;
use App\Notifications\TrackingExceptionDetected;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\Concerns\ConsultsCarrierPolicyForOffers;
use App\Services\Carriers\FakeCarrierAdapter;
use App\Services\TrackingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Saloon\Http\Response;

it('refreshes a package tracking snapshot and dispatches a status change event', function (): void {
    Event::fake([TrackingStatusUpdated::class]);

    $package = Package::factory()->fedex()->create([
        'tracking_status' => TrackingStatus::PreTransit,
        'tracking_details' => null,
    ]);

    $adapter = new class implements DirectCarrierAdapter
    {
        use ConsultsCarrierPolicyForOffers;

        public function getCarrierName(): string
        {
            return 'FedEx';
        }

        public function getRates(RateRequest $request, array $serviceCodes): Collection
        {
            return collect();
        }

        public function prepareRateRequest(RateRequest $request, array $serviceCodes): ?PreparedRateRequest
        {
            return null;
        }

        public function parseRateResponse(Response $response, RateRequest $request, array $serviceCodes): Collection
        {
            return collect();
        }

        public function createShipment(ShipRequest $request): ShipResponse
        {
            return ShipResponse::failure('Not implemented');
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function cancelShipment(string $trackingNumber, Package $package): CancelResponse
        {
            return CancelResponse::failure('Not implemented');
        }

        public function supportsTracking(): bool
        {
            return true;
        }

        public function trackShipment(Package $package): TrackShipmentResponse
        {
            return TrackShipmentResponse::success(
                status: TrackingStatus::InTransit,
                events: [
                    new TrackingEventData(
                        timestamp: CarbonImmutable::parse('2026-04-08T12:00:00Z'),
                        location: 'Memphis, TN, US',
                        description: 'Arrived at FedEx location',
                        statusCode: 'IT',
                        status: 'IN_TRANSIT',
                    ),
                ],
                estimatedDeliveryAt: CarbonImmutable::parse('2026-04-10T18:00:00Z'),
                statusLabel: 'In transit',
                details: ['raw' => ['provider' => 'fedex']],
            );
        }

        public function supportsMultiPackage(): bool
        {
            return false;
        }

        public function supportsCarrierManifest(): bool
        {
            return false;
        }

        public function packagingRequirementFor(RateResponse $rate): PackagingRequirement
        {
            return PackagingRequirement::shipperPackaging();
        }

        public function customsDocumentDelivery(AddressData $from, AddressData $to, ?RateResponse $rate = null): CustomsDocumentDelivery
        {
            return CustomsDocumentDelivery::None;
        }

        public function serviceCapability(string $serviceCode): ServiceCapability
        {
            return ServiceCapability::NotImplemented;
        }

        public function declaredValueCap(): ?float
        {
            return null;
        }
    };

    app(CarrierRegistry::class)->registerInstance('FedEx', $adapter);

    $response = app(TrackingService::class)->refreshPackage($package);

    $package->refresh();

    expect($response->success)->toBeTrue()
        ->and($package->tracking_status)->toBe(TrackingStatus::InTransit)
        ->and($package->tracking_updated_at)->not->toBeNull()
        ->and($package->tracking_checked_at)->not->toBeNull()
        ->and(data_get($package->tracking_details, 'events.0.description'))->toBe('Arrived at FedEx location')
        ->and(data_get($package->tracking_details, 'raw.provider'))->toBe('fedex');

    Event::assertDispatched(TrackingStatusUpdated::class, function (TrackingStatusUpdated $event) use ($package): bool {
        return $event->package->is($package)
            && $event->previousStatus === TrackingStatus::PreTransit
            && $event->currentStatus === TrackingStatus::InTransit;
    });
});

it('returns unsupported tracking safely without changing status unexpectedly', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'UPS',
        'tracking_status' => TrackingStatus::PreTransit,
    ]);

    $adapter = new class implements DirectCarrierAdapter
    {
        use ConsultsCarrierPolicyForOffers;

        public function getCarrierName(): string
        {
            return 'UPS';
        }

        public function getRates(RateRequest $request, array $serviceCodes): Collection
        {
            return collect();
        }

        public function prepareRateRequest(RateRequest $request, array $serviceCodes): ?PreparedRateRequest
        {
            return null;
        }

        public function parseRateResponse(Response $response, RateRequest $request, array $serviceCodes): Collection
        {
            return collect();
        }

        public function createShipment(ShipRequest $request): ShipResponse
        {
            return ShipResponse::failure('Not implemented');
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function cancelShipment(string $trackingNumber, Package $package): CancelResponse
        {
            return CancelResponse::failure('Not implemented');
        }

        public function supportsTracking(): bool
        {
            return false;
        }

        public function trackShipment(Package $package): TrackShipmentResponse
        {
            return TrackShipmentResponse::unsupported();
        }

        public function supportsMultiPackage(): bool
        {
            return false;
        }

        public function supportsCarrierManifest(): bool
        {
            return false;
        }

        public function packagingRequirementFor(RateResponse $rate): PackagingRequirement
        {
            return PackagingRequirement::shipperPackaging();
        }

        public function customsDocumentDelivery(AddressData $from, AddressData $to, ?RateResponse $rate = null): CustomsDocumentDelivery
        {
            return CustomsDocumentDelivery::None;
        }

        public function serviceCapability(string $serviceCode): ServiceCapability
        {
            return ServiceCapability::NotImplemented;
        }

        public function declaredValueCap(): ?float
        {
            return null;
        }
    };

    app(CarrierRegistry::class)->registerInstance('UPS', $adapter);

    $response = app(TrackingService::class)->refreshPackage($package);

    $package->refresh();

    expect($response->supported)->toBeFalse()
        ->and($package->tracking_status)->toBe(TrackingStatus::PreTransit)
        ->and(data_get($package->tracking_details, 'supported'))->toBeFalse();
});

it('notifies operational users when a package enters exception or is stuck in pre-transit', function (): void {
    Notification::fake();

    $admin = User::factory()->create(['role' => Role::Admin, 'active' => true]);
    $manager = User::factory()->create(['role' => Role::Manager, 'active' => true]);
    User::factory()->create(['role' => Role::Packer, 'active' => true]);

    $package = Package::factory()->fedex()->create([
        'tracking_status' => TrackingStatus::InTransit,
        'shipped_at' => now()->subDays(3),
        'tracking_details' => [],
    ]);

    $adapter = new class implements DirectCarrierAdapter
    {
        use ConsultsCarrierPolicyForOffers;

        public function getCarrierName(): string
        {
            return 'FedEx';
        }

        public function getRates(RateRequest $request, array $serviceCodes): Collection
        {
            return collect();
        }

        public function prepareRateRequest(RateRequest $request, array $serviceCodes): ?PreparedRateRequest
        {
            return null;
        }

        public function parseRateResponse(Response $response, RateRequest $request, array $serviceCodes): Collection
        {
            return collect();
        }

        public function createShipment(ShipRequest $request): ShipResponse
        {
            return ShipResponse::failure('Not implemented');
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function cancelShipment(string $trackingNumber, Package $package): CancelResponse
        {
            return CancelResponse::failure('Not implemented');
        }

        public function supportsTracking(): bool
        {
            return true;
        }

        public function trackShipment(Package $package): TrackShipmentResponse
        {
            return TrackShipmentResponse::success(
                status: TrackingStatus::Exception,
                statusLabel: 'Delayed',
                details: ['raw' => ['provider' => 'fedex']],
            );
        }

        public function supportsMultiPackage(): bool
        {
            return false;
        }

        public function supportsCarrierManifest(): bool
        {
            return false;
        }

        public function packagingRequirementFor(RateResponse $rate): PackagingRequirement
        {
            return PackagingRequirement::shipperPackaging();
        }

        public function customsDocumentDelivery(AddressData $from, AddressData $to, ?RateResponse $rate = null): CustomsDocumentDelivery
        {
            return CustomsDocumentDelivery::None;
        }

        public function serviceCapability(string $serviceCode): ServiceCapability
        {
            return ServiceCapability::NotImplemented;
        }

        public function declaredValueCap(): ?float
        {
            return null;
        }
    };

    app(CarrierRegistry::class)->registerInstance('FedEx', $adapter);

    app(TrackingService::class)->refreshPackage($package);

    Notification::assertSentTo([$admin, $manager], TrackingExceptionDetected::class);
});

it('preserves an existing delivery date when a later poll resolves no date', function (): void {
    $deliveredAt = CarbonImmutable::parse('2026-04-09T18:15:00Z');

    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_status' => TrackingStatus::Delivered,
        'delivered_at' => $deliveredAt,
    ]);

    // A subsequent poll still reports Delivered but without a parseable date.
    $adapter = new class('USPS') extends FakeCarrierAdapter
    {
        public function supportsTracking(): bool
        {
            return true;
        }

        public function trackShipment(Package $package): TrackShipmentResponse
        {
            return TrackShipmentResponse::success(
                status: TrackingStatus::Delivered,
                statusLabel: 'Delivered',
                deliveredAt: null,
                details: ['raw' => ['provider' => 'usps']],
            );
        }
    };

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    app(TrackingService::class)->refreshPackage($package);

    $package->refresh();

    expect($package->tracking_status)->toBe(TrackingStatus::Delivered)
        ->and($package->delivered_at?->toIso8601String())->toBe($deliveredAt->toIso8601String());
});

it('records the reason instead of throwing when the carrier is unavailable', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_status' => TrackingStatus::PreTransit,
    ]);

    $adapter = new class('USPS') extends FakeCarrierAdapter
    {
        public function supportsTracking(): bool
        {
            return true;
        }

        public function trackShipment(Package $package): TrackShipmentResponse
        {
            throw new CarrierUnavailableException('USPS', 'USPS is not available in sandbox mode when connected via OAuth.');
        }
    };

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $response = app(TrackingService::class)->refreshPackage($package);

    $package->refresh();

    expect($response->success)->toBeFalse()
        ->and($response->message)->toContain('sandbox mode')
        ->and($package->tracking_status)->toBe(TrackingStatus::PreTransit)
        ->and($package->tracking_checked_at)->not->toBeNull()
        ->and(data_get($package->tracking_details, 'message'))->toContain('sandbox mode');
});

it('drops a tracking answer when the label is voided while the carrier call is in flight', function (): void {
    Event::fake([TrackingStatusUpdated::class]);
    Notification::fake();

    User::factory()->create(['role' => Role::Manager, 'active' => true]);

    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223197428490',
        'tracking_status' => TrackingStatus::PreTransit,
    ]);

    $adapter = new class('USPS') extends FakeCarrierAdapter
    {
        public function supportsTracking(): bool
        {
            return true;
        }

        public function trackShipment(Package $package): TrackShipmentResponse
        {
            // Operator voids the label on another request before the carrier replies.
            Package::findOrFail($package->id)->clearShipping(VoidReason::Operator);

            return TrackShipmentResponse::success(
                status: TrackingStatus::Exception,
                statusLabel: 'Exception',
                details: ['raw' => ['provider' => 'usps']],
            );
        }
    };

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    app(TrackingService::class)->refreshPackage($package);

    $fresh = $package->fresh();

    expect($fresh->status)->toBe(PackageStatus::Unshipped)
        ->and($fresh->tracking_number)->toBeNull()
        ->and($fresh->tracking_status)->toBeNull()
        ->and($fresh->tracking_details)->toBeNull()
        ->and($fresh->tracking_checked_at)->toBeNull()
        ->and($fresh->tracking_updated_at)->toBeNull()
        ->and($fresh->delivered_at)->toBeNull();

    Event::assertNotDispatched(TrackingStatusUpdated::class);
    Notification::assertNothingSent();
});

it('drops a stale tracking answer when the label is voided and re-shipped with a new tracking number', function (): void {
    Event::fake([TrackingStatusUpdated::class]);
    Notification::fake();

    User::factory()->create(['role' => Role::Manager, 'active' => true]);

    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => 'OLD-TRACKING-100',
        'tracking_status' => TrackingStatus::PreTransit,
    ]);

    $adapter = new class('USPS') extends FakeCarrierAdapter
    {
        public function supportsTracking(): bool
        {
            return true;
        }

        public function trackShipment(Package $package): TrackShipmentResponse
        {
            $other = Package::findOrFail($package->id);
            $other->clearShipping(VoidReason::Operator);
            $other->markShipped(
                ShipResponse::success(
                    trackingNumber: 'NEW-TRACKING-200',
                    labelData: base64_encode('NEW-LABEL'),
                    carrier: 'USPS',
                    service: 'Ground Advantage',
                    cost: 6.25,
                ),
                PostageSource::CarrierAccount,
            );

            return TrackShipmentResponse::success(
                status: TrackingStatus::Delivered,
                statusLabel: 'Delivered',
                deliveredAt: CarbonImmutable::parse('2026-04-11T15:00:00Z'),
                details: ['raw' => ['provider' => 'usps']],
            );
        }
    };

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    app(TrackingService::class)->refreshPackage($package);

    $fresh = $package->fresh();

    expect($fresh->status)->toBe(PackageStatus::Shipped)
        ->and($fresh->tracking_number)->toBe('NEW-TRACKING-200')
        ->and($fresh->tracking_status)->toBe(TrackingStatus::PreTransit)
        ->and($fresh->tracking_details)->toBeNull()
        ->and($fresh->tracking_checked_at)->toBeNull()
        ->and($fresh->delivered_at)->toBeNull();

    Event::assertNotDispatched(TrackingStatusUpdated::class);
    Notification::assertNothingSent();
});

it('returns false from record() when a loaded package was already voided', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223197428499',
        'tracking_status' => TrackingStatus::PreTransit,
    ]);

    Package::findOrFail($package->id)->clearShipping(VoidReason::Operator);

    $recorded = app(TrackingService::class)->record(
        $package,
        TrackShipmentResponse::success(status: TrackingStatus::InTransit, statusLabel: 'In transit'),
    );

    $fresh = $package->fresh();

    expect($recorded)->toBeFalse()
        ->and($fresh->status)->toBe(PackageStatus::Unshipped)
        ->and($fresh->tracking_status)->toBeNull()
        ->and($fresh->tracking_details)->toBeNull();
});
