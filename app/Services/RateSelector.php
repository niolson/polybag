<?php

namespace App\Services;

use App\DataTransferObjects\Shipping\ClassifiedRate;
use App\DataTransferObjects\Shipping\OfferRequirements;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RuleComparison;
use App\DataTransferObjects\Shipping\UnattendedRateSelection;
use App\Enums\AutomationSelectionMode;
use App\Enums\DeliveryEstimate;
use App\Models\Location;
use App\Models\ShippingMethod;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class RateSelector
{
    /**
     * Classify and sort rates into on-time then late, each group sorted cheapest first.
     * "On-time" requires a known delivery date on or before the deadline.
     * Unknown delivery date with a deadline counts as late.
     * No deadline = all rates classified as on-time.
     *
     * Each rate also carries the delivery estimate the Ship page shows, which
     * does not change that order or what automation buys: a rate with no
     * delivery date, or one already past, is unknown there rather than late
     * or on time (ui-review/01).
     *
     * A rate whose price is only known at purchase time sorts after every
     * priced rate in its group, so it is never mistaken for the cheapest one.
     * It stays in the list: this is the attended view, where a packer sees what
     * is unpriced and takes responsibility for choosing it. What it may not do
     * is win unattended — see {@see self::selectBest()}.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @return Collection<int, ClassifiedRate>
     */
    public function classify(Collection $rates, ?Carbon $deadline): Collection
    {
        $today = Carbon::today(Location::timezone());

        $classified = $rates->map(
            fn (RateResponse $rate): ClassifiedRate => new ClassifiedRate(
                rate: $rate,
                isOnTime: $this->isOnTime($rate, $deadline),
                delivery: $this->deliveryEstimate($rate, $deadline, $today),
            )
        );

        $onTime = $classified
            ->filter(fn (ClassifiedRate $cr): bool => $cr->isOnTime)
            ->sortBy(fn (ClassifiedRate $cr): array => $this->sortKey($cr->rate));

        $late = $classified
            ->filter(fn (ClassifiedRate $cr): bool => ! $cr->isOnTime)
            ->sortBy(fn (ClassifiedRate $cr): array => $this->sortKey($cr->rate));

        return $onTime->merge($late)->values();
    }

    /**
     * Select the best rate: cheapest on-time when a deadline exists, otherwise cheapest overall.
     *
     * Unpriced rates are dropped rather than ranked last, and null is the
     * honest answer when nothing priced is left. This is the unattended path —
     * auto-ship, batch ship — and "it only wins when nothing else is offered"
     * is precisely the case ADR-0003 decision 5 refuses: spending money at a
     * price nobody has seen, on nobody's authority, because the alternatives
     * happened to be unavailable.
     *
     * A rate outside the shipping method's allowance is refused for the same
     * reason and by the same rule — see {@see selectForAutomation()}, which is
     * this method with the refusals kept rather than dropped.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @param  ShippingMethod  $method  The shipment's shipping method, whose postage-source rows are the allowance
     */
    public function selectBest(Collection $rates, ?Carbon $deadline, ShippingMethod $method): ?RateResponse
    {
        return $this->selectForAutomation($rates, $deadline, $method)->rate;
    }

    /**
     * The same selection, with the rates it refused to consider.
     *
     * Who is choosing decides what may be bought. Every quoted offer stays on
     * the Ship page for a packer who sees the price and takes responsibility.
     * Auto-ship, batch ship and shipping rules buy only within the shipping
     * method's allowance (ADR-0006 decisions 5 and 8,
     * `carrier-catalog-reset/13`). This is the one place that is enforced.
     *
     * The refusals come back because a batch that reports "no rates available"
     * for a package that was quoted three sends an operator to the carrier,
     * when the actual answer is that the shipping method does not allow what
     * was quoted.
     *
     * The order's shipping method can also require that the rate arrive by
     * the due-by date, or, for an Amazon order, be OTDR-protected, or both
     * (`amazon-buy-shipping/17`). A rate that fails either is refused the same
     * way one outside the allowance is: kept for the Ship page, named in the
     * result. With neither required, a late rate is still bought when nothing
     * is on time, as before. An order with no due-by date cannot show that any
     * rate is late, so it refuses none, except an Amazon order, which refuses
     * every rate rather than passing them all the way {@see classify()} does.
     *
     * A content-restricted rate is refused before the allowance is asked
     * about. It is valid only for contents nothing in PolyBag vouches for, so
     * no allowance, not even *any service*, can make automation the party that
     * vouches (ADR-0006 decision 10). It is kept for the Ship page and named in
     * the result as its own refusal.
     *
     * So is a rate naming a catalog service or carrier somebody deactivated,
     * which no allowance releases either.
     *
     * So is a rate whose source decides the duties terms (Amazon, Shopify),
     * into a destination whose source-decided terms nobody has verified: EU,
     * GB, NO and AU (ADR-0008 decision 5). It is kept for the Ship page, where
     * a person chooses it, and named in the result as its own refusal.
     *
     * Rate shopping also skips a service the method excludes from rate
     * shopping, whichever source sells it: a direct rate or a mapped Amazon
     * offer. An unmapped Amazon offer names no catalog service, so no flag
     * reaches it. A Try first rule choosing among its targets passes
     * {@see AutomationSelectionMode::Preferring}, because the flag reserves
     * the service for exactly that choice (shipping-rules PRD decision 1).
     * A skipped service is still a packer's to buy, so it is kept and named
     * in the result. It is checked after the allowance: a Try first rule could
     * not buy a service the allowance refuses either, so that is the honest
     * reason for one. A matching Also compare rule lets a skipped service
     * back into the comparison, for a rate sold through a source its Sold
     * through allows (`shipping-rules/09` decision 6). What a Never use or
     * Don't buy automatically rule removed never arrives here, so an
     * exclusion still beats it.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @param  ShippingMethod  $method  The shipment's shipping method, whose postage-source rows are the allowance. A shipment with none is never rated (`carrier-catalog-reset/16`)
     *                                  Rates a Don't buy automatically rule withheld never reach this, but a packer can
     *                                  still buy them, so they come in as `$withheldByRules` to say so: a
     *                                  decline they caused is not "No shipping rates available"
     *                                  (shipping-rules PRD decision 2).
     * @param  string|null  $sourceTermsDestination  The destination country when source-decided duties terms are held from automation there, else null
     * @param  Collection<int, RateResponse>|null  $withheldByRules  Rates a Don't buy automatically rule withheld from automation, never a deactivated one
     * @param  AutomationSelectionMode  $mode  Rate shopping, or a Try first rule choosing among its targets
     * @param  list<RuleComparison>  $comparisons  The matching Also compare rules, which only rate shopping reads
     */
    public function selectForAutomation(
        Collection $rates,
        ?Carbon $deadline,
        ShippingMethod $method,
        ?OfferRequirements $requirements = null,
        ?string $sourceTermsDestination = null,
        ?Collection $withheldByRules = null,
        AutomationSelectionMode $mode = AutomationSelectionMode::RateShopping,
        array $comparisons = [],
    ): UnattendedRateSelection {
        $requirements ??= OfferRequirements::none();
        $withheldByRules = $withheldByRules?->values() ?? collect();

        [$contentRestricted, $unrestricted] = $rates->partition(fn (RateResponse $rate): bool => $rate->contentRestricted);

        $inactive = InactiveCatalog::among($unrestricted->values());
        [$deactivated, $unrestricted] = $unrestricted->partition(fn (RateResponse $rate): bool => $inactive->includes($rate));

        // After the inactivity check: the Ship page grays an inactive service
        // out, so it is no attended alternative and must be reported as
        // inactive, not as held for the destination.
        [$heldForSourceTerms, $unrestricted] = $this->partitionBySourceTerms($unrestricted->values(), $sourceTermsDestination);

        [$eligible, $notAllowed, $excludedFromRateShopping] = $this->partitionByAllowance($unrestricted->values(), $method);

        [$reservedForRules, $eligible] = $this->partitionByRateShoppingExclusion($eligible, $excludedFromRateShopping, $mode, $comparisons);

        $classified = $this->classify(
            $eligible->reject(fn (RateResponse $rate): bool => $rate->priceUnknown),
            $deadline,
        );

        $refusesAsLate = fn (ClassifiedRate $cr): bool => $requirements->refusesAsLate($cr->isOnTime, $deadline !== null);

        $late = $classified
            ->filter($refusesAsLate)
            ->map(fn (ClassifiedRate $cr): RateResponse => $cr->rate)
            ->values();
        $unprotected = $classified
            ->filter(fn (ClassifiedRate $cr): bool => $requirements->refusesAsUnprotected($cr->rate))
            ->map(fn (ClassifiedRate $cr): RateResponse => $cr->rate)
            ->values();

        $acceptable = $classified->first(fn (ClassifiedRate $cr): bool => ! $refusesAsLate($cr)
            && ! $requirements->refusesAsUnprotected($cr->rate));

        return new UnattendedRateSelection(
            rate: $acceptable?->rate,
            notAllowed: $notAllowed,
            shippingMethodName: $method->name,
            // Not a deactivated rate: the Ship page will not sell it either.
            attendedAlternativeAvailable: $notAllowed->isNotEmpty()
                || $withheldByRules->isNotEmpty()
                || $reservedForRules->isNotEmpty()
                || $contentRestricted->isNotEmpty()
                || $heldForSourceTerms->isNotEmpty()
                || $late->isNotEmpty()
                || $unprotected->isNotEmpty()
                || $eligible->contains(fn (RateResponse $rate): bool => $rate->priceUnknown),
            late: $late,
            unprotected: $unprotected,
            requirements: $requirements,
            deadlineMissing: $requirements->deadlineRequired && $deadline === null,
            contentRestricted: $contentRestricted->values(),
            deactivated: $deactivated->values(),
            heldForSourceTerms: $heldForSourceTerms,
            sourceTermsDestination: $heldForSourceTerms->isNotEmpty() ? $sourceTermsDestination : null,
            withheldByRules: $withheldByRules,
            reservedForRules: $reservedForRules,
        );
    }

    /**
     * Split off the allowed rates for a service this method excludes from
     * rate shopping, when rate shopping is choosing, unless a matching Also
     * compare rule lets the rate compete. A Try first rule's choice splits
     * off nothing.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @param  list<int>  $excluded  The listed services the method excludes from rate shopping
     * @param  list<RuleComparison>  $comparisons
     * @return array{0: Collection<int, RateResponse>, 1: Collection<int, RateResponse>} reserved for rules, then the rest
     */
    private function partitionByRateShoppingExclusion(Collection $rates, array $excluded, AutomationSelectionMode $mode, array $comparisons): array
    {
        if (! $mode->skipsServicesExcludedFromRateShopping() || $excluded === []) {
            return [collect(), $rates];
        }

        [$reserved, $rest] = $rates->partition(fn (RateResponse $rate): bool => $rate->carrierServiceId !== null
            && in_array($rate->carrierServiceId, $excluded, true)
            && ! collect($comparisons)->contains(fn (RuleComparison $comparison): bool => $comparison->matchesRate($rate)));

        return [$reserved->values(), $rest->values()];
    }

    /**
     * Split off the rates whose source decides the duties terms, when the
     * destination is one whose source-decided terms nobody has verified
     * (ADR-0008 decision 5). With no such destination, nothing is held.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @return array{0: Collection<int, RateResponse>, 1: Collection<int, RateResponse>} held, then the rest
     */
    private function partitionBySourceTerms(Collection $rates, ?string $sourceTermsDestination): array
    {
        if ($sourceTermsDestination === null) {
            return [collect(), $rates];
        }

        [$held, $rest] = $rates->partition(fn (RateResponse $rate): bool => $rate->isSourceDecided());

        return [$held->values(), $rest->values()];
    }

    /**
     * Split rates into the ones the shipping method allows automation to buy
     * and the ones it does not.
     *
     * One check for every source kind. A rate passes when the method has a
     * postage-source row for its kind, and its service is one the method lists
     * or that row allows unlisted services. A connection that does not sell
     * postage was never asked, so none of its rates arrive here. A Shopify blind
     * purchase is not a rate and never arrives here: the explicit-choice rule
     * governs it (`carrier-catalog-reset/09`).
     *
     * An inactive listed service does not count as listed. A rate naming one
     * never gets here: {@see InactiveCatalog} refused it first.
     *
     * The method's rows and service ids are read once, not per rate: this runs
     * on the batch-ship path for every package. The same read returns which
     * listed services the method excludes from rate shopping, as
     * {@see ShippingMethod::serviceIdsExcludedFromRateShopping()} counts them.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @return array{0: Collection<int, RateResponse>, 1: Collection<int, RateResponse>, 2: list<int>} allowed, then not, then the listed services excluded from rate shopping
     */
    private function partitionByAllowance(Collection $rates, ShippingMethod $method): array
    {
        $method->loadMissing('postageSources');
        $flags = $method->carrierServices()
            ->active()
            ->withActiveCarrier()
            ->pluck('carrier_service_shipping_method.excluded_from_rate_shopping', 'carrier_services.id');
        $listed = $flags->keys()->map(fn (mixed $id): int => (int) $id)->all();
        $excludedFromRateShopping = $flags->filter()->keys()->map(fn (mixed $id): int => (int) $id)->values()->all();

        [$allowed, $notAllowed] = $rates->partition(function (RateResponse $rate) use ($method, $listed): bool {
            $row = $method->postageSourceFor($rate->sourceKind());

            return $row !== null
                && ($row->allowsUnlistedServices() || in_array($rate->carrierServiceId, $listed, true));
        });

        return [$allowed->values(), $notAllowed->values(), $excludedFromRateShopping];
    }

    /**
     * @return array{0: int, 1: float}
     */
    private function sortKey(RateResponse $rate): array
    {
        return [$rate->priceUnknown ? 1 : 0, $rate->price];
    }

    private function deliveryEstimate(RateResponse $rate, ?Carbon $deadline, Carbon $today): DeliveryEstimate
    {
        $deliveryDate = $rate->parsedDeliveryDate()?->toDateString();

        if ($deliveryDate === null || $deliveryDate < $today->toDateString()) {
            return DeliveryEstimate::Unknown;
        }

        if ($deadline === null) {
            return DeliveryEstimate::OnTime;
        }

        return $deliveryDate <= $deadline->toDateString() ? DeliveryEstimate::OnTime : DeliveryEstimate::Late;
    }

    private function isOnTime(RateResponse $rate, ?Carbon $deadline): bool
    {
        if (! $deadline) {
            return true;
        }

        $deliveryDate = $rate->parsedDeliveryDate();

        // Deadlines are calendar dates (midnight); ignore the carrier's time-of-day
        // commitment so a same-day delivery at, e.g., 5pm isn't flagged late.
        return $deliveryDate !== null && $deliveryDate->startOfDay()->lte($deadline->copy()->startOfDay());
    }
}
