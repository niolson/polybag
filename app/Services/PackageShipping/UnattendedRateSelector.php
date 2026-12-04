<?php

namespace App\Services\PackageShipping;

use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\DroppedRate;
use App\DataTransferObjects\Shipping\OfferRequirements;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleExclusion;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\DataTransferObjects\Shipping\UnattendedRateSelection;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Models\Package;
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
            quote: fn (): Collection => $this->shippingRateService->getShippingRates($package->id),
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
     * @param  bool  $ratesInHand  Whether `$quote` costs nothing (Ship page already quoted)
     */
    private function decide(Package $package, ShippingRulePlan $plan, \Closure $quote, bool $ratesInHand = false): UnattendedRateSelection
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

        $deadline = $package->shipment->getDeliverByDate();
        $requirements = $this->offerRequirementsFor($package);

        // Phase 2: Hard blocks (Everyone) first, then soft blocks (Automation
        // only) and price limits.
        $quoted = $quote();
        $offered = $quoted
            ->reject(fn (RateResponse $rate): bool => $plan->excludes($rate))
            ->values();
        $inactive = InactiveCatalog::among($offered);
        $trace = $trace->countingOffers($plan, $quoted, $this->shippingRateService->getBlindPurchaseOffers(), $inactive);
        [$withheldRates, $rates] = $offered->partition(fn (RateResponse $rate): bool => ! $inactive->includes($rate)
            && $withheld($plan->withholdingRuleFor($rate)));
        $withheldRates = $withheldRates->values();
        $rates = $rates->values();

        // Phase 3: Rate-shop surviving offers (Service Routing arrives in slice 02).
        $selection = $this->rateSelector->selectForAutomation(
            $rates,
            $deadline,
            $method,
            $requirements,
            $sourceTermsDestination,
            $withheldRates,
        );

        if ($selection->rate === null) {
            $sole = $this->shippingRateService->soleBlindPurchaseOfferForAutomation(
                $package->id,
                $plan->excludesBlindOffer(...),
            );

            if ($sole !== null && ! $withholdsBlindOffer($sole) && ! $holdBlind($sole)) {
                return new UnattendedRateSelection(
                    rate: null,
                    notAllowed: $selection->notAllowed,
                    shippingMethodName: $selection->shippingMethodName,
                    blindOffer: $sole,
                    trace: $trace,
                );
            }
        }

        $selection = $finish(new UnattendedRateSelection(
            rate: $selection->rate,
            notAllowed: $selection->notAllowed,
            shippingMethodName: $selection->shippingMethodName,
            attendedAlternativeAvailable: $selection->attendedAlternativeAvailable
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

        return $selection->rate === null && $selection->blindOffer === null
            ? $selection->withholdingRules(array_values($withholdingRules), $blindOffersStoppedByPriceLimits)
            : $selection;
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

        if (! $selection->withheldByRulesAnything() || $selection->hasUnreadableRules()) {
            return $refusal;
        }

        $this->log('info', 'Declined an automated purchase a shipping rule withheld or held for a person', [
            'package_id' => $package->id,
            'rules' => [...$selection->holdingRuleNames, ...$selection->withholdingRuleNames],
        ]);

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
}
