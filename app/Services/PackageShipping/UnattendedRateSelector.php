<?php

namespace App\Services\PackageShipping;

use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\AlsoRateShopRule;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\DroppedRate;
use App\DataTransferObjects\Shipping\OfferRequirements;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RoutingRule;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\DataTransferObjects\Shipping\UnattendedRateSelection;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Enums\PreferFallback;
use App\Enums\RuleTraceEffect;
use App\Models\Package;
use App\Models\ShippingMethod;
use App\Services\AddressReferenceService;
use App\Services\Customs\CustomsTermsResolver;
use App\Services\InactiveCatalog;
use App\Services\PostageSources\PostageSourceResolver;
use App\Services\RateSelector;
use App\Services\RuleEvaluator;
use App\Services\ShippingRateService;
use Illuminate\Support\Collection;

/**
 * What automation may buy for a package, and why it bought nothing.
 *
 * Kept apart from {@see EloquentPackageShippingWorkflow}, which buys: every
 * rule the purchase enforces applies alike to what this selects and to what
 * the Ship page sends, because both reach it through the same path
 * (`project-review/05`).
 */
class UnattendedRateSelector
{
    private const ATTENDED_SHIPPING_REQUIRED = 'Attended Shipping Required';

    /**
     * Whether this call is automation deciding, rather than the Ship page
     * asking what it would decide. Only a decision writes its logs.
     */
    private bool $recording = true;

    public function __construct(
        private readonly ShippingRateService $shippingRateService,
        private readonly RuleEvaluator $ruleEvaluator,
        private readonly RateSelector $rateSelector,
        private readonly PostageSourceResolver $postageSourceResolver,
        private readonly CustomsTermsResolver $customsTerms,
        private readonly AddressReferenceService $addresses,
    ) {}

