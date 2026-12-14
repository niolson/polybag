<?php

namespace App\Services;

use App\DataTransferObjects\Shipping\AlsoRateShopRule;
use App\DataTransferObjects\Shipping\ClassifiedRate;
use App\DataTransferObjects\Shipping\OfferRequirements;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\RoutingRule;
use App\DataTransferObjects\Shipping\UnattendedRateSelection;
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
     * Each rate also carries the delivery estimate the Ship page shows. Both
     * come from one comparison of calendar dates, so the badge, the order and
     * what automation buys never disagree (`carrier-aware-deadlines/03`). A
     * rate with no delivery date, or one already past, is unknown on the page
     * rather than late or on time (ui-review/01), and so not on time against
     * a deadline.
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
            function (RateResponse $rate) use ($deadline, $today): ClassifiedRate {
                $delivery = $this->deliveryEstimate($rate, $deadline, $today);

                return new ClassifiedRate(
                    rate: $rate,
                    isOnTime: $deadline === null || $delivery === DeliveryEstimate::OnTime,
                    delivery: $delivery,
                );
            }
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
     * @param  Collection<int, RateResponse>  $rates
     * @param  ShippingMethod  $method  The shipment's shipping method, whose postage-source rows and listed services are the allowance. A shipment with none is never rated (`carrier-catalog-reset/16`)
     * @param  string|null  $sourceTermsDestination  The destination country when source-decided duties terms are held from automation there, else null
     * @param  Collection<int, RateResponse>|null  $withheldByRules  Rates a Guardrail rule withheld from automation, never a deactivated one
     * @param  list<RoutingRule|AlsoRateShopRule>  $extraAllowed  Matching Service Routing rules introducing extra services into this selection's allowance
     */
    public function selectForAutomation(
        Collection $rates,
        ?Carbon $deadline,
        ShippingMethod $method,
        ?OfferRequirements $requirements = null,
        ?string $sourceTermsDestination = null,
        ?Collection $withheldByRules = null,
        array $extraAllowed = [],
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

        [$eligible, $notAllowed] = $this->partitionByAllowance($unrestricted->values(), $method, $extraAllowed);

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
        );
    }

    /**
     * Of `$rates`, the ones automation would accept if no shipping rule
     * withheld them: priced, unrestricted, active, within the allowance, and
     * meeting the shipping method's requirements, cheapest on-time first.
     *
     * Asked of the rates a Price limit or Block (Automation only) rule took
     * out before {@see selectForAutomation()} looked, so that a refusal for
     * "no on-time rate" can say when on-time rates were quoted and a rule
     * kept them from automation, rather than that none arrive on time.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @param  list<RoutingRule|AlsoRateShopRule>  $extraAllowed
     * @return Collection<int, RateResponse>
     */
    public function acceptableIgnoringRules(
        Collection $rates,
        ?Carbon $deadline,
        ShippingMethod $method,
        ?OfferRequirements $requirements = null,
        ?string $sourceTermsDestination = null,
        array $extraAllowed = [],
    ): Collection {
        $requirements ??= OfferRequirements::none();

        $candidates = $rates
            ->reject(fn (RateResponse $rate): bool => $rate->contentRestricted || $rate->priceUnknown)
            ->values();
        $inactive = InactiveCatalog::among($candidates);
        $candidates = $candidates->reject(fn (RateResponse $rate): bool => $inactive->includes($rate))->values();

        [, $candidates] = $this->partitionBySourceTerms($candidates, $sourceTermsDestination);
        [$eligible] = $this->partitionByAllowance($candidates->values(), $method, $extraAllowed);

        return $this->classify($eligible, $deadline)
            ->filter(fn (ClassifiedRate $cr): bool => ! $requirements->refusesAsLate($cr->isOnTime, $deadline !== null)
                && ! $requirements->refusesAsUnprotected($cr->rate))
            ->map(fn (ClassifiedRate $cr): RateResponse => $cr->rate)
            ->values();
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
     * postage-source row for its kind, and its service is one the method lists,
     * one introduced by a matching Service Routing rule (`$extraAllowed`), or
     * that row allows unlisted services. A connection that does not sell
     * postage was never asked, so none of its rates arrive here. A Shopify blind
     * purchase is not a rate and never arrives here: the explicit-choice rule
     * governs it (`carrier-catalog-reset/09`).
     *
     * An inactive listed service does not count as listed. A rate naming one
     * never gets here: {@see InactiveCatalog} refused it first.
     *
     * The method's rows and service ids are read once, not per rate: this runs
     * on the batch-ship path for every package.
     *
     * @param  Collection<int, RateResponse>  $rates
     * @param  list<RoutingRule|AlsoRateShopRule>  $extraAllowed
     * @return array{0: Collection<int, RateResponse>, 1: Collection<int, RateResponse>} allowed, then not
     */
    private function partitionByAllowance(Collection $rates, ShippingMethod $method, array $extraAllowed = []): array
    {
        $method->loadMissing('postageSources');
        $listed = $method->carrierServices()
            ->active()
            ->withActiveCarrier()
            ->pluck('carrier_services.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        [$allowed, $notAllowed] = $rates->partition(function (RateResponse $rate) use ($method, $listed, $extraAllowed): bool {
            $row = $method->postageSourceFor($rate->sourceKind());

            if ($row === null) {
                return false;
            }

            if ($row->allowsUnlistedServices() || in_array($rate->carrierServiceId, $listed, true)) {
                return true;
            }

            foreach ($extraAllowed as $rule) {
                if ($rule->matchesRate($rate)) {
                    return true;
                }
            }

            return false;
        });

        return [$allowed->values(), $notAllowed->values()];
    }

    /**
     * @return array{0: int, 1: float}
     */
    private function sortKey(RateResponse $rate): array
    {
        return [$rate->priceUnknown ? 1 : 0, $rate->price];
    }

    /**
     * The one comparison: the rate's delivery date against today and the
     * deadline, as calendar dates. Each adapter gives the date in its source's
     * own convention, so no instant is read here.
     */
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
}
