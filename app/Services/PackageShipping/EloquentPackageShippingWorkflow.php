<?php

namespace App\Services\PackageShipping;

use App\Contracts\CarrierAdapterInterface;
use App\Contracts\LimitsAddressFieldLengths;
use App\Contracts\PackageDraftWorkflow;
use App\Contracts\PackageShippingWorkflow;
use App\Contracts\PostageOfferSource;
use App\Contracts\RecoversUnresolvedPurchase;
use App\Contracts\SendsCustomsTerms;
use App\DataTransferObjects\Customs\CustomsFinding;
use App\DataTransferObjects\Customs\ResolvedCustomsTerms;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingOptions;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\BuyShippingBenefits;
use App\DataTransferObjects\Shipping\ClassifiedRate;
use App\DataTransferObjects\Shipping\DroppedRate;
use App\DataTransferObjects\Shipping\PackageData;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleTrace;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Enums\CustomsTermsOrigin;
use App\Enums\DeliveryEstimate;
use App\Enums\DutiesTerms;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Exceptions\Carriers\CarrierException;
use App\Exceptions\Carriers\ShopifyLabelPurchaseException;
use App\Exceptions\Carriers\UnclassifiablePackagingException;
use App\Exceptions\Carriers\UnreadablePurchaseResponseException;
use App\Exceptions\LabelNotRecoverableException;
use App\Exceptions\MissingDeclaredValueException;
use App\Exceptions\PackageDraftIncompleteException;
use App\Exceptions\ShopifyDeclaredWeightException;
use App\Exceptions\UnconvertibleCustomsValueException;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierAlias;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\ShippingRule;
use App\Models\SpecialService;
use App\Models\User;
use App\Notifications\LabelNotRecorded;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\Customs\CustomsReadiness;
use App\Services\Customs\CustomsTermsSnapshot;
use App\Services\InactiveCatalog;
use App\Services\PostageSources\OfferStore;
use App\Services\PostageSources\PostageSourceDispatcher;
use App\Services\PostageSources\PostageSourceResolver;
use App\Services\RateQuoteLogger;
use App\Services\RateSelector;
use App\Services\RuleEvaluator;
use App\Services\ShippingRateService;
use App\Services\SpecialServiceResolver;
use App\Support\BillableWeight;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Exceptions\Request\ServerException;
use Saloon\Exceptions\Request\Statuses\RequestTimeOutException;

class EloquentPackageShippingWorkflow implements PackageShippingWorkflow
{
    /**
     * What the Ship page says of a USPS rate bought with duties prepaid: USPS
     * charges them to the account on top of the postage shown.
     */
    public const string USPS_DDP_NOTICE = 'Duties prepaid: charged to the account at purchase';

    public function __construct(
        private readonly ShippingRateService $shippingRateService,
        private readonly RuleEvaluator $ruleEvaluator,
        private readonly RateSelector $rateSelector,
        private readonly RateQuoteLogger $rateQuoteLogger,
        private readonly CarrierRegistry $carrierRegistry,
        private readonly OfferStore $offerStore,
        private readonly PostageSourceDispatcher $postageSources,
        private readonly PostageSourceResolver $postageSourceResolver,
        private readonly PackageDraftWorkflow $packageDrafts,
        private readonly UnattendedRateSelector $unattendedRates,
        private readonly CustomsReadiness $customsReadiness,
        private readonly CustomsTermsSnapshot $customsTermsSnapshot,
    ) {}

    public function prepareRates(Package $package): PackageShippingOptions
    {
        $package->loadMissing(['shipment.shippingMethod']);

        $plan = $this->ruleEvaluator->planFor($package->shipment, $package);

        $rates = $this->shippingRateService->getShippingRates($package->id, $plan);

        $exclusions = $this->shippingRateService->getExclusions();

        if ($plan->hasUnreadableRules()) {
            logger()->warning('Showed rates for a package whose shipping rules include one that cannot be checked', [
                'package_id' => $package->id,
                'rules' => array_map(fn (UnreadableRule $rule): array => [
                    'shipping_rule_id' => $rule->ruleId,
                    'condition_type' => $rule->conditionType,
                    'action_type' => $rule->actionType,
                ], $plan->unreadableRules),
            ]);
        }

        // The default highlight is automation's own choice over these same
        // rates, never a second quote. It reads the list; nothing it decides
        // filters it. A shipment with no method is quoted nothing, and
        // automation never decides for one.
        $automation = $package->shipment->shipping_method_id === null
            ? null
            : $this->unattendedRates->selectAmongQuoted($package, $plan, $rates);

        $allBlindPurchaseOffers = $this->shippingRateService->getBlindPurchaseOffers();
        $hiddenOffers = $this->summarizeHiddenOffers($plan, $rates, $allBlindPurchaseOffers);

        if ($plan->shouldFilterRates()) {
            $rates = $rates->reject(fn (RateResponse $rate): bool => $plan->excludes($rate));
        }

        $deadline = $this->shippingRateService->deadlineFor($package);
        $classified = $this->rateSelector->classify($rates, $deadline);
        $inactive = InactiveCatalog::among($rates);
        $selectedRateIndex = $this->selectedRateIndex($classified, $automation?->rate, $inactive);

        $method = $package->shipment->shippingMethod;
        $methodDefaultServiceIds = $method?->activeDefaultCarrierServiceIds() ?? [];

        // Per-rate special service visibility: which requested services will
        // actually be purchased with each rate, which get stripped by
        // carrier-service scoping, and which rule requested them — so
        // behavioral differences between rates are never silent on the Ship page.
        $resolver = app(SpecialServiceResolver::class);
        $specialServiceDetails = $resolver->resolveDetailsForPackage($package, $plan);
        $requestedCodes = $specialServiceDetails['requested'];
        $serviceNames = $requestedCodes === []
            ? collect()
            : SpecialService::whereIn('code', $requestedCodes)->pluck('name', 'code');
        [$packageSpecialServices, $specialServiceRuleByCode] = $this->resolvePackageSpecialServices(
            $plan,
            $specialServiceDetails,
            $serviceNames,
        );

        $labels = [];
        $descriptions = [];
        $options = [];

        // Display only, and only where the label crosses a customs border: who
        // decides the duties terms of a rate PolyBag cannot set them on
        // (ADR-0008 decision 5). Nothing reads it back at purchase.
        $crossesBorder = $this->shippingRateService->getCustomsTerms()?->applies === true;

        foreach ($classified as $key => $classifiedRate) {
            $labels[$key] = $classifiedRate->rate->formLabel();
            $delivery = $classifiedRate->delivery;
            // The price is the page's own column; this is when it arrives.
            $descriptions[$key] = $classifiedRate->rate->deliveryDescription(showDeliveryDate: $delivery !== DeliveryEstimate::Unknown) ?? '';
            $rateArray = $classifiedRate->rate->toArray();

            // Shown as a badge, and only against a due-by date: without one
            // nothing is late, and a missing date is no news.
            if ($deadline !== null && $delivery !== DeliveryEstimate::OnTime) {
                $rateArray['delivery'] = $delivery->value;
            }

            if ($requestedCodes !== []) {
                $appliedCodes = $resolver->resolveForPackageAndRate($package, $classifiedRate->rate, plan: $plan);
                $strippedCodes = array_values(array_diff($requestedCodes, $appliedCodes));
                $toNames = fn (array $codes): array => array_values(
                    array_map(fn (string $code): string => (string) $serviceNames->get($code, $code), $codes)
                );
                $ruleAttribution = [];

                foreach ([...$appliedCodes, ...$strippedCodes] as $code) {
                    if (isset($specialServiceRuleByCode[$code])) {
                        $ruleAttribution[(string) $serviceNames->get($code, $code)] = $specialServiceRuleByCode[$code];
                    }
                }

                $rateArray['specialServices'] = [
                    'applied' => $toNames($appliedCodes),
                    'stripped' => $toNames($strippedCodes),
                    ...($ruleAttribution === [] ? [] : ['ruleAttribution' => $ruleAttribution]),
                ];
            }

            // Amazon's OTDR protection, beside the lateness marked above: the
            // two are separate facts and can disagree (`amazon-buy-shipping/16`).
            if ($benefits = BuyShippingBenefits::fromRateMetadata($classifiedRate->rate->metadata)) {
                $rateArray['otdrProtection'] = [
                    'protected' => $benefits->isOtdrProtected(),
                    'reasons' => $benefits->otdrExclusionReasons(),
                ];
            }

            if ($crossesBorder && ($decidedBy = $classifiedRate->rate->sourceDecidedBy()) !== null) {
                $rateArray['dutiesDecidedBy'] = $decidedBy;
            }

            // A USPS DDP label bills the duties to the account at purchase,
            // on top of the postage shown. Display only.
            if ($crossesBorder && $this->prepaysDutiesAtPurchase($classifiedRate->rate, $this->shippingRateService->getCustomsTerms())) {
                $rateArray['dutiesCharge'] = self::USPS_DDP_NOTICE;
            }

            if (($billableNotice = BillableWeight::shipNotice(
                $classifiedRate->rate->billableWeight,
                $package->weight === null ? null : (float) $package->weight,
            )) !== null) {
                $rateArray['billableWeightNotice'] = $billableNotice;
            }

            // Shown, so the packer sees why an offer cannot be chosen, and
            // unselectable: nothing buys a deactivated service or carrier.
            if (($reason = $inactive->reasonFor($classifiedRate->rate)) !== null) {
                $rateArray['inactive'] = $reason;
            }

            $ruleAnnotations = $this->rateRuleAnnotations(
                $classifiedRate,
                $plan,
                $methodDefaultServiceIds,
                $method,
                hasDeadline: $deadline !== null,
                isSelected: $key === $selectedRateIndex,
                selectedByRuleId: $automation?->selectedByRuleId,
                selectedByRuleName: $automation?->selectedByRuleName,
                isInactive: $inactive->includes($classifiedRate->rate),
            );

            if ($ruleAnnotations !== []) {
                $rateArray['ruleAnnotations'] = $ruleAnnotations;
            }

            $options[$key] = $rateArray;
        }

        $blindPurchaseOffers = $allBlindPurchaseOffers
            ->reject(fn (BlindPurchaseOffer $offer): bool => $plan->excludesBlindOffer($offer))
            ->values();
        $selectedBlindOfferId = $this->selectedBlindOfferId($blindPurchaseOffers, $automation?->blindOffer);
        $decline = $automation !== null && $automation->rate === null && $automation->blindOffer === null
            ? $this->unattendedRates->refusalForPage($package, $automation)
            : null;

        return new PackageShippingOptions(
            rateOptions: $options,
            rateOptionLabels: $labels,
            rateOptionDescriptions: $descriptions,
            deliverByDate: $deadline?->format('D, M j'),
            // Every rate dated and late: an unknown date may yet be on time.
            allRatesLate: $deadline !== null && $classified->isNotEmpty() && $classified->every(fn (ClassifiedRate $cr): bool => $cr->delivery === DeliveryEstimate::Late),
            exclusions: $exclusions,
            selectedRateIndex: $selectedRateIndex,
            // Alongside the rates, never among them. Pre-selected only when
            // automation would buy it, and even then the packer must still
            // confirm it here: that is their consent (ADR-0003 decision 6).
            blindPurchaseOffers: $blindPurchaseOffers
                ->map(function (BlindPurchaseOffer $offer) use ($crossesBorder, $plan, $methodDefaultServiceIds, $method, $selectedBlindOfferId, $automation): array {
                    $offerArray = $crossesBorder
                        ? [...$offer->toArray(), 'dutiesDecidedBy' => $offer->source]
                        : $offer->toArray();

                    $annotations = $this->blindOfferRuleAnnotations(
                        $offer,
                        $plan,
                        $methodDefaultServiceIds,
                        $method,
                        isSelected: $offer->id() === $selectedBlindOfferId,
                        selectedByRuleId: $automation?->selectedByRuleId,
                        selectedByRuleName: $automation?->selectedByRuleName,
                    );

                    if ($annotations !== []) {
                        $offerArray['ruleAnnotations'] = $annotations;
                    }

                    return $offerArray;
                })
                ->values()
                ->all(),
            droppedRates: array_map(
                fn (DroppedRate $dropped): array => $dropped->toArray(),
                $this->shippingRateService->getDroppedRates(),
            ),
            allRatesDroppedForCustomsTerms: $this->shippingRateService->allRatesDroppedForCustomsTerms(),
            unratedSources: $this->shippingRateService->getUnratedSources(),
            selectedBlindOfferId: $selectedBlindOfferId,
            automationDecline: $decline === null ? null : [
                'title' => (string) $decline->title,
                'message' => (string) $decline->message,
            ],
            ruleTrace: $this->ruleTraceForPanel($automation === null ? $plan->trace : $automation->trace),
            hiddenOffers: $hiddenOffers,
            specialServices: $packageSpecialServices,
        );
    }

