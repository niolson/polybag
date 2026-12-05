<?php

namespace App\Services;

use App\Contracts\AsyncRateQuoting;
use App\Contracts\BlindPurchaseSource;
use App\Contracts\CarrierAdapterInterface;
use App\Contracts\DeclaresSellableServices;
use App\Contracts\LimitsAddressFieldLengths;
use App\Contracts\PostageOfferSource;
use App\DataTransferObjects\Customs\ResolvedCustomsTerms;
use App\DataTransferObjects\PostageSources\OfferDraft;
use App\DataTransferObjects\PostageSources\PostageSourceCandidate;
use App\DataTransferObjects\PostageSources\PostageSourceResolution;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\AddressFieldTooLong;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\DroppedRate;
use App\DataTransferObjects\Shipping\PackageData;
use App\DataTransferObjects\Shipping\PreparedRateRequest;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\Enums\PostageSource;
use App\Enums\PostageSourceKind;
use App\Enums\ServiceCapability;
use App\Exceptions\Carriers\CarrierRateFetchException;
use App\Exceptions\Carriers\CarrierUnavailableException;
use App\Exceptions\InvalidPackageDimensionsException;
use App\Exceptions\NoActiveCarrierServicesException;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierService;
use App\Models\CarrierServiceSpecialService;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\SourceServiceMapping;
use App\Models\SpecialService;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PostageSources\OfferStore;
use App\Services\PostageSources\PostageSourceResolver;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShipmentImport\Sources\ShopifySource;
use App\Services\Shipping\ContentsFilter;
use App\Services\Shipping\DutiesTermsFilter;
use App\Services\Shipping\PackagingFilter;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use Illuminate\Support\Collection;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Response;
use Saloon\Http\Senders\GuzzleSender;

/**
 * @phpstan-type RatingTask array{key: string, source: string, label: string, candidate: PostageSourceCandidate, carrierAccount: CarrierAccount|null, serviceCodes: array<int, string>, specialServiceCodes: array<int, string>, requiredSpecialServiceCodes: array<int, string>}
 * @phpstan-type ServiceAssignment array{candidate: PostageSourceCandidate, source: string, services: Collection<int, CarrierService>, serviceCodes: array<int, string>|null}
 */
class ShippingRateService
{
    /**
     * Sources excluded from the last getShippingRates() call, keyed by the
     * source instance's key. `carrier` is what an operator reads, `source` the
     * registry name a caller can match on.
     *
     * @var array<string, array{carrier: string, source: string, reason: string}>
     */
    private array $exclusions = [];

    /**
     * Blind-purchase offers advertised during the last getShippingRates() call.
     *
     * Kept apart from the rates rather than mixed in, because they are not
     * rates and must never be sorted against one (ADR-0003 decision 6). The
     * caller presents them separately and automation considers them only under
     * the explicit selection policy in the package shipping workflow.
     *
     * @var Collection<int, BlindPurchaseOffer>
     */
    private Collection $blindPurchaseOffers;

    /**
     * Configured sellers represented by the last getShippingRates() task set:
     * each task's key, and the registry name of the source behind it.
     *
     * @var array<string, string>
     */
    private array $configuredSources = [];

    /**
     * Keys of configured sellers whose successful response contained rates,
     * but none compatible with the Package's packaging.
     *
     * @var array<int, string>
     */
    private array $packagingIneligibleSourceKeys = [];

    /**
     * Why rates quoted in the last getShippingRates() call were dropped for
     * the Shipment's customs terms, one per carrier and reason.
     *
     * @var list<DroppedRate>
     */
    private array $droppedRates = [];

    /** The customs terms the last getShippingRates() call quoted on. */
    private ?ResolvedCustomsTerms $customsTerms = null;

    /**
     * Whether the last getShippingRates() call had rates to offer and the
     * customs-terms filter dropped every one, as opposed to no source
     * answering at all.
     */
    private bool $allRatesDroppedForCustomsTerms = false;

    /**
     * Sellers the last getShippingRates() call asked that returned no rate,
     * by label, and not otherwise explained by an exclusion.
     *
     * @var list<string>
     */
    private array $unratedSources = [];

    /** Package owning the configured-source and blind-offer snapshot. */
    private ?int $ratedPackageId = null;

    /** Shipping Method governing the snapshot; null means inference is not authorized. */
    private ?int $ratedShippingMethodId = null;

    public function __construct()
    {
        $this->blindPurchaseOffers = collect();
    }

    /**
     * @param  (Closure(BlindPurchaseOffer): bool)|null  $excludes  Whether a shipping rule excludes the offer
     * @return Collection<int, BlindPurchaseOffer>
     */
    public function getBlindPurchaseOffers(?Closure $excludes = null): Collection
    {
        if ($excludes === null) {
            return $this->blindPurchaseOffers;
        }

        return $this->blindPurchaseOffers->reject($excludes)->values();
    }

    /**
     * Returns sources excluded from the last getShippingRates() call.
     *
     * `carrier` names the source as an operator reads it: a carrier's label,
     * or the name of the channel's catalog row. `source` is its registry name.
     *
     * @return array<int, array{carrier: string, source: string, reason: string}>
     */
    public function getExclusions(): array
    {
        return array_values($this->exclusions);
    }

    /**
     * Why rates quoted by the last getShippingRates() call were dropped for
     * the Shipment's customs terms ({@see DutiesTermsFilter}).
     *
     * @return list<DroppedRate>
     */
    public function getDroppedRates(): array
    {
        return $this->droppedRates;
    }

    /**
     * The same, but only when the last call rated this Package, so a batch
     * that rates many Packages in turn cannot report another's reasons.
     *
     * @return list<DroppedRate>
     */
    public function droppedRatesFor(int $packageId): array
    {
        return $this->ratedPackageId === $packageId ? $this->droppedRates : [];
    }

    /**
     * The customs terms the last getShippingRates() call quoted on.
     */
    public function getCustomsTerms(): ?ResolvedCustomsTerms
    {
        return $this->customsTerms;
    }

    /**
     * Whether the last getShippingRates() call quoted rates and the customs
     * terms dropped all of them.
     */
    public function allRatesDroppedForCustomsTerms(): bool
    {
        return $this->allRatesDroppedForCustomsTerms;
    }

    /**
     * Make unredeemable the Offers a source issued for rates the customs-terms
     * filter dropped. Amazon issues its own Offers inside `getRates()`, before
     * any filter runs, and {@see offer()} only stamps the rates it keeps, so a
     * dropped rate's Offer would otherwise stay spendable with no quote
     * fingerprint to retire it.
     *
     * @param  list<RateResponse>  $rates
     */
    private function retireOffersOf(Package $package, array $rates): void
    {
        $offerIds = array_values(array_filter(array_map(fn (RateResponse $rate): ?string => $rate->offerId, $rates)));

        if ($offerIds === []) {
            return;
        }

        ShippingOffer::query()
            ->where('package_id', $package->id)
            ->whereIn('public_id', $offerIds)
            ->whereNull('consumed_at')
            ->update(['expires_at' => now()->subSecond()]);
    }

