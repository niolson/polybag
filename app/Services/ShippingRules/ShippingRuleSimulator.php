<?php

namespace App\Services\ShippingRules;

use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\AlsoRateShopRule;
use App\DataTransferObjects\Shipping\HypotheticalPackageInput;
use App\DataTransferObjects\Shipping\RoutingRule;
use App\DataTransferObjects\Shipping\RuleContext;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\RuleSpecialService;
use App\DataTransferObjects\Shipping\RuleTraceEntry;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\DataTransferObjects\Shipping\ShippingRuleSimulationResult;
use App\DataTransferObjects\Shipping\SimulatedCandidateService;
use App\DataTransferObjects\Shipping\SimulatedSpecialService;
use App\Enums\AmazonOrderProgram;
use App\Enums\OtdrProtectedOrders;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\RuleConditionOutcome;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Services\PostageSources\PostageSourceResolver;
use App\Services\RuleEvaluator;
use App\Services\SettingsService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShipmentImport\Sources\ShopifySource;
use App\Services\Shipping\CandidateServiceResolver;
use App\Services\SpecialServiceResolver;
use App\Support\BillableWeight;
use App\Support\DimensionalWeight;
use Illuminate\Support\Collection;

/**
 * Dry-run Phase 1 shipping rule simulator (`shipping-rules-redesign/06`).
 *
 * Evaluates rules through {@see RuleEvaluator::planFor()} and filters
 * candidate services through {@see CandidateServiceResolver} against either an
 * existing open Shipment (including its active Package Draft when present) or
 * hypothetical in-memory package inputs. Never writes to the database (even
 * when previewing non-USD declared value) and never calls any carrier rating API.
 */
class ShippingRuleSimulator
{
    public function __construct(
        private readonly RuleEvaluator $ruleEvaluator,
        private readonly SpecialServiceResolver $specialServiceResolver,
        private readonly CandidateServiceResolver $candidateServiceResolver,
        private readonly PostageSourceResolver $postageSourceResolver,
        private readonly SettingsService $settings,
    ) {}

    public function simulateShipment(Shipment $shipment): ShippingRuleSimulationResult
    {
        $shipment->loadMissing([
            'shippingMethod.postageSources',
            'shippingMethod.carrierServices.carrier',
            'client',
            'location',
            'channel',
            'dataSource',
            'shipmentItems.product',
            'packages',
        ]);

        $packageDraft = $shipment->packages()
            ->where('status', PackageStatus::Unshipped)
            ->with(['location', 'boxSize', 'packageItems.product', 'packageItems.shipmentItem'])
            ->oldest('id')
            ->first();

        $packageDraft?->setRelation('shipment', $shipment);

        $probePackage = $packageDraft ?? tap(new Package, function (Package $package) use ($shipment): void {
            $package->location_id = $shipment->location_id;
            $package->setRelation('shipment', $shipment);
        });

        $originChannel = $this->postageSourceResolver->channelSourceFor($probePackage);
        $originSellsShopify = $originChannel !== null
            && $originChannel->sellsPostage()
            && $originChannel->source_type === ShopifySource::class;
        $originSellsAmazon = $originChannel !== null
            && $originChannel->sellsPostage()
            && $originChannel->source_type === AmazonSource::class;
        // Null for an Amazon order, and when no Amazon connection is scoped to
        // sell Amazon Shipping to this order's location and client.
        $amazonShippingConnectionAvailable = $this->postageSourceResolver->offAmazonShippingSourceFor($probePackage) !== null;

        $plan = $this->ruleEvaluator->planFor($shipment, $packageDraft);
        $context = RuleContext::for($shipment, $packageDraft);

        return $this->buildResult(
            plan: $plan,
            context: $context,
            shippingMethod: $shipment->shippingMethod,
            isHypothetical: false,
            shipment: $shipment,
            packageDraft: $packageDraft,
            originSellsShopify: $originSellsShopify,
            originSellsAmazon: $originSellsAmazon,
            amazonShippingConnectionAvailable: $amazonShippingConnectionAvailable,
        );
    }