    /**
     * Structured per-rate rule annotations for the Ship page rate card.
     *
     * @param  list<int>  $methodDefaultServiceIds
     * @return array{selected?: array{ruleId: ?int, ruleName: ?string, label: string}, addedBy?: list<array{ruleId: int, ruleName: string}>, skippedByAutomation?: list<array{ruleId: int, ruleName: string, reason: 'block'|'price_limit'}>}
     */
    private function rateRuleAnnotations(
        ClassifiedRate $classifiedRate,
        ShippingRulePlan $plan,
        array $methodDefaultServiceIds,
        ?ShippingMethod $method,
        bool $hasDeadline,
        bool $isSelected,
        ?int $selectedByRuleId,
        ?string $selectedByRuleName,
        bool $isInactive,
    ): array {
        $annotations = [];

        if ($isSelected) {
            $annotations['selected'] = $selectedByRuleName !== null
                ? [
                    'ruleId' => $selectedByRuleId,
                    'ruleName' => $selectedByRuleName,
                    'label' => "Selected by: {$selectedByRuleName}",
                ]
                : [
                    'ruleId' => null,
                    'ruleName' => null,
                    'label' => match (true) {
                        ! $hasDeadline => 'Cheapest',
                        $classifiedRate->isOnTime => 'Cheapest on-time',
                        default => 'Cheapest available',
                    },
                ];
        }

        $addedBy = $plan->introducingRulesFor($classifiedRate->rate, $methodDefaultServiceIds, $method);

        if ($addedBy !== []) {
            $annotations['addedBy'] = $addedBy;
        }

        if (! $isInactive) {
            $skippedByAutomation = $plan->automationSkippingRulesFor($classifiedRate->rate);

            if ($skippedByAutomation !== []) {
                $annotations['skippedByAutomation'] = $skippedByAutomation;
            }
        }

        return $annotations;
    }

    /**
     * Structured per-offer rule annotations for a blind-purchase card on the Ship page.
     *
     * @param  list<int>  $methodDefaultServiceIds
     * @return array{selected?: array{ruleId: int, ruleName: string, label: string}, addedBy?: list<array{ruleId: int, ruleName: string}>, skippedByAutomation?: list<array{ruleId: int, ruleName: string, reason: 'block'|'price_limit'}>}
     */
    private function blindOfferRuleAnnotations(
        BlindPurchaseOffer $offer,
        ShippingRulePlan $plan,
        array $methodDefaultServiceIds,
        ?ShippingMethod $method,
        bool $isSelected,
        ?int $selectedByRuleId,
        ?string $selectedByRuleName,
    ): array {
        $annotations = [];

        if ($isSelected && $selectedByRuleId !== null && $selectedByRuleName !== null) {
            $annotations['selected'] = [
                'ruleId' => $selectedByRuleId,
                'ruleName' => $selectedByRuleName,
                'label' => "Selected by: {$selectedByRuleName}",
            ];
        }

        $addedBy = $plan->introducingRulesForBlindOffer($offer, $methodDefaultServiceIds, $method);

        if ($addedBy !== []) {
            $annotations['addedBy'] = $addedBy;
        }

        $skippedByAutomation = $plan->automationSkippingRulesForBlindOffer($offer);

        if ($skippedByAutomation !== []) {
            $annotations['skippedByAutomation'] = $skippedByAutomation;
        }

        return $annotations;
    }

    /**
     * Count offers hidden by hard Block (Everyone) rules along with the
     * deduplicated rule names responsible.
     *
     * @param  Collection<int, RateResponse>  $quotedRates
     * @param  Collection<int, BlindPurchaseOffer>  $blindOffers
     * @return array{count: int, quotedCount: int, blindCount: int, ruleNames: list<string>}|null
     */
    private function summarizeHiddenOffers(ShippingRulePlan $plan, Collection $quotedRates, Collection $blindOffers): ?array
    {
        if (! $plan->shouldFilterRates()) {
            return null;
        }

        $quotedCount = 0;
        $blindCount = 0;
        /** @var array<int, true> $matchedRuleIds */
        $matchedRuleIds = [];

        foreach ($quotedRates as $rate) {
            $blockingRules = $plan->hardBlockingRulesFor($rate);

            if ($blockingRules === []) {
                continue;
            }

            $quotedCount++;

            foreach ($blockingRules as $rule) {
                $matchedRuleIds[$rule->ruleId] = true;
            }
        }

        foreach ($blindOffers as $offer) {
            $blockingRules = $plan->hardBlockingRulesForBlindOffer($offer);

            if ($blockingRules === []) {
                continue;
            }

            $blindCount++;

            foreach ($blockingRules as $rule) {
                $matchedRuleIds[$rule->ruleId] = true;
            }
        }

        $total = $quotedCount + $blindCount;

        if ($total === 0) {
            return null;
        }

        /** @var array<int, string> $ruleNames */
        $ruleNames = [];

        foreach ($plan->hardBlocks as $block) {
            if (isset($matchedRuleIds[$block->ruleId])) {
                $ruleNames[$block->ruleId] = $block->ruleName;
            }
        }

        return [
            'count' => $total,
            'quotedCount' => $quotedCount,
            'blindCount' => $blindCount,
            'ruleNames' => array_values($ruleNames),
        ];
    }

    /**
     * Resolve package-level special services and rule attribution for any
     * service added or upgraded by a matching Policy.
     *
     * @param  array{required: array<int, string>, default: array<int, string>, requested: array<int, string>, methodByMode: array{required: array<int, string>, default: array<int, string>}, productRequired: Collection<string, int>}  $details
     * @param  Collection<string, string>  $serviceNames
     * @return array{0: list<array{code: string, name: string, mode: string, ruleId: ?int, ruleName: ?string}>, 1: array<string, array{ruleId: int, ruleName: string, mode: string}>}
     */
    private function resolvePackageSpecialServices(
        ShippingRulePlan $plan,
        array $details,
        Collection $serviceNames,
    ): array {
        if ($details['requested'] === []) {
            return [[], []];
        }

        $methodByMode = $details['methodByMode'];
        $productRequiredCodes = $details['productRequired'];

        $packageSpecialServices = [];
        $ruleByCode = [];

        foreach ($details['requested'] as $code) {
            $isRequired = in_array($code, $details['required'], true);
            $isProduct = $productRequiredCodes->has($code);
            $methodRequired = in_array($code, $methodByMode['required'], true);
            $methodDefault = in_array($code, $methodByMode['default'], true);
            $ruleService = $plan->specialServiceRuleFor($code);

            $attributedRule = (! $isProduct
                && ! $methodRequired
                && $ruleService !== null
                && (! $methodDefault || $ruleService->isRequired()))
                ? $ruleService
                : null;

            $name = (string) $serviceNames->get($code, $code);

            if ($attributedRule !== null) {
                $ruleByCode[$code] = [
                    'ruleId' => $attributedRule->ruleId,
                    'ruleName' => $attributedRule->ruleName,
                    'mode' => $attributedRule->mode->value,
                ];
            }

            $packageSpecialServices[] = [
                'code' => $code,
                'name' => $name,
                'mode' => $isRequired ? 'required' : 'default',
                'ruleId' => $attributedRule?->ruleId,
                'ruleName' => $attributedRule?->ruleName,
            ];
        }

        return [$packageSpecialServices, $ruleByCode];
    }

    /**
     * The trace for the Ship page's panel, each rule with its sentence.
     * The page belongs to one method, so the sentence leaves the scope out.
     *
     * @return list<array{ruleId: int, ruleName: string, group: string, action: string, outcome: string, conditionLabel: ?string, summary: string, sentence: ?string}>
     */
    private function ruleTraceForPanel(RuleTrace $trace): array
    {
        $entries = $trace->toArray();

        if ($entries === []) {
            return [];
        }

        $rules = ShippingRule::query()
            ->with(['actions.targetServices.carrier', 'actions.targetCarriers', 'actions.targetSpecialServices'])
            ->findMany(array_column($entries, 'ruleId'))
            ->keyBy('id');

        return array_map(fn (array $entry): array => [
            ...$entry,
            'sentence' => $rules->get($entry['ruleId'])?->sentence(withScope: false),
        ], $entries);
    }

    /**
     * Buy what the Ship page chose.
     *
     * The one entry point the browser reaches. A quoted rate must name an
     * offer, as every purchase's must — see {@see purchase()}.
     */
    public function ship(Package $package, PackageShippingRequest $request): PackageShippingResult
    {
        if ($refusal = $this->notReadyToShip($package)) {
            return $refusal;
        }

        return $this->purchase($package, $request);
    }

