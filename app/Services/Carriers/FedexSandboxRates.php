<?php

namespace App\Services\Carriers;

use App\DataTransferObjects\Shipping\PackageData;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\FedexPackageType;
use App\Models\Carrier;
use App\Models\CarrierService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Stand-in FedEx rates for sandbox mode, domestic and international.
 *
 * The FedEx sandbox cannot rate honestly. The request shape {@see FedexAdapter}
 * sends in production misses the sandbox's canned bodies and reaches a rating
 * engine that answered fewer than half the requests sent to it on 2026-12-13.
 * The rest got a 503 after about twelve seconds. A shape that does match a
 * canned body gets the same seven US services every time, with prices that
 * ignore the parcel, delivery dates in July 2023, and FedEx Ground offered to
 * a residence (`carrier-sandbox-stand-ins/01`). So in sandbox mode no rate
 * request is sent, and these quotes stand in.
 *
 * Only rating is faked: the label is still bought from the real sandbox, which
 * accepted every service quoted here. That label charges what the sandbox's
 * rating engine would have quoted, which no table can match on every lane, so
 * a label bought on a stand-in rate records the quoted price as its cost
 * ({@see FedexAdapter::createShipment()}).
 *
 * Prices are made up but deterministic, so nothing downstream sees a rate
 * change under it. They grow with billable weight and distance, and the
 * domestic ones are fitted to the sandbox engine's quotes from Woodinville,
 * WA on 2026-12-13. Delivery dates count business days from the ship date.
 *
 * What these quotes cannot know is which lanes each service actually serves.
 * The real rate API answers that by not returning a service for an origin and
 * destination it does not cover. A table has no such filter, so a narrow
 * service can be selected and then refused at purchase:
 * `FEDEX_INTERNATIONAL_PRIORITY_EXPRESS` from Washington to Ontario comes back
 * as REQUESTEDSHIPMENT.SERVICETYPE.NOTSUPPORTED. That refusal is FedEx being
 * right, and it cannot happen outside sandbox mode.
 *
 * Not stood in for: FedEx Ground Economy (`SMART_POST`), which no sandbox
 * label has been bought for; One Rate; and Saturday delivery.
 */
class FedexSandboxRates
{
    /**
     * Domestic services, priced for a commercial address in the nearest
     * distance band. Ordered slowest to fastest.
     *
     * @var array<string, array{name: string, base: float, perPound: float, transitDays: int|null}>
     */
    private const DOMESTIC_SERVICES = [
        'FEDEX_GROUND' => ['name' => 'FedEx Ground®', 'base' => 14.50, 'perPound' => 0.75, 'transitDays' => null],
        'GROUND_HOME_DELIVERY' => ['name' => 'FedEx Home Delivery®', 'base' => 14.50, 'perPound' => 0.75, 'transitDays' => null],
        'FEDEX_EXPRESS_SAVER' => ['name' => 'FedEx Express Saver®', 'base' => 33.50, 'perPound' => 3.80, 'transitDays' => 3],
        'FEDEX_2_DAY' => ['name' => 'FedEx 2Day®', 'base' => 39.00, 'perPound' => 5.40, 'transitDays' => 2],
        'FEDEX_2_DAY_AM' => ['name' => 'FedEx 2Day® A.M.', 'base' => 46.00, 'perPound' => 7.00, 'transitDays' => 2],
        'STANDARD_OVERNIGHT' => ['name' => 'FedEx Standard Overnight®', 'base' => 83.50, 'perPound' => 9.80, 'transitDays' => 1],
        'PRIORITY_OVERNIGHT' => ['name' => 'FedEx Priority Overnight®', 'base' => 98.50, 'perPound' => 10.00, 'transitDays' => 1],
        'FIRST_OVERNIGHT' => ['name' => 'FedEx First Overnight®', 'base' => 131.50, 'perPound' => 9.90, 'transitDays' => 1],
    ];

    /**
     * The ground services, which travel by truck: their transit time follows
     * distance, and they cannot ship in FedEx Express packaging.
     */
    private const GROUND_SERVICES = ['FEDEX_GROUND', 'GROUND_HOME_DELIVERY'];