    /**
     * What automation may buy for this package, and what it refused to.
     *
     * Every unattended path arrives here — auto-ship from Pack and Manual Ship,
     * and batch ship through `GenerateLabelJob` — and every one of them leaves
     * through {@see RateSelector::selectForAutomation()}, which enforces the
     * shipping method's allowance for quoted services.
     *
     * Accepts a pre-evaluated {@see ShippingRulePlan} so callers evaluate rules
     * once per Package per operation.
     */
    public function select(Package $package, ?ShippingRulePlan $plan = null): UnattendedRateSelection
    {
        if ($plan === null) {
            // Read afresh when evaluating here: rules and the quote must see the
            // destination the database holds now.
            $package->load(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod']);
            $plan = $this->ruleEvaluator->planFor($package->shipment, $package);
        } else {
            $package->loadMissing(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod']);
        }

        return $this->decide(
            $package,
            $plan,
            quote: fn (): Collection => $this->shippingRateService->getShippingRates($package->id, $plan),
            blindOffers: fn (): Collection => $this->shippingRateService->blindPurchaseOffersFor($package, $plan),
        );
    }

    /**
     * What {@see select()} would decide, over rates the Ship page already
     * quoted, for its default highlight.
     *
     * Nothing is quoted again and nothing is logged as decided, because a page
     * render decides nothing.
     *
     * @param  Collection<int, RateResponse>  $quoted  Every rate quoted, before hard blocks
     */
    public function selectAmongQuoted(Package $package, ShippingRulePlan $plan, Collection $quoted): UnattendedRateSelection
    {
        $package->loadMissing(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod']);

        return $this->quietly(fn (): UnattendedRateSelection => $this->decide(
            $package,
            $plan,
            quote: fn (): Collection => $quoted,
            blindOffers: fn (): Collection => $this->shippingRateService->getBlindPurchaseOffers(),
            ratesInHand: true,
        ));
    }

    /**
     * {@see refusal()} for the Ship page's banner, without the logs a
     * decision writes.
     */
    public function refusalForPage(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        return $this->quietly(fn (): PackageShippingResult => $this->refusal($package, $selection));
    }

    /**
     * One structured line per automation decision, bought or declined: the
     * package, the outcome, and the trace. Rule identity and outcomes only,
     * never an address, postal code, order value, or item.
     */
    public function recordDecision(Package $package, UnattendedRateSelection $selection, ?PackageShippingResult $refusal = null): void
    {
        $rate = $selection->rate;
        $blindOffer = $selection->blindOffer;

        logger()->info('Shipping automation decided', [
            'package_id' => $package->id,
            'outcome' => match (true) {
                $rate !== null => 'rate',
                $blindOffer !== null => 'blind_purchase',
                default => 'declined',
            },
            'selected' => match (true) {
                $rate !== null => [
                    'source' => $rate->sourceKind()->value,
                    'carrier' => $rate->carrier,
                    'service' => $rate->serviceCode,
                    'carrier_service_id' => $rate->carrierServiceId,
                ],
                $blindOffer !== null => [
                    'source' => $blindOffer->source,
                    'selection' => $blindOffer->id(),
                ],
                default => null,
            },
            'decline' => $refusal?->title,
            'rules' => $selection->trace->toLogContext(),
        ]);
    }

    /**
     * @param  \Closure(): Collection<int, RateResponse>  $quote
     * @param  \Closure(): Collection<int, BlindPurchaseOffer>  $blindOffers
     * @param  bool  $ratesInHand  Whether `$quote` costs nothing (Ship page already quoted)
     */
    private function decide(Package $package, ShippingRulePlan $plan, \Closure $quote, \Closure $blindOffers, bool $ratesInHand = false): UnattendedRateSelection
    {
        $trace = $plan->trace;

        // Fail-safe: any unreadable condition or action declines before quoting.
        if ($plan->hasUnreadableRules()) {
            return UnattendedRateSelection::declinedForUnreadableRules($plan->unreadableRules)->withTrace($trace);
        }

        $method = $package->shipment->shippingMethod
            ?? throw new \LogicException('autoShip() refuses a shipment with no shipping method before selecting a rate.');

        // Hold for a person: unattended paths decline without quoting; the Ship
        // page already has rates in hand, so it counts guardrail effects on the
        // trace and highlights nothing.
        if ($plan->isHeld()) {
            if ($ratesInHand) {
                $quoted = $quote();
                $offered = $quoted->reject(fn (RateResponse $rate): bool => $plan->excludes($rate))->values();
                $inactive = InactiveCatalog::among($offered);
                $trace = $trace->countingOffers($plan, $quoted, $this->shippingRateService->getBlindPurchaseOffers(), $inactive);
            } else {
                $trace = $trace->markingHolds($plan);
            }

            return (new UnattendedRateSelection(
                rate: null,
                notAllowed: collect(),
                shippingMethodName: $method->name,
                attendedAlternativeAvailable: true,
                trace: $trace,
            ))->withholdingRules([], [], $plan->holdingRuleNames());
        }

        $sourceTermsDestination = $this->customsTerms->unverifiedSourceTermsDestination($package);

        /** @var Collection<int, BlindPurchaseOffer> $heldForSourceTerms */
        $heldForSourceTerms = collect();

        /** @var array<int, array<string, true>> $blindOffersWithheldByPriceLimits */
        $blindOffersWithheldByPriceLimits = [];

        $finish = function (UnattendedRateSelection $selection) use ($package, $heldForSourceTerms, $sourceTermsDestination, &$trace, &$blindOffersWithheldByPriceLimits): UnattendedRateSelection {
            if ($selection->rate !== null && $heldForSourceTerms->isNotEmpty()) {
                $this->log('info', 'Replaced a held blind purchase with a quoted purchase', [
                    'package_id' => $package->id,
                    'destination' => $sourceTermsDestination,
                    'held_sources' => $heldForSourceTerms->map(fn (BlindPurchaseOffer $offer): string => $offer->source)->unique()->values()->all(),
                ]);
            }

            return $selection->holdingBlindOffers($heldForSourceTerms, $sourceTermsDestination)
                ->withTrace($trace->withholdingBlindOffers(array_map(count(...), $blindOffersWithheldByPriceLimits)));
        };

        $holdBlind = function (BlindPurchaseOffer $offer) use ($sourceTermsDestination, $heldForSourceTerms): bool {
            if ($sourceTermsDestination === null) {
                return false;
            }

            if (! $heldForSourceTerms->contains(fn (BlindPurchaseOffer $other): bool => $other->id() === $offer->id())) {
                $heldForSourceTerms->push($offer);
            }

            return true;
        };

        $withholdingRules = [];
        $withheld = function (?RuleExclusion $rule) use (&$withholdingRules): bool {
            if ($rule === null) {
                return false;
            }

            $withholdingRules[$rule->ruleId] = $rule->ruleName;

            return true;
        };

        $blindOffersStoppedByPriceLimits = [];
        $withholdsBlindOffer = function (BlindPurchaseOffer $offer) use ($plan, $withheld, &$blindOffersStoppedByPriceLimits, &$blindOffersWithheldByPriceLimits): bool {
            $rule = $plan->withholdingRuleForBlindOffer($offer);

            if ($rule?->setsPriceLimit()) {
                $blindOffersStoppedByPriceLimits[$offer->sourceLabel] ??= $rule->ruleName;
                $blindOffersWithheldByPriceLimits[$rule->ruleId][$offer->id()] = true;
            }

            return $withheld($rule);
        };

        $requirements = $this->offerRequirementsFor($package);

        // Phase 2 runs lazily on first need (skipped when a top-priority blind
        // routing rule settles an unattended decision before quoting carriers).
        /** @var Collection<int, RateResponse>|null $quoted */
        $quoted = null;
        /** @var Collection<int, RateResponse>|null $withheldRates */
        $withheldRates = null;
        /** @var Collection<int, RateResponse>|null $rates */
        $rates = null;

        // Read once the quote is in hand: a commitment counts from the soonest
        // ship date among the carriers just quoted, the same deadline the Ship
        // page shows (`carrier-aware-deadlines/01`).
        $deadline = null;

        $ensureQuoted = function () use (&$quoted, &$withheldRates, &$rates, &$trace, &$deadline, $quote, $plan, $withheld, $package): void {
            if ($quoted !== null) {
                return;
            }

            $quoted = $quote();
            $deadline = $this->shippingRateService->deadlineFor($package);
            $offered = $quoted
                ->reject(fn (RateResponse $rate): bool => $plan->excludes($rate))
                ->values();
            $inactive = InactiveCatalog::among($offered);
            $trace = $trace->countingOffers($plan, $quoted, $this->shippingRateService->getBlindPurchaseOffers(), $inactive);
            [$withheldRates, $rates] = $offered->partition(fn (RateResponse $rate): bool => ! $inactive->includes($rate)
                && $withheld($plan->withholdingRuleFor($rate)));
            $withheldRates = $withheldRates->values();
            $rates = $rates->values();
        };

        /** @var Collection<int, BlindPurchaseOffer>|null $cachedBlindOffers */
        $cachedBlindOffers = null;
        $getBlindOffers = function () use (&$cachedBlindOffers, &$quoted, $blindOffers): Collection {
            if ($quoted !== null) {
                return $this->shippingRateService->getBlindPurchaseOffers();
            }

            return $cachedBlindOffers ??= $blindOffers();
        };

        $markOutrankedAfter = function (int $winningIndex) use ($plan, &$trace): void {
            for ($j = $winningIndex + 1, $total = count($plan->routingRules); $j < $total; $j++) {
                $trace = $trace->routing($plan->routingRules[$j]->ruleId, RuleTraceEffect::Outranked);
            }
        };

        // Phase 3a: Walk matching Prefer / Require rules in priority order.
        $routingCount = count($plan->routingRules);

        foreach ($plan->routingRules as $index => $routing) {
            $preferMissEffect = $index + 1 < $routingCount
                ? RuleTraceEffect::Passed
                : RuleTraceEffect::FellBack;

            if ($routing->isBlindChoice()) {
                $blindOutcome = $this->evaluateBlindRoutingRule(
                    $package,
                    $method,
                    $plan,
                    $routing,
                    $getBlindOffers,
                    $withholdsBlindOffer,
                    $holdBlind,
                );

                if ($blindOutcome instanceof BlindPurchaseOffer) {
                    $trace = $trace->routing($routing->ruleId, RuleTraceEffect::Preferred);
                    $markOutrankedAfter($index);

                    if ($ratesInHand) {
                        $ensureQuoted();
                    }

                    return $finish(new UnattendedRateSelection(
                        rate: null,
                        notAllowed: collect(),
                        shippingMethodName: $method->name,
                        blindOffer: $blindOutcome,
                        trace: $trace,
                        selectedByRuleId: $routing->ruleId,
                        selectedByRuleName: $routing->ruleName,
                    ));
                }

                if ($routing->required) {
                    $fallback = $blindOutcome instanceof PreferFallback ? $blindOutcome : PreferFallback::NotAllowed;
                    $trace = $trace->routing($routing->ruleId, RuleTraceEffect::HeldForPerson, $fallback);
                    $markOutrankedAfter($index);

                    if ($ratesInHand) {
                        $ensureQuoted();
                    }

                    return $finish(new UnattendedRateSelection(
                        rate: null,
                        notAllowed: collect(),
                        shippingMethodName: $method->name,
                        attendedAlternativeAvailable: true,
                        requiredRuleName: $routing->ruleName,
                        requiredRuleReason: $fallback->reason(),
                        trace: $trace,
                    ));
                }

                $trace = $blindOutcome instanceof PreferFallback
                    ? $trace->routing($routing->ruleId, $preferMissEffect, $blindOutcome)
                    : $trace->routing($routing->ruleId, $blindOutcome);

                continue;
            }

            if (! $routing->allowsForMethod($method)) {
                if ($routing->required) {
                    if ($ratesInHand) {
                        $ensureQuoted();
                    }

                    $fallback = PreferFallback::NotAllowed;
                    $trace = $trace->routing($routing->ruleId, RuleTraceEffect::HeldForPerson, $fallback);
                    $markOutrankedAfter($index);

                    return $finish(new UnattendedRateSelection(
                        rate: null,
                        notAllowed: collect(),
                        shippingMethodName: $method->name,
                        attendedAlternativeAvailable: true,
                        requiredRuleName: $routing->ruleName,
                        requiredRuleReason: $fallback->reason(),
                        trace: $trace,
                    ));
                }

                $trace = $trace->routing($routing->ruleId, RuleTraceEffect::DoesNothingOnMethod);

                continue;
            }

            $ensureQuoted();

            $targets = $rates->filter(fn (RateResponse $rate): bool => $routing->matchesRate($rate))->values();
            $preferred = $targets->isEmpty()
                ? null
                : $this->rateSelector->selectForAutomation(
                    $targets,
                    $deadline,
                    $method,
                    $requirements->requiringOnTime(),
                    $sourceTermsDestination,
                    extraAllowed: [$routing],
                );

            if ($preferred?->rate !== null) {
                $trace = $trace->routing($routing->ruleId, RuleTraceEffect::Preferred);
                $markOutrankedAfter($index);

                return $finish($preferred->selectedByRule($routing->ruleId, $routing->ruleName));
            }

            $fallback = $this->quotedRoutingFallback($routing, $quoted, $targets, $preferred);

            if ($routing->required) {
                $trace = $trace->routing($routing->ruleId, RuleTraceEffect::HeldForPerson, $fallback);
                $markOutrankedAfter($index);

                return $finish(new UnattendedRateSelection(
                    rate: null,
                    notAllowed: collect(),
                    shippingMethodName: $method->name,
                    attendedAlternativeAvailable: true,
                    requiredRuleName: $routing->ruleName,
                    requiredRuleReason: $fallback->reason(),
                    trace: $trace,
                ));
            }

            $trace = $trace->routing($routing->ruleId, $preferMissEffect, $fallback);
            $this->log('info', 'A Prefer routing rule had no qualifying on-time target for this package; continuing', [
                'package_id' => $package->id,
                'quoted_targets' => $targets->count(),
                'fallback' => $fallback->value,
                ...$routing->toLogContext(),
            ]);
        }

        // Phase 3b: Every matching routing rule was Prefer and fell through (or
        // none matched) -> rate-shop method defaults plus stacked Also rate-shop
        // services under the method's on-time / late-rate and OTDR policies.
        $ensureQuoted();

        $method->loadMissing('postageSources');
        $methodDefaultServiceIds = $method->activeDefaultCarrierServiceIds();

        /** @var list<AlsoRateShopRule> $activeAlsoRateShop */
        $activeAlsoRateShop = [];

        foreach ($plan->alsoRateShopRules as $alsoRule) {
            if (! $alsoRule->allowsForMethod($method)) {
                $trace = $trace->comparing($alsoRule->ruleId, RuleTraceEffect::DoesNothingOnMethod);
            } else {
                $activeAlsoRateShop[] = $alsoRule;
            }
        }

        // Rates quoted solely for a fallen-through Prefer rule (not on the
        // method's default list, not on an unlisted-services source row, and
        // not in any Also rate-shop rule) stay out of fallback rate shopping
        // without being misreported as "not allowed by shipping method".
        $isPreferOnly = function (RateResponse $rate) use ($plan, $method, $methodDefaultServiceIds, $activeAlsoRateShop): bool {
            if ($plan->routingRules === []) {
                return false;
            }

            $row = $method->postageSourceFor($rate->sourceKind());

            if ($row === null || $row->allowsUnlistedServices() || in_array($rate->carrierServiceId, $methodDefaultServiceIds, true)) {
                return false;
            }

            foreach ($activeAlsoRateShop as $alsoRule) {
                if ($alsoRule->matchesRate($rate)) {
                    return false;
                }
            }

            foreach ($plan->routingRules as $routing) {
                if ($routing->matchesRate($rate)) {
                    return true;
                }
            }

            return false;
        };

        [$preferOnlyRates, $rateShoppingRates] = $rates->partition($isPreferOnly);
        $rateShoppingRates = $rateShoppingRates->values();

        $selection = $this->rateSelector->selectForAutomation(
            $rateShoppingRates,
            $deadline,
            $method,
            $requirements,
            $sourceTermsDestination,
            $withheldRates,
            extraAllowed: $activeAlsoRateShop,
        );

        $boughtRate = $selection->rate;
        $boughtIsExtra = $boughtRate?->carrierServiceId !== null
            && ! in_array($boughtRate->carrierServiceId, $methodDefaultServiceIds, true);

        foreach ($activeAlsoRateShop as $alsoRule) {
            $competed = $rateShoppingRates->contains(fn (RateResponse $rate): bool => $alsoRule->matchesRate($rate));

            if ($boughtRate !== null && $boughtIsExtra && $alsoRule->matchesRate($boughtRate)) {
                $trace = $trace->comparing($alsoRule->ruleId, RuleTraceEffect::ComparedBought);
            } elseif ($competed) {
                $trace = $trace->comparing($alsoRule->ruleId, RuleTraceEffect::Compared);
            }
        }

        if ($selection->rate === null) {
            $excludePreferOnlyBlind = fn (BlindPurchaseOffer $offer): bool => $plan->excludesBlindOffer($offer)
                || ($offer->carrierServiceId !== null && ! in_array($offer->carrierServiceId, $methodDefaultServiceIds, true));

            $sole = $this->shippingRateService->soleBlindPurchaseOfferForAutomation(
                $package->id,
                $excludePreferOnlyBlind,
            );

            if ($sole !== null && ! $withholdsBlindOffer($sole) && ! $holdBlind($sole)) {
                return $finish(new UnattendedRateSelection(
                    rate: null,
                    notAllowed: $selection->notAllowed,
                    shippingMethodName: $selection->shippingMethodName,
                    blindOffer: $sole,
                    trace: $trace,
                ));
            }
        }

        $selection = $finish(new UnattendedRateSelection(
            rate: $selection->rate,
            notAllowed: $selection->notAllowed,
            shippingMethodName: $selection->shippingMethodName,
            attendedAlternativeAvailable: $selection->attendedAlternativeAvailable
                || $preferOnlyRates->isNotEmpty()
                || $this->shippingRateService->getBlindPurchaseOffers($plan->excludesBlindOffer(...))->isNotEmpty(),
            late: $selection->late,
            unprotected: $selection->unprotected,
            requirements: $selection->requirements,
            deadlineMissing: $selection->deadlineMissing,
            contentRestricted: $selection->contentRestricted,
            deactivated: $selection->deactivated,
            heldForSourceTerms: $selection->heldForSourceTerms,
            sourceTermsDestination: $selection->sourceTermsDestination,
            withheldByRules: $selection->withheldByRules,
        ));

        // A rule may have withheld the very rates that meet the method's
        // requirements, as a price limit does the fast ones. The refusal then
        // says so rather than that no rate meets them.
        if ($selection->rate === null && $selection->blindOffer === null
            && $selection->refusedForRequirements() && ($withheldRates?->isNotEmpty() ?? false)) {
            $qualifyingWithheld = $this->rateSelector->acceptableIgnoringRules(
                $withheldRates,
                $deadline,
                $method,
                $requirements,
                $sourceTermsDestination,
                $activeAlsoRateShop,
            );

            if ($qualifyingWithheld->isNotEmpty()) {
                $selection = $selection->withQualifyingWithheld(
                    $qualifyingWithheld,
                    $qualifyingWithheld->every(fn (RateResponse $rate): bool => $plan->withholdingRuleFor($rate)?->setsPriceLimit() ?? false),
                );
            }
        }

        return $selection->rate === null && $selection->blindOffer === null
            ? $selection->withholdingRules(array_values($withholdingRules), $blindOffersStoppedByPriceLimits)
            : $selection;
    }

    /**
     * Evaluate a Prefer / Require rule targeting a Shopify blind purchase
     * (either Shopify's automatic choice or one Shopify-mapped service).
     *
     * @param  \Closure(): Collection<int, BlindPurchaseOffer>  $getBlindOffers
     * @param  \Closure(BlindPurchaseOffer): bool  $withholdsBlindOffer
     * @param  \Closure(BlindPurchaseOffer): bool  $holdBlind
     */
    private function evaluateBlindRoutingRule(
        Package $package,
        ShippingMethod $method,
        ShippingRulePlan $plan,
        RoutingRule $routing,
        \Closure $getBlindOffers,
        \Closure $withholdsBlindOffer,
        \Closure $holdBlind,
    ): BlindPurchaseOffer|PreferFallback|RuleTraceEffect {
        if (! $routing->allowsForMethod($method)) {
            $this->log('debug', 'Skipped a routing rule naming a blind purchase the shipping method does not allow', [
                'package_id' => $package->id,
                'shipping_method_id' => $method->id,
                ...$routing->toLogContext(),
            ]);

            return $routing->required ? PreferFallback::NotAllowed : RuleTraceEffect::DoesNothingOnMethod;
        }

        $offer = $getBlindOffers()->first(fn (BlindPurchaseOffer $candidate): bool => $routing->matchesBlindOffer($candidate));

        if ($offer === null) {
            return PreferFallback::NotOffered;
        }

        if ($plan->excludesBlindOffer($offer) || $withholdsBlindOffer($offer)) {
            return PreferFallback::ExcludedByRules;
        }

        if ($holdBlind($offer)) {
            return PreferFallback::HeldForDutiesTerms;
        }

        return $offer;
    }

    /**
     * Why a quoted Prefer / Require rule had no qualifying on-time offer.
     *
     * @param  Collection<int, RateResponse>  $quoted  Every rate quoted, before hard blocks
     * @param  Collection<int, RateResponse>  $targets  Its targets among surviving rates
     */
    private function quotedRoutingFallback(
        RoutingRule $routing,
        Collection $quoted,
        Collection $targets,
        ?UnattendedRateSelection $preferred,
    ): PreferFallback {
        return match (true) {
            ! $quoted->contains(fn (RateResponse $rate): bool => $routing->matchesRate($rate)) => PreferFallback::NotOffered,
            $targets->isEmpty() || $preferred === null => PreferFallback::ExcludedByRules,
            $preferred->deadlineMissing || ($preferred->late?->isNotEmpty() ?? false) => PreferFallback::NoneOnTime,
            $preferred->unprotected?->isNotEmpty() ?? false => PreferFallback::NoneProtected,
            $preferred->notAllowedAnything() => PreferFallback::NotAllowed,
            $preferred->heldForSourceTermsAnything() => PreferFallback::HeldForDutiesTerms,
            default => PreferFallback::NotBuyable,
        };
    }

    /**
     * Run this without writing the logs a decision writes.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function quietly(\Closure $callback): mixed
    {
        $recording = $this->recording;
        $this->recording = false;

        try {
            return $callback();
        } finally {
            $this->recording = $recording;
        }
    }

    /**
     * A log a decision writes, and a page render does not.
     *
     * @param  'debug'|'info'|'warning'  $level
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context): void
    {
        if ($this->recording) {
            logger()->{$level}($message, $context);
        }
    }

    /**
     * What the order's shipping method requires of the rate automation buys
     * for it. OTDR protection is only ever required of Amazon's own orders.
     */
    private function offerRequirementsFor(Package $package): OfferRequirements
    {
        return OfferRequirements::forShipment(
            $package->shipment,
            $this->postageSourceResolver->isAmazonOrder($package),
        );
    }

    /**
     * Why nothing was bought, in words an operator can act on.
     */
    public function refusal(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        $refusal = $this->refusalNamingRules($package, $selection);

        $shortForm = $selection->trace->shortForm();

        return $shortForm === null ? $refusal : $refusal->withMessageAppended($shortForm);
    }

    private function refusalNamingRules(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        $refusal = $this->refusalForSelection($package, $selection);

        if (! $selection->withheldByRulesAnything() || $selection->hasUnreadableRules() || $selection->heldByRequiredRule()) {
            return $refusal;
        }

        $this->log('info', 'Declined an automated purchase a shipping rule withheld or held for a person', [
            'package_id' => $package->id,
            'rules' => [...$selection->holdingRuleNames, ...$selection->withholdingRuleNames],
        ]);

        $generic = $refusal->title === self::ATTENDED_SHIPPING_REQUIRED;

        // A specific reason, such as no on-time rate, is what stopped the
        // purchase, so it leads. The rules that also withheld offers are
        // named once, by the trace refusal() appends, rather than first.
        if (! $generic && $selection->trace->shortForm() !== null) {
            return PackageShippingResult::attendedSelectionRequired(
                (string) $refusal->title,
                trim((string) $refusal->message.' '.$selection->blindPriceLimitNote()),
            );
        }

        return PackageShippingResult::attendedSelectionRequired(
            $generic ? ($selection->heldForPersonOnly() ? 'Held for a Person' : 'Not Bought Automatically') : (string) $refusal->title,
            $selection->ruleDeclineReason().' '
            .($generic ? 'A person can still buy it from the Ship page.' : (string) $refusal->message),
        );
    }

    private function refusalForSelection(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        if ($selection->hasUnreadableRules()) {
            $this->log('warning', 'Declined an automated purchase because a shipping rule cannot be checked', [
                'package_id' => $package->id,
                'rules' => array_map(fn (UnreadableRule $rule): array => [
                    'shipping_rule_id' => $rule->ruleId,
                    'condition_type' => $rule->conditionType,
                    'action_type' => $rule->actionType,
                ], $selection->unreadableRules),
            ]);

            return PackageShippingResult::attendedSelectionRequired(
                'Shipping Rule Can\'t Be Checked',
                implode(' ', array_map(fn (UnreadableRule $rule): string => $rule->message(), $selection->unreadableRules))
                .' Automation does not buy while it can\'t tell what the rule would do. '
                .'Fix or disable the rule, or ship this package from the Ship page, where a person chooses the rate.',
            );
        }

        if ($selection->heldByRequiredRule()) {
            $this->log('info', 'Declined an automated purchase because a Require routing rule had no qualifying target', [
                'package_id' => $package->id,
                'rule' => $selection->requiredRuleName,
                'reason' => $selection->requiredRuleReason,
            ]);

            return PackageShippingResult::attendedSelectionRequired(
                'Held for a Person',
                "Held for a person by rule “{$selection->requiredRuleName}”: {$selection->requiredRuleReason}. "
                .'A person can still buy it from the Ship page.',
            );
        }

        if (! $selection->attendedAlternativeAvailable
            && ($dropped = $this->shippingRateService->droppedRatesFor($package->id)) !== []) {
            return PackageShippingResult::failed(
                'Customs Terms',
                implode(' ', array_map(fn (DroppedRate $notice): string => rtrim($notice->reason, '.').'.', $dropped)),
            );
        }

        if (! $selection->attendedAlternativeAvailable) {
            if ($selection->deactivatedAnything()) {
                return $this->onlyInactiveServices($package, $selection);
            }

            $reasons = array_values(array_unique(array_column($this->shippingRateService->getExclusions(), 'reason')));

            return PackageShippingResult::failed(
                'Shipping Error',
                $reasons === [] ? 'No shipping rates available for this package.' : implode(' ', $reasons),
            );
        }

        if ($selection->contentRestrictedAnything()) {
            $this->log('info', 'Withheld a content-restricted rate from automated purchase', [
                'package_id' => $package->id,
                'content_restricted' => $selection->contentRestrictedSummary(),
            ]);
        }

        if ($selection->deactivatedAnything()) {
            $this->log('info', 'Refused a rate for a deactivated service or carrier', [
                'package_id' => $package->id,
                'deactivated' => $selection->deactivatedSummary(),
            ]);
        }

        if ($selection->heldForSourceTermsAnything()) {
            $this->log('info', 'Held source-decided postage from automated purchase into a destination whose duties terms are unverified', [
                'package_id' => $package->id,
                'destination' => $selection->sourceTermsDestination,
                'held' => $selection->heldForSourceTermsSummary(),
            ]);
        }

        if ($selection->refusedForRequirements()) {
            return $this->refusedForMethodRequirements($package, $selection);
        }

        if (! $selection->notAllowedAnything() && $selection->heldForSourceTermsAnything()) {
            return PackageShippingResult::attendedSelectionRequired(
                'Source Decides Duties Terms',
                "This package was offered {$selection->heldForSourceTermsSummary()}, but the source decides the duties terms on a label to {$this->sourceTermsCountry($selection)}, "
                .'and PolyBag has not verified what it declares there, so automation does not buy it. '
                .$this->amazonShippingNote($selection)
                .$this->contentRestrictionNote($selection)
                .$this->deactivatedNote($selection)
                .$this->droppedRatesNote($package)
                .'Ship this package from the Ship page, where a person chooses it.',
            );
        }

        if (! $selection->notAllowedAnything() && $selection->contentRestrictedAnything()) {
            return PackageShippingResult::attendedSelectionRequired(
                'Content-Restricted Rates Only',
                'This package was quoted, but automation never buys '.$selection->contentRestrictedSummary()
                .': the service is valid only for restricted contents, and nothing in PolyBag vouches for what this package holds. '
                .$this->deactivatedNote($selection)
                .'Ship it from the Ship page, where a person checks the contents and chooses the rate.',
            );
        }

        if (! $selection->notAllowedAnything()) {
            return PackageShippingResult::attendedSelectionRequired(
                self::ATTENDED_SHIPPING_REQUIRED,
                'Auto Ship cannot purchase the available attended-only postage. Continue on the Ship page to review and confirm it.',
            );
        }

        $this->log('warning', 'Refused a rate for automated purchase because the shipping method does not allow it', [
            'package_id' => $package->id,
            'shipping_method' => $selection->shippingMethodName,
            'not_allowed' => $selection->notAllowedForLog(),
        ]);

        return PackageShippingResult::attendedSelectionRequired(
            'Not Allowed by Shipping Method',
            'This package was quoted, but '.$this->methodPhrase($selection).' does not allow automation to buy any service it was offered: '
            .$selection->notAllowedSummary().'. '
            .$this->contentRestrictionNote($selection)
            .$this->deactivatedNote($selection)
            .$this->sourceTermsNote($selection)
            .'Add the service to the shipping method or allow its source any service, or ship this package from the Ship page, where a person chooses the rate.',
        );
    }

    private function methodPhrase(UnattendedRateSelection $selection): string
    {
        return $selection->shippingMethodName !== null
            ? "the shipping method \"{$selection->shippingMethodName}\""
            : 'the shipping method';
    }

    private function contentRestrictionNote(UnattendedRateSelection $selection): string
    {
        return $selection->contentRestrictedAnything()
            ? 'Automation also never buys '.$selection->contentRestrictedSummary()
                .', which is valid only for restricted contents nothing in PolyBag vouches for. '
            : '';
    }

    private function deactivatedNote(UnattendedRateSelection $selection): string
    {
        return $selection->deactivatedAnything()
            ? 'Nothing buys '.$selection->deactivatedSummary()
                .', because the service or its carrier is inactive. '
            : '';
    }

    private function onlyInactiveServices(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        $this->log('info', 'Every rate quoted names a deactivated service or carrier', [
            'package_id' => $package->id,
            'deactivated' => $selection->deactivatedSummary(),
        ]);

        return PackageShippingResult::failed(
            'Inactive Services Only',
            'This package was quoted only '.$selection->deactivatedSummary()
            .', and the service or its carrier is inactive, so nothing can buy it. '
            .'Reactivate it under Carriers or Carrier Services, or give the shipment a shipping method that lists an active service.',
        );
    }

    private function sourceTermsNote(UnattendedRateSelection $selection): string
    {
        return $selection->heldForSourceTermsAnything()
            ? 'Automation also never buys '.$selection->heldForSourceTermsSummary()
                ." into {$this->sourceTermsCountry($selection)}, because the source decides the duties terms and PolyBag has not verified what it declares there. "
                .$this->amazonShippingNote($selection)
            : '';
    }

    private function amazonShippingNote(UnattendedRateSelection $selection): string
    {
        return $selection->heldAmazonShipping()
            ? 'PolyBag cannot set duties terms on Amazon Shipping, which ships within the continental US only. '
            : '';
    }

    private function droppedRatesNote(Package $package): string
    {
        $dropped = $this->shippingRateService->droppedRatesFor($package->id);

        return $dropped === []
            ? ''
            : implode(' ', array_map(fn (DroppedRate $notice): string => rtrim($notice->reason, '.').'.', $dropped)).' ';
    }

    private function sourceTermsCountry(UnattendedRateSelection $selection): string
    {
        $code = (string) $selection->sourceTermsDestination;

        return $this->addresses->getCountryOptions()[$code] ?? $code;
    }

    private function refusedForMethodRequirements(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        $requirements = $selection->requirements ?? OfferRequirements::none();
        $refusedLate = $selection->late?->isNotEmpty() ?? false;
        $refusedUnprotected = $selection->unprotected?->isNotEmpty() ?? false;

        $missing = match (true) {
            $refusedLate && $refusedUnprotected => 'arrives on time and is OTDR-protected',
            $refusedLate => 'arrives by the due-by date',
            default => 'is OTDR-protected',
        };

        $method = "The shipping method \"{$requirements->shippingMethodName}\"";

        if ($selection->deadlineMissing) {
            $this->log('info', 'Refused every rate for an Amazon order that requires on-time delivery but has no due-by date', [
                'package_id' => $package->id,
            ]);

            return PackageShippingResult::attendedSelectionRequired(
                'No Due-By Date',
                "{$method} requires on-time delivery, but this order has no due-by date to check a rate against. "
                .'Ship it from the Ship page, where a person chooses the rate, or give its shipping method a delivery commitment.',
            );
        }

        $this->log('info', 'Refused every rate under the shipping method\'s offer requirements', [
            'package_id' => $package->id,
            'shipping_method' => $requirements->shippingMethodName,
            'requires_on_time' => $requirements->onTime,
            'requires_otdr_protection' => $requirements->otdrProtection,
            'late' => $selection->late?->count() ?? 0,
            'unprotected' => $selection->unprotected?->count() ?? 0,
        ]);

        if ($selection->qualifyingWithheldAnything()) {
            return $this->qualifyingRatesWithheld($selection, lcfirst($method), $refusedLate, $refusedUnprotected);
        }

        $allowed = $selection->notAllowedAnything() ? 'Allowed ' : '';
        $scope = $selection->notAllowedAnything()
            ? 'none of the rates it allows automation to buy does. Not allowed: '
                .$selection->notAllowedSummary().'.'
            : "none of this package's rates does.";

        return PackageShippingResult::attendedSelectionRequired(
            match (true) {
                $refusedLate && $refusedUnprotected => "No {$allowed}On-Time, Protected Rates",
                $refusedLate => "No {$allowed}On-Time Rates",
                default => "No {$allowed}OTDR-Protected Rates",
            },
            "{$method} requires a rate that {$missing}, and {$scope} "
            .$this->contentRestrictionNote($selection)
            .$this->deactivatedNote($selection)
            .$this->sourceTermsNote($selection)
            .'Ship it from the Ship page, where a person chooses the rate, or change the requirement on the shipping method.',
        );
    }

    /**
     * Rates met the shipping method's requirements and a rule kept every one
     * of them from automation: "FedEx 2Day® ($97.35) arrives by the due-by
     * date, but it is over a price limit set by a shipping rule." The rule is
     * named once, by the trace {@see refusal()} appends.
     */
    private function qualifyingRatesWithheld(UnattendedRateSelection $selection, string $method, bool $refusedLate, bool $refusedUnprotected): PackageShippingResult
    {
        $one = $selection->qualifyingWithheld?->count() === 1;
        $byPriceLimits = $selection->qualifyingWithheldByPriceLimitsOnly;

        $meets = match (true) {
            $refusedLate && $refusedUnprotected => $one ? 'arrives on time and is OTDR-protected' : 'arrive on time and are OTDR-protected',
            $refusedLate => $one ? 'arrives by the due-by date' : 'arrive by the due-by date',
            default => $one ? 'is OTDR-protected' : 'are OTDR-protected',
        };

        $withheld = $byPriceLimits
            ? ($one ? 'it is over a price limit set by a shipping rule' : 'they are over a price limit set by a shipping rule')
            : ($one ? 'a shipping rule keeps it from automatic purchase' : 'shipping rules keep them from automatic purchase');

        $nextStep = $byPriceLimits
            ? 'Buy it from the Ship page, where a person chooses the rate, or raise the limit on the rule.'
            : 'Buy it from the Ship page, where a person chooses the rate, or change the rule.';

        return PackageShippingResult::attendedSelectionRequired(
            match (true) {
                $byPriceLimits && $refusedLate => 'On-Time Rates Over Price Limit',
                $byPriceLimits => 'Protected Rates Over Price Limit',
                $refusedLate => 'On-Time Rates Withheld by Rules',
                default => 'Protected Rates Withheld by Rules',
            },
            "{$selection->qualifyingWithheldSummary()} {$meets}, as {$method} requires, but {$withheld}. "
            .$nextStep,
        );
    }
}