    /**
     * Why this package may not be bought for yet, or null when it may.
     *
     * The Pack page checks this before sending anyone to buy, but the Ship
     * page is reachable by URL for any unshipped package — one opened on the
     * Pack page and left before a box or an item was scanned among them. So
     * the purchase checks for itself, whoever sent it.
     */
    private function notReadyToShip(Package $package): ?PackageShippingResult
    {
        // Refused later, with its own message, where the purchase re-reads
        // it. Read here too: a stale page's package can still say unshipped.
        if (Package::whereKey($package->id)->where('status', PackageStatus::Shipped)->exists()) {
            return null;
        }

        // Read from the database: an import or a manager may have cancelled the
        // order since the page or the batch loaded it.
        if (Shipment::query()->whereKey($package->shipment_id)->where('status', ShipmentStatus::Cancelled)->exists()) {
            return PackageShippingResult::shipmentCancelled();
        }

        try {
            $this->packageDrafts->assertPackageReadyToShip($package);
        } catch (PackageDraftIncompleteException $e) {
            return PackageShippingResult::notReady($e->getMessage());
        }

        return null;
    }

    /**
     * Refuses a Package whose Shipment is on hold, or waiting on address
     * validation behind the gate. Read from the database: a person or address
     * validation may have held the order since the batch or page loaded it.
     *
     * Steps aside for a Package that already has its Label, as
     * {@see notReadyToShip()} does, so the purchase reports that instead of
     * saying nothing was bought.
     */
    private function keptOffFloor(Package $package): ?PackageShippingResult
    {
        if (Package::whereKey($package->id)->where('status', PackageStatus::Shipped)->exists()) {
            return null;
        }

        $reason = Shipment::query()
            ->whereKey($package->shipment_id)
            ->where('status', ShipmentStatus::Open)
            ->first(['id', 'status', 'on_hold', 'hold_reason', 'awaiting_validation'])
            ?->keptOffFloorReason();

        return $reason === null ? null : PackageShippingResult::shipmentKeptOffFloor($reason);
    }

    /**
     * The settle step a purchase runs first, on its own — *Ask again* on
     * the package page (`postage-source-split/16`).
     *
     * Under the same per-package lock as a purchase, so it cannot ask a source
     * about an offer a purchase is settling at the same moment. Buys nothing.
     */
    public function checkEarlierPurchases(Package $package, string $labelFormat = 'pdf', ?int $labelDpi = null, ?int $userId = null): ?PackageShippingResult
    {
        $offer = $this->unaccountedPurchases($package)->first();

        if ($offer === null) {
            return null;
        }

        // A request has to name what it buys; recovery reads only the label
        // format, the user and the offer's own rate or blind offer from it.
        $request = new PackageShippingRequest(
            selectedRate: $offer->isBlindPurchase() ? null : $this->rateFromOffer($offer),
            labelFormat: $labelFormat,
            labelDpi: $labelDpi,
            userId: $userId,
            blindOffer: $offer->isBlindPurchase() ? $this->blindOfferFromOffer($offer) : null,
        );

        $lock = PurchaseLock::for($package);

        if (! $lock->get()) {
            return PackageShippingResult::offerUnavailable(
                'Purchase In Progress',
                'Postage for this package is being bought right now. Wait for that attempt to finish, then check again.',
            );
        }

        try {
            return $this->settleEarlierPurchases($package, $request);
        } finally {
            $lock->release();
        }
    }

