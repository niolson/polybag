<?php

namespace App\Services\PackageShipping;

use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\DroppedRate;
use App\DataTransferObjects\Shipping\OfferRequirements;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\UnattendedRateSelection;
use App\DataTransferObjects\Shipping\UnreadableRule;
use App\Models\Package;
use App\Services\AddressReferenceService;
use App\Services\Customs\CustomsTermsResolver;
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
     * through {@see RateSelector::selectForAutomation()}, which is the single
     * place the shipping method's allowance is enforced for quoted services
     * (`carrier-catalog-reset/13`). A blind
     * purchase follows a separate explicit-choice policy: a matching rule may
     * name it, or it may be inferred only when it is the ShippingMethod's sole
     * configured, package-eligible choice.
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
     * its price, for a packer to take responsibility for — and its
     * `selectedRateIndex` is a default highlight, not a decision. Reading a
     * choice off the attended list is how the two would come to mean the same
     * thing again.
     */
    public function select(Package $package): UnattendedRateSelection
    {
        // Read afresh: the hold below, the rules and the quote must all see the
        // destination the database holds now, or a Shipment edited since this
        // Package was loaded would be held (or not) for the wrong country
        // while rate shopping, which reloads, quotes the right one.
        $package->load(['location', 'packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod']);

        $ruleResult = $this->ruleEvaluator->evaluate($package->shipment, $package);

        // A rule nobody can check might have excluded, held or chosen
        // anything, so automation buys nothing rather than guess, and says
        // which rule (shipping-rules PRD decision 8). Before any quote: no
        // answer from a carrier changes that.
        if ($ruleResult->hasUnreadableRules()) {
            return UnattendedRateSelection::declinedForUnreadableRules($ruleResult->unreadableRules);
        }

        $method = $package->shipment->shippingMethod
            ?? throw new \LogicException('autoShip() refuses a shipment with no shipping method before selecting a rate.');
        $sourceTermsDestination = $this->customsTerms->unverifiedSourceTermsDestination($package);

        /** @var Collection<int, BlindPurchaseOffer> $heldForSourceTerms */
        $heldForSourceTerms = collect();
        $finish = function (UnattendedRateSelection $selection) use ($package, $heldForSourceTerms, $sourceTermsDestination): UnattendedRateSelection {
            // A blind offer a rule or the sole-choice rule would have bought was
            // held, and rate shopping bought a direct or quoted rate instead:
            // said, so the swap is never silent.
            if ($selection->rate !== null && $heldForSourceTerms->isNotEmpty()) {
                logger()->info('Replaced a held blind purchase with a quoted purchase', [
                    'package_id' => $package->id,
                    'destination' => $sourceTermsDestination,
                    'held_sources' => $heldForSourceTerms->map(fn (BlindPurchaseOffer $offer): string => $offer->source)->unique()->values()->all(),
                ]);
            }

            return $selection->holdingBlindOffers($heldForSourceTerms, $sourceTermsDestination);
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

        // A blind purchase is never held to the method's requirements: a rule
        // naming it, or its being the method's only choice, is the operator's
        // consent to an undated purchase, due-by date or not
        // (`project-review/20`). The method form says so.
        if ($ruleResult->hasPreSelectedBlindPurchase()) {
            $blindOffer = $this->shippingRateService
                ->blindPurchaseOffersFor($package)
                ->reject($ruleResult->excludesBlindOffer(...))
                ->first(fn (BlindPurchaseOffer $offer): bool => $offer->id() === $ruleResult->preSelectedBlindPurchaseId);

            // A rule cannot reach what a source decides the duties terms of
            // for a destination nobody has verified. Rate shopping goes on, as it does when the
            // offer is gone.
            if ($blindOffer && ! $holdBlind($blindOffer)) {
                return new UnattendedRateSelection(
                    rate: null,
                    notAllowed: collect(),
                    blindOffer: $blindOffer,
                );
            }
        }

        $deadline = $package->shipment->getDeliverByDate();
        $requirements = $this->offerRequirementsFor($package);

        // A rule naming a scope of quoted rates selects among them like any
        // rate-shopped offer, so a service outside the allowance is refused and named,
        // and a rate an *Exclude* rule matches is never in it
        // (`project-review/17`). A *Direct* rule's service is chosen this way
        // too, on a real quote with a price and a delivery date
        // (`project-review/18`). Never a blind purchase. A rule naming Amazon
        // buys from Amazon or not at all (`amazon-buy-shipping/19`); any other
        // scope with nothing quoted in it falls through to rate shopping.
        $quoted = null;

        if ($ruleResult->hasPreSelectedScope()) {
            $scope = $ruleResult->preSelectedScope;
            $quoted = $this->shippingRateService->getShippingRates($package->id);
            $rates = $quoted
                ->reject(fn (RateResponse $rate): bool => $ruleResult->excludes($rate))
                ->filter(fn (RateResponse $rate): bool => $scope->matches($rate))
                ->values();

            if ($rates->isNotEmpty() || $scope->strict) {
                if ($rates->isEmpty()) {
                    logger()->info('A shipping rule names a source that quoted nothing buyable for this package', [
                        'package_id' => $package->id,
                        ...$scope->toLogContext(),
                    ]);
                }

                return $finish($this->rateSelector->selectForAutomation($rates, $deadline, $method, $requirements, $sourceTermsDestination));
            }

            logger()->info('A shipping rule names a service no source quoted, or an Exclude rule removed, for this package; rate shopping instead', [
                'package_id' => $package->id,
                ...$scope->toLogContext(),
            ]);
        }

        $rates = $quoted ?? $this->shippingRateService->getShippingRates($package->id);

        if ($ruleResult->shouldFilterRates()) {
            $rates = $rates->reject(fn (RateResponse $rate): bool => $ruleResult->excludes($rate));
        }

        $selection = $this->rateSelector->selectForAutomation($rates, $deadline, $method, $requirements, $sourceTermsDestination);

        if ($selection->rate === null) {
            $blindOffer = $this->shippingRateService->soleBlindPurchaseOfferForAutomation(
                $package->id,
                $ruleResult->excludesBlindOffer(...),
            );

            if ($blindOffer && ! $holdBlind($blindOffer)) {
                return new UnattendedRateSelection(
                    rate: null,
                    notAllowed: $selection->notAllowed,
                    shippingMethodName: $selection->shippingMethodName,
                    blindOffer: $blindOffer,
                );
            }
        }

        return $finish(new UnattendedRateSelection(
            rate: $selection->rate,
            notAllowed: $selection->notAllowed,
            shippingMethodName: $selection->shippingMethodName,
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
        ));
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
        if ($selection->hasUnreadableRules()) {
            logger()->warning('Declined an automated purchase because a shipping rule has a condition that cannot be checked', [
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
            logger()->info('Withheld a content-restricted rate from automated purchase', [
                'package_id' => $package->id,
                'content_restricted' => $selection->contentRestrictedSummary(),
            ]);
        }

        if ($selection->deactivatedAnything()) {
            logger()->info('Refused a rate for a deactivated service or carrier', [
                'package_id' => $package->id,
                'deactivated' => $selection->deactivatedSummary(),
            ]);
        }

        if ($selection->heldForSourceTermsAnything()) {
            logger()->info('Held source-decided postage from automated purchase into a destination whose duties terms are unverified', [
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
                'Attended Shipping Required',
                'Auto Ship cannot purchase the available attended-only postage. Continue on the Ship page to review and confirm it.',
            );
        }

        logger()->warning('Refused a rate for automated purchase because the shipping method does not allow it', [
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
     * Every rate quoted names a deactivated service or carrier.
     *
     * Not an attended selection: the Ship page shows those rates grayed out
     * and the purchase refuses them, so sending the operator there would
     * leave them with nothing to choose. What helps is reactivating the
     * service or carrier, or a shipping method that lists an active one.
     */
    private function onlyInactiveServices(Package $package, UnattendedRateSelection $selection): PackageShippingResult
    {
        logger()->info('Every rate quoted names a deactivated service or carrier', [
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
            logger()->info('Refused every rate for an Amazon order that requires on-time delivery but has no due-by date', [
                'package_id' => $package->id,
            ]);

            return PackageShippingResult::attendedSelectionRequired(
                'No Due-By Date',
                "{$method} requires on-time delivery, but this order has no due-by date to check a rate against. "
                .'Ship it from the Ship page, where a person chooses the rate, or give its shipping method a delivery commitment.',
            );
        }

        logger()->info('Refused every rate under the shipping method\'s offer requirements', [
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
            .'Ship it from the Ship page, where a person chooses the rate, or change the requirement on the shipping method.',
        );
    }
}