    /**
     * Get shipping rates for a package from all applicable carriers.
     *
     * @return Collection<int, RateResponse>
     *
     * @throws NoActiveCarrierServicesException
     */
    public function getShippingRates(int $packageId, ?ShippingRulePlan $plan = null): Collection
    {
        $this->configuredSources = [];
        $this->packagingIneligibleSourceKeys = [];
        $this->unratedSources = [];
        $this->ratedPackageId = null;
        $this->ratedShippingMethodId = null;
        $this->droppedRates = [];
        $this->customsTerms = null;
        $this->allRatesDroppedForCustomsTerms = false;

        $package = Package::with(['packageItems', 'shipment.shippingMethod.postageSources'])
            ->findOrFail($packageId);

        if ($plan === null && $package->shipment !== null) {
            $plan = app(RuleEvaluator::class)->planFor($package->shipment, $package);
        }

        $destination = AddressData::fromShipment($package->shipment);
        $rateRequest = RateRequest::fromPackage($package, $destination, $plan);
        $this->customsTerms = $rateRequest->customsTerms;
        $tasks = $this->buildRatingTasks($package, $rateRequest, $destination, $plan);

        // One ship date per task, read once and used twice: the source is
        // quoted for it, and the offer's window ends with it. Reading it again
        // after the calls would let a pickup cutoff or an End of Day run in
        // between hand the offer a later day than the one it was priced for.
        $shipDates = $this->shipDatesFor($tasks, $rateRequest->locationId);

        // Before the quote log: a rate the package's packaging rules out was
        // never offered, and must not be logged as one (ADR-0005 decision 4).
        // Nor was one for a service whose required contents the package does
        // not have, such as Media Mail for a parcel that is not all media
        // (ADR-0006 decision 11). Nor was one whose carrier cannot ship on
        // the Shipment's duties term, or any rate PolyBag sets terms on while
        // an EU term is unresolved (ADR-0008 decisions 1 and 4). Each rate
        // keeps the key of the task that quoted it, so its offer is windowed
        // on that task's date.
        $packageData = PackageData::fromPackage($package);
        $dutiesTermsFilter = app(DutiesTermsFilter::class);
        $rateOptions = collect();
        $rateTaskKeys = [];
        $dropped = [];
        $droppedForTerms = [];
        $quoted = 0;

        $answered = [];

        foreach ($this->fetchRatesConcurrently($tasks, $rateRequest, $shipDates) as $taskKey => $taskRates) {
            $answered[$taskKey] = $taskRates->isNotEmpty();
            $eligible = ContentsFilter::keepQualifying(
                PackagingFilter::keepCompatible($taskRates, $packageData->carrierPackaging),
                $packageData->qualifyingContents,
            );
            $quoted += $eligible->count();
            $filtered = $dutiesTermsFilter->apply($eligible, $this->customsTerms);

            foreach ($filtered['dropped'] as $notice) {
                $dropped[$notice->carrier.'|'.$notice->reason] = $notice;
            }

            array_push($droppedForTerms, ...$filtered['droppedRates']);

            foreach ($filtered['kept'] as $rate) {
                $rateOptions->push($rate);
                $rateTaskKeys[] = $taskKey;
            }
        }

        $this->retireOffersOf($package, $droppedForTerms);

        if ($this->customsTerms?->isUnresolved()) {
            $dropped = [
                'unresolved' => $dutiesTermsFilter->unresolvedNotice(
                    $this->customsTerms,
                    otherOffersRemain: $rateOptions->isNotEmpty() || $this->blindPurchaseOffers->isNotEmpty(),
                ),
                ...$dropped,
            ];
        }

        $this->unratedSources = $this->unratedSourcesAmong($tasks, $answered);
        $this->droppedRates = array_values($dropped);
        $this->allRatesDroppedForCustomsTerms = $quoted > 0 && $rateOptions->isEmpty() && $droppedForTerms !== [];
        $rates = $this->offer($package, $rateOptions, $rateTaskKeys, $shipDates, $rateRequest->fingerprint());
        $this->ratedPackageId = $package->id;
        $this->ratedShippingMethodId = $package->shipment?->shipping_method_id;

        return $rates;
    }