    /**
     * International services, with the shape of a plausible quote for each.
     * Ordered slowest to fastest.
     *
     * @var array<string, array{name: string, base: float, perPound: float, transitDays: int}>
     */
    private const INTERNATIONAL_SERVICES = [
        'FEDEX_INTERNATIONAL_CONNECT_PLUS' => ['name' => 'FedEx International Connect Plus®', 'base' => 24.80, 'perPound' => 2.15, 'transitDays' => 6],
        'INTERNATIONAL_ECONOMY' => ['name' => 'FedEx International Economy®', 'base' => 38.45, 'perPound' => 3.40, 'transitDays' => 5],
        'FEDEX_INTERNATIONAL_PRIORITY' => ['name' => 'FedEx International Priority®', 'base' => 52.90, 'perPound' => 4.75, 'transitDays' => 3],
        'FEDEX_INTERNATIONAL_PRIORITY_EXPRESS' => ['name' => 'FedEx International Priority® Express', 'base' => 68.20, 'perPound' => 5.60, 'transitDays' => 2],
        'INTERNATIONAL_FIRST' => ['name' => 'FedEx International First®', 'base' => 91.75, 'perPound' => 6.85, 'transitDays' => 1],
    ];

    /**
     * What a residence adds to a domestic rate: the sandbox engine's
     * residential delivery charge, rounded.
     */
    private const RESIDENTIAL_SURCHARGE = 6.45;

    /**
     * FedEx's divisor for dimensional weight, in cubic inches per pound.
     */
    private const DIM_DIVISOR = 139;

    /**
     * Price factor and ground transit days for each distance band.
     *
     * @var array<string, array{factor: float, groundDays: int}>
     */
    private const DISTANCE_BANDS = [
        'near' => ['factor' => 1.0, 'groundDays' => 2],
        'mid' => ['factor' => 1.25, 'groundDays' => 4],
        'far' => ['factor' => 1.5, 'groundDays' => 5],
    ];

    /**
     * Quotes for the requested services this stand-in covers.
     *
     * An empty `$serviceCodes` means the caller placed no restriction, and
     * every service for the destination is quoted. A domestic quote offers Home
     * Delivery to a residence and FedEx Ground to a business, never both,
     * because FedEx refuses a Ground label to a residence
     * (SERVICETYPEANDADDRESS.MISMATCH). FedEx Express packaging gets no ground
     * service at all.
     *
     * @param  array<int, string>  $serviceCodes
     * @param  int|null  $carrierAccountId  The account the adapter resolved, stamped on the stub as on a real quote so the offer records it.
     * @return Collection<int, RateResponse>
     */
    public function ratesFor(
        RateRequest $request,
        array $serviceCodes,
        bool $international,
        FedexPackageType $packagingType,
        PackagingRequirement $packagingRequirement,
        ?int $carrierAccountId = null,
    ): Collection {
        $services = $international ? self::INTERNATIONAL_SERVICES : $this->domesticServicesFor($request, $packagingType);
        $quoted = $serviceCodes === []
            ? array_keys($services)
            : array_values(array_intersect(array_keys($services), $serviceCodes));

        if ($quoted === []) {
            return collect();
        }

        $package = $request->packages[0] ?? null;
        // Priced at 1 lb without a package, but reported as unknown: the
        // stand-in never invents a billed weight it did not compute.
        $reportedBillableWeight = $package instanceof PackageData ? (float) $this->billableWeight($package) : null;
        $billableWeight = $reportedBillableWeight ?? 1;
        $band = $international ? 'near' : $this->distanceBand($request);
        $surcharge = ! $international && $request->residential ? self::RESIDENTIAL_SURCHARGE : 0.0;
        $names = $this->catalogNames($quoted);
        $firstDay = $this->firstBusinessDay($request->shipDate ?? now());

        logger()->info('FedEx sandbox mode: standing in for rates the sandbox cannot quote', [
            'service_codes' => $quoted,
            'destination_country' => $request->destinationCountry,
        ]);

        return collect($quoted)->map(function (string $code) use ($services, $names, $billableWeight, $reportedBillableWeight, $band, $surcharge, $firstDay, $packagingType, $packagingRequirement, $carrierAccountId): RateResponse {
            $service = $services[$code];
            $days = $service['transitDays'] ?? self::DISTANCE_BANDS[$band]['groundDays'];
            $price = ($service['base'] + $service['perPound'] * $billableWeight) * self::DISTANCE_BANDS[$band]['factor'] + $surcharge;

            return new RateResponse(
                carrier: Carrier::FEDEX,
                serviceCode: $code,
                serviceName: $names[$code] ?? $service['name'],
                price: round($price, 2),
                deliveryCommitment: $this->commitment($days),
                deliveryDate: $firstDay->copy()->addWeekdays($days)->toDateString(),
                transitTime: $this->commitment($days),
                metadata: [
                    // createShipment reads the service and packaging off the
                    // metadata, exactly as it would for a rate FedEx had quoted.
                    'serviceType' => $code,
                    'packagingType' => $packagingType->value,
                    'isSandboxStub' => true,
                ],
                packagingRequirement: $packagingRequirement,
                carrierAccountId: $carrierAccountId,
                billableWeight: $reportedBillableWeight,
            );
        });
    }

