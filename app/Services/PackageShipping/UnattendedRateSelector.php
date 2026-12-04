<?php

namespace App\Services\PackageShipping;

use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\DroppedRate;
use App\DataTransferObjects\Shipping\OfferRequirements;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleEvaluationResult;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\RulePreference;
use App\DataTransferObjects\Shipping\UnattendedRateSelection;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Enums\AutomationSelectionMode;
use App\Enums\PreferFallback;
use App\Enums\RuleTraceEffect;
use App\Models\Package;
use App\Models\ShippingMethod;
use App\Services\AddressReferenceService;
use App\Services\Customs\CustomsTermsResolver;
use App\Services\InactiveCatalog;
use App\Services\PostageSources\MethodSourceAllowance;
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
        private readonly MethodSourceAllowance $allowance,
    ) {}

    /**
     * What automation may buy for this package, and what it refused to.
     *
     * Every unattended path arrives here — auto-ship from Pack and Manual Ship,
     * and batch ship through `GenerateLabelJob` — and every one of them leaves
     * through {@see RateSelector::selectForAutomation()}, which is the single
     * place the shipping method's allowance is enforced for quoted services
     * (`carrier-catalog-reset/13`). A blind
     * purchase follows a separate explicit-choice policy: a matching rule may
     * name it, or it may be inferred only when it is the ShippingMethod's sole
     * configured, package-eligible choice.
     *
     * Shipping rules apply in a fixed order (shipping-rules PRD decision 2):
     * every Never use, then every Don't buy automatically and Hold for a
     * person, then the highest-priority Try first, which buys only an on-time
     * target, then rate shopping. What those withheld is still a packer's to
     * buy, so a decline they caused names the rule and offers the Ship page.
     * Rate shopping skips a service the method excludes from rate shopping, a
     * Try first rule does not, and a decline that caused names the service
     * (PRD decision 1).
     *
     * A price limit is part of a Don't buy automatically rule. Within its
     * targets it withholds a rate whose quoted total is over the limit or
     * unknown, and every blind purchase, rule-chosen or sole choice, since a
     * blind purchase has no price (PRD decision 4). Shopify's own choice is
     * always within them. Packers still see and buy all of them.
     *
     * Either way, a connection that does not sell postage was never asked, so
     * nothing it would sell reaches automation (ADR-0006 decision 6).
     *
     * Postage whose source decides the duties terms — Amazon Buy Shipping,
     * Amazon Shipping on a connection, a Shopify blind purchase — is bought
     * only for a destination outside the EU, GB, NO and AU, until a test
     * purchase shows what the source declares there (ADR-0008 decision 5).
     * Both paths hold it, and a hold names the destination. A person can
     * still buy it from the Ship page.
     *
     * Deliberately not routed through {@see EloquentPackageShippingWorkflow::prepareRates()}. That builds the
     * attended view — where a service outside the allowance is *supposed* to appear, with
     * its price, for a packer to take responsibility for. Reading a choice off
     * the attended list is how the two would come to mean the same thing
     * again. Information flows the other way: the page's default highlight is
     * {@see selectAmongQuoted()}, this same decision over the rates it shows.
     */
    public function select(Package $package): UnattendedRateSelection
    {
        // Read afresh: the hold below, the rules and the quote must all see the
        // destination the database holds now, or a Shipment edited since this
        // Package was loaded would be held (or not) for the wrong country
        // while rate shopping, which reloads, quotes the right one.
        $package->load(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod']);

        return $this->decide(
            $package,
            $this->ruleEvaluator->evaluate($package->shipment, $package),
            quote: fn (): Collection => $this->shippingRateService->getShippingRates($package->id),
            // Asked without quoting, so a Try first rule's blind purchase is
            // bought without spending a quote on rates nobody will buy.
            blindOffers: fn (): Collection => $this->shippingRateService->blindPurchaseOffersFor($package),
        );
    }

    /**
     * What {@see select()} would decide, over rates the Ship page already
     * quoted, for its default highlight (shipping-rules PRD decision 5).
     *
     * The same decision, under the same rules, allowance, on-time ranking,
     * flags and limits, but nothing is quoted again: the rates are the page's,
     * and the blind offers are the ones that quote advertised. Nor is anything
     * logged as decided, because a page render decides nothing.
     *
     * @param  Collection<int, RateResponse>  $quoted  Every rate quoted, before Never use
     */
    public function selectAmongQuoted(Package $package, RuleEvaluationResult $ruleResult, Collection $quoted): UnattendedRateSelection
    {
        $package->loadMissing(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod']);

        return $this->quietly(fn (): UnattendedRateSelection => $this->decide(
            $package,
            $ruleResult,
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
     * One structured line per automation decision, bought or declined
     * (shipping-rules PRD decision 10): the package, the outcome and the
     * trace. Rule identity and outcomes only, never an address, postal code,
     * order value or item.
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
     * Rates arrive through `$quote`, called at most once and only once no rule
     * or blind purchase has settled it, and blind offers for a Try first rule
     * through `$blindOffers`.
     *
     * @param  \Closure(): Collection<int, RateResponse>  $quote
     * @param  \Closure(): Collection<int, BlindPurchaseOffer>  $blindOffers
     * @param  bool  $ratesInHand  Whether `$quote` costs nothing, so the trace counts offers even when a blind purchase settles it first
     */
    private function decide(Package $package, RuleEvaluationResult $ruleResult, \Closure $quote, \Closure $blindOffers, bool $ratesInHand = false): UnattendedRateSelection
    {
        $trace = $ruleResult->trace;

        // A rule nobody can check might have excluded, held or chosen
        // anything, so automation buys nothing rather than guess, and says
        // which rule (shipping-rules PRD decision 8). Before any quote: no
        // answer from a carrier changes that.
        if ($ruleResult->hasUnreadableRules()) {
            return UnattendedRateSelection::declinedForUnreadableRules($ruleResult->unreadableRules)->withTrace($trace);
        }

        $method = $package->shipment->shippingMethod
            ?? throw new \LogicException('autoShip() refuses a shipment with no shipping method before selecting a rate.');

        // An Also compare rule acts only on services the method lists as
        // *Only by rules*, through a source its Sold through allows, so one
        // that can compare none of them here does nothing, as the method
        // page and the editor say (`shipping-rules/09` decision 6). Read
        // once, and only when one matched.
        $onlyByRules = $ruleResult->comparisons === [] ? [] : $method->serviceIdsExcludedFromRateShopping();
        $comparing = [];

        foreach ($ruleResult->comparisons as $comparison) {
            if (! $this->allowance->comparesOn($comparison, $method, $onlyByRules)) {
                $trace = $trace->comparing($comparison->ruleId, RuleTraceEffect::DoesNothingOnMethod);
            } else {
                $comparing[] = $comparison;
            }
        }
        $sourceTermsDestination = $this->customsTerms->unverifiedSourceTermsDestination($package);

        /** @var Collection<int, BlindPurchaseOffer> $heldForSourceTerms */
        $heldForSourceTerms = collect();

        // The blind purchases automation would have bought, withheld by a
        // price-limit rule, by rule and offer: the only blind offers a price
        // limit's trace counts, since none has a price to be over it.
        /** @var array<int, array<string, true>> $blindOffersWithheldByPriceLimits */
        $blindOffersWithheldByPriceLimits = [];

        $finish = function (UnattendedRateSelection $selection) use ($package, $heldForSourceTerms, $sourceTermsDestination, &$trace, &$blindOffersWithheldByPriceLimits): UnattendedRateSelection {
            // A blind offer a rule or the sole-choice rule would have bought was
            // held, and rate shopping bought a direct or quoted rate instead:
            // said, so the swap is never silent.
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

        // A blind offer the rules would buy is held when the destination is
        // one whose source-decided terms nobody has verified.
        $holdBlind = function (BlindPurchaseOffer $offer) use ($sourceTermsDestination, $heldForSourceTerms): bool {
            if ($sourceTermsDestination === null) {
                return false;
            }

            if (! $heldForSourceTerms->contains(fn (BlindPurchaseOffer $other): bool => $other->id() === $offer->id())) {
                $heldForSourceTerms->push($offer);
            }

            return true;
        };

        // Every Don't buy automatically and Hold for a person rule that
        // withheld something a packer can still buy, for the decline reason.
        $withholdingRules = [];
        $holdingRules = [];
        $withheld = function (?RuleExclusion $rule) use (&$withholdingRules, &$holdingRules): bool {
            if ($rule === null) {
                return false;
            }

            if ($rule->everything) {
                $holdingRules[$rule->ruleId] = $rule->ruleName;
            } else {
                $withholdingRules[$rule->ruleId] = $rule->ruleName;
            }

            return true;
        };

        // A blind purchase automation would have bought, withheld by a Don't
        // buy automatically or Hold for a person rule. A price limit withholds
        // every one its targets match, and Shopify's own choice, since none
        // has a price to compare (shipping-rules PRD decision 4), and the
        // decline says so: the rule names no source.
        $blindOffersStoppedByPriceLimits = [];
        $withholdsBlindOffer = function (BlindPurchaseOffer $offer) use ($ruleResult, $withheld, &$blindOffersStoppedByPriceLimits, &$blindOffersWithheldByPriceLimits): bool {
            $rule = $ruleResult->withholdingRuleForBlindOffer($offer);

            if ($rule?->setsPriceLimit()) {
                $blindOffersStoppedByPriceLimits[$offer->sourceLabel] ??= $rule->ruleName;
                $blindOffersWithheldByPriceLimits[$rule->ruleId][$offer->id()] = true;
            }

            return $withheld($rule);
        };

        $preference = $ruleResult->preference;

        // A blind purchase is never held to the method's requirements: a rule
        // naming it, or its being the method's only choice, is the operator's
        // consent to an undated purchase, due-by date or not
        // (`project-review/20`). The method form says so.
        if ($preference?->isBlind()) {
            $blindOffer = $this->preferredBlindOffer($package, $method, $ruleResult, $preference, $blindOffers, $withholdsBlindOffer);

            // A rule cannot reach what a source decides the duties terms of
            // for a destination nobody has verified. Rate shopping goes on, as
            // it does when the offer is gone.
            if ($blindOffer instanceof BlindPurchaseOffer && ! $holdBlind($blindOffer)) {
                $trace = $trace->preferring($preference->ruleId, RuleTraceEffect::Preferred);

                // Bought without quoting. Where the rates were quoted
                // anyway, for the Ship page, the trace still counts what
                // each exclusion did to them.
                if ($ratesInHand) {
                    $quoted = $quote();
                    $trace = $trace->countingOffers(
                        $ruleResult,
                        $quoted,
                        $this->shippingRateService->getBlindPurchaseOffers(),
                        InactiveCatalog::among($quoted->reject(fn (RateResponse $rate): bool => $ruleResult->excludes($rate))->values()),
                    );
                }

                return new UnattendedRateSelection(
                    rate: null,
                    notAllowed: collect(),
                    blindOffer: $blindOffer,
                    trace: $trace,
                );
            }

            $trace = match (true) {
                $blindOffer instanceof BlindPurchaseOffer => $trace->preferring($preference->ruleId, RuleTraceEffect::FellBack, PreferFallback::HeldForDutiesTerms),
                $blindOffer instanceof PreferFallback => $trace->preferring($preference->ruleId, RuleTraceEffect::FellBack, $blindOffer),
                default => $trace->preferring($preference->ruleId, $blindOffer),
            };
        }

        $deadline = $package->shipment->getDeliverByDate();
        $requirements = $this->offerRequirementsFor($package);

        // Never use first, then Don't buy automatically and Hold for a
        // person: what is left is what automation may consider. What those
        // withheld is still a packer's to buy, so it is said to be there.
        $quoted = $quote();
        $offered = $quoted
            ->reject(fn (RateResponse $rate): bool => $ruleResult->excludes($rate))
            ->values();
        // A deactivated service is not withheld: nobody can buy it, the Ship
        // page grays it out, and rate shopping reports it as inactive.
        $inactive = InactiveCatalog::among($offered);
        $trace = $trace->countingOffers($ruleResult, $quoted, $this->shippingRateService->getBlindPurchaseOffers(), $inactive);
        [$withheldRates, $rates] = $offered->partition(fn (RateResponse $rate): bool => ! $inactive->includes($rate)
            && $withheld($ruleResult->withholdingRuleFor($rate)));
        $withheldRates = $withheldRates->values();
        $rates = $rates->values();

        // A Try first rule selects among its targets like any rate-shopped
        // offer, so a service outside the allowance is refused, but only an
        // on-time one wins. With none on time, quoted or allowed, rate shopping
        // decides, under the method's own late-rate policy: a Try first rule
        // never buys a late target over an on-time alternative
        // (shipping-rules PRD decision 2).
        if ($preference !== null && ! $preference->isBlind()) {
            $targets = $rates->filter(fn (RateResponse $rate): bool => $preference->matchesRate($rate))->values();
            $preferred = $targets->isEmpty()
                ? null
                : $this->rateSelector->selectForAutomation(
                    $targets,
                    $deadline,
                    $method,
                    $requirements->requiringOnTime(),
                    $sourceTermsDestination,
                    mode: AutomationSelectionMode::Preferring,
                );

            if ($preferred?->rate !== null) {
                $trace = $trace->preferring($preference->ruleId, RuleTraceEffect::Preferred);

                return $finish($preferred);
            }

            $fallback = $this->quotedPreferenceFallback($preference, $method, $quoted, $targets, $preferred);
            $trace = $fallback === null
                ? $trace->preferring($preference->ruleId, RuleTraceEffect::DoesNothingOnMethod)
                : $trace->preferring($preference->ruleId, RuleTraceEffect::FellBack, $fallback);

            $this->log('info', 'A Try first rule had no on-time, quoted and allowed target for this package; rate shopping instead', [
                'package_id' => $package->id,
                'quoted_targets' => $targets->count(),
                ...$preference->toLogContext(),
            ]);
        }

        $selection = $this->rateSelector->selectForAutomation(
            $rates,
            $deadline,
            $method,
            $requirements,
            $sourceTermsDestination,
            $withheldRates,
            AutomationSelectionMode::RateShopping,
            $comparing,
        );

        // An Also compare rule let its services compete only when a rate it
        // names survived the exclusions and holds; one whose service won is
        // named as what brought it in. One that an exclusion or a hold beat
        // keeps no effect, so a decline never says it let anything compete.
        $boughtRate = $selection->rate;
        $boughtOnlyByRules = $boughtRate?->carrierServiceId !== null && in_array($boughtRate->carrierServiceId, $onlyByRules, true);

        foreach ($comparing as $comparison) {
            $competed = $rates->contains(fn (RateResponse $rate): bool => $rate->carrierServiceId !== null
                && in_array($rate->carrierServiceId, $onlyByRules, true)
                && $comparison->matchesRate($rate));

            if ($boughtOnlyByRules && $comparison->matchesRate($boughtRate)) {
                $trace = $trace->comparing($comparison->ruleId, RuleTraceEffect::ComparedBought);
            } elseif ($competed) {
                $trace = $trace->comparing($comparison->ruleId, RuleTraceEffect::Compared);
            }
        }

        /** @var Collection<int, BlindPurchaseOffer> $blindOffersReservedForRules */
        $blindOffersReservedForRules = collect();

        if ($selection->rate === null) {
            // A blind purchase requesting a service the method excludes from
            // rate shopping is reserved for a Try first rule, like a rate for
            // it. Shopify's own choice names no service and is never reserved.
            $excludedFromRateShopping = $method->serviceIdsExcludedFromRateShopping();
            $reservesBlindOffer = fn (BlindPurchaseOffer $offer): bool => $offer->carrierServiceId !== null
                && in_array($offer->carrierServiceId, $excludedFromRateShopping, true);

            $blindOffer = $this->soleBlindOfferForRateShopping($package, $ruleResult, $reservesBlindOffer, $withholdsBlindOffer, $holdBlind, $blindOffersReservedForRules);

            if ($blindOffer && ! $holdBlind($blindOffer)) {
                return new UnattendedRateSelection(
                    rate: null,
                    notAllowed: $selection->notAllowed,
                    shippingMethodName: $selection->shippingMethodName,
                    blindOffer: $blindOffer,
                    trace: $trace,
                );
            }
        }

        $selection = $finish(new UnattendedRateSelection(
            rate: $selection->rate,
            notAllowed: $selection->notAllowed,
            shippingMethodName: $selection->shippingMethodName,
            // A blind offer only Don't buy automatically or Hold for a person
            // removed is still a packer's.
            attendedAlternativeAvailable: $selection->attendedAlternativeAvailable
                || $this->shippingRateService->getBlindPurchaseOffers($ruleResult->excludesBlindOffer(...))->isNotEmpty(),
            late: $selection->late,
            unprotected: $selection->unprotected,
            requirements: $selection->requirements,
            deadlineMissing: $selection->deadlineMissing,
            contentRestricted: $selection->contentRestricted,
            deactivated: $selection->deactivated,
            heldForSourceTerms: $selection->heldForSourceTerms,
            sourceTermsDestination: $selection->sourceTermsDestination,
            withheldByRules: $selection->withheldByRules,
            reservedForRules: $selection->reservedForRules,
            blindOffersReservedForRules: $blindOffersReservedForRules,
        ));

        return $selection->rate === null && $selection->blindOffer === null
            ? $selection->withholdingRules(array_values($withholdingRules), $blindOffersStoppedByPriceLimits, array_values($holdingRules))
            : $selection;
    }

    /**
     * The sole-choice blind purchase rate shopping may buy, before the hold
     * for source-decided duties terms, which the caller applies.
     *
     * The sole choice is found first as if no service were excluded from
     * rate shopping, so the flag is blamed only when it is what stopped the
     * purchase. Then, in the order rates are refused:
     *
     * - a Don't buy automatically or Hold for a person rule withholding it is
     *   named, as for a rate; a price limit withholds every blind purchase
     *   its targets match, and Shopify's own choice;
     * - a destination whose source-decided terms are unverified holds it,
     *   since a Try first rule could not buy it there either;
     * - otherwise a flagged service is reserved for rules and recorded.
     *
     * With no sole choice, a flagged offer leaves the count as a Never use
     * exclusion would, so it can't make the sole choice look like two:
     * Shopify's own choice beside a flagged service is the sole choice. Nothing
     * is recorded as reserved then. With two sources, or several offers left,
     * un-flagging the service would not let automation buy either.
     *
     * @param  \Closure(BlindPurchaseOffer): bool  $reservesBlindOffer
     * @param  \Closure(BlindPurchaseOffer): bool  $withholdsBlindOffer  Whether a Don't buy automatically or Hold for a person rule withholds it, recording the rule
     * @param  \Closure(BlindPurchaseOffer): bool  $holdBlind
     * @param  Collection<int, BlindPurchaseOffer>  $reservedForRules  Filled with the sole choice the flag reserved
     */
    private function soleBlindOfferForRateShopping(
        Package $package,
        RuleEvaluationResult $ruleResult,
        \Closure $reservesBlindOffer,
        \Closure $withholdsBlindOffer,
        \Closure $holdBlind,
        Collection $reservedForRules,
    ): ?BlindPurchaseOffer {
        $sole = $this->shippingRateService->soleBlindPurchaseOfferForAutomation(
            $package->id,
            $ruleResult->excludesBlindOffer(...),
        );

        if ($sole === null) {
            $sole = $this->shippingRateService->soleBlindPurchaseOfferForAutomation(
                $package->id,
                fn (BlindPurchaseOffer $offer): bool => $ruleResult->excludesBlindOffer($offer) || $reservesBlindOffer($offer),
            );

            return $sole === null || $withholdsBlindOffer($sole) ? null : $sole;
        }

        if ($withholdsBlindOffer($sole)) {
            return null;
        }

        if (! $reservesBlindOffer($sole)) {
            return $sole;
        }

        if ($holdBlind($sole)) {
            return null;
        }

        $reservedForRules->push($sole);

        return null;
    }

    /**
     * The blind purchase a Try first rule sold through Shopify names, if
     * automation may buy it here: the method's allowance permits it, no Never
     * use rule removed it and no Don't buy automatically or Hold for a person
     * rule withheld it. A matching price limit withholds it, since it has no
     * price to compare.
     *
     * The method excluding its service from rate shopping does not stop it: a
     * Try first rule is what that flag reserves the service for.
     *
     * Otherwise, for the trace, why not: the rule does nothing on this method,
     * or the reason it falls back to rate shopping.
     *
     * @param  \Closure(): Collection<int, BlindPurchaseOffer>  $blindOffers
     * @param  \Closure(BlindPurchaseOffer): bool  $withholdsBlindOffer  Whether a Don't buy automatically or Hold for a person rule withholds it, recording the rule
     */
    private function preferredBlindOffer(Package $package, ShippingMethod $method, RuleEvaluationResult $ruleResult, RulePreference $preference, \Closure $blindOffers, \Closure $withholdsBlindOffer): BlindPurchaseOffer|PreferFallback|RuleTraceEffect
    {
        $id = $preference->blindPurchaseId();

        if ($id === null || ! $this->allowance->permitsPreference($preference, $method)) {
            $this->log('debug', 'Skipped a Try first rule naming a blind purchase the shipping method does not allow', [
                'package_id' => $package->id,
                'shipping_method_id' => $method->id,
                ...$preference->toLogContext(),
            ]);

            return RuleTraceEffect::DoesNothingOnMethod;
        }

        $offer = $blindOffers()->first(fn (BlindPurchaseOffer $offer): bool => $offer->id() === $id);

        if ($offer === null) {
            return PreferFallback::NotOffered;
        }

        if ($ruleResult->excludesBlindOffer($offer) || $withholdsBlindOffer($offer)) {
            return PreferFallback::ExcludedByRules;
        }

        return $offer;
    }

    /**
     * Why a Try first rule naming quoted offers left nothing to buy, or null
     * when the method's allowance permits nothing it names, so it does nothing
     * on this method. Asked only once it has fallen back, so the allowance
     * check costs nothing on a package it decided.
     *
     * @param  Collection<int, RateResponse>  $quoted  Every rate quoted, before Never use
     * @param  Collection<int, RateResponse>  $targets  Its targets among what the exclusions left
     */
    private function quotedPreferenceFallback(RulePreference $preference, ShippingMethod $method, Collection $quoted, Collection $targets, ?UnattendedRateSelection $preferred): ?PreferFallback
    {
        if (! $this->allowance->permitsPreference($preference, $method)) {
            return null;
        }

        return match (true) {
            ! $quoted->contains(fn (RateResponse $rate): bool => $preference->matchesRate($rate)) => PreferFallback::NotOffered,
            $targets->isEmpty() || $preferred === null => PreferFallback::ExcludedByRules,
            $preferred->refusedForRequirements() || $preferred->deadlineMissing => PreferFallback::NoneOnTime,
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
     *
     * "No shipping rates available" is true of an empty rate list and false of
     * a package that was quoted three services none of which its shipping
     * method allows — and it sends whoever reads it to the carrier rather than
     * to the shipping method. A batch of several hundred is exactly where that
     * misdirection costs the most, so the refusal names itself.
     */
    public function refusal(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        $refusal = $this->refusalNamingRules($package, $selection);

        // The trace's short form, so a batch item or the Pack banner says
        // what every rule that applied did (shipping-rules PRD decision 10).
        $shortForm = $selection->trace->shortForm();

        return $shortForm === null ? $refusal : $refusal->withMessageAppended($shortForm);
    }

    private function refusalNamingRules(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        $refusal = $this->refusalForSelection($package, $selection);

        if (! $selection->withheldByRulesAnything() || $selection->hasUnreadableRules()) {
            return $refusal;
        }

        $this->log('info', 'Declined an automated purchase a shipping rule withheld or held for a person', [
            'package_id' => $package->id,
            'rules' => [...$selection->holdingRuleNames, ...$selection->withholdingRuleNames],
        ]);

        // The rule is the reason. Anything else that stood in the way is
        // said after it, so changing the rule alone is not expected to
        // release the package.
        $generic = $refusal->title === self::ATTENDED_SHIPPING_REQUIRED;

        return PackageShippingResult::attendedSelectionRequired(
            $generic ? ($selection->heldForPersonOnly() ? 'Held for a Person' : 'Not Bought Automatically') : (string) $refusal->title,
            $selection->ruleDeclineReason().' '
            .($generic ? 'A person can still buy it from the Ship page.' : (string) $refusal->message),
        );
    }

    private function refusalForSelection(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        if ($selection->hasUnreadableRules()) {
            $this->log('warning', 'Declined an automated purchase because a shipping rule has a condition that cannot be checked', [
                'package_id' => $package->id,
                'rules' => array_map(fn (UnreadableRule $rule): array => [
                    'shipping_rule_id' => $rule->ruleId,
                    'condition_type' => $rule->conditionType,
                ], $selection->unreadableRules),
            ]);

            return PackageShippingResult::attendedSelectionRequired(
                'Shipping Rule Can\'t Be Checked',
                implode(' ', array_map(fn (UnreadableRule $rule): string => $rule->message(), $selection->unreadableRules))
                .' Automation does not buy while it can\'t tell what the rule would do. '
                .'Fix or disable the rule, or ship this package from the Ship page, where a person chooses the rate.',
            );
        }

        // Rates the Shipment's customs terms ruled out are the reason, not a
        // carrier that quoted nothing: no duties terms for an EU destination,
        // or a carrier that cannot ship on the term the order resolved to
        // (ADR-0008 decisions 1 and 4). Only the Ship page reads the dropped
        // rates itself, so a batch row would otherwise say "no rates".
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

            // A carrier left out before it was rated says why: an address
            // line it cannot take (`release-polish/44`), or a required
            // service it lacks. Otherwise a batch row would only say "no rates".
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
                .$this->reservedForRulesNote($selection)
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
                .$this->reservedForRulesNote($selection)
                .'Ship it from the Ship page, where a person checks the contents and chooses the rate.',
            );
        }

        if (! $selection->notAllowedAnything() && $selection->reservedForRulesAnything()) {
            $this->log('info', 'Rate shopping skipped services the shipping method excludes from rate shopping', [
                'package_id' => $package->id,
                'shipping_method' => $selection->shippingMethodName,
                'reserved' => $selection->reservedForRulesSummary(),
            ]);

            return PackageShippingResult::attendedSelectionRequired(
                'Reserved for Shipping Rules',
                'This package was offered '.$selection->reservedForRulesSummary().', but '.$this->methodPhrase($selection)
                .' excludes it from rate shopping, so automation buys it only when a shipping rule picks it (Try first) or lets it compete (Also compare). '
                .$this->deactivatedNote($selection)
                .'Ship this package from the Ship page, where a person chooses the rate, or add a Try first or Also compare rule for the service.',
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
            .$this->reservedForRulesNote($selection)
            .'Add the service to the shipping method or allow its source any service, or ship this package from the Ship page, where a person chooses the rate.',
        );
    }

    /**
     * The shipping method, named, or what stands in for one.
     */
    private function methodPhrase(UnattendedRateSelection $selection): string
    {
        return $selection->shippingMethodName !== null
            ? "the shipping method \"{$selection->shippingMethodName}\""
            : 'the shipping method';
    }

    /**
     * A sentence naming the content-restricted rates beside another refusal,
     * so an operator changing the shipping method does not expect that to
     * release them. Nothing would.
     */
    private function contentRestrictionNote(UnattendedRateSelection $selection): string
    {
        return $selection->contentRestrictedAnything()
            ? 'Automation also never buys '.$selection->contentRestrictedSummary()
                .', which is valid only for restricted contents nothing in PolyBag vouches for. '
            : '';
    }

    /**
     * A sentence naming the deactivated services beside another refusal, so an
     * operator changing the shipping method does not expect that to release
     * them. Only reactivating them would.
     */
    private function deactivatedNote(UnattendedRateSelection $selection): string
    {
        return $selection->deactivatedAnything()
            ? 'Nothing buys '.$selection->deactivatedSummary()
                .', because the service or its carrier is inactive. '
            : '';
    }

    /**
     * A sentence naming the services rate shopping skipped beside another
     * refusal, so an operator does not expect fixing that one alone to have
     * automation buy them. Only a Try first or Also compare rule would.
     */
    private function reservedForRulesNote(UnattendedRateSelection $selection): string
    {
        return $selection->reservedForRulesAnything()
            ? 'Automation buys '.$selection->reservedForRulesSummary()
                .' only when a shipping rule picks it (Try first) or lets it compete (Also compare), because the shipping method excludes it from rate shopping. '
            : '';
    }

    /**
     * Every rate quoted names a deactivated service or carrier.
     *
     * Not an attended selection: the Ship page shows those rates grayed out
     * and the purchase refuses them, so sending the operator there would
     * leave them with nothing to choose. What helps is reactivating the
     * service or carrier, or a shipping method that lists an active one.
     */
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

    /**
     * A sentence naming what the destination held back beside another
     * refusal, so an operator changing the shipping method does not expect
     * that to release it. Only a person on the Ship page, or a verified source,
     * would.
     */
    private function sourceTermsNote(UnattendedRateSelection $selection): string
    {
        return $selection->heldForSourceTermsAnything()
            ? 'Automation also never buys '.$selection->heldForSourceTermsSummary()
                ." into {$this->sourceTermsCountry($selection)}, because the source decides the duties terms and PolyBag has not verified what it declares there. "
                .$this->amazonShippingNote($selection)
            : '';
    }

    /**
     * Why Amazon Shipping, sold on a connection, is among the held offers:
     * PolyBag sends it no duties terms, and it ships within the continental
     * US only, so it is not a service for these destinations anyway.
     */
    private function amazonShippingNote(UnattendedRateSelection $selection): string
    {
        return $selection->heldAmazonShipping()
            ? 'PolyBag cannot set duties terms on Amazon Shipping, which ships within the continental US only. '
            : '';
    }

    /**
     * What else the Shipment's customs terms ruled out. A held offer makes an
     * attended alternative available, which is why the refusal would
     * otherwise never mention it: with no EU duties terms set, setting them is
     * what lets a direct rate be bought unattended.
     */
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

    /**
     * Nothing met what the order's shipping method requires. Said as such,
     * because "no rates" would send the operator to the carrier when the rates
     * are right there on the Ship page, marked (`amazon-buy-shipping/17`).
     */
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

        // The requirements are checked only against allowed rates, so with a
        // service outside the allowance the honest claim is about allowed
        // rates alone: the other one may well have met them.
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
            .$this->reservedForRulesNote($selection)
            .'Ship it from the Ship page, where a person chooses the rate, or change the requirement on the shipping method.',
        );
    }
}