    /**
     * The sellers asked for a rate that gave none: answered empty, or failed
     * without an exclusion saying why. A blind-purchase source quotes nothing
     * by design and is never one of them.
     *
     * @param  array<int, RatingTask>  $tasks
     * @param  array<string, bool>  $answered  Whether each answering task returned any rate
     * @return list<string>
     */
    private function unratedSourcesAmong(array $tasks, array $answered): array
    {
        $registry = app(CarrierRegistry::class);

        return collect($tasks)
            ->filter(fn (array $task): bool => isset($this->configuredSources[$task['key']])
                && ! isset($this->exclusions[$task['key']])
                && ! ($answered[$task['key']] ?? false)
                && ! ($registry->has($task['source']) && $registry->get($task['source']) instanceof BlindPurchaseSource))
            ->pluck('label')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The sellers the last getShippingRates() call asked that returned no
     * rate, by label.
     *
     * @return list<string>
     */
    public function getUnratedSources(): array
    {
        return $this->unratedSources;
    }

    /**
     * The ship date each task will be quoted for, by task key.
     *
     * Dated by the carrier expected to carry the parcel (ADR-0006, guideline
     * 12). A direct task is its carrier, and so is Amazon Shipping sold on a
     * connection (`carrier-catalog-reset/15`). Shopify is the carrier its
     * connection's *Date Shopify's choice as* names. A Buy Shipping task gets
     * no date: `getRates` sends none, each offer carries Amazon's own window,
     * and the purchase is dated by the carrier the offer names.
     *
     * @param  array<int, RatingTask>  $tasks
     * @return array<string, CarbonImmutable|null>
     */
    private function shipDatesFor(array $tasks, ?int $locationId): array
    {
        $shipDateService = app(ShipDateService::class);
        $shipDates = [];

        foreach ($tasks as $task) {
            $candidate = $task['candidate'];

            $shipDates[$task['key']] = match (true) {
                $candidate->isDirect() => $shipDateService->getShipDate(
                    Carrier::query()->where('name', $candidate->carrier)->first(),
                    $locationId,
                ),
                $candidate->offAmazon => $shipDateService->getShipDate(
                    Carrier::query()->where('name', Carrier::AMAZON_SHIPPING)->first(),
                    $locationId,
                ),
                $candidate->isChannel() && $candidate->dataSourceType === ShopifySource::class => $shipDateService->getShipDate(
                    DataSource::find($candidate->postageDataSourceId)?->shipDateCarrier(),
                    $locationId,
                ),
                default => null,
            };
        }

        return $shipDates;
    }

    /**
     * Log every surviving rate and put an offer behind each one.
     *
     * The one loop no adapter can bypass and a new adapter cannot forget,
     * placed after the packaging filter so a rate never offered never holds
     * an identifier. Runs on every quoting path — the Ship page, batch ship,
     * auto-ship — because the purchase path is shared and restores from the
     * offer whenever a rate carries one; the rows the unattended paths leave
     * behind are unconsumed and age out with the rest.
     *
     * A direct-carrier rate becomes a {@see ShippingOffer} with
     * `postage_source = CarrierAccount`, the account the adapter quoted on,
     * and no purchase context: the account still buys, but the price, service
     * and the metadata the adapter reads at purchase are now the server's
     * copy rather than the browser's. Its window is the end of the quoted
     * ship day in the location's timezone — nothing about a direct rate moves
     * intra-day — and it is bound to the rate request it answers and to the
     * quoting account's billing identity, so an edit to either retires it. A
     * rate that already carries an offer — Amazon issues its own from inside
     * `getRates()`, with the purchase tokens only it holds — is left as it
     * is, and only pointed at its quote row and stamped with the same quote
     * fingerprint — computed here, from the package-level request, because
     * the request an adapter holds has been narrowed to the codes that
     * carrier can express and would not digest the same.
     *
     * The quote log and the offers are written together so they can point at
     * each other: `markSelected()` marks by that pointer. A quote log that
     * fails to write is a warning, as before, and the offers are issued
     * without a pointer rather than not at all — the log is analytics, the
     * offer is what the purchase needs.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @param  array<int, string>  $rateTaskKeys  The key of the task that quoted each rate, by position
     * @param  array<string, CarbonImmutable|null>  $shipDates  The date each task was quoted for, by task key
     * @param  string  $quoteFingerprint  {@see RateRequest::fingerprint()} of the request every rate here answers
     * @return Collection<int, RateResponse>
     */
    private function offer(Package $package, Collection $rates, array $rateTaskKeys, array $shipDates, string $quoteFingerprint): Collection
    {
        $rates = $rates->values();

        // One read per account quoted, not per rate: several rates share one.
        $accountFingerprints = CarrierAccount::query()
            ->whereIn('id', $rates->pluck('carrierAccountId')->filter()->unique())
            ->get()
            ->mapWithKeys(fn (CarrierAccount $account): array => [$account->id => $account->fingerprint()]);

        try {
            $quoteIds = app(RateQuoteLogger::class)->logRates($package->id, $rates);
        } catch (\Exception $e) {
            logger()->warning('Failed to log rate quotes', [
                'package_id' => $package->id,
                'error' => $e->getMessage(),
            ]);

            $quoteIds = [];
        }

        $offerStore = app(OfferStore::class);

        return $rates->map(function (RateResponse $rate, int $index) use ($package, $quoteIds, $offerStore, $rateTaskKeys, $shipDates, $quoteFingerprint, $accountFingerprints): RateResponse {
            $quoteId = $quoteIds[$index] ?? null;

            if ($rate->offerId !== null) {
                ShippingOffer::query()
                    ->where('public_id', $rate->offerId)
                    ->whereNull('rate_quote_id')
                    ->update(array_filter([
                        'rate_quote_id' => $quoteId,
                        'quote_fingerprint' => $quoteFingerprint,
                    ]));

                return $rate;
            }

            return $this->issueDirectOffer(
                $offerStore,
                $package,
                $rate,
                $shipDates[$rateTaskKeys[$index]],
                $quoteFingerprint,
                $accountFingerprints->get($rate->carrierAccountId),
                $quoteId,
            );
        });
    }

    /**
     * Issue the direct-carrier offer for one rate and return the rate naming it.
     *
     * `postage_source = CarrierAccount`, the account the adapter quoted on, and
     * no purchase context. Its window ends with the ship day it was quoted for,
     * stored as the start of the next day: the column keeps whole seconds, so
     * an `endOfDay()` of 23:59:59.999999 would be stored as 23:59:59 and an
     * offer quoted in the day's last second would be issued already expired.
     */
    private function issueDirectOffer(
        OfferStore $offerStore,
        Package $package,
        RateResponse $rate,
        ?CarbonImmutable $shipDate,
        ?string $quoteFingerprint,
        ?string $carrierAccountFingerprint,
        ?int $quoteId = null,
    ): RateResponse {
        $offer = $offerStore->issue($package, new OfferDraft(
            carrier: $rate->carrier,
            postageSource: PostageSource::CarrierAccount,
            carrierAccountId: $rate->carrierAccountId,
            carrierId: $rate->carrierId,
            carrierServiceId: $rate->carrierServiceId,
            serviceCode: $rate->serviceCode,
            serviceName: $rate->serviceName,
            price: $rate->priceUnknown ? null : $rate->price,
            currency: 'USD',
            // The packaging requirement travels with the metadata so the
            // purchase-time check classifies what the server quoted.
            rateMetadata: $rate->packagingRequirement->intoRateMetadata($rate->metadata),
            expiresAt: $shipDate?->addDay()->startOfDay(),
            rateQuoteId: $quoteId,
            quoteFingerprint: $quoteFingerprint,
            carrierAccountFingerprint: $carrierAccountFingerprint,
        ));

        return $rate->withOfferId($offer->public_id);
    }

    /**
     * The blind-purchase offers this package is eligible for, asking nobody for
     * a rate.
     *
     * The purchase path's answer to "was this ever offered?". Everything that
     * decides eligibility runs again — the shipping method's services, the
     * destination, special-service capability, and each source's own gates
     * (whether the connection sells postage, a fulfillment order to buy against, a cataloged
     * selection) — while `fetchRatesConcurrently()` and its carrier calls are
     * skipped, because no rate is wanted and no money may be spent finding one.
     *
     * Sharing `buildRatingTasks()` with quoting is the point: an offer is
     * eligible here exactly when it would have been advertised there, rather
     * than under a second copy of the rules that can drift from the first.
     *
     * @return Collection<int, BlindPurchaseOffer>
     *
     * @throws NoActiveCarrierServicesException
     */
    public function blindPurchaseOffersFor(Package $package, ?ShippingRulePlan $plan = null): Collection
    {
        $this->configuredSources = [];
        $this->packagingIneligibleSourceKeys = [];
        $this->ratedPackageId = null;
        $this->ratedShippingMethodId = null;

        if ($plan === null && $package->shipment !== null) {
            $plan = app(RuleEvaluator::class)->planFor($package->shipment, $package);
        }

        $destination = AddressData::fromShipment($package->shipment);
        $rateRequest = RateRequest::fromPackage($package, $destination, $plan);
        $registry = app(CarrierRegistry::class);
        $tasks = $this->buildRatingTasks($package, $rateRequest, $destination, $plan);
        $shipDates = $this->shipDatesFor($tasks, $rateRequest->locationId);

        foreach ($tasks as $task) {
            $source = $registry->blindPurchaseSourceFor($task['source']);

            if (! $source || ! $source->isConfigured()) {
                continue;
            }

            $this->blindPurchaseOffers = $this->blindPurchaseOffers->merge($source->blindPurchaseOffers(
                $rateRequest
                    ->withShipDate($shipDates[$task['key']])
                    ->withSpecialServiceCodes($task['specialServiceCodes'], $task['requiredSpecialServiceCodes']),
                $task['serviceCodes'],
            ));
        }

        return $this->blindPurchaseOffers;
    }

    /**
     * The sole blind purchase automation may infer from a ShippingMethod.
     *
     * This is based on the configured sources that can sell one of the
     * method's services for this package, not on which rate calls happened to
     * return an answer. A configured direct seller therefore prevents Shopify
     * becoming a fallback during an outage, while a direct account whose
     * integration sells none of the method's services is no seller at all
     * (ADR-0006 decision 3). A shipping rule can make a more specific choice
     * separately.
     *
     * @param  (Closure(BlindPurchaseOffer): bool)|null  $excludes  Whether a shipping rule excludes the offer
     *
     * @throws \LogicException when no completed rate snapshot exists for this package
     */
    public function soleBlindPurchaseOfferForAutomation(int $packageId, ?Closure $excludes = null): ?BlindPurchaseOffer
    {
        if ($this->ratedPackageId !== $packageId) {
            throw new \LogicException('soleBlindPurchaseOfferForAutomation() must follow getShippingRates() for the same package.');
        }

        $registry = app(CarrierRegistry::class);

        $eligibleSources = array_values(array_diff_key(
            $this->configuredSources,
            array_flip($this->packagingIneligibleSourceKeys),
        ));

        if ($this->ratedShippingMethodId === null || count($eligibleSources) !== 1) {
            return null;
        }

        $source = $registry->blindPurchaseSourceFor($eligibleSources[0]);

        if (! $source) {
            return null;
        }

        $offers = $this->getBlindPurchaseOffers($excludes);

        return $offers->count() === 1 ? $offers->first() : null;
    }

    /**
     * Which sources may be asked for this package, and with what.
     *
     * Source-first (ADR-0006 decision 4): the package's postage sources are
     * resolved once, then each is given the method's services it can sell and
     * the special services it can apply. A source that can sell none of them
     * gets no task.
     *
     * Resets the exclusions and offers recorded from any earlier call, so a
     * caller reads the reasons belonging to the tasks it just built.
     *
     * A shipment with no shipping method gets no tasks, so no rates and no
     * Offers: nothing is bought for it until one is chosen
     * (`carrier-catalog-reset/16`).
     *
     * @return array<int, RatingTask>
     *
     * @throws NoActiveCarrierServicesException
     */
    private function buildRatingTasks(
        Package $package,
        RateRequest $rateRequest,
        AddressData $destination,
        ?ShippingRulePlan $plan = null,
    ): array {
        $package->loadMissing('shipment.shippingMethod.postageSources');
        $shipment = $package->shipment;
        $shippingMethod = $shipment->shippingMethod;

        ['required' => $requiredCodes, 'default' => $defaultCodes] = app(SpecialServiceResolver::class)->resolveByModeForPackage($package, $plan);

        $this->exclusions = [];
        $this->blindPurchaseOffers = collect();

        if ($shippingMethod === null) {
            logger()->debug('ShippingRateService: No shipping method assigned, nothing is rated', [
                'package_id' => $package->id,
            ]);

            return [];
        }

        $scopeMap = $this->loadServiceScopes([...$requiredCodes, ...$defaultCodes]);
        $serviceNames = SpecialService::whereIn('code', [...$requiredCodes, ...$defaultCodes])
            ->pluck('name', 'code');

        $defaultServiceIds = $this->methodDefaultServiceIds($shippingMethod);
        $methodServices = $this->getActiveCarrierServices($shippingMethod, $destination, $plan, $defaultServiceIds);

        // A method may list nothing when Shopify may choose for itself, or
        // when it asks Amazon Buy Shipping, whose services are discovered
        // per quote.
        if ($methodServices->isEmpty()
            && ! $shippingMethod->allowsUnlistedServices(PostageSourceKind::Shopify)
            && ! $shippingMethod->allowsSource(PostageSourceKind::Amazon)) {
            throw new NoActiveCarrierServicesException($shippingMethod->name);
        }

        logger()->debug('ShippingRateService: Getting rates', [
            'package_id' => $package->id,
            'shipping_method' => $shippingMethod->name,
            'active_carrier_services_count' => $methodServices->count(),
            'carrier_services' => $methodServices->pluck('service_code', 'name')->toArray(),
        ]);

        $sources = app(PostageSourceResolver::class)->resolve($package, $shippingMethod, $plan);
        $origin = $package->location ? AddressData::fromLocation($package->location) : null;
        $tasks = [];

        foreach ($this->assignServices($sources, $shippingMethod, $methodServices, $defaultServiceIds, $plan) as $assignment) {
            $task = $this->buildTask(
                $assignment['candidate'],
                $assignment['source'],
                $assignment['services'],
                $assignment['serviceCodes'],
                $requiredCodes,
                $defaultCodes,
                $scopeMap,
                $serviceNames,
                $rateRequest,
            );

            if ($task && ($tooLong = $this->addressFieldTooLong($assignment['source'], $origin, $destination)) !== null) {
                $this->exclude($task, $tooLong->message());

                continue;
            }

            if ($task) {
                $tasks[] = $task;
            }
        }

        return $tasks;
    }

    /**
     * An address field longer than the carrier takes. The carrier is left
     * out with the reason rather than quoted for a label it would refuse, or
     * that would carry a cut address (`release-polish/44`). The purchase
     * checks again, for an offer quoted before the address changed.
     */
    private function addressFieldTooLong(string $sourceName, ?AddressData $origin, AddressData $destination): ?AddressFieldTooLong
    {
        $registry = app(CarrierRegistry::class);
        $adapter = $registry->has($sourceName) ? $registry->get($sourceName) : null;

        if (! $adapter instanceof LimitsAddressFieldLengths || $origin === null) {
            return null;
        }

        return $adapter->addressFieldTooLong($origin, $destination);
    }

    /**
     * The services each resolved source can sell (ADR-0006 decision 3).
     *
     * - A direct account sells its carrier's services that its integration
     *   supports ({@see DeclaresSellableServices}), when the method's policy
     *   allows direct at all ({@see PostageSourceResolver}).
     * - Shopify sells the method's services it has a mapping for, and `auto`
     *   when the method allows its own choice ({@see assignShopify()}).
     * - Amazon Buy Shipping, for Amazon's own orders, is asked when the method
     *   has its `amazon` row ({@see assignAmazonBuyShipping()}).
     * - Amazon Shipping sold to other channels sells the method's Amazon
     *   Shipping services, like a direct carrier, through the scoped
     *   connection (`carrier-catalog-reset/15`).
     *
     * A source that sells none of the method's services is left out. The
     * method's services are already narrowed to those that reach the
     * destination ({@see getActiveCarrierServices()}).
     *
     * @param  Collection<int, CarrierService>  $methodServices
     * @param  list<int>  $defaultServiceIds
     * @return array<int, ServiceAssignment>
     */
    private function assignServices(
        PostageSourceResolution $sources,
        ShippingMethod $shippingMethod,
        Collection $methodServices,
        array $defaultServiceIds = [],
        ?ShippingRulePlan $plan = null,
    ): array {
        $registry = app(CarrierRegistry::class);
        $assignments = [];

        $servicesForKind = function (PostageSourceKind $kind) use ($methodServices, $defaultServiceIds, $plan): Collection {
            if ($plan === null || $plan->extraCarrierServiceIds === []) {
                return $methodServices;
            }

            return $methodServices
                ->filter(fn (CarrierService $service): bool => in_array($service->id, $defaultServiceIds, true)
                    || $plan->introducesServiceFor($kind, $service->id))
                ->values();
        };

        foreach ($sources->candidates as $candidate) {
            $sourceName = $this->registryNameFor($candidate);

            if ($sourceName === null || ! $registry->has($sourceName)) {
                continue;
            }

            if ($candidate->isChannel() && $candidate->dataSourceType === ShopifySource::class) {
                $assignment = $this->assignShopify($candidate, $sourceName, $shippingMethod, $servicesForKind(PostageSourceKind::Shopify));

                if ($assignment !== null) {
                    $assignments[] = $assignment;
                }

                continue;
            }

            if ($candidate->isChannel() && $candidate->dataSourceType === AmazonSource::class) {
                $assignment = $this->assignAmazonBuyShipping($candidate, $sourceName, $shippingMethod);

                if ($assignment !== null) {
                    $assignments[] = $assignment;
                }

                continue;
            }

            $services = $servicesForKind(PostageSourceKind::Direct)
                ->filter(fn (CarrierService $service): bool => $service->carrier?->name === $sourceName);

            $adapter = $candidate->isDirect() ? $registry->directAdapterFor($sourceName) : null;

            if ($adapter instanceof DeclaresSellableServices) {
                $services = $services->filter(fn (CarrierService $service): bool => $adapter->sellsService($service->service_code));
            }

            if ($services->isEmpty()) {
                continue;
            }

            $assignments[] = [
                'candidate' => $candidate,
                'source' => $sourceName,
                'services' => $services->values(),
                'serviceCodes' => null,
            ];
        }

        return $assignments;
    }

    /**
     * What Shopify is asked for on this method, or null when it is asked
     * nothing (`carrier-catalog-reset/09`).
     *
     * Only with the method's `shopify` policy row. Each listed service with a
     * Shopify mapping is asked for by that mapping's outward code, and `auto`
     * is added when the row allows Shopify's own choice.
     *
     * @param  Collection<int, CarrierService>  $methodServices
     * @return ServiceAssignment|null
     */
    private function assignShopify(PostageSourceCandidate $candidate, string $sourceName, ShippingMethod $shippingMethod, Collection $methodServices): ?array
    {
        if (! $shippingMethod->allowsSource(PostageSourceKind::Shopify)) {
            return null;
        }

        $mappings = SourceServiceMapping::forServices(PostageSourceKind::Shopify, $methodServices->pluck('id'));
        $services = $methodServices
            ->filter(fn (CarrierService $service): bool => $mappings->has($service->id))
            ->values();

        $serviceCodes = $services
            ->map(fn (CarrierService $service): string => ShopifyAdapter::serviceCodeFromMapping($mappings->get($service->id)))
            ->all();

        if ($shippingMethod->allowsUnlistedServices(PostageSourceKind::Shopify)) {
            $serviceCodes[] = ShopifyAdapter::AUTO_SERVICE_CODE;
        }

        if ($serviceCodes === []) {
            return null;
        }

        return [
            'candidate' => $candidate,
            'source' => $sourceName,
            'services' => $services,
            'serviceCodes' => $serviceCodes,
        ];
    }

    /**
     * What Amazon Buy Shipping is asked for on this method, or null when it is
     * not asked (`carrier-catalog-reset/12`).
     *
     * Only with the method's `amazon` policy row. It is handed no services:
     * `getRates` takes no service filter, and what Amazon offers is discovered
     * per quote.
     *
     * @return ServiceAssignment|null
     */
    private function assignAmazonBuyShipping(PostageSourceCandidate $candidate, string $sourceName, ShippingMethod $shippingMethod): ?array
    {
        if (! $shippingMethod->allowsSource(PostageSourceKind::Amazon)) {
            return null;
        }

        return [
            'candidate' => $candidate,
            'source' => $sourceName,
            'services' => collect(),
            'serviceCodes' => [],
        ];
    }

    /**
     * The name a resolved source's adapter is registered under.
     *
     * A direct carrier's fixed name is the registry's key (ADR-0006 decision
     * 1, as amended). Shopify and Amazon Buy Shipping are registered under
     * names no carrier row carries (`carrier-catalog-reset/09` and `12`). An
     * Amazon connection scoped to
     * sell Amazon Shipping to other channels is that carrier's adapter
     * (`carrier-catalog-reset/15`).
     */
    private function registryNameFor(PostageSourceCandidate $candidate): ?string
    {
        if ($candidate->isDirect()) {
            return $candidate->carrier;
        }

        if ($candidate->offAmazon) {
            return Carrier::AMAZON_SHIPPING;
        }

        return match ($candidate->dataSourceType) {
            ShopifySource::class => ShopifyAdapter::CARRIER_NAME,
            AmazonSource::class => AmazonBuyShippingAdapter::SOURCE_NAME,
            default => null,
        };
    }

    /**
     * Fetch rates from every task concurrently using a shared Guzzle sender.
     *
     * Each direct task is rated on the account its source resolved, handed
     * over on the request rather than stored on the adapter: the registry
     * shares one adapter instance between tasks.
     *
     * @param  array<int, RatingTask>  $tasks
     * @param  array<string, CarbonImmutable|null>  $shipDates  The date to quote each task for, by task key; null where the source takes none
     * @return array<string, Collection<int, RateResponse>> Rates by the key of the task that quoted them, in the order they arrived
     */
    private function fetchRatesConcurrently(array $tasks, RateRequest $rateRequest, array $shipDates): array
    {
        $ratesByTask = [];
        $preparedRequests = [];
        $taskMeta = [];

        $registry = app(CarrierRegistry::class);

        // Phase 1: Prepare all requests (authenticate connectors, build request bodies)
        foreach ($tasks as $task) {
            $key = $task['key'];
            $sourceName = $task['source'];
            $serviceCodes = $task['serviceCodes'];

            try {
                if (! $registry->has($sourceName)) {
                    logger()->warning("ShippingRateService: Unknown carrier {$sourceName}");

                    continue;
                }

                $adapter = $registry->get($sourceName);

                if (! $adapter->isConfigured()) {
                    logger()->warning("ShippingRateService: {$sourceName} is not configured");

                    continue;
                }

                $this->configuredSources[$key] = $sourceName;

                $taskRateRequest = $rateRequest
                    ->withShipDate($shipDates[$key])
                    ->withSpecialServiceCodes($task['specialServiceCodes'], $task['requiredSpecialServiceCodes'])
                    ->withCarrierAccount($task['carrierAccount']);

                if ($adapter instanceof AsyncRateQuoting) {
                    $prepared = $adapter->prepareRateRequest($taskRateRequest, $serviceCodes);

                    if ($prepared) {
                        $preparedRequests[$key] = $prepared;
                        $taskMeta[$key] = ['task' => $task, 'adapter' => $adapter, 'serviceCodes' => $serviceCodes, 'rateRequest' => $taskRateRequest];

                        continue;
                    }
                }

                // A source with no rate API at all advertises a purchase rather
                // than quoting one. Collected separately: it has no price, so
                // there is nothing to compare it with and nowhere in this
                // collection it could honestly sit.
                if ($adapter instanceof BlindPurchaseSource) {
                    $this->blindPurchaseOffers = $this->blindPurchaseOffers->merge(
                        $adapter->blindPurchaseOffers($taskRateRequest, $serviceCodes)
                    );

                    continue;
                }

                // Nothing to send: mock rates, or an adapter that declined to
                // prepare one. Ask it synchronously instead. Only sources that
                // got this far can reach the parse phase below, which is why the
                // two halves of AsyncRateQuoting travel together.
                if ($adapter instanceof CarrierAdapterInterface) {
                    $rates = $adapter->getRates($taskRateRequest, $serviceCodes);
                    $this->recordPackagingEligibility($key, $rates, $taskRateRequest);
                    $ratesByTask[$key] = $rates;
                }
            } catch (CarrierUnavailableException $e) {
                $this->recordUnavailable($task, $e);
            } catch (InvalidPackageDimensionsException $e) {
                $this->exclude($task, $task['label'].' requires valid package dimensions before rates can be requested.');

                logger()->warning("ShippingRateService: {$sourceName} cannot rate an unmeasured package", [
                    'carrier' => $sourceName,
                    'error' => $e->getMessage(),
                ]);
            } catch (CarrierRateFetchException $e) {
                $this->recordRateFetchFailure($task, $e);
            } catch (\Exception $e) {
                logger()->error("ShippingRateService: {$sourceName} prepare error", [
                    'carrier' => $sourceName,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Fall back to synchronous sends when only one source needs an API call (no
        // concurrency overhead needed) or when any request has a fake/mock response set
        // (Saloon faking bypasses the sender, so the shared GuzzleSender can't handle it).
        $hasFakeResponses = collect($preparedRequests)->contains(
            fn (PreparedRateRequest $p): bool => $p->pendingRequest->hasFakeResponse()
        );

        if (count($preparedRequests) <= 1 || $hasFakeResponses) {
            foreach (array_keys($preparedRequests) as $key) {
                $meta = $taskMeta[$key];
                $sourceName = $meta['task']['source'];

                try {
                    $rates = $meta['adapter']->getRates($meta['rateRequest'], $meta['serviceCodes']);
                    $this->recordPackagingEligibility($key, $rates, $meta['rateRequest']);
                    $ratesByTask[$key] = $rates;
                } catch (CarrierUnavailableException $e) {
                    $this->recordUnavailable($meta['task'], $e);
                } catch (CarrierRateFetchException $e) {
                    $this->recordRateFetchFailure($meta['task'], $e);
                }
            }

            return $ratesByTask;
        }

        // Phase 2: Send all requests concurrently through a shared Guzzle sender.
        // Resolved from the container, like every other collaborator here, so a
        // test can drive the concurrent path — the fake-response check above
        // routes anything Saloon has faked down the synchronous branch instead.
        $sharedSender = app(GuzzleSender::class);
        $promises = [];

        foreach ($preparedRequests as $key => $prepared) {
            logger()->debug("ShippingRateService: Sending async rate request to {$taskMeta[$key]['task']['source']}");
            $promises[$key] = $sharedSender->sendAsync($prepared->pendingRequest);
        }

        $results = PromiseUtils::settle($promises)->wait();

        // Phase 3: Parse responses
        foreach ($results as $key => $result) {
            $meta = $taskMeta[$key];
            $sourceName = $meta['task']['source'];

            // Saloon rejects an async send that came back 4xx or 5xx, but the
            // reply is still the carrier's answer: parse it as a synchronous
            // getRates() would, so its reason reaches the packer.
            $response = match (true) {
                $result['state'] === 'fulfilled' => $result['value'],
                $result['reason'] instanceof RequestException => $result['reason']->getResponse(),
                default => null,
            };

            if ($response instanceof Response) {
                try {
                    $rates = $meta['adapter']->parseRateResponse(
                        $response,
                        $meta['rateRequest'],
                        $meta['serviceCodes'],
                    );

                    logger()->debug("ShippingRateService: Got {$sourceName} rates", [
                        'rates_count' => $rates->count(),
                    ]);

                    $this->recordPackagingEligibility($key, $rates, $meta['rateRequest']);
                    $ratesByTask[$key] = $rates;
                } catch (CarrierUnavailableException $e) {
                    $this->recordUnavailable($meta['task'], $e);
                } catch (CarrierRateFetchException $e) {
                    $this->recordRateFetchFailure($meta['task'], $e);
                } catch (\Exception $e) {
                    logger()->error("ShippingRateService: {$sourceName} parse error", [
                        'carrier' => $sourceName,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                logger()->error("ShippingRateService: {$sourceName} request failed", [
                    'error' => $result['reason']?->getMessage() ?? 'Unknown error',
                ]);
            }
        }

        return $ratesByTask;
    }

    /**
     * A source that answered, or could not be asked, because of how it is set
     * up — an Amazon connection not signed up for Amazon Shipping, say. That
     * is not a failed request: it has no offers, and the packer is told why
     * beside the rates rather than left to wonder where they went.
     *
     * @param  array{key: string, source: string, label: string}  $task
     */
    private function recordUnavailable(array $task, CarrierUnavailableException $e): void
    {
        $this->exclude($task, $e->getMessage());

        logger()->warning("ShippingRateService: {$task['source']} is unavailable", [
            'carrier' => $task['source'],
            'reason' => $e->getMessage(),
        ]);
    }

    /**
     * A source whose rate request failed. The packer is told why beside the
     * rates, in the carrier's words when the adapter could read them, rather
     * than the source silently going missing.
     *
     * @param  array{key: string, source: string, label: string}  $task
     */
    private function recordRateFetchFailure(array $task, CarrierRateFetchException $e): void
    {
        $this->exclude($task, $e->getMessage());

        $loggedException = $e->getPrevious() ?? $e;

        logger()->error("ShippingRateService: {$task['source']} rate fetch failed", [
            'carrier' => $task['source'],
            'exception' => $loggedException::class,
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * Record why a source was not asked, or answered nothing, keyed by its
     * source instance.
     *
     * @param  array{key: string, source: string, label: string}  $task
     */
    private function exclude(array $task, string $reason): void
    {
        $this->exclusions[$task['key']] = [
            'carrier' => $task['label'],
            'source' => $task['source'],
            'reason' => $reason,
        ];
    }

    /**
     * A successful non-empty response proves a seller is ineligible when every
     * returned rate conflicts with the Package's packaging. Empty responses and
     * failures remain conservatively eligible so Shopify cannot become an
     * outage fallback.
     *
     * A rate dropped for contents the Package lacks does not count against its
     * seller here. Were a direct USPS account that quoted only Media Mail read
     * as ineligible, Shopify could become the sole choice and be bought blind
     * for the same Media Mail the drop just refused.
     *
     * @param  Collection<int, RateResponse>  $rates
     */
    private function recordPackagingEligibility(string $taskKey, Collection $rates, RateRequest $rateRequest): void
    {
        if ($rates->isEmpty()) {
            return;
        }

        $carrierPackaging = $rateRequest->packages[0]->carrierPackaging ?? null;

        if (PackagingFilter::keepCompatible($rates, $carrierPackaging)->isEmpty()) {
            $this->packagingIneligibleSourceKeys[] = $taskKey;
        }
    }

    /**
     * Build the rate task for one source, applying capability and carrier-service
     * scope checks. Hard-required codes (shipping-method required mode + product
     * compliance) drop carrier services that aren't scoped for them and exclude
     * the source entirely when nothing survives (or the source prohibits /
     * hasn't implemented the code). Default-mode codes never drop a carrier
     * service — the code is stripped from the source's request instead.
     *
     * Catalog scoping applies to direct sources only (ADR-0006 decision 10):
     * it records what our own integrations can request. Shopify cannot
     * guarantee a special service at all, and Amazon's offers are judged one
     * by one on the value-added services each returns (ADR-0002 decision 8).
     * Capability and declared-value checks apply to every source.
     *
     * Returns null (recording the reason in $this->exclusions) when the source
     * is excluded.
     *
     * @param  Collection<int, CarrierService>  $services  The method's services this source sells; empty for Amazon Buy Shipping, whose services are discovered per quote
     * @param  array<int, string>|null  $serviceCodes  What to ask the source for, when that is not the services' own codes
     * @param  array<int, string>  $requiredCodes
     * @param  array<int, string>  $defaultCodes
     * @param  array<string, array<int, array<int, array<int, string>|null>>>  $scopeMap
     * @param  Collection<string, string>  $serviceNames
     * @return RatingTask|null
     */
    private function buildTask(
        PostageSourceCandidate $candidate,
        string $sourceName,
        Collection $services,
        ?array $serviceCodes,
        array $requiredCodes,
        array $defaultCodes,
        array $scopeMap,
        Collection $serviceNames,
        RateRequest $rateRequest,
    ): ?array {
        $destinationCountry = $rateRequest->destinationCountry;
        $registry = app(CarrierRegistry::class);
        $specialServiceCodes = [];
        $requiredSpecialServiceCodes = [];
        $scoped = $candidate->isDirect();
        $label = $sourceName === ShopifyAdapter::CARRIER_NAME
            ? ShopifyAdapter::SOURCE_LABEL
            : Carrier::labelForName($sourceName);
        $task = ['key' => $candidate->key(), 'source' => $sourceName, 'label' => $label];

        // Shopify has no sandbox, so in Demo a blind purchase on a live store
        // would be a real label charged to the merchant (`live-store-demo/02`).
        // Said beside the rates rather than left to go missing, and checked
        // here so the purchase, which re-derives its offer from these tasks,
        // refuses it too.
        if ($candidate->isChannel()
            && $candidate->dataSource?->isShopify()
            && ! app(StoreWriteGuard::class)->allowsWritesTo($candidate->dataSource)) {
            $this->exclude($task, ShopifyAdapter::DEMO_LIVE_STORE_MESSAGE);

            return null;
        }

        $adapter = $registry->has($sourceName) ? $registry->get($sourceName) : null;

        foreach ($requiredCodes as $code) {
            $capability = $adapter?->offerCapability($code);

            if ($capability !== null && $capability !== ServiceCapability::Supported) {
                // Prohibited, Unguaranteed and NotImplemented all exclude: a
                // hard-required service the offer can't actually apply must not
                // be skipped.
                $this->exclude($task, $this->requiredServiceExclusion(
                    $capability,
                    $label,
                    $serviceNames->get($code, $code),
                ));

                return null;
            }

            if ($capReason = $this->declaredValueCapViolation($code, $adapter, $rateRequest, $label)) {
                $this->exclude($task, $capReason);

                return null;
            }

            $carrierScopes = $scoped ? $this->scopesForCarrier($scopeMap, $code, $services) : null;

            if ($carrierScopes !== null) {
                $services = $services->filter(
                    fn (CarrierService $service): bool => $this->scopeAllows($carrierScopes, $service->id, $destinationCountry)
                );

                if ($services->isEmpty()) {
                    $this->exclude($task, $label.' has no services that support '.$serviceNames->get($code, $code).' for this destination.');

                    return null;
                }
            }

            $specialServiceCodes[] = $code;
            $requiredSpecialServiceCodes[] = $code;
        }

        foreach ($defaultCodes as $code) {
            if ($adapter) {
                $capability = $adapter->offerCapability($code);

                if ($capability === ServiceCapability::Prohibited) {
                    $this->exclude($task, $label.' does not support '.$serviceNames->get($code, $code).'.');

                    return null;
                }

                // A preference this offer cannot express is dropped, not fatal —
                // the same treatment as a code we have not wired up.
                if ($capability === ServiceCapability::NotImplemented || $capability === ServiceCapability::Unguaranteed) {
                    continue;
                }
            }

            if ($capReason = $this->declaredValueCapViolation($code, $adapter, $rateRequest, $label)) {
                // Stripping a default declared value silently would under-insure
                // the package — exclude the source visibly instead.
                $this->exclude($task, $capReason);

                return null;
            }

            $carrierScopes = $scoped ? $this->scopesForCarrier($scopeMap, $code, $services) : null;

            if ($carrierScopes !== null && $services->doesntContain(
                fn (CarrierService $service): bool => $this->scopeAllows($carrierScopes, $service->id, $destinationCountry)
            )) {
                logger()->debug("ShippingRateService: {$sourceName} has no services scoped for default service {$code}, requesting rates without it");

                continue;
            }

            $specialServiceCodes[] = $code;
        }

        // A direct carrier takes one signature on the wire, so a preferred
        // adult signature that survived replaces the required plain one it
        // implies. A channel source keeps both and buys the strongest each
        // offer has.
        if ($candidate->isDirect()) {
            $specialServiceCodes = SpecialServiceResolver::normalizeCodes(collect($specialServiceCodes))->values()->all();
            $requiredSpecialServiceCodes = array_values(array_intersect($requiredSpecialServiceCodes, $specialServiceCodes));
        }

        return [
            ...$task,
            'candidate' => $candidate,
            'carrierAccount' => $candidate->carrierAccount,
            // Scoping narrows only a direct source's services, and only a
            // direct source is asked by its services' own codes.
            'serviceCodes' => $serviceCodes ?? $services->pluck('service_code')->values()->all(),
            'specialServiceCodes' => $specialServiceCodes,
            // A source that filters its own offers by what each can add needs
            // to know which codes are requirements and which are preferences.
            'requiredSpecialServiceCodes' => $requiredSpecialServiceCodes,
        ];
    }

    /**
     * Why a hard-required special service dropped this offer.
     *
     * Unguaranteed reads differently on purpose: the carrier behind a Shopify
     * offer may well support the service, and telling an operator that "Shopify
     * does not support Signature Required" would send them looking for a
     * carrier setting to change. The problem is that nobody has picked the
     * carrier yet.
     */
    private function requiredServiceExclusion(ServiceCapability $capability, string $sourceLabel, string $serviceName): string
    {
        return $capability === ServiceCapability::Unguaranteed
            ? $sourceLabel.' cannot guarantee '.$serviceName.' — it picks the carrier and service after the label is bought.'
            : $sourceLabel.' does not support '.$serviceName.'.';
    }

    /**
     * Exclusion reason when the package's declared value exceeds the source's
     * cap, or null when the code isn't declared_value / no cap applies.
     */
    private function declaredValueCapViolation(
        string $code,
        ?PostageOfferSource $adapter,
        RateRequest $rateRequest,
        string $sourceLabel,
    ): ?string {
        if ($code !== 'declared_value' || ! $adapter) {
            return null;
        }

        $cap = $adapter->offerDeclaredValueCap();
        $amount = $rateRequest->specialServiceConfig('declared_value')['amount'] ?? null;

        if ($cap === null || $amount === null || $amount <= $cap) {
            return null;
        }

        return sprintf(
            '%s cannot declare a value of $%s — its maximum is $%s.',
            $sourceLabel,
            number_format((float) $amount, 2),
            number_format($cap, 0),
        );
    }

    /**
     * Carrier-service scope rows for one code, limited to this carrier.
     * Returns null when the code has no rows for any of this carrier's services —
     * the code is unscoped for this carrier and only the carrier-wide capability
     * check applies. Also null when there is no carrier-service list to filter.
     *
     * @param  array<string, array<int, array<int, array<int, string>|null>>>  $scopeMap
     * @param  Collection<int, CarrierService>  $services
     * @return array<int, array<int, string>|null>|null carrier_service_id => restricted_countries
     */
    private function scopesForCarrier(array $scopeMap, string $code, Collection $services): ?array
    {
        if ($services->isEmpty() || ! isset($scopeMap[$code])) {
            return null;
        }

        $carrierId = $services->first()->carrier_id;

        return $scopeMap[$code][$carrierId] ?? null;
    }

    /**
     * @param  array<int, array<int, string>|null>  $carrierScopes  carrier_service_id => restricted_countries
     */
    private function scopeAllows(array $carrierScopes, int $carrierServiceId, string $destinationCountry): bool
    {
        if (! array_key_exists($carrierServiceId, $carrierScopes)) {
            return false;
        }

        $restrictedCountries = $carrierScopes[$carrierServiceId];

        return empty($restrictedCountries) || in_array($destinationCountry, $restrictedCountries, true);
    }

    /**
     * Load carrier_service_special_service rows for the given codes into a
     * lookup of code => carrier_id => carrier_service_id => restricted_countries.
     *
     * @param  array<int, string>  $codes
     * @return array<string, array<int, array<int, array<int, string>|null>>>
     */
    private function loadServiceScopes(array $codes): array
    {
        if (empty($codes)) {
            return [];
        }

        $codesByServiceId = SpecialService::whereIn('code', $codes)->pluck('code', 'id');

        if ($codesByServiceId->isEmpty()) {
            return [];
        }

        $rows = CarrierServiceSpecialService::whereIn('special_service_id', $codesByServiceId->keys())->get();

        $carrierIdsByServiceId = CarrierService::whereIn('id', $rows->pluck('carrier_service_id'))
            ->pluck('carrier_id', 'id');

        $map = [];

        foreach ($rows as $row) {
            $code = $codesByServiceId[$row->special_service_id];
            $carrierId = (int) $carrierIdsByServiceId[$row->carrier_service_id];

            $map[$code][$carrierId][(int) $row->carrier_service_id] = $row->restricted_countries;
        }

        return $map;
    }

    /**
     * The sources rate shopping would ask for this shipment, before it has a
     * Package: those that resolve for it and can sell one of its method's
     * services at this destination, with a configured adapter behind them.
     *
     * The same resolution and service assignment {@see buildRatingTasks()}
     * uses, and the same `isConfigured()` the task runner checks, so a caller
     * deciding ahead of a purchase what the purchase could buy reads the set
     * the purchase will. `BatchLabelService` asks this before a batch starts,
     * for the report printer skip: an unconfigured carrier, one whose services
     * cannot reach a PO Box or military address, or a channel the shipment did
     * not come from would otherwise count as an option the batch does not
     * actually have.
     *
     * Special-service exclusions are not applied here; they are per-package
     * and resolved once the rate request exists.
     *
     * @return Collection<int, PostageOfferSource>
     */
    public function sellersForShipment(Shipment $shipment, ?int $locationId, AddressData $destination, ?ShippingRulePlan $plan = null): Collection
    {
        $registry = app(CarrierRegistry::class);
        $shippingMethod = $shipment->shippingMethod;

        // The Package the batch is about to prepare, so the shipment resolves
        // exactly as its rating will.
        $package = new Package;
        $package->location_id = $locationId;
        $package->setRelation('shipment', $shipment);

        // Nothing is bought without a method, so there is no seller either.
        if ($shippingMethod === null) {
            return collect();
        }

        $sources = app(PostageSourceResolver::class)->resolve($package, $shippingMethod, $plan);
        $defaultServiceIds = $this->methodDefaultServiceIds($shippingMethod);
        $methodServices = $this->getActiveCarrierServices($shippingMethod, $destination, $plan, $defaultServiceIds);

        return collect($this->assignServices($sources, $shippingMethod, $methodServices, $defaultServiceIds, $plan))
            ->pluck('source')
            ->unique()
            ->map(fn (string $name): PostageOfferSource => $registry->get($name))
            ->filter(fn (PostageOfferSource $seller): bool => $seller->isConfigured())
            ->values();
    }

    /**
     * @return list<int>
     */
    private function methodDefaultServiceIds(ShippingMethod $shippingMethod): array
    {
        return $shippingMethod->carrierServices()
            ->pluck('carrier_services.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Get active carrier services for a shipping method plus any services
     * introduced by matching Service Routing rules in `$plan`.
     * Filters to only include services where both the carrier and the service
     * are active and eligible for the destination (PO Box / military).
     *
     * @param  list<int>|null  $defaultServiceIds
     * @return Collection<int, CarrierService>
     */
    private function getActiveCarrierServices(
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
}