    public function simulateHypothetical(HypotheticalPackageInput $input): ShippingRuleSimulationResult
    {
        $shippingMethod = $input->shippingMethodId !== null
            ? ShippingMethod::query()
                ->with(['postageSources', 'carrierServices.carrier'])
                ->find($input->shippingMethodId)
            : null;

        $client = $this->resolveHypotheticalClient($input->clientId);
        $location = $this->resolveHypotheticalLocation($input->locationId);
        $channel = $input->channelId !== null ? Channel::query()->find($input->channelId) : null;

        $amazonCodes = [];

        foreach ($input->amazonPrograms as $program) {
            array_push($amazonCodes, ...$program->codes());
        }

        $amazonCodes = array_values(array_unique($amazonCodes));

        $country = $this->cleanCode($input->country);
        $region = $this->cleanCode($input->region);
        $postalCode = $this->cleanString($input->postalCode);

        $shipment = new Shipment;
        $shipment->forceFill([
            'shipping_method_id' => $shippingMethod?->id,
            'client_id' => $client?->id,
            'location_id' => $location?->id,
            'channel_id' => $channel?->id,
            'address1' => $input->isPoBox ? 'PO Box 1' : '',
            'city' => '',
            'country' => $country,
            'state_or_province' => $region,
            'postal_code' => $postalCode,
            'residential' => $input->addressType !== 'commercial',
            'value' => $input->orderValue,
            'currency' => Shipment::DEFAULT_CURRENCY,
            'metadata' => $amazonCodes !== [] ? ['amazon_programs' => $amazonCodes] : null,
        ]);

        $items = new Collection;

        if ($input->itemCount !== null && $input->itemCount > 0) {
            $item = new ShipmentItem;
            $item->forceFill(['quantity' => $input->itemCount]);
            $item->setRelation('product', null);
            $items->push($item);
        }

        $shipment->setRelation('shippingMethod', $shippingMethod);
        $shipment->setRelation('client', $client);
        $shipment->setRelation('location', $location);
        $shipment->setRelation('channel', $channel);
        $shipment->setRelation('shipmentItems', $items);

        $inMemoryPackage = null;

        if ($input->weight !== null || $input->hasDimensions()) {
            $inMemoryPackage = new Package;
            $inMemoryPackage->forceFill([
                'weight' => $input->weight,
                'length' => $input->length,
                'width' => $input->width,
                'height' => $input->height,
                'location_id' => $location?->id,
            ]);
            $inMemoryPackage->setRelation('location', $location);
            $inMemoryPackage->setRelation('boxSize', null);
            $inMemoryPackage->setRelation('shipment', $shipment);
        }

        $plan = $this->ruleEvaluator->planFor($shipment, $inMemoryPackage);
        $context = RuleContext::for($shipment, $inMemoryPackage);

        return $this->buildResult(
            plan: $plan,
            context: $context,
            shippingMethod: $shippingMethod,
            isHypothetical: true,
            shipment: null,
            packageDraft: null,
            originSellsShopify: null,
            originSellsAmazon: null,
            amazonShippingConnectionAvailable: DataSource::resolveOffAmazonShipping($location?->id, $client?->id) !== null,
        );
    }

