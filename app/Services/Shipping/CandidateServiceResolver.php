<?php

namespace App\Services\Shipping;

use App\Contracts\DeclaresSellableServices;
use App\Contracts\DirectCarrierAdapter;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\Enums\PostageSourceKind;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\SourceServiceMapping;
use App\Services\Carriers\CarrierRegistry;
use App\Services\PostageSources\PostageSourceResolver;
use App\Services\ShippingRateService;
use App\Services\ShippingRules\ShippingRuleSimulator;
use Illuminate\Support\Collection;

/**
 * Shared Phase 1 candidate-service filter used by both {@see ShippingRateService}
 * and {@see ShippingRuleSimulator}.
 *
 * Keeps method-default + rule-introduced service eligibility, PO Box / military
 * filtering, source-kind narrowing, `DeclaresSellableServices` checks, and
 * Shopify service-mapping lookups in one place so the dry-run simulator never
 * drifts from live quoting.
 */
class CandidateServiceResolver
{
    public function __construct(
        private readonly CarrierRegistry $carrierRegistry,
    ) {}

    /**
     * @return list<int>
     */
    public function methodDefaultServiceIds(ShippingMethod $shippingMethod): array
    {
        return $shippingMethod->carrierServices()
            ->pluck('carrier_services.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Active catalog services for a shipping method plus any services
     * introduced by matching Service Routing rules in `$plan`, filtered by
     * active carrier/service status and destination capability (PO Box / military).
     *
     * @param  list<int>|null  $defaultServiceIds
     * @return Collection<int, CarrierService>
     */
    public function activeServicesForDestination(
        ShippingMethod $shippingMethod,
        AddressData $destination,
        ?ShippingRulePlan $plan = null,
        ?array $defaultServiceIds = null,
    ): Collection {
        $defaultIds = $defaultServiceIds ?? $this->methodDefaultServiceIds($shippingMethod);
        $extraIds = $plan !== null ? $plan->extraCarrierServiceIds : [];
        $serviceIds = array_values(array_unique([...$defaultIds, ...$extraIds]));

        if ($serviceIds === []) {
            return collect();
        }

        $query = CarrierService::query()
            ->whereIn('id', $serviceIds)
            ->active()
            ->withActiveCarrier()
            ->with('carrier');

        if ($destination->isPoBox()) {
            $query->where('can_ship_to_po_boxes', true);
        }

        if ($destination->isMilitary()) {
            $query->where('can_ship_to_military_addresses', true);
        }

        return $query->get();
    }

    /**
     * Narrow active method services to those eligible for `$kind`: method
     * defaults plus any extra service introduced by a matching rule for `$kind`.
     *
     * @param  Collection<int, CarrierService>  $activeServices
     * @param  list<int>  $defaultServiceIds
     * @return Collection<int, CarrierService>
     */
    public function servicesForSourceKind(
        Collection $activeServices,
        array $defaultServiceIds,
        ?ShippingRulePlan $plan,
        PostageSourceKind $kind,
    ): Collection {
        if ($plan === null || $plan->extraCarrierServiceIds === []) {
            return $activeServices;
        }

        return $activeServices
            ->filter(fn (CarrierService $service): bool => in_array($service->id, $defaultServiceIds, true)
                || $plan->introducesServiceFor($kind, $service->id))
            ->values();
    }

    /**
     * Services from `$directServices` that one direct source (`$sourceName`)
     * actually sells, applying {@see DeclaresSellableServices} when the
     * registered direct adapter declares a sellable list.
     *
     * @param  Collection<int, CarrierService>  $directServices  Already narrowed to `PostageSourceKind::Direct`
     * @return Collection<int, CarrierService>
     */
    public function directSellableServicesForSource(
        Collection $directServices,
        string $sourceName,
        bool $isDirectAdapter = true,
    ): Collection {
        $adapter = $isDirectAdapter ? $this->carrierRegistry->directAdapterFor($sourceName) : null;

        return $directServices
            ->filter(fn (CarrierService $service): bool => $service->carrier?->name === $sourceName
                && $this->adapterSells($adapter, $service))
            ->values();
    }

    /**
     * Whether `$service` can be sold directly: through its carrier's direct
     * integration, or, for Amazon Shipping, through an Amazon connection scoped
     * to sell it to this order (`channelType: EXTERNAL`; never an Amazon order,
     * see {@see PostageSourceResolver::offAmazonShippingSourceFor()}).
     */
    public function canDirectSourceSell(CarrierService $service, bool $amazonShippingConnectionAvailable): bool
    {
        $carrierName = $service->carrier?->name;

        if ($carrierName === null) {
            return false;
        }

        if ($carrierName === Carrier::AMAZON_SHIPPING) {
            return $amazonShippingConnectionAvailable;
        }

        $adapter = $this->carrierRegistry->directAdapterFor($carrierName);

        return $adapter !== null && $this->adapterSells($adapter, $service);
    }

    /**
     * An adapter that declares what it sells ({@see DeclaresSellableServices})
     * sells only those services; any other source sells every service it is
     * handed.
     */
    private function adapterSells(?DirectCarrierAdapter $adapter, CarrierService $service): bool
    {
        return ! $adapter instanceof DeclaresSellableServices
            || $adapter->sellsService($service->service_code);
    }

    /**
     * Narrow `$shopifyServices` (already filtered for `PostageSourceKind::Shopify`)
     * to services that have a Shopify `SourceServiceMapping`.
     *
     * @param  Collection<int, CarrierService>  $shopifyServices
     * @return array{services: Collection<int, CarrierService>, mappings: Collection<int, SourceServiceMapping>}
     */
    public function shopifyMappedServices(Collection $shopifyServices): array
    {
        if ($shopifyServices->isEmpty()) {
            return [
                'services' => collect(),
                'mappings' => collect(),
            ];
        }

        $mappings = SourceServiceMapping::forServices(PostageSourceKind::Shopify, $shopifyServices->pluck('id'));
        $services = $shopifyServices
            ->filter(fn (CarrierService $service): bool => $mappings->has($service->id))
            ->values();

        return [
            'services' => $services,
            'mappings' => $mappings,
        ];
    }
}