    /**
     * Buy postage for exactly one attempt at a time, per package.
     *
     * The unresolved-purchase guard and the offer claim inside are two separate
     * writes, so without this two requests carrying two *different* valid
     * offers would both read a clean package, claim their own row, and buy a
     * label each. The lock is what makes "does this package already have a
     * purchase in flight?" and "claim this offer" one decision.
     *
     * Taken without waiting. Queueing behind a carrier call that may run for a
     * minute would leave a packer staring at a frozen button, and the honest
     * answer — someone is already buying this — is one they can act on.
     *
     * A blind purchase needs a second, coarser lock on top of this one, because
     * what it buys against belongs to the shipment rather than to the package —
     * see {@see withBlindPurchaseLock()}.
     *
     * A quoted rate must name an offer, whichever entry point sent it. The
     * offer row is the server's copy of the price, service and metadata, so a
     * rate without one from the Ship page is a description the browser could
     * have written (`postage-source-split/14`). Automation's rates are built
     * server-side, but the offer is also the claim and the record a timed-out
     * purchase is recovered from: bought without one, a timeout can buy twice
     * (`project-review/02`). So both sides of the trust boundary are held to it
     * here rather than at either entry point (`project-review/05`).
     *
     * A blind offer carries no rate and is revalidated against the server's
     * own list in {@see resolveBlindOffer()}, so it is not subject to this.
     */
    private function purchase(Package $package, PackageShippingRequest $request, ?ShippingRulePlan $plan = null): PackageShippingResult
    {
        if ($request->selectedRate !== null && $request->selectedRate->offerId === null) {
            logger()->warning('Refused a rate that names no offer', [
                'package_id' => $package->id,
                'carrier' => $request->selectedRate->carrier,
                'service_code' => $request->selectedRate->serviceCode,
            ]);

            return PackageShippingResult::offerUnavailable(
                'Rate Unavailable',
                'This rate is not one on file for this package. Get rates again and choose one.',
                requiresRequote: true,
            );
        }

        $lock = PurchaseLock::for($package);

        if (! $lock->get()) {
            return PackageShippingResult::offerUnavailable(
                'Purchase In Progress',
                'Postage for this package is already being bought. Wait for that attempt to finish before trying again.',
            );
        }

        try {
            return $this->withBlindPurchaseLock(
                $package,
                $request,
                fn (): PackageShippingResult => $this->buyPostage($package, $request, $plan),
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Serialize a blind purchase across every package of one shipment.
     *
     * The per-package lock above is keyed by package, which is the right grain
     * for postage bought against a package. A blind purchase is not: it is
     * bought against a shipment-level resource — for Shopify, the fulfillment
     * order recorded on `shipments.metadata`, which every package of the
     * shipment shares. Two packages therefore hold two different package locks,
     * both revalidate cleanly because neither sibling has been marked shipped
     * or carries a purchase marker yet, and both buy against the same
     * fulfillment order.
     *
     * Withdrawing the offer (see `ShopifyAdapter::shipmentAlreadyBoughtALabel()`)
     * closes that only once the first purchase has left a trace. This closes
     * the window before it does, by making revalidation and purchase one
     * decision per shipment rather than per package.
     *
     * Only blind purchases take it. Postage bought from a carrier account is
     * per-package by nature, and serializing those would refuse a second packer
     * boxing a second parcel of the same shipment for no reason.
     *
     * Taken after the package lock and never the other way round, and like that
     * one taken without waiting — so there is no ordering in which two requests
     * can wait on each other.
     *
     * @param  \Closure(): PackageShippingResult  $buy
     */
    private function withBlindPurchaseLock(
        Package $package,
        PackageShippingRequest $request,
        \Closure $buy,
    ): PackageShippingResult {
        $offer = $request->blindOffer;

        if ($offer === null || ! $package->shipment_id) {
            return $buy();
        }

        $lock = Cache::lock("shipment-blind-purchase:{$package->shipment_id}", PurchaseLock::SECONDS);

        if (! $lock->get()) {
            return PackageShippingResult::offerUnavailable(
                'Purchase In Progress',
                "{$offer->sourceLabel} buys against the whole order, and another package on this shipment is buying from it right now. "
                .'Wait for that attempt to finish, then get rates again.',
            );
        }

        try {
            return $buy();
        } finally {
            $lock->release();
        }
    }

    private function buyPostage(Package $package, PackageShippingRequest $request, ?ShippingRulePlan $plan = null): PackageShippingResult
    {
        // Read from the database, not the instance: the Ship page keeps its
        // package loaded from before the purchase, and stays open when the
        // label it bought could not be printed. A second Ship on that page,
        // with a different rate selected, would otherwise pay for a second
        // label on a package that already has one.
        if (($stored = Package::query()->find($package->id)) && $stored->status === PackageStatus::Shipped) {
            return PackageShippingResult::alreadyShipped($stored->tracking_number);
        }

        // Checked again under the purchase lock, attended or not: a hold placed
        // while rates were fetched still stops the buy. Holding does not take
        // this lock, so one placed during the carrier's purchase call is not.
        if ($refusal = $this->keptOffFloor($package)) {
            return $refusal;
        }

        // Nothing is bought for a shipment with no shipping method, whatever a
        // stale page or an old Offer says (`carrier-catalog-reset/16`). Read
        // from the database for the same reason as the check above.
        if (Shipment::query()->whereKey($package->shipment_id)->value('shipping_method_id') === null) {
            return PackageShippingResult::shippingMethodRequired();
        }

        // Nothing is spent on a package that already has a purchase nobody can
        // account for. An offer consumed without the source either confirming
        // or declining may have bought a label we never recorded, and a second
        // purchase would pay for a second one.
        if (($blocked = $this->settleEarlierPurchases($package, $request)) !== null) {
            return $blocked;
        }

        // Evaluate in-scope shipping rules once from fresh database state when
        // the caller didn't already hand over a plan (attended Ship page
        // purchases). Reused across Offer fingerprint verification, hard-block
        // checks, special-service resolution, and label recording.
        $plan ??= $this->freshPlanFor($package);

        // A blind offer names itself and nothing else: the carrier, the
        // selection and the eligibility all come back off the server's own
        // list, never off the request.
        $blindOffer = $request->blindOffer;

        if ($blindOffer !== null) {
            $resolved = $this->resolveBlindOffer($package, $blindOffer, $plan);

            if ($resolved instanceof PackageShippingResult) {
                return $resolved;
            }

            $blindOffer = $resolved;
        }

        // A rate carrying an offer identifier is bought against the offer, not
        // against its description: what came back from the browser says which
        // offer, and nothing more. The carrier, service and price come off the
        // stored row, so a tampered or stale rate cannot spend one offer and
        // buy something else. Every rate the Ship page lists carries one now,
        // direct or resold; ship() refuses one that does not.
        $offer = null;
        $selectedRate = $request->selectedRate;

        if ($selectedRate !== null && $selectedRate->offerId !== null) {
            $inspection = $this->offerStore->inspect($package, $selectedRate->offerId, $plan);

            if ($inspection->wasRejected()) {
                return PackageShippingResult::offerUnavailable(
                    $inspection->title(),
                    $inspection->message(),
                    $inspection->requiresRequote(),
                );
            }

            $offer = $inspection->offer;

            if ($rejection = $this->accountNoLongerResolves($offer, $package)) {
                return $rejection;
            }

            if ($rejection = $this->excludedByShippingRule($offer, $package, $plan)) {
                return $rejection;
            }

            $selectedRate = $this->rateFromOffer($offer, $selectedRate);
        }

        // The rate's packaging requirement was checked once at rate shopping;
        // it is checked again here, against the Package as it is now, because
        // this is the only check `04` cannot ship without (ADR-0005 decision 4).
        if ($selectedRate !== null && ($refused = $this->packagingRefused($package, $offer, $selectedRate)) !== null) {
            return $refused;
        }

        // Nothing buys a deactivated service or carrier, a packer included.
        // The Ship page shows such an offer unselectable; this is the check a
        // stale page, or one deactivated since it was quoted, cannot pass.
        if ($selectedRate !== null && ($reason = InactiveCatalog::among(collect([$selectedRate]))->reasonFor($selectedRate)) !== null) {
            logger()->info('Refused a purchase for a deactivated service or carrier', [
                'package_id' => $package->id,
                'offer' => $offer?->public_id,
                'carrier_service_id' => $selectedRate->carrierServiceId,
                'carrier_id' => $selectedRate->carrierId,
            ]);

            return PackageShippingResult::failed(
                'Service Inactive',
                "{$reason} Choose another rate, or ask an administrator to reactivate it under Carriers or Carrier Services.",
            );
        }

        $adapter = null;

        try {
            $adapter = $blindOffer !== null
                ? $this->carrierRegistry->get($blindOffer->source)
                : $this->sellerFor($offer, $selectedRate);

            if ($adapter === null) {
                return $this->unsupportedDispatch($offer, $selectedRate);
            }

            $shipRequest = $blindOffer !== null
                ? ShipRequest::fromPackageAndBlindOffer(
                    $package,
                    $blindOffer,
                    $request->labelFormat,
                    $request->labelDpi,
                )
                : ShipRequest::fromPackageAndRate(
                    $package,
                    $selectedRate,
                    $request->labelFormat,
                    $request->labelDpi,
                    $offer,
                    $plan,
                );

            // Everything that can fail locally fails before the offer is
            // claimed. A customs-weight prompt is a round trip through the
            // operator, and consuming the offer on the way out would leave the
            // confirmed retry with nothing to buy.
            //
            // The workstation is checked first: a purchase that returns a
            // customs document this workstation cannot print is refused
            // outright, before any question about the data is asked.
            if (($refused = $this->reportPrinterRefused($adapter, $shipRequest, $request)) !== null) {
                return $refused;
            }

            // Rating left out a carrier that cannot take the address as
            // written; this catches an offer quoted before the address
            // changed. Nothing is cut to fit (`release-polish/44`).
            if ($adapter instanceof LimitsAddressFieldLengths
                && ($tooLong = $adapter->addressFieldTooLong($shipRequest->fromAddress, $shipRequest->toAddress)) !== null) {
                logger()->info('Refused a purchase whose address field is longer than the carrier takes', [
                    'package_id' => $package->id,
                    'carrier' => $tooLong->carrier,
                    'field' => $tooLong->field,
                    'ship_from' => $tooLong->isShipFrom,
                    'length' => $tooLong->length,
                    'limit' => $tooLong->limit,
                ]);

                return PackageShippingResult::addressTooLong($tooLong->message());
            }

            // The customs readiness check, for every path alike: the Ship
            // page, batch ship and automation. A block is refused outright —
            // the zero-value and product-identifier guards among them, which
            // have no override, since the fix is made once on the product or
            // the shipment, not per label — and before the Offer is claimed,
            // so nothing is bought and the Offer stays spendable.
            $blocks = CustomsReadiness::blocks($this->customsReadiness->check(
                $package,
                $offer,
                $selectedRate,
                $blindOffer,
                $shipRequest->fromAddress,
                $shipRequest->toAddress,
                $shipRequest->customsItems,
            ));

            if ($blocks !== []) {
                return PackageShippingResult::failed(
                    $blocks[0]->title,
                    implode(' ', array_map(fn (CustomsFinding $finding): string => $finding->message, $blocks)),
                );
            }

            if ($request->requireCustomsWeightOverride && $this->requiresCustomsWeightOverride($shipRequest, $request->overrideCustomsWeights)) {
                return PackageShippingResult::customsWeightOverrideRequired(
                    $this->customsItemsWeight($shipRequest),
                    $shipRequest->packageData->weight,
                );
            }

            if ($request->overrideCustomsWeights) {
                $shipRequest = $shipRequest->withScaledCustomsWeights();
            }

            if ($request->overrideDeclaredWeight) {
                $shipRequest = $shipRequest->withDeclaredWeightOverride();
            }

            // What this purchase declares, decided from the request that is
            // sent. Kept on the offer at the claim below: a purchase whose
            // reply never arrives is recorded later, by recovery or by hand,
            // and must record what was sent, not the Shipment as it is then.
            $declaredTerms = $this->declaredCustomsTerms($adapter, $shipRequest);

            // The one-way door, immediately before the money is spent. The
            // inspection above was advisory; this is the claim that a
            // concurrent attempt loses. A blind purchase has no quote-time
            // offer, so its offer is issued and claimed right here to anchor
            // recovery, cleanup protection, and by-hand resolution in the
            // same store as every other source.
            if ($offer !== null) {
                $claim = $this->offerStore->redeem($package, $offer->public_id, $plan);

                if ($claim->wasRejected()) {
                    return PackageShippingResult::offerUnavailable(
                        $claim->title(),
                        $claim->message(),
                        $claim->requiresRequote(),
                    );
                }

                $offer = $claim->offer;
                $offer->forceFill(['declared_customs_terms' => $declaredTerms])->save();
            } elseif ($blindOffer !== null) {
                $offer = $this->offerStore->issueAndRedeemBlind($package, $blindOffer, $declaredTerms);
                $shipRequest = $shipRequest->withOffer($offer);
            }

            $response = $adapter->createShipment($shipRequest);

            if (! $response->success) {
                // The source answered and declined, so the offer is settled
                // rather than ambiguous: nothing was bought, and the package is
                // free to be quoted again.
                $this->resolveOfferAsFailed($offer, $response->errorMessage ?? 'The carrier rejected the shipment.');

                return PackageShippingResult::failed('Shipping Error', $response->errorMessage ?? 'Failed to create shipment.');
            }

            // The catalog service comes off the server's copy of the rate:
            // the offer for a Ship-page purchase, the rate service or the
            // rule for automation. A blind purchase records none.
            $unrecorded = $this->recordBoughtLabel(
                $package,
                $offer,
                $response,
                $request,
                $blindOffer === null ? $selectedRate?->carrierServiceId : null,
                $declaredTerms,
                $plan,
            );

            return $unrecorded ?? PackageShippingResult::shipped($response, $selectedRate, $package);
        } catch (MissingDeclaredValueException $e) {
            return PackageShippingResult::failed('Declared Value Required', $e->getMessage());
        } catch (UnconvertibleCustomsValueException $e) {
            // Thrown while deciding what the label declares, before the offer
            // is claimed: nothing was bought.
            return PackageShippingResult::failed('Exchange Rate Needed', $e->getMessage());
        } catch (ShopifyDeclaredWeightException $e) {
            // Nothing was bought — Shopify's own declaration would have made
            // the purchase fail, and it was withheld before the mutation.
            // Settle the purchase-time blind offer so the confirmed retry is
            // not blocked by it.
            $this->resolveOfferAsFailed($offer, $e->getMessage());

            return PackageShippingResult::declaredWeightOverrideRequired($e->getMessage());
        } catch (ShopifyLabelPurchaseException $e) {
            // Only thrown when Shopify may have started or completed buying
            // the label (poll timeout, internal error, download failed); leave
            // the offer unresolved so recovery asks Shopify before anything
            // else is bought.
            return PackageShippingResult::failed('Shipping Error', $e->getMessage());
        } catch (UnreadablePurchaseResponseException $e) {
            // The carrier answered 2xx — the label exists and is paid for — but
            // the adapter could not read the reply. Like a timeout, nothing
            // settles the offer: the next attempt asks the carrier for the same
            // label before buying another (`project-review/11`). The adapter
            // has already logged the raw reply.
            if ($offer !== null && $e->trackingNumber !== null) {
                $this->offerStore->recordReportedTrackingNumber($offer, $e->trackingNumber);
            }

            logger()->error('Carrier accepted a purchase but its reply could not be read', [
                'carrier' => $e->carrier,
                'package_id' => $package->id,
                'offer' => $offer?->public_id,
                'tracking_number' => $e->trackingNumber,
                'error' => $e->getMessage(),
            ]);

            return PackageShippingResult::failed(
                'Carrier Reply Unreadable',
                "{$e->carrier} accepted the purchase but its reply could not be read"
                .($e->trackingNumber !== null ? " (tracking number {$e->trackingNumber})" : '')
                .'. Try again to retrieve the same label; a second label will not be bought.',
            );
        } catch (RequestTimeOutException|FatalRequestException|ServerException) {
            // No usable reply either way — a 5xx included, since the carrier
            // may have created the label before failing. Nothing here settles
            // the offer: the adapters that can be asked let these through on
            // purpose, so that the next attempt asks the source before buying
            // again.
            $seller = $this->sellerName($request);

            logger()->error('Carrier API timeout', [
                'carrier' => $seller,
                'package_id' => $package->id,
            ]);

            return PackageShippingResult::failed(
                'Carrier Timeout',
                "{$seller} is not responding. Try again in a moment.",
            );
        } catch (RequestException $e) {
            $seller = $this->sellerName($request);

            logger()->error('Carrier API error', [
                'carrier' => $seller,
                'package_id' => $package->id,
                'error' => $e->getMessage(),
            ]);

            return PackageShippingResult::failed(
                'Carrier Error',
                "{$seller} could not be reached. Try again in a moment.",
            );
        } catch (QueryException $e) {
            // Before the carrier sold anything: everything after the sale is
            // caught in recordBoughtLabel(). A database error is not a race,
            // and its SQL is no message for a packer.
            logger()->error('Database error while buying postage', [
                'package_id' => $package->id,
                'error' => $e->getMessage(),
            ]);

            return PackageShippingResult::unexpectedError();
        } catch (CarrierException $e) {
            logger()->warning('Carrier exception while buying postage', [
                'carrier' => $e->carrier,
                'package_id' => $package->id,
                'error' => $e->getMessage(),
            ]);

            return PackageShippingResult::failed('Shipping Error', $e->getMessage());
        } catch (\RuntimeException $e) {
            return PackageShippingResult::stateConflict($e->getMessage());
        } catch (\Exception $e) {
            logger()->error('Shipping error', [
                'package_id' => $package->id,
                'error' => $e->getMessage(),
            ]);

            return PackageShippingResult::failed('Shipping Error', 'An unexpected error occurred. Try again.');
        }
    }

    public function autoShip(Package $package, PackageAutoShippingRequest $request): PackageShippingResult
    {
        if ($refusal = $this->notReadyToShip($package)) {
            return $refusal;
        }

        // Read from the database: the batch saw the order open, but an import
        // or a person may have shipped it since.
        if ($request->fromBatch
            && Shipment::query()->whereKey($package->shipment_id)->where('status', ShipmentStatus::Shipped)->exists()) {
            return PackageShippingResult::shipmentShippedSinceBatch();
        }

        // Before any quote, so a held order costs no rating; checked again
        // right before the buy.
        if ($refusal = $this->keptOffFloor($package)) {
            return $refusal;
        }

        // Before any quote: a shipment with no method is not rated, and the
        // remedy is a person choosing one on the Ship page.
        if ($package->shipment()->value('shipping_method_id') === null) {
            return PackageShippingResult::shippingMethodRequired();
        }

        try {
            $package->load(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod']);
            $plan = $this->ruleEvaluator->planFor($package->shipment, $package);

            $selection = $this->unattendedRates->select($package, $plan);
            $selectedRate = $selection->rate;
            $blindOffer = $selection->blindOffer;

            if (! $selectedRate && ! $blindOffer) {
                $result = $this->unattendedRates->refusal($package, $selection);
                $this->unattendedRates->recordDecision($package, $selection, $result);
                $this->cleanupPackage($package, $request, $result);

                return $result;
            }

            $this->unattendedRates->recordDecision($package, $selection);

            // Every rate selected here was rate-shopped, a rule's choice
            // included, so it names the Offer that quote issued: the claim,
            // the unresolved state after a timeout, and the handle the carrier
            // is asked about all live on it (`project-review/02`, `/18`).

            // Through purchase(), which holds this rate to the same offer
            // requirement as the Ship page's; readiness was checked above.
            $result = $this->purchase(
                $package,
                new PackageShippingRequest(
                    selectedRate: $selectedRate,
                    labelFormat: $request->labelFormat,
                    labelDpi: $request->labelDpi,
                    requireCustomsWeightOverride: false,
                    userId: $request->userId,
                    blindOffer: $blindOffer,
                    hasReportPrinter: $request->hasReportPrinter,
                    labelBatchId: $request->labelBatchId,
                ),
                $plan,
            );

            $this->cleanupPackage($package, $request, $result);

            return $result;
        } catch (RequestTimeOutException|FatalRequestException|ServerException) {
            logger()->error('AutoShip timeout', ['package_id' => $package->id]);
            $result = PackageShippingResult::failed('Carrier Timeout', 'The carrier is not responding. Try again in a moment.');
            $this->cleanupPackage($package, $request, $result);

            return $result;
        } catch (RequestException $e) {
            logger()->error('AutoShip carrier error', ['package_id' => $package->id, 'error' => $e->getMessage()]);
            $result = PackageShippingResult::failed('Carrier Error', 'The carrier could not be reached. Try again in a moment.');
            $this->cleanupPackage($package, $request, $result);

            return $result;
        } catch (MissingDeclaredValueException $e) {
            // Thrown by rate shopping, before anything was offered or bought:
            // the same refusal the Ship page shows instead of rates, not an
            // unexpected error. A rule's choice is rate-shopped too
            // (`project-review/18`), so it reaches here as well.
            $result = PackageShippingResult::failed('Declared Value Required', $e->getMessage());
            $this->cleanupPackage($package, $request, $result);

            return $result;
        } catch (QueryException $e) {
            logger()->error('AutoShip database error', ['package_id' => $package->id, 'error' => $e->getMessage()]);

            return PackageShippingResult::unexpectedError();
        } catch (CarrierException $e) {
            logger()->warning('AutoShip carrier exception', [
                'carrier' => $e->carrier,
                'package_id' => $package->id,
                'error' => $e->getMessage(),
            ]);
            $result = PackageShippingResult::failed('Shipping Error', $e->getMessage());
            $this->cleanupPackage($package, $request, $result);

            return $result;
        } catch (\RuntimeException $e) {
            logger()->warning('AutoShip race condition', ['package_id' => $package->id, 'error' => $e->getMessage()]);

            return PackageShippingResult::stateConflict($e->getMessage());
        } catch (\Exception $e) {
            logger()->error('AutoShip error', ['package_id' => $package->id, 'error' => $e->getMessage()]);
            $result = PackageShippingResult::failed('Auto Ship Error', 'An unexpected error occurred. Try again.');
            $this->cleanupPackage($package, $request, $result);

            return $result;
        }
    }

    /**
     * Tell the buyer and every active manager and admin, in the bell rather
     * than only a toast, so an unrecorded label is not forgotten. Best effort:
     * the database that refused the label may refuse this too, and the error
     * log already carries the tracking number.
     */
    private function notifyLabelNotRecorded(Package $package, string $seller, ?string $trackingNumber, bool $recoverable, ?int $userId): void
    {
        try {
            User::query()
                ->where('active', true)
                ->where(fn ($query) => $query
                    ->whereIn('role', [Role::Manager->value, Role::Admin->value])
                    ->when($userId !== null, fn ($query) => $query->orWhere('id', $userId)))
                ->get()
                // Once per label: a retry that fails to record the same label
                // again is the same news, already in the bell.
                ->reject(fn (User $user): bool => LabelNotRecorded::isUnreadFor($user, $package, $trackingNumber))
                ->each(fn (User $user) => $user->notify(new LabelNotRecorded($package, $seller, $trackingNumber, $recoverable)));
        } catch (\Throwable $e) {
            logger()->error('Could not send the label-not-recorded notification', [
                'package_id' => $package->id,
                'tracking_number' => $trackingNumber,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Who the label is being bought from, for a message a packer reads.
     */
    private function sellerName(PackageShippingRequest $request): string
    {
        if ($request->blindOffer !== null) {
            return $request->blindOffer->sourceLabel;
        }

        return $request->selectedRate === null ? 'carrier' : $request->selectedRate->carrier;
    }

    /**
     * The blind offer as the server knows it, or the refusal to buy one.
     *
     * What arrives from the browser is a *claim* that this package was offered
     * something — a public Livewire property, hydrated from whatever the client
     * sent back, so its source and service code are the client's words. Taking
     * them at face value would let anyone who can reach the Ship page name a
     * selection that was never advertised: a service code outside the shipping
     * method, one that a hard-required special service had excluded, or a
     * source that never offered anything for this package at all.
     *
     * So the offers are derived again here, from the package, and the incoming
     * one is used only to pick from them by identifier. It is the same rule the
     * offer store follows for a quoted rate: what comes back says *which*
     * offer, and nothing more.
     *
     * Consent is checked first and separately because it deserves its own
     * message — the offer will also be absent for a connection that does not
     * sell postage, and "no longer available" would send an operator looking
     * for the wrong thing.
     *
     * @return BlindPurchaseOffer|PackageShippingResult the offer to buy, or the reason not to
     */
    private function resolveBlindOffer(Package $package, BlindPurchaseOffer $requested, ?ShippingRulePlan $plan = null): BlindPurchaseOffer|PackageShippingResult
    {
        $package->loadMissing(['shipment.shippingMethod']);

        $connection = $this->postageSourceResolver->channelSourceFor($package);

        if ($connection && ! $connection->sellsPostage()) {
            logger()->warning('Refused a blind purchase from a connection that does not sell postage', [
                'package_id' => $package->id,
                'source' => $requested->source,
                'data_source_id' => $connection->id,
            ]);

            return PackageShippingResult::offerUnavailable(
                'Connection Does Not Sell Postage',
                "{$requested->sourceLabel} buys postage without reporting a price or a service, and the connection \"{$connection->name}\" does not sell postage. "
                .'Turn on Sells Postage for it under Integrations → Connections, or choose a rate from a carrier account.',
            );
        }

        try {
            $effectivePlan = $plan ?? $this->ruleEvaluator->planFor($package->shipment, $package);
            $advertised = $this->shippingRateService->blindPurchaseOffersFor($package, $effectivePlan);
            $advertised = $advertised->reject($effectivePlan->excludesBlindOffer(...));
        } catch (\Exception $e) {
            logger()->error('Could not re-derive blind purchase offers before buying', [
                'package_id' => $package->id,
                'source' => $requested->source,
                'error' => $e->getMessage(),
            ]);

            $advertised = collect();
        }

        $offer = $advertised->first(fn (BlindPurchaseOffer $candidate): bool => $candidate->id() === $requested->id());

        if ($offer) {
            return $offer;
        }

        // The most useful thing to say is usually why the source dropped out,
        // which rate shopping has just recorded — "cannot guarantee Signature
        // Required", rather than a bare "not available". Only exclusions naming
        // this source are relevant; another carrier's is somebody else's news.
        $exclusion = collect($this->shippingRateService->getExclusions())
            ->first(fn (array $entry): bool => $entry['source'] === $requested->source);

        logger()->warning('Refused a blind purchase that is not on offer for this package', [
            'package_id' => $package->id,
            'source' => $requested->source,
            'service_code' => $requested->serviceCode,
            'exclusion' => $exclusion['reason'] ?? null,
        ]);

        return PackageShippingResult::offerUnavailable(
            'Rate Unavailable',
            $exclusion['reason'] ?? "{$requested->sourceLabel} is not offering this option for this package. Get rates again and choose from what comes back.",
        );
    }

    /**
     * The refusal to redeem an Offer a Block (Everyone) rule now matches, or null.
     *
     * The Ship page drops those rates from its list, but an Offer issued
     * before the rule (or before the Shipment changed to match it) is still
     * redeemable from a stale page. Checked again here, as a blind purchase
     * already is in {@see resolveBlindOffer()}. A Block (Automation only) or
     * Price limit rule binds automation only, so it is not asked. A rule that
     * can't be checked excludes nothing, so a packer can still buy.
     */
    private function excludedByShippingRule(ShippingOffer $offer, Package $package, ?ShippingRulePlan $plan = null): ?PackageShippingResult
    {
        if ($plan !== null) {
            $rule = $plan->exclusionForOffer($offer);
        } else {
            // Read afresh: a Ship page left open holds the Shipment as it was.
            $shipment = $package->shipment()->first();
            $rule = $shipment === null ? null : $this->ruleEvaluator->planFor($shipment, $package)->exclusionForOffer($offer);
        }

        if ($rule === null) {
            return null;
        }

        logger()->info('Refused to redeem an Offer a shipping rule excludes', [
            'package_id' => $package->id,
            'offer' => $offer->public_id,
            'shipping_rule_id' => $rule->ruleId,
            'carrier_service_id' => $offer->carrier_service_id,
            'carrier_id' => $offer->carrier_id,
        ]);

        return PackageShippingResult::offerUnavailable(
            'Excluded by Shipping Rule',
            trim("The shipping rule “{$rule->ruleName}” doesn't offer {$offer->carrier} {$offer->service_name}").' for this package. Get rates again and choose another.',
            requiresRequote: true,
        );
    }

    /**
     * Who to ask to buy this rate.
     *
     * An offer names its own seller, and that is the only correct answer for
     * channel postage: an Amazon rate carried by OnTrac has to be bought from
     * Amazon, while the carrier name on it — the carrier of record, which is
     * what the packer reads and what the package will record — would find a
     * direct adapter we do not have and hold no account with.
     *
     * Every rate reaching a purchase carries an offer now — ship() refuses one
     * that does not, and autoShip() buys only rates rate shopping quoted.
     * The carrier-name fallback is for a caller that bypasses both, and
     * dispatches exactly as a direct offer would.
     */
    private function sellerFor(?ShippingOffer $offer, ?RateResponse $selectedRate): ?PostageOfferSource
    {
        if ($offer !== null) {
            return $this->postageSources->sellerFor($offer);
        }

        return $selectedRate === null
            ? null
            : $this->carrierRegistry->quotingAdapterFor($selectedRate->carrier);
    }

    /**
     * Refuse a rate nothing can honestly be asked to buy.
     *
     * Reached when the offer's source no longer sells postage — a data source
     * re-pointed at a database driver between quote and purchase, say. Falling
     * back to the carrier here is the one thing that must not happen: it would
     * buy the label on an account of ours that never quoted the price.
     */
    private function unsupportedDispatch(?ShippingOffer $offer, ?RateResponse $selectedRate): PackageShippingResult
    {
        logger()->error('An offer was selected that no source can be asked to buy', [
            'package_id' => $offer?->package_id,
            'offer' => $offer?->public_id,
            'postage_source' => $offer?->postage_source->value,
            'carrier' => $offer->carrier ?? $selectedRate?->carrier,
        ]);

        return PackageShippingResult::offerUnavailable(
            'Rate Not Purchasable',
            'Nothing configured can sell this rate any more — the account or channel it was quoted through '
            .'no longer offers postage. Get rates again and choose from what comes back.',
        );
    }

    /**
     * Account for every purchase this package has already spent an offer on.
     *
     * A consumed offer with no answer either way may have bought a label
     * upstream that we never recorded, so nothing else may be spent until it is
     * settled. Settling it is a question for the source, not for us: Amazon
     * recognizes a repeated purchase under the same idempotency key and hands
     * back the shipment it already made, USPS reprints by the
     * `X-Idempotency-Key` the purchase carried, and UPS finds the shipment by
     * the reference it was created with — each a lookup rather than a second
     * purchase, which is exactly what {@see RecoversUnresolvedPurchase}
     * claims of whoever implements it.
     *
     * Three ways out, in the order they are worth having: the label exists and
     * the package ships on it; the source is certain nothing was bought and the
     * offer resolves, freeing the package to be quoted again; or nobody can
     * say, and the package stays blocked. Only the last is what this used to do
     * unconditionally, and it is a state a single dropped connection could put
     * a parcel into permanently.
     */
    private function settleEarlierPurchases(Package $package, PackageShippingRequest $request): ?PackageShippingResult
    {
        // Both kinds of earlier purchase: the unconfirmed, and the confirmed
        // whose Label was never saved. The source is asked about either before
        // anything new is bought.
        $unresolved = $this->unaccountedPurchases($package);

        if ($unresolved->isEmpty()) {
            return null;
        }

        foreach ($unresolved as $offer) {
            if ($shipped = $this->recoverPurchase($package, $offer, $request)) {
                return $shipped;
            }
        }

        if (($stillUnresolved = $this->unaccountedPurchases($package))->isEmpty()) {
            return null;
        }

        logger()->warning('Refused to buy postage while an earlier purchase is unaccounted for', [
            'package_id' => $package->id,
            'offers' => $stillUnresolved->pluck('public_id')->all(),
        ]);

        $reported = $stillUnresolved
            ->map(fn (ShippingOffer $offer): mixed => $offer->purchase_context[OfferStore::REPORTED_TRACKING_NUMBER] ?? null)
            ->filter(fn (mixed $trackingNumber): bool => is_string($trackingNumber))
            ->implode(', ');

        $offer = $stillUnresolved->first();
        $seller = $offer->sellerName();

        $unrecoverable = $offer->purchase_context[OfferStore::UNRECOVERABLE_REASON] ?? null;

        $message = match (true) {
            is_string($unrecoverable) => $offer->isBlindPurchase()
                ? "{$unrecoverable} No other label can be bought until a manager settles this on the package page."
                : "{$seller} sold a label for this package earlier that PolyBag failed to save, and it cannot be fetched: {$unrecoverable} "
                    .'No other label can be bought until a manager records it on the package page and, if it should not be used, voids it.',
            $offer->purchase_reference !== null => "{$seller} sold a label for this package earlier, but PolyBag failed to save it. "
                .'No other label can be bought until it is recorded, which a manager can do on the package page.',
            $this->canBeAsked($offer) => "PolyBag tried to buy a label for this package earlier and never heard back from {$seller}, so it may already exist. "
                ."No other label can be bought until that is settled. Try again in a few minutes, since each try asks {$seller} again. "
                .'If it keeps happening, a manager can settle it on the package page.',
            default => "PolyBag tried to buy a label for this package earlier and never heard back from {$seller}, so it may already exist. "
                .'No other label can be bought until a manager settles it on the package page.',
        };

        return PackageShippingResult::offerUnavailable(
            PackageShippingResult::UNFINISHED_PURCHASE,
            $message.($reported !== '' ? " {$seller} reported tracking number {$reported}." : ''),
        );
    }

    /**
     * @return Collection<int, ShippingOffer>
     */
    private function unaccountedPurchases(Package $package): Collection
    {
        return $this->offerStore->awaitingPurchaseConfirmation($package)
            ->concat($this->offerStore->boughtButUnrecorded($package))
            ->sortBy('consumed_at')
            ->values();
    }

    /**
     * Ask one source what became of one spent offer.
     *
     * Returns a shipped result only when the source produced the label it had
     * already been paid for. A definite "nothing was bought" resolves the offer
     * and returns null, so the caller carries on to the purchase the operator
     * actually asked for; anything else leaves the offer unresolved on purpose.
     *
     * A direct carrier that cannot be asked gets the second answer without
     * the question. "Spent, nothing confirmed" is only a useful state when a
     * later attempt can ask what happened, which is what
     * {@see RecoversUnresolvedPurchase} promises. USPS and UPS implement it
     * (`postage-source-split/18`); FedEx does not and cannot — its
     * `customerTransactionId` is echoed, not deduplicated, and the Ship API
     * has no lookup — but FedEx also never bills a label that was created and
     * not tendered, so for it the state can never resolve and costs nothing.
     * Leaving it would strand the package behind a refusal nobody can clear,
     * over a purchase that in practice was a worker killed between the claim
     * and the reply — the FedEx adapter itself turns a timeout into a
     * decline. Settling it keeps the package buyable, and the claim has
     * already stopped the double-click.
     *
     * Only a direct carrier. An offer whose channel can no longer be found —
     * a data source deleted or re-pointed since the quote — is not settled:
     * the channel may well have sold the label, and someone restoring the
     * source is how it gets asked. Until then it blocks, and `16` is the
     * by-hand way out.
     */
    private function recoverPurchase(Package $package, ShippingOffer $offer, PackageShippingRequest $request): ?PackageShippingResult
    {
        $seller = $this->postageSources->sellerFor($offer);

        if ($offer->postage_source === PostageSource::CarrierAccount && ! $seller instanceof RecoversUnresolvedPurchase) {
            logger()->warning('Settled an unresolved purchase on a source that cannot be asked what became of it', [
                'package_id' => $package->id,
                'offer' => $offer->public_id,
                'carrier' => $offer->carrier,
            ]);

            $this->offerStore->recordFailure(
                $offer,
                'No reply was recorded and the carrier cannot be asked what happened; settled on the next attempt',
            );

            return null;
        }

        if (! $seller instanceof RecoversUnresolvedPurchase) {
            return null;
        }

        $plan = $this->freshPlanFor($package);

        try {
            $shipRequest = $offer->isBlindPurchase()
                ? ShipRequest::fromPackageAndBlindOffer(
                    $package,
                    $this->blindOfferFromOffer($offer),
                    $request->labelFormat,
                    $request->labelDpi,
                    $offer,
                )
                : ShipRequest::fromPackageAndRate(
                    $package,
                    $this->rateFromOffer($offer),
                    $request->labelFormat,
                    $request->labelDpi,
                    $offer,
                    $plan,
                );

            $response = $seller->recoverPurchase($shipRequest);
        } catch (LabelNotRecoverableException $e) {
            $this->offerStore->recordUnrecoverableLabel($offer, $e->sourceReason);

            return null;
        } catch (\Exception $e) {
            logger()->error('Could not ask a postage source about an unresolved purchase', [
                'package_id' => $package->id,
                'offer' => $offer->public_id,
                'error' => $e->getMessage(),
            ]);

            $this->offerStore->recordUnansweredRecovery($offer);

            return null;
        }

        if ($response === null) {
            // Asked, and nobody could say. Stamped so the purge command can
            // tell a real unknown from an offer nobody has retried yet.
            $this->offerStore->recordUnansweredRecovery($offer);

            return null;
        }

        if (! $response->success) {
            $this->offerStore->recordFailure(
                $offer,
                $response->errorMessage ?? 'The source reported no purchase against this offer.',
            );

            return null;
        }

        logger()->info('Recovered a label bought against an offer whose reply never arrived', [
            'package_id' => $package->id,
            'offer' => $offer->public_id,
        ]);

        return $this->recordBoughtLabel($package, $offer, $response, $request, $offer->carrier_service_id, $offer->declared_customs_terms, $plan)
            ?? PackageShippingResult::shipped($response, null, $package);
    }

    /**
     * Evaluate in-scope shipping rules once from fresh database state for a
     * purchase or recovery path that did not receive a pre-evaluated plan.
     */
    private function freshPlanFor(Package $package): ?ShippingRulePlan
    {
        $stored = Package::query()
            ->with(['packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod', 'shipment.packages', 'boxSize', 'location'])
            ->find($package->id);

        if ($stored?->shipment === null) {
            return null;
        }

        return $this->ruleEvaluator->planFor($stored->shipment, $stored);
    }

    /**
     * Record a label the source has already sold: stamp the offer and ship the
     * package, together or not at all.
     *
     * Stamping the offer first and shipping second left a window in which the
     * offer read as settled while the package had no label — so the next
     * attempt found nothing unresolved and bought a second label. In one
     * transaction a failure leaves the offer unresolved, and the next attempt
     * asks the source for this label before buying another.
     *
     * Anything thrown here is thrown after the money was spent, so it is never
     * reported as a race or a generic error: the packer is told a label exists
     * and which one, and the tracking number is logged and kept on the offer
     * for a person to find if recovery cannot.
     */
    private function recordBoughtLabel(
        Package $package,
        ?ShippingOffer $offer,
        ShipResponse $response,
        PackageShippingRequest $request,
        ?int $carrierServiceId,
        ?array $customsTerms = null,
        ?ShippingRulePlan $plan = null,
    ): ?PackageShippingResult {
        try {
            DB::transaction(function () use ($package, $offer, $response, $request, $carrierServiceId, $customsTerms, $plan): void {
                $this->recordPurchaseAgainstOffer($offer, $response->trackingNumber);
                $package->markShipped(
                    $response,
                    $response->postageSource,
                    $request->userId,
                    $carrierServiceId,
                    customsTerms: $customsTerms,
                    rateQuoteId: $offer?->rate_quote_id,
                    plan: $plan,
                    billableWeight: $offer?->billable_weight === null ? null : (float) $offer->billable_weight,
                    labelBatchId: $request->labelBatchId,
                );

                // Only a recorded purchase marks its quote selected; a refusal,
                // decline or lost claim leaves it as one of the rates offered.
                // Marked through the offer, which points at the row the quote
                // log wrote for exactly this rate. Nothing to mark for a blind
                // purchase, which logged no quote (`postage-source-split/17`).
                if ($offer !== null) {
                    $this->rateQuoteLogger->markSelected($offer);
                }
            });

            return null;
        } catch (\Throwable $e) {
            if ($this->labelWasRecorded($package, $response)) {
                // The commit landed and something after it — a PackageShipped
                // listener, or queueing one — threw. The label is saved, so the
                // purchase succeeded; reporting it as unrecorded would stop the
                // print and count a bought label as a failure.
                logger()->warning('Recorded a label but post-ship work failed', [
                    'package_id' => $package->id,
                    'tracking_number' => $response->trackingNumber,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                $package->refresh();

                return null;
            }

            if ($offer !== null && $response->trackingNumber !== null) {
                try {
                    $this->offerStore->recordReportedTrackingNumber($offer, $response->trackingNumber);
                } catch (\Throwable) {
                    // The log line below still carries the tracking number.
                }
            }

            $seller = $this->sellerOfBoughtLabel($response, $request);
            $recoverable = $this->sourceCanBeAskedAbout($offer);

            logger()->error('Bought a label but could not record it', [
                'seller' => $seller,
                'carrier' => $response->carrier,
                'package_id' => $package->id,
                'offer' => $offer?->public_id,
                'tracking_number' => $response->trackingNumber,
                'recoverable' => $recoverable,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            $this->notifyLabelNotRecorded($package, $seller, $response->trackingNumber, $recoverable, $request->userId);

            return PackageShippingResult::labelNotRecorded($seller, $response->trackingNumber, $recoverable);
        }
    }

    /**
     * What the Label bought through this seller declared, for its record.
     *
     * Recorded when the adapter sends the customs terms, or when the seller
     * decided them and PolyBag declared none (ADR-0008 decision 5). A direct
     * adapter that does not send them yet is not recorded: a snapshot of terms
     * the carrier never saw would be false.
     *
     * @return array<string, mixed>|null
     */
    private function declaredCustomsTerms(?object $seller, ShipRequest $shipRequest): ?array
    {
        $sourceDecided = $shipRequest->customsTerms?->dutiesTermsOrigin === CustomsTermsOrigin::SourceDecided;

        if (! $seller instanceof SendsCustomsTerms && ! $sourceDecided) {
            return null;
        }

        return $this->customsTermsSnapshot->forRequest($shipRequest, $seller);
    }

    /**
     * Whether the package's active label is this one, read back from the database.
     *
     * Best effort: when the database is what failed, it reads as unrecorded and
     * the caller takes the safe path.
     */
    private function labelWasRecorded(Package $package, ShipResponse $response): bool
    {
        if ($response->trackingNumber === null) {
            return false;
        }

        return rescue(
            fn (): bool => $package->activeLabel()->where('tracking_number', $response->trackingNumber)->exists(),
            false,
            report: false,
        );
    }

    /**
     * Who sold a label, named by where its postage was bought rather than who
     * carries it: USPS postage bought through Amazon was sold, and must be
     * voided, by Amazon.
     */
    private function sellerOfBoughtLabel(ShipResponse $response, PackageShippingRequest $request): string
    {
        if ($request->blindOffer !== null) {
            return $request->blindOffer->sourceLabel;
        }

        if ($response->postageSource === PostageSource::PostageDataSource) {
            // Best effort: the database may be what just failed.
            $connection = rescue(
                fn (): ?DataSource => DataSource::query()->find($response->postageDataSourceId),
                null,
                report: false,
            );

            return match (true) {
                $connection === null => 'The sales channel',
                $connection->isAmazon() => "Amazon (connection \"{$connection->name}\")",
                default => "The connection \"{$connection->name}\"",
            };
        }

        return filled($response->carrier) ? $response->carrier : $this->sellerName($request);
    }

    /**
     * Whether the next attempt can ask the source for this label rather than
     * buy another — the only case in which "try again" is safe advice.
     */
    private function sourceCanBeAskedAbout(?ShippingOffer $offer): bool
    {
        if ($offer === null) {
            return false;
        }

        return rescue(
            fn (): bool => $this->canBeAsked($offer),
            false,
            report: false,
        );
    }

    private function canBeAsked(ShippingOffer $offer): bool
    {
        return $this->postageSources->sellerFor($offer) instanceof RecoversUnresolvedPurchase
            && (! $offer->isBlindPurchase() || $offer->hasShopifyRecoveryHandle());
    }

    private function blindOfferFromOffer(ShippingOffer $offer): BlindPurchaseOffer
    {
        return new BlindPurchaseOffer(
            source: $offer->carrier,
            sourceLabel: ShopifyAdapter::SOURCE_LABEL,
            serviceCode: $offer->service_code ?? ShopifyAdapter::AUTO_SERVICE_CODE,
            selectionLabel: $offer->service_name ?? ShopifyAdapter::AUTO_SELECTION_LABEL,
            postageDataSourceId: $offer->postage_data_source_id,
            carrierServiceId: $offer->carrier_service_id,
            carrierId: $offer->carrier_id,
        );
    }

    /**
     * Refuse an offer whose carrier account is no longer the one that would buy.
     *
     * An offer records which account quoted it, but the purchase cannot yet be
     * told to use that account: adapters resolve their own through
     * `ResolvesCarrierAccount`, from the package's location and client, and
     * `ShipRequest` has nowhere to name one. Usually the two agree. They stop
     * agreeing when scopes are edited between quote and purchase, or when rate
     * shopping quoted several accounts for one carrier and priority has since
     * moved — and then the label is bought on an account that never offered
     * that price.
     *
     * So this compares rather than plumbs, using the same resolution the
     * adapter will use rather than a copy of its rules, and refuses when they
     * diverge. Passing the account through `ShipRequest` is the real answer and
     * belongs with the interface work in `amazon-buy-shipping/03`.
     */
    private function accountNoLongerResolves(ShippingOffer $offer, Package $package): ?PackageShippingResult
    {
        if ($offer->carrier_account_id === null) {
            return null;
        }

        $carrierId = Carrier::where('name', $offer->carrier)->value('id');

        $resolved = $carrierId === null ? null : CarrierAccount::resolveForShipment(
            $carrierId,
            $package->location_id,
            $package->shipment?->client_id,
        )->first();

        if ($resolved?->id === $offer->carrier_account_id) {
            return $this->accountNowBillsSomeoneElse($offer, $resolved, $package);
        }

        logger()->warning('Refused an offer whose carrier account is no longer the one that would be used', [
            'package_id' => $package->id,
            'offer' => $offer->public_id,
            'quoted_on_account' => $offer->carrier_account_id,
            'would_buy_on_account' => $resolved?->id,
        ]);

        return PackageShippingResult::offerUnavailable(
            'Carrier Account Changed',
            'This rate was quoted on a carrier account that is no longer the one this package would ship on. '
            .'Get rates again so the price matches the account that will be billed.',
        );
    }

    /**
     * Refuse an offer whose account row is the same but whose payer is not.
     *
     * The id check above says the same `CarrierAccount` would buy. It does
     * not say the same account would be billed: the adapters read the account
     * number, EPS account or CRID fresh from the row's credentials at
     * purchase, and those are editable. The offer recorded a digest of that
     * billing identity — and of nothing secret, so a refreshed OAuth token or
     * a rotated client secret leaves it alone — and the purchase compares.
     * An offer that recorded none, issued before the digest existed or
     * resold through a channel, is not judged by it.
     */
    private function accountNowBillsSomeoneElse(ShippingOffer $offer, CarrierAccount $resolved, Package $package): ?PackageShippingResult
    {
        if ($offer->carrier_account_fingerprint === null
            || $resolved->fingerprint() === $offer->carrier_account_fingerprint) {
            return null;
        }

        logger()->warning('Refused an offer whose carrier account credentials changed after the quote', [
            'package_id' => $package->id,
            'offer' => $offer->public_id,
            'carrier_account_id' => $resolved->id,
        ]);

        return PackageShippingResult::offerUnavailable(
            'Carrier Account Changed',
            'The carrier account this rate was quoted on has had its account details changed since. '
            .'Get rates again so the price matches the account that will be billed.',
        );
    }

    /**
     * Refuse a purchase that returns a customs document this workstation has
     * nowhere to print.
     *
     * The gate `shopify-shipping-carrier/07` decided on (constraint 3), read
     * off the seller's own answer through
     * {@see PostageOfferSource::customsDocumentDelivery()} rather than off
     * {@see AddressData::requiresCustomsDeclaration()}: the address says a
     * declaration exists, the seller says whether it comes back on paper. USPS
     * fuses its CP72 into the label and is never refused; UPS, Shopify and an
     * Amazon offering that declares a `CUSTOM_FORM` return a separate Letter
     * document and are, when no report printer is configured.
     *
     * Only ever asked when the workstation has no report printer and the lane
     * crosses a customs zone: with a report printer every answer prints, and
     * a lane inside one zone carries no declaration for any seller — the same
     * pair test {@see requiresCustomsWeightOverride()} gates on. The addresses
     * and rate come off the ship request the seller is about to be handed, so
     * the lane and the offering checked are the ones bought.
     */
    private function reportPrinterRefused(PostageOfferSource $seller, ShipRequest $shipRequest, PackageShippingRequest $request): ?PackageShippingResult
    {
        if ($request->hasReportPrinter || $shipRequest->fromAddress->sharesCustomsZoneWith($shipRequest->toAddress)) {
            return null;
        }

        $delivery = $seller->customsDocumentDelivery($shipRequest->fromAddress, $shipRequest->toAddress, $shipRequest->selectedRate);

        if (! $delivery->needsReportPrinter()) {
            return null;
        }

        logger()->info('Refused a purchase that returns a customs document with no report printer configured', [
            'package_id' => $shipRequest->packageId,
            'seller' => $seller->getCarrierName(),
            'destination_country' => $shipRequest->toAddress->country,
        ]);

        return PackageShippingResult::reportPrinterRequired(
            'This shipment needs a customs form, and '.$seller->getCarrierName().' returns it as a separate document '
            .'that prints on the document printer. Choose a document printer in Workstation Settings on this workstation, '
            .'then ship again.',
        );
    }

    /**
     * Refuse a rate that is not valid in the packaging this Package is in.
     *
     * The requirement is asked of the adapter that will buy, through
     * {@see CarrierAdapterInterface::packagingRequirementFor()}, and not read
     * off {@see RateResponse::$packagingRequirement}: for a direct-carrier rate
     * that field was rebuilt from browser state, and a check that trusted it
     * would be one the browser could switch off. The adapter classifies from
     * the same metadata it will send — which, for an offer-backed rate, the
     * server has already rebuilt from the stored offer.
     *
     * The packaging is read through {@see PackageData::fromPackage()}, the
     * same fact every adapter is handed, rather than off a column of its own.
     *
     * A seller that is not a quoting adapter — none, or a source that no
     * longer sells postage — is left to {@see unsupportedDispatch()}.
     */
    private function packagingRefused(Package $package, ?ShippingOffer $offer, RateResponse $rate): ?PackageShippingResult
    {
        $seller = $this->sellerFor($offer, $rate);

        if (! $seller instanceof CarrierAdapterInterface) {
            return null;
        }

        $packaging = PackageData::fromPackage($package)->carrierPackaging;

        try {
            $required = $seller->packagingRequirementFor($rate);
        } catch (UnclassifiablePackagingException $e) {
            logger()->warning('Refused a rate whose packaging the adapter could not classify', [
                'package_id' => $package->id,
                'carrier' => $rate->carrier,
                'service_code' => $rate->serviceCode,
                'metadata' => $rate->metadata,
                'reason' => $e->getMessage(),
            ]);

            return PackageShippingResult::packagingMismatch(
                'This rate names a '.$rate->carrier.' product PolyBag cannot match to a packaging. '
                .'Get rates again and choose one quoted for this package.',
            );
        }

        if ($required->accepts($packaging)) {
            return null;
        }

        logger()->warning('Refused a rate whose packaging requirement the package does not meet', [
            'package_id' => $package->id,
            'carrier' => $rate->carrier,
            'service_code' => $rate->serviceCode,
            'required' => $required->toArray(),
            'package_packaging' => $packaging?->value,
        ]);

        return PackageShippingResult::packagingMismatch(
            "This rate is only valid in {$required->describe()}, and this package is in "
            .($packaging?->getLabel() ?? 'your own packaging')
            .'. Get rates again and choose one quoted for this packaging.',
        );
    }

    /**
     * The rate as the server knows it, for an offer the browser only named.
     *
     * Carrier, service, price and rate metadata all come off the stored offer,
     * and so do the catalog service and carrier ids the Label records and the
     * purchase is dated by; the delivery commitment and transit time are
     * carried through because they are display text that cannot change what
     * is bought.
     *
     * The metadata matters more than it looks. FedEx reads
     * `metadata['serviceType']` with no fallback and USPS reads `mailClass`,
     * `rateIndicator` and `processingCategory` the same way, so an offer that
     * dropped it would not buy the wrong label — it would fail to buy one at
     * all. It is restored from the offer rather than from the request for the
     * same reason the price is: the source stated it, and the browser does not
     * get to restate it. The packaging requirement travels the same way, under
     * {@see PackagingRequirement::RATE_METADATA_KEY}, so that the purchase
     * re-check runs on what the source said and not on what came back.
     */
    private function rateFromOffer(ShippingOffer $offer, ?RateResponse $selected = null): RateResponse
    {
        $metadata = $offer->rate_metadata ?? [];

        return new RateResponse(
            carrier: $offer->carrier,
            serviceCode: $offer->service_code ?? '',
            serviceName: $offer->service_name ?? '',
            price: (float) ($offer->price ?? 0.0),
            deliveryCommitment: $selected?->deliveryCommitment,
            deliveryDate: $selected?->deliveryDate,
            transitTime: $selected?->transitTime,
            metadata: $metadata,
            priceUnknown: $offer->price === null,
            offerId: $offer->public_id,
            packagingRequirement: PackagingRequirement::fromRateMetadata($metadata),
            carrierAccountId: $offer->carrier_account_id,
            carrierServiceId: $offer->carrier_service_id,
            carrierId: $offer->carrier_id,
            billableWeight: $offer->billable_weight === null ? null : (float) $offer->billable_weight,
        );
    }

    /**
     * Settle an offer the source declined.
     *
     * Only ever called on a response — a reply from the source is proof that
     * nothing was bought. An exception is not: a timeout leaves the offer
     * unresolved on purpose, so the next attempt asks the source what
     * happened before anything else is bought — see {@see recoverPurchase()},
     * including what it does for a source that cannot be asked.
     *
     * Which adapters let a transport error reach the caller follows from
     * which can be asked: USPS, UPS and Amazon let it through, so their offer
     * stays unresolved and {@see recoverPurchase()} asks; FedEx catches it
     * inside `createShipment()` and answers with a failed `ShipResponse`, so
     * its timeout arrives as a decline and is settled here like one.
     */
    private function resolveOfferAsFailed(?ShippingOffer $offer, string $reason): void
    {
        if ($offer !== null) {
            $this->offerStore->recordFailure($offer, $reason);
        }
    }

    /**
     * Tie the offer to the purchase it paid for, if nothing else did first.
     *
     * A backstop, not the primary record: an adapter that talks to the source
     * should stamp the source's own identifier the moment the source confirms,
     * because the window where a purchase exists upstream and not here opens
     * before this line is reached. A tracking number is the weaker reference
     * that stops the offer looking unresolved when nobody set a better one.
     */
    private function recordPurchaseAgainstOffer(?ShippingOffer $offer, ?string $trackingNumber): void
    {
        if ($offer === null || $trackingNumber === null) {
            return;
        }

        $this->offerStore->recordPurchase($offer, $trackingNumber);
    }

    private function prepaysDutiesAtPurchase(RateResponse $rate, ?ResolvedCustomsTerms $terms): bool
    {
        return $terms?->dutiesTerms === DutiesTerms::Ddp
            && ! $rate->isSourceDecided()
            && CarrierAlias::lookupKey($rate->carrier) === CarrierAlias::lookupKey(Carrier::USPS);
    }

    /**
     * The option automation would buy, so the packer sees its choice first
     * (shipping-rules PRD decision 5).
     *
     * Found by the Offer its rate names: every quoted rate is issued one, and
     * the selection is made over the very rates this list shows. Never a rate
     * for a deactivated service or carrier, which the page shows but cannot
     * select. With no rate chosen, a declined package or a blind purchase,
     * nothing is highlighted.
     *
     * @param  Collection<int, ClassifiedRate>  $classified
     */
    private function selectedRateIndex(Collection $classified, ?RateResponse $chosen, InactiveCatalog $inactive): ?int
    {
        if ($chosen?->offerId === null) {
            return null;
        }

        $key = $classified->search(fn (ClassifiedRate $cr): bool => $cr->rate->offerId === $chosen->offerId
            && ! $inactive->includes($cr->rate));

        return $key === false ? null : $key;
    }

    /**
     * The blind purchase automation would buy, when the page offers it. Never
     * the confirmation: the packer still gives that per purchase.
     *
     * @param  Collection<int, BlindPurchaseOffer>  $offered
     */
    private function selectedBlindOfferId(Collection $offered, ?BlindPurchaseOffer $chosen): ?string
    {
        if ($chosen === null) {
            return null;
        }

        return $offered->contains(fn (BlindPurchaseOffer $offer): bool => $offer->id() === $chosen->id()) ? $chosen->id() : null;
    }

    /**
     * Whether the packer has to be asked before our customs declaration is
     * scaled down to fit the box.
     *
     * Never for a blind purchase. The remedy behind this prompt is
     * {@see ShipRequest::withScaledCustomsWeights()}, which rewrites the
     * `customsItems` array — and a blind purchase does not send one: the seller
     * builds the declaration from its own catalog, so the scaling is applied
     * to an array nobody reads. Asking anyway would put a confirmation in front
     * of an operator that changes nothing, and then fail the purchase for the
     * reason they thought they had just resolved. Shopify's version of this
     * condition runs the other way — its declaration must not exceed the total
     * weight we send — and is refused before the mutation instead, raising
     * {@see ShopifyDeclaredWeightException}.
     */
    private function requiresCustomsWeightOverride(ShipRequest $shipRequest, bool $overrideCustomsWeights): bool
    {
        if ($overrideCustomsWeights
            || $shipRequest->blindOffer !== null
            || $shipRequest->fromAddress->sharesCustomsZoneWith($shipRequest->toAddress)
            || empty($shipRequest->customsItems)) {
            return false;
        }

        return $this->customsItemsWeight($shipRequest) > $shipRequest->packageData->weight;
    }

    /**
     * The weight the customs declaration gives the goods, in pounds.
     */
    private function customsItemsWeight(ShipRequest $shipRequest): float
    {
        return (float) collect($shipRequest->customsItems)->sum(fn ($item): float => $item->weight * $item->quantity);
    }

    private function cleanupPackage(Package $package, PackageAutoShippingRequest $request, PackageShippingResult $result): void
    {
        if (! $request->cleanupOnFailure || $result->success || $result->leavePackageIntact) {
            return;
        }

        // A timeout reads as a plain failure, but the offer it spent is the
        // only record that a label may exist, and it would go with the package.
        if ($this->offerStore->hasUnresolvedPurchase($package)) {
            return;
        }

        if ($package->exists && $package->status !== PackageStatus::Shipped) {
            $package->packageItems()->delete();
            $package->delete();
        }
    }
}