    private function buildResult(
        ShippingRulePlan $plan,
        RuleContext $context,
        ?ShippingMethod $shippingMethod,
        bool $isHypothetical,
        ?Shipment $shipment,
        ?Package $packageDraft,
        ?bool $originSellsShopify,
        ?bool $originSellsAmazon,
        bool $amazonShippingConnectionAvailable,
    ): ShippingRuleSimulationResult {
        [$carriersById, $servicesById] = $this->loadReferencedCatalog($plan);

        [$automationStatus, $automationStatusLabel] = $this->resolveAutomationStatus($plan, $shippingMethod);

        $specialServices = $this->buildSpecialServices($plan, $isHypothetical, $packageDraft);

        $hardBlocks = array_map(
            fn (RuleExclusion $block): array => [
                'ruleId' => $block->ruleId,
                'ruleName' => $block->ruleName,
                'targetSummary' => $this->describeExclusionTargets($block, $carriersById, $servicesById, 'Any rate'),
            ],
            $plan->hardBlocks,
        );

        $automationBlocks = array_map(
            fn (RuleExclusion $block): array => [
                'ruleId' => $block->ruleId,
                'ruleName' => $block->ruleName,
                'targetSummary' => $this->describeExclusionTargets($block, $carriersById, $servicesById, 'Any rate'),
            ],
            $plan->automationBlocks,
        );

        $priceCaps = array_map(
            fn (RuleExclusion $limit): array => [
                'ruleId' => $limit->ruleId,
                'ruleName' => $limit->ruleName,
                'amount' => (float) $limit->priceLimit,
                'targetSummary' => $this->describePriceLimitTargets($limit, $carriersById, $servicesById),
                'sourceLabel' => $limit->kind?->label() ?? 'Any source',
            ],
            $plan->priceLimits,
        );

        $routingChain = [];

        foreach ($plan->routingRules as $index => $routing) {
            $routingChain[] = [
                'position' => $index + 1,
                'ruleId' => $routing->ruleId,
                'ruleName' => $routing->ruleName,
                'actionLabel' => $routing->required ? 'Require' : 'Prefer',
                'required' => $routing->required,
                'targetSummary' => $this->describeRoutingTargets($routing, $servicesById),
                'sourceLabel' => $routing->shopifyAuto
                    ? PostageSourceKind::Shopify->label()
                    : ($routing->kind?->label() ?? 'Any priced source'),
                'fallbackBehavior' => $routing->required
                    ? 'Hold for a person if none qualifies'
                    : 'Fall through to next routing rule or rate shopping',
                'allowedByMethod' => $shippingMethod !== null && $routing->allowsForMethod($shippingMethod),
            ];
        }

        $alsoRateShopRules = array_map(
            fn (AlsoRateShopRule $also): array => [
                'ruleId' => $also->ruleId,
                'ruleName' => $also->ruleName,
                'targetSummary' => $this->describeServiceIds($also->carrierServiceIds, $servicesById),
                'sourceLabel' => $also->kind?->label() ?? 'Any priced source',
                'allowedByMethod' => $shippingMethod !== null && $also->allowsForMethod($shippingMethod),
            ],
            $plan->alsoRateShopRules,
        );

        $candidateServices = $shippingMethod !== null
            ? $this->resolveCandidateServices(
                $shippingMethod,
                $context->address,
                $plan,
                $isHypothetical,
                $originSellsShopify,
                $amazonShippingConnectionAvailable,
            )
            : [];

        $allowedPostageSources = $shippingMethod !== null
            ? $this->buildAllowedPostageSources(
                $shippingMethod,
                $isHypothetical,
                $originSellsShopify,
                $originSellsAmazon,
            )
            : [];

        $destinationCapabilityFilters = [];

        if ($context->address->isPoBox()) {
            $destinationCapabilityFilters[] = 'PO Box';
        }

        if ($context->address->isMilitary()) {
            $destinationCapabilityFilters[] = 'Military (APO/FPO/DPO)';
        }

        $trace = $this->buildTrace($plan);

        return new ShippingRuleSimulationResult(
            plan: $plan,
            isHypothetical: $isHypothetical,
            shippingMethod: $shippingMethod,
            shipment: $shipment,
            packageDraft: $packageDraft,
            destination: $context->address,
            contextSummary: $this->buildContextSummary($context, $shippingMethod, $isHypothetical, $packageDraft),
            automationStatus: $automationStatus,
            automationStatusLabel: $automationStatusLabel,
            specialServices: $specialServices,
            hardBlocks: $hardBlocks,
            automationBlocks: $automationBlocks,
            priceCaps: $priceCaps,
            routingChain: $routingChain,
            alsoRateShopRules: $alsoRateShopRules,
            candidateServices: $candidateServices,
            allowedPostageSources: $allowedPostageSources,
            destinationCapabilityFilters: $destinationCapabilityFilters,
            trace: $trace,
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveAutomationStatus(ShippingRulePlan $plan, ?ShippingMethod $shippingMethod): array
    {
        if ($shippingMethod === null) {
            return [
                ShippingRuleSimulationResult::STATUS_NO_METHOD,
                'No shipping method assigned',
            ];
        }

        if ($plan->hasUnreadableRules()) {
            $names = array_values(array_unique(array_map(
                fn ($unreadable): string => $unreadable->ruleName,
                $plan->unreadableRules,
            )));

            return [
                ShippingRuleSimulationResult::STATUS_DECLINED_UNREADABLE,
                'Declined (unreadable rule: '.implode(', ', $names).')',
            ];
        }

        if ($plan->isHeld()) {
            return [
                ShippingRuleSimulationResult::STATUS_HELD,
                'Held by '.implode(', ', $plan->holdingRuleNames()),
            ];
        }

        return [
            ShippingRuleSimulationResult::STATUS_READY,
            'Ready to rate-shop',
        ];
    }

    /**
     * @return list<SimulatedSpecialService>
     */
    private function buildSpecialServices(
        ShippingRulePlan $plan,
        bool $isHypothetical,
        ?Package $packageDraft,
    ): array {
        if ($plan->specialServices === []) {
            return [];
        }

        $computedDeclaredValue = null;
        $hasDeclaredValueRule = array_any(
            $plan->specialServices,
            fn (RuleSpecialService $service): bool => $service->code === 'declared_value',
        );

        if ($hasDeclaredValueRule && ! $isHypothetical && $packageDraft !== null) {
            $computedDeclaredValue = $this->specialServiceResolver->declaredValueForPackage(
                $packageDraft,
                pinRateDate: false,
            );
        }

        return array_map(function (RuleSpecialService $service) use ($isHypothetical, $packageDraft, $computedDeclaredValue): SimulatedSpecialService {
            if ($service->code !== 'declared_value') {
                return new SimulatedSpecialService(
                    ruleId: $service->ruleId,
                    ruleName: $service->ruleName,
                    code: $service->code,
                    name: $service->name,
                    mode: $service->mode,
                );
            }

            if (! $isHypothetical && $packageDraft !== null && $computedDeclaredValue !== null) {
                return new SimulatedSpecialService(
                    ruleId: $service->ruleId,
                    ruleName: $service->ruleName,
                    code: $service->code,
                    name: $service->name,
                    mode: $service->mode,
                    declaredValueUsd: $computedDeclaredValue,
                    declaredValueNote: '$'.number_format($computedDeclaredValue, 2).' USD',
                );
            }

            return new SimulatedSpecialService(
                ruleId: $service->ruleId,
                ruleName: $service->ruleName,
                code: $service->code,
                name: $service->name,
                mode: $service->mode,
                declaredValueUsd: null,
                declaredValueNote: SimulatedSpecialService::HYPOTHETICAL_DECLARED_VALUE_NOTE,
            );
        }, $plan->specialServices);
    }

    /**
     * Compute active, destination-capable candidate services through the shared
     * {@see CandidateServiceResolver} used by live quoting:
     *
     * - **Direct:** included when the method allows Direct and the direct
     *   carrier (or off-Amazon Amazon Shipping for non-Amazon orders) sells it.
     * - **Shopify:** included in real-Shipment mode only when the Shipment's
     *   originating connection is an active postage-selling Shopify connection;
     *   in hypothetical mode, included conditionally and labeled as Shopify-orders-only.
     * - **Amazon Buy Shipping:** never pinned to individual catalog services
     *   because Amazon receives no service filter and discovers offers at quote
     *   time; shown instead under Allowed Postage Sources.
     *
     * @return list<SimulatedCandidateService>
     */
    private function resolveCandidateServices(
        ShippingMethod $shippingMethod,
        AddressData $destination,
        ShippingRulePlan $plan,
        bool $isHypothetical,
        ?bool $originSellsShopify,
        bool $amazonShippingConnectionAvailable,
    ): array {
        $shippingMethod->loadMissing(['postageSources', 'carrierServices']);

        $defaultIds = $this->candidateServiceResolver->methodDefaultServiceIds($shippingMethod);
        $activeServices = $this->candidateServiceResolver->activeServicesForDestination(
            $shippingMethod,
            $destination,
            $plan,
            $defaultIds,
        );

        if ($activeServices->isEmpty()) {
            return [];
        }

        $addedByRules = $this->ruleIntroducedNamesByServiceId($plan, $defaultIds);

        $directEligibleIds = [];

        if ($shippingMethod->allowsSource(PostageSourceKind::Direct)) {
            $directServices = $this->candidateServiceResolver->servicesForSourceKind(
                $activeServices,
                $defaultIds,
                $plan,
                PostageSourceKind::Direct,
            );

            foreach ($directServices as $service) {
                if ($this->candidateServiceResolver->canDirectSourceSell($service, $amazonShippingConnectionAvailable)) {
                    $directEligibleIds[$service->id] = true;
                }
            }
        }

        $shopifyEligibleIds = [];
        $includeShopify = $shippingMethod->allowsSource(PostageSourceKind::Shopify)
            && ($isHypothetical || $originSellsShopify === true);

        if ($includeShopify) {
            $shopifyCandidates = $this->candidateServiceResolver->servicesForSourceKind(
                $activeServices,
                $defaultIds,
                $plan,
                PostageSourceKind::Shopify,
            );
            ['services' => $mappedShopifyServices] = $this->candidateServiceResolver->shopifyMappedServices($shopifyCandidates);

            foreach ($mappedShopifyServices as $service) {
                $shopifyEligibleIds[$service->id] = true;
            }
        }

        $candidates = [];

        foreach ($activeServices as $service) {
            $sourceKinds = [];

            if (isset($directEligibleIds[$service->id])) {
                $sourceKinds[] = PostageSourceKind::Direct;
            }

            if (isset($shopifyEligibleIds[$service->id])) {
                $sourceKinds[] = PostageSourceKind::Shopify;
            }

            if ($sourceKinds === []) {
                continue;
            }

            $candidates[] = new SimulatedCandidateService(
                carrierServiceId: $service->id,
                carrierName: $service->carrier->label(),
                serviceName: $service->name,
                isMethodDefault: in_array($service->id, $defaultIds, true),
                addedByRuleNames: array_values(array_unique($addedByRules[$service->id] ?? [])),
                sourceKinds: $sourceKinds,
                shopifyConditional: $isHypothetical && isset($shopifyEligibleIds[$service->id]),
                amazonShippingConditional: $isHypothetical
                    && isset($directEligibleIds[$service->id])
                    && $service->carrier->name === Carrier::AMAZON_SHIPPING,
            );
        }

        usort($candidates, function (SimulatedCandidateService $a, SimulatedCandidateService $b): int {
            if ($a->isMethodDefault !== $b->isMethodDefault) {
                return $a->isMethodDefault ? -1 : 1;
            }

            return strnatcasecmp($a->label(), $b->label());
        });

        return $candidates;
    }

    /**
     * @param  list<int>  $defaultIds
     * @return array<int, list<string>>
     */
    private function ruleIntroducedNamesByServiceId(ShippingRulePlan $plan, array $defaultIds): array
    {
        $addedByRules = [];

        foreach ($plan->routingRules as $routing) {
            if ($routing->shopifyAuto) {
                continue;
            }

            foreach ($routing->carrierServiceIds as $serviceId) {
                if (! in_array($serviceId, $defaultIds, true)) {
                    $addedByRules[$serviceId][] = $routing->ruleName;
                }
            }
        }

        foreach ($plan->alsoRateShopRules as $also) {
            foreach ($also->carrierServiceIds as $serviceId) {
                if (! in_array($serviceId, $defaultIds, true)) {
                    $addedByRules[$serviceId][] = $also->ruleName;
                }
            }
        }

        return $addedByRules;
    }

    /**
     * @return list<array{kind: PostageSourceKind, label: string, scope: string, otdr: ?string, activeForOrder: ?bool, note: ?string}>
     */
    private function buildAllowedPostageSources(
        ShippingMethod $shippingMethod,
        bool $isHypothetical,
        ?bool $originSellsShopify,
        ?bool $originSellsAmazon,
    ): array {
        $shippingMethod->loadMissing('postageSources');

        return $shippingMethod->postageSources
            ->sortBy(fn (ShippingMethodPostageSource $source): string => $source->source_kind->label())
            ->map(function (ShippingMethodPostageSource $source) use ($isHypothetical, $originSellsShopify, $originSellsAmazon): array {
                $otdr = $source->otdr_protection_orders?->isNotEmpty()
                    ? $source->otdr_protection_orders
                        ->map(fn (OtdrProtectedOrders $kind): string => $kind->getLabel())
                        ->join(', ')
                    : null;

                [$activeForOrder, $note] = match ($source->source_kind) {
                    PostageSourceKind::Direct => [true, null],
                    PostageSourceKind::Amazon => $isHypothetical
                        ? [null, 'Only for orders from a postage-selling Amazon connection (discovers available services at quote time).']
                        : ($originSellsAmazon === true
                            ? [true, 'Asked without a service filter — Amazon discovers available services at quote time.']
                            : [false, 'Not asked for this order (did not come from a postage-selling Amazon connection).']),
                    PostageSourceKind::Shopify => $isHypothetical
                        ? [null, 'Only for orders from a postage-selling Shopify connection.']
                        : ($originSellsShopify === true
                            ? [true, null]
                            : [false, 'Not asked for this order (did not come from a postage-selling Shopify connection).']),
                };

                return [
                    'kind' => $source->source_kind,
                    'label' => $source->source_kind->label(),
                    'scope' => $source->allowsUnlistedServices()
                        ? ($source->source_kind->unlistedServicesLabel() ?? $source->source_kind->listedServicesLabel())
                        : $source->source_kind->listedServicesLabel(),
                    'otdr' => $otdr,
                    'activeForOrder' => $activeForOrder,
                    'note' => $note,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{ruleId: int, ruleName: string, groupLabel: string, groupValue: string, actionLabels: list<string>, outcome: string, outcomeLabel: string, conditionLabel: ?string, summary: string, sentence: string}>
     */
    private function buildTrace(ShippingRulePlan $plan): array
    {
        $ruleIds = array_map(
            fn (RuleTraceEntry $entry): int => $entry->ruleId,
            $plan->trace->entries,
        );

        $rulesById = $ruleIds === []
            ? collect()
            : ShippingRule::query()
                ->whereIn('id', $ruleIds)
                ->with([
                    'shippingMethods',
                    'clients',
                    'actions.targetServices.carrier',
                    'actions.targetCarriers',
                    'actions.targetSpecialServices',
                ])
                ->get()
                ->keyBy('id');

        return array_map(function (RuleTraceEntry $entry) use ($rulesById): array {
            $rule = $rulesById->get($entry->ruleId);

            return [
                'ruleId' => $entry->ruleId,
                'ruleName' => $entry->ruleName,
                'groupLabel' => $entry->group->getLabel(),
                'groupValue' => $entry->group->value,
                'actionLabels' => $entry->actionLabels,
                'outcome' => match ($entry->outcome) {
                    RuleConditionOutcome::Matched => 'matched',
                    RuleConditionOutcome::NotMatched => 'not_matched',
                    RuleConditionOutcome::Unreadable => 'unreadable',
                },
                'outcomeLabel' => match ($entry->outcome) {
                    RuleConditionOutcome::Matched => 'Matched',
                    RuleConditionOutcome::NotMatched => "Didn't match",
                    RuleConditionOutcome::Unreadable => 'Unreadable',
                },
                'conditionLabel' => $entry->conditionLabel,
                'summary' => $entry->summary(),
                'sentence' => $rule instanceof ShippingRule ? $rule->sentence() : $entry->ruleName,
            ];
        }, $plan->trace->entries);
    }

    /**
     * @return array<string, string>
     */
    private function buildContextSummary(
        RuleContext $context,
        ?ShippingMethod $shippingMethod,
        bool $isHypothetical,
        ?Package $packageDraft,
    ): array {
        $summary = [
            'Shipping method' => $shippingMethod instanceof ShippingMethod ? $shippingMethod->name : 'None assigned',
        ];

        if ((bool) $this->settings->get('multi_client_enabled', false)) {
            $summary['Client'] = $context->shipment->client instanceof Client
                ? $context->shipment->client->name
                : 'Unspecified (all-client rules only)';
        }

        $destinationParts = array_filter([
            $context->country,
            $context->region,
            $context->postalCode,
        ]);
        $summary['Destination'] = $destinationParts !== [] ? implode(', ', $destinationParts) : 'Unspecified';

        $addressLabel = $context->address->isResidential() ? 'Residential' : 'Commercial';

        if ($context->address->isPoBox()) {
            $addressLabel .= ' · PO Box';
        }

        if ($context->address->isMilitary()) {
            $addressLabel .= ' · Military';
        }

        $summary['Address type'] = $addressLabel;

        if ($context->package !== null && $context->package->weight !== null) {
            $weightText = $this->formatWeight((float) $context->package->weight);
            $summary['Package weight'] = ! $isHypothetical && $packageDraft !== null
                ? "{$weightText} (from Package Draft)"
                : $weightText;
        } else {
            $estimatedWeight = (float) $context->items->sum(
                fn (ShipmentItem $item): int|float => $item->quantity * ($item->product->weight ?? 0),
            );
            $weightText = $this->formatWeight($estimatedWeight);
            $summary['Package weight'] = $isHypothetical
                ? 'Unspecified (0 lbs)'
                : "{$weightText} (estimated from items)";
        }

        if ($context->dimensionalWeight !== null) {
            $dim = $context->dimensionalWeight;
            $dimText = $dim->formattedRawDimensions().' in';

            if ($dim->isFlatRate) {
                $summary['Dimensions'] = "{$dimText} (flat rate)";
            } else {
                $summary['Dimensions'] = "{$dimText} ({$dim->dimWeight} lb DIM ÷".DimensionalWeight::STANDARD_DIVISOR.')';

                $effectiveText = $this->formatWeight($context->effectiveWeight());
                $dimExcess = $context->dimExcess();

                $summary['Effective weight'] = $dimExcess !== null && $dimExcess > 0
                    ? $effectiveText.' (+'.BillableWeight::format($dimExcess).' DIM excess)'
                    : $effectiveText;
            }
        }

        $orderValue = (float) ($context->shipment->value ?? 0);
        $currency = $context->shipment->currency ?: Shipment::DEFAULT_CURRENCY;
        $summary['Order value'] = $context->shipment->value !== null
            ? '$'.number_format($orderValue, 2).($currency !== 'USD' ? " {$currency}" : '')
            : '$0.00';

        $summary['Item count'] = (string) ((int) $context->items->sum('quantity'));

        if ($context->shipment->channel !== null) {
            $summary['Sales channel'] = $context->shipment->channel->name;
        }

        $amazonPrograms = AmazonOrderProgram::forShipment($context->shipment);

        if ($amazonPrograms !== []) {
            $summary['Amazon program'] = implode(', ', array_map(
                fn (AmazonOrderProgram $program): string => $program->getLabel(),
                $amazonPrograms,
            ));
        }

        return $summary;
    }

    /**
     * @return array{0: Collection<int, Carrier>, 1: Collection<int, CarrierService>}
     */
    private function loadReferencedCatalog(ShippingRulePlan $plan): array
    {
        $carrierIds = [];
        $serviceIds = [];

        foreach ([...$plan->hardBlocks, ...$plan->automationBlocks, ...$plan->priceLimits] as $exclusion) {
            array_push($carrierIds, ...$exclusion->carrierIds);
            array_push($serviceIds, ...$exclusion->carrierServiceIds);
        }

        foreach ($plan->routingRules as $routing) {
            array_push($serviceIds, ...$routing->carrierServiceIds);
        }

        foreach ($plan->alsoRateShopRules as $also) {
            array_push($serviceIds, ...$also->carrierServiceIds);
        }

        $carrierIds = array_values(array_unique($carrierIds));
        $serviceIds = array_values(array_unique($serviceIds));

        $carriers = $carrierIds === []
            ? collect()
            : Carrier::query()->whereIn('id', $carrierIds)->get()->keyBy('id');

        $services = $serviceIds === []
            ? collect()
            : CarrierService::query()->with('carrier')->whereIn('id', $serviceIds)->get()->keyBy('id');

        return [$carriers, $services];
    }

    /**
     * @param  Collection<int, Carrier>  $carriersById
     * @param  Collection<int, CarrierService>  $servicesById
     */
    private function describeExclusionTargets(
        RuleExclusion $exclusion,
        Collection $carriersById,
        Collection $servicesById,
        string $emptyFallback,
    ): string {
        $names = $this->targetNames($exclusion->carrierIds, $exclusion->carrierServiceIds, $carriersById, $servicesById);
        $source = $exclusion->kind !== null ? "sold through {$exclusion->kind->label()}" : null;

        if ($names !== []) {
            $label = ShippingRule::listed($names, 'or');

            return $source !== null ? "{$label} ({$source})" : $label;
        }

        return $source !== null ? ucfirst($source) : $emptyFallback;
    }

    /**
     * @param  Collection<int, Carrier>  $carriersById
     * @param  Collection<int, CarrierService>  $servicesById
     */
    private function describePriceLimitTargets(
        RuleExclusion $limit,
        Collection $carriersById,
        Collection $servicesById,
    ): string {
        $names = $this->targetNames($limit->carrierIds, $limit->carrierServiceIds, $carriersById, $servicesById);

        return $names !== [] ? ShippingRule::listed($names, 'or') : 'Any rate';
    }

    /**
     * @param  Collection<int, CarrierService>  $servicesById
     */
    private function describeRoutingTargets(RoutingRule $routing, Collection $servicesById): string
    {
        if ($routing->shopifyAuto) {
            return "Shopify's automatic choice";
        }

        return $this->describeServiceIds($routing->carrierServiceIds, $servicesById);
    }

    /**
     * @param  list<int>  $serviceIds
     * @param  Collection<int, CarrierService>  $servicesById
     */
    private function describeServiceIds(array $serviceIds, Collection $servicesById): string
    {
        $names = [];

        foreach ($serviceIds as $id) {
            $service = $servicesById->get($id);
            $names[] = $service instanceof CarrierService
                ? $service->displayName()
                : "Service #{$id}";
        }

        return $names !== [] ? ShippingRule::listed($names, 'or') : 'No services';
    }

    /**
     * @param  list<int>  $carrierIds
     * @param  list<int>  $serviceIds
     * @param  Collection<int, Carrier>  $carriersById
     * @param  Collection<int, CarrierService>  $servicesById
     * @return list<string>
     */
    private function targetNames(
        array $carrierIds,
        array $serviceIds,
        Collection $carriersById,
        Collection $servicesById,
    ): array {
        $names = [];

        foreach ($carrierIds as $id) {
            $carrier = $carriersById->get($id);
            $names[] = $carrier instanceof Carrier ? $carrier->label() : "Carrier #{$id}";
        }

        foreach ($serviceIds as $id) {
            $service = $servicesById->get($id);
            $names[] = $service instanceof CarrierService
                ? $service->displayName()
                : "Service #{$id}";
        }

        return $names;
    }

    private function resolveHypotheticalClient(?int $clientId): ?Client
    {
        if ($clientId !== null) {
            return Client::query()->find($clientId);
        }

        if ((bool) $this->settings->get('multi_client_enabled', false)) {
            return null;
        }

        return Client::query()->where('is_default', true)->first();
    }

    private function resolveHypotheticalLocation(?int $locationId): ?Location
    {
        if ($locationId !== null) {
            return Location::query()->find($locationId);
        }

        return Location::getDefault()
            ?? Location::query()->active()->first()
            ?? Location::query()->first();
    }

    private function cleanCode(?string $value): ?string
    {
        $cleaned = strtoupper(trim((string) $value));

        return $cleaned === '' ? null : $cleaned;
    }

    private function cleanString(?string $value): ?string
    {
        $cleaned = trim((string) $value);

        return $cleaned === '' ? null : $cleaned;
    }

    private function formatWeight(float $pounds): string
    {
        return rtrim(rtrim(number_format($pounds, 2), '0'), '.').' lbs';
    }
}