    /**
     * @return array<string, array{name: string, base: float, perPound: float, transitDays: int|null}>
     */
    private function domesticServicesFor(RateRequest $request, FedexPackageType $packagingType): array
    {
        $groundCode = $request->residential && $request->destinationCountry === 'US'
            ? 'GROUND_HOME_DELIVERY'
            : 'FEDEX_GROUND';

        return array_filter(
            self::DOMESTIC_SERVICES,
            fn (string $code): bool => in_array($code, self::GROUND_SERVICES, true)
                ? $code === $groundCode && $packagingType === FedexPackageType::YOUR_PACKAGING
                : true,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Whole pounds, the greater of actual and dimensional weight, at least one.
     */
    private function billableWeight(PackageData $package): int
    {
        $dimensions = [$package->length, $package->width, $package->height];
        $dimensionalWeight = min($dimensions) > 0
            ? array_product(array_map(fn (float $inches): float => ceil($inches), $dimensions)) / self::DIM_DIVISOR
            : 0.0;

        return (int) max(1, ceil(max($package->weight, $dimensionalWeight)));
    }

    /**
     * How far apart two US ZIP codes are, read from their first digits, which
     * run roughly east (0) to west (9). Anything else counts as middling.
     */
    private function distanceBand(RateRequest $request): string
    {
        $origin = $request->originPostalCode;
        $destination = $request->destinationPostalCode;

        if (! ctype_digit(substr($origin, 0, 1)) || ! ctype_digit(substr($destination, 0, 1))
            || $request->originCountry !== 'US' || $request->destinationCountry !== 'US') {
            return 'mid';
        }

        return match (true) {
            abs((int) $origin[0] - (int) $destination[0]) <= 1 => 'near',
            abs((int) $origin[0] - (int) $destination[0]) <= 4 => 'mid',
            default => 'far',
        };
    }

    /**
     * The day the parcel is counted as leaving: a weekend ship date moves to
     * the Monday after, as FedEx's own commit dates do.
     */
    private function firstBusinessDay(CarbonInterface $shipDate): CarbonInterface
    {
        $day = $shipDate->copy()->startOfDay();

        return $day->isWeekend() ? $day->nextWeekday() : $day;
    }

    /**
     * Cataloged service names, so a stubbed rate reads on the Ship page the way
     * the real one does. Falls back to the built-in name for a code the
     * catalog has no row for.
     *
     * @param  array<int, string>  $serviceCodes
     * @return array<string, string>
     */
    private function catalogNames(array $serviceCodes): array
    {
        return CarrierService::query()
            ->whereIn('service_code', $serviceCodes)
            ->whereHas('carrier', fn (Builder $query) => $query->where('name', Carrier::FEDEX))
            ->pluck('name', 'service_code')
            ->all();
    }

    private function commitment(int $days): string
    {
        return $days === 1 ? '1 Business Day' : "{$days} Business Days";
    }
}
