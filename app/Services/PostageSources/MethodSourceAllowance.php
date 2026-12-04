<?php

namespace App\Services\PostageSources;

use App\DataTransferObjects\Shipping\RuleComparison;
use App\DataTransferObjects\Shipping\RulePreference;
use App\DataTransferObjects\Shipping\ServiceListingOffer;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\SourceServiceMapping;
use App\Services\RateSelector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a shipping method allows a Try first rule to pick from, and an Also
 * compare rule to let compete — ADR-0006 decision 12, shipping-rules PRD
 * decision 7.
 *
 * A rule picks within this and grants nothing. The sources are the method's
 * source policy rows (`carrier-catalog-reset/09`):
 *
 * - Direct is allowed by the method's `direct` row, for the services it lists.
 * - Shopify is allowed by its `shopify` row. It sells the method's services it
 *   has a mapping for, and `auto` when the row allows Shopify's own choice.
 * - Amazon Buy Shipping is allowed by its `amazon` row, for the listed
 *   services, or any service when the row says so.
 *
 * Quoted offers are held to the allowance where automation selects them
 * ({@see RateSelector::selectForAutomation()}). This answers the
 * same question ahead of any quote: for the blind purchase a Try first rule
 * names, for the "does nothing here" warnings, and for which services saving
 * a rule offers to list (`shipping-rules/08`).
 */
class MethodSourceAllowance
{
    /**
     * The source kinds that may sell for this method.
     *
     * @return list<PostageSourceKind>
     */
    public function kindsFor(ShippingMethod $method): array
    {
        $method->loadMissing('postageSources');

        return array_values(array_filter(
            PostageSourceKind::cases(),
            fn (PostageSourceKind $kind): bool => $method->allowsSource($kind),
        ));
    }

    /**
     * The priced kinds a Try first rule sold through Any ranks across for this
     * method. A blind purchase never enters it.
     *
     * @return list<PostageSourceKind>
     */
    public function pricedKindsFor(ShippingMethod $method): array
    {
        return array_values(array_filter(
            $this->kindsFor($method),
            fn (PostageSourceKind $kind): bool => $kind !== PostageSourceKind::Shopify,
        ));
    }

    /**
     * Whether the method lets a channel sell, so Sold through means anything
     * on a rule for it.
     */
    public function sellsThroughChannels(ShippingMethod $method): bool
    {
        $method->loadMissing('postageSources');

        return $method->allowsSource(PostageSourceKind::Shopify) || $method->allowsSource(PostageSourceKind::Amazon);
    }

    /**
     * Whether the blind purchase a Try first rule sold through Shopify names is
     * one this method lets automation buy.
     */
    public function permitsPreference(RulePreference $preference, ShippingMethod $method): bool
    {
        $soldThrough = $preference->kind === null
            ? ShippingRuleSoldThrough::Any
            : ShippingRuleSoldThrough::from($preference->kind->value);

        if ($preference->carrierServiceIds === []) {
            return $this->permitsTarget($soldThrough, null, $method);
        }

        return CarrierService::query()
            ->whereKey($preference->carrierServiceIds)
            ->get()
            ->contains(fn (CarrierService $service): bool => $this->permitsTarget($soldThrough, $service, $method));
    }

    /**
     * What a rule that buys names that does nothing on this method, and why
     * (`shipping-rules/08` decision 6, `shipping-rules/09` decision 6):
     * services by name, or the source itself when a Try first rule names no
     * service. `listable` marks a service that listing would make buyable,
     * which saving the rule offers (`shipping-rules/08`). Empty for any other
     * action, which grants nothing to permit.
     *
     * The rule need not be saved: the editor asks about the one being edited,
     * with its targets set as relations.
     *
     * @return list<array{target: string, reason: string, listable: bool}>
     */
    public function unpermittedTargets(ShippingRule $rule, ShippingMethod $method): array
    {
        return match ($rule->action) {
            ShippingRuleAction::TryFirst => $this->unpermittedTryFirstTargets($rule, $method),
            ShippingRuleAction::AlsoCompare => $this->uncomparedTargets($rule, $method),
            default => [],
        };
    }

    /**
     * What a Try first rule names that this method's allowance doesn't permit.
     *
     * @return list<array{target: string, reason: string, listable: bool}>
     */
    private function unpermittedTryFirstTargets(ShippingRule $rule, ShippingMethod $method): array
    {
        if ($rule->targetServices->isEmpty()) {
            return $this->permitsTarget($rule->sold_through, null, $method)
                ? []
                : [['target' => $rule->describeTargets(), 'reason' => $this->whyNot($rule->sold_through, null, $method), 'listable' => false]];
        }

        return $rule->targetServices
            ->loadMissing('carrier')
            ->toBase()
            ->reject(fn (CarrierService $service): bool => $this->permitsTarget($rule->sold_through, $service, $method))
            ->map(fn (CarrierService $service): array => [
                'target' => "{$service->carrier->label()} {$service->name}",
                'reason' => $this->whyNot($rule->sold_through, $service, $method),
                'listable' => $this->listingWouldPermit($rule->sold_through, $service, $method),
            ])
            ->values()
            ->all();
    }

    /**
     * What an Also compare rule names that it can't let compete here. It acts
     * only on a service the method lists as *Only by rules*, through a source
     * its Sold through allows: a *Rate shopping* service already competes,
     * and an unlisted one is never quoted, except by an Amazon row that
     * allows any service, where its offers already compete
     * (`shipping-rules/09` decision 6).
     *
     * @return list<array{target: string, reason: string, listable: bool}>
     */
    private function uncomparedTargets(ShippingRule $rule, ShippingMethod $method): array
    {
        if ($rule->targetServices->isEmpty()) {
            return [['target' => $rule->describeTargets(), 'reason' => 'it names no service to compare', 'listable' => false]];
        }

        // Active and with an active carrier, as rate shopping counts them:
        // the service id, and whether rate shopping skips it.
        $listed = $method->carrierServices()
            ->active()
            ->withActiveCarrier()
            ->pluck('carrier_service_shipping_method.excluded_from_rate_shopping', 'carrier_services.id')
            ->mapWithKeys(fn (mixed $onlyByRules, mixed $id): array => [(int) $id => (bool) $onlyByRules])
            ->all();

        return $rule->targetServices
            ->loadMissing('carrier')
            ->toBase()
            ->map(function (CarrierService $service) use ($rule, $method, $listed): ?array {
                $onlyByRules = $listed[$service->id] ?? null;
                $listable = false;

                if ($rule->sold_through === ShippingRuleSoldThrough::Shopify) {
                    $reason = 'a Shopify Shipping label has no price to compare';
                } elseif ($onlyByRules === false) {
                    $reason = 'rate shopping already compares it';
                } elseif ($onlyByRules === true) {
                    $reason = $this->permitsTarget($rule->sold_through, $service, $method)
                        ? null
                        : $this->whyNot($rule->sold_through, $service, $method);
                } elseif ($rule->sold_through->kind() !== null
                    && $this->listingWouldPermit($rule->sold_through, $service, $method)
                    && $this->permitsTarget($rule->sold_through, $service, $method)) {
                    // Unlisted, but the source's row allows any service, so
                    // its offers for it compete already.
                    $reason = "{$rule->sold_through->getLabel()} offers for it already compete in rate shopping";
                } else {
                    $reason = $this->whyNot($rule->sold_through, $service, $method);
                    $listable = $this->listingWouldPermit($rule->sold_through, $service, $method);
                }

                return $reason === null ? null : [
                    'target' => "{$service->carrier->label()} {$service->name}",
                    'reason' => $reason,
                    'listable' => $listable,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Whether a matching Also compare rule can let any of its services
     * compete on this method: one the method lists as *Only by rules*, that
     * its Sold through can sell here. The same answer as
     * {@see unpermittedTargets()}, for the trace.
     *
     * @param  list<int>  $onlyByRules  The method's *Only by rules* services, as {@see ShippingMethod::serviceIdsExcludedFromRateShopping()} gives them
     */
    public function comparesOn(RuleComparison $comparison, ShippingMethod $method, array $onlyByRules): bool
    {
        $ids = array_values(array_intersect($comparison->carrierServiceIds, $onlyByRules));

        if ($ids === [] || $comparison->kind === PostageSourceKind::Shopify) {
            return false;
        }

        $soldThrough = $comparison->kind === null
            ? ShippingRuleSoldThrough::Any
            : ShippingRuleSoldThrough::from($comparison->kind->value);

        return CarrierService::query()
            ->whereKey($ids)
            ->get()
            ->contains(fn (CarrierService $service): bool => $this->permitsTarget($soldThrough, $service, $method));
    }

    /**
     * The active methods in the rule's scope that it names a service for but
     * doesn't list, where listing the service as *Only by rules* would let
     * the rule buy it (`shipping-rules/08` decision 3). Ticked where the
     * rule names the method, unless listing would take the method's
     * any-service Amazon offers for it out of rate shopping. A rule sold
     * through Amazon Buy Shipping that such a row already lets buy the
     * service is not offered it.
     *
     * The rule need not be saved; its methods and targets are read from its
     * relations.
     *
     * @return list<ServiceListingOffer>
     */
    public function listingOffers(ShippingRule $rule): array
    {
        // An Also compare rule can't be sold through Shopify, so listing
        // would make nothing comparable.
        if (! $rule->action->buysServices()
            || $rule->targetServices->isEmpty()
            || ($rule->action === ShippingRuleAction::AlsoCompare && $rule->sold_through === ShippingRuleSoldThrough::Shopify)) {
            return [];
        }

        $named = $rule->shippingMethods->modelKeys();
        $methods = ShippingMethod::query()
            ->where('active', true)
            ->when($named !== [], fn (Builder $query) => $query->whereKey($named))
            ->with('postageSources')
            ->orderBy('name')
            ->get();
        $services = $rule->targetServices->loadMissing('carrier');

        $offers = [];

        foreach ($methods as $method) {
            $listed = $method->carrierServices()->pluck('carrier_services.id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach ($services as $service) {
                if (in_array($service->id, $listed, true) || ! $this->listingWouldPermit($rule->sold_through, $service, $method)) {
                    continue;
                }

                // Sold through one source that already sells it unlisted
                // (an any-service Amazon row), listing gains the rule
                // nothing and only takes those offers out of rate shopping.
                // Sold through Any it still helps: direct accounts need it
                // listed.
                if ($rule->sold_through->kind() !== null && $this->permitsTarget($rule->sold_through, $service, $method)) {
                    continue;
                }

                $amazonRateShops = $method->allowsUnlistedServices(PostageSourceKind::Amazon);

                $offers[] = new ServiceListingOffer(
                    method: $method,
                    service: $service,
                    ticked: $named !== [] && ! $amazonRateShops,
                    amazonRateShops: $amazonRateShops,
                );
            }
        }

        return $offers;
    }

    /**
     * Each service this method lists as *Only by rules*, active and with an
     * active carrier, with the enabled rules in scope here that buy it.
     *
     * A rule buys a service when it names it, or, for a Try first rule,
     * names no service through a priced source, and its Sold through could
     * sell it here. An Also compare rule buys what it lets compete. A rule for every
     * method counts, and so does one scoped to particular clients: it buys the
     * service for some shipments.
     *
     * @return array<int, array{service: CarrierService, rules: Collection<int, ShippingRule>}>
     */
    public function onlyByRulesServices(ShippingMethod $method): array
    {
        $onlyByRules = $method->serviceIdsExcludedFromRateShopping();

        if ($onlyByRules === []) {
            return [];
        }

        // A Try first rule naming no service buys anything its source
        // sells, so a flagged service too, except through Shopify, where
        // naming none means Shopify's own choice. An Also compare rule
        // naming none compares nothing (`shipping-rules/09` decision 6), and
        // none sold through Shopify compares anything: a blind purchase has
        // no price.
        $buyingRules = ShippingRule::query()
            ->active()
            ->forMethod($method->id)
            ->whereIn('action', ShippingRuleAction::buying())
            ->where(fn (Builder $query) => $query
                ->where('action', '!=', ShippingRuleAction::AlsoCompare)
                ->orWhere('sold_through', '!=', ShippingRuleSoldThrough::Shopify))
            ->where(fn (Builder $query) => $query
                ->whereHas('targetServices', fn (Builder $query) => $query->whereKey($onlyByRules))
                ->orWhere(fn (Builder $query) => $query
                    ->where('action', ShippingRuleAction::TryFirst)
                    ->whereDoesntHave('targetServices')
                    ->where('sold_through', '!=', ShippingRuleSoldThrough::Shopify)))
            ->with(['targetServices', 'clients'])
            ->get();

        return CarrierService::query()
            ->whereKey($onlyByRules)
            ->with('carrier')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (CarrierService $service): array => [$service->id => [
                'service' => $service,
                'rules' => $buyingRules
                    ->filter(fn (ShippingRule $rule): bool => ($rule->targetServices->isEmpty() || $rule->targetServices->contains('id', $service->id))
                        && $this->permitsTarget($rule->sold_through, $service, $method))
                    ->values(),
            ]])
            ->all();
    }

    /**
     * The services this method lists as *Only by rules* that no enabled rule
     * in scope here buys, by name. Automation never buys them on this method
     * (shipping-rules PRD decision 1).
     *
     * @return list<string>
     */
    public function servicesNoRuleBuys(ShippingMethod $method): array
    {
        return collect($this->onlyByRulesServices($method))
            ->filter(fn (array $entry): bool => $entry['rules']->isEmpty())
            ->map(fn (array $entry): string => "{$entry['service']->carrier->label()} {$entry['service']->name}")
            ->values()
            ->all();
    }

    /**
     * Whether listing this service on the method would let a rule sold
     * through this buy it: the service and its carrier are active, and a
     * source the method allows could then sell it.
     */
    private function listingWouldPermit(ShippingRuleSoldThrough $soldThrough, CarrierService $service, ShippingMethod $method): bool
    {
        return $service->active
            && ($service->carrier->active ?? false)
            && $this->permitsTarget($soldThrough, $service, $method, assumeListed: true);
    }

    /**
     * Why automation can't buy this here, as it follows "does nothing here:".
     */
    private function whyNot(ShippingRuleSoldThrough $soldThrough, ?CarrierService $service, ShippingMethod $method): string
    {
        $kind = $soldThrough->kind();

        if ($service !== null && ! $service->active) {
            return 'the service is inactive';
        }

        if ($service !== null && ! ($service->carrier->active ?? false)) {
            return "{$service->carrier->label()} is inactive";
        }

        if ($kind !== null && ! $method->loadMissing('postageSources')->allowsSource($kind)) {
            return "this method doesn't let {$soldThrough->getLabel()} sell";
        }

        if ($kind === null && $this->pricedKindsFor($method) === []) {
            return 'this method lets no priced source sell';
        }

        if ($service === null) {
            return $kind === PostageSourceKind::Shopify
                ? "this method's Shopify Shipping row doesn't allow Shopify's own choice"
                : "this method doesn't let automation buy it";
        }

        if ($this->listingWouldPermit($soldThrough, $service, $method)) {
            return "this method doesn't list it";
        }

        if ($kind === PostageSourceKind::Shopify && ! $this->shopifySells($service)) {
            return 'Shopify Shipping has no mapping for it';
        }

        return "this method doesn't let automation buy it";
    }

    /**
     * Whether this method lets automation buy this service — or, with no
     * service, whatever the source sells — through this source. Assuming it
     * listed answers whether listing it would.
     */
    private function permitsTarget(ShippingRuleSoldThrough $soldThrough, ?CarrierService $service, ShippingMethod $method, bool $assumeListed = false): bool
    {
        $method->loadMissing('postageSources');
        $kind = $soldThrough->kind();
        $kinds = $kind !== null
            ? ($method->allowsSource($kind) ? [$kind] : [])
            : $this->pricedKindsFor($method);

        foreach ($kinds as $kind) {
            if ($kind === PostageSourceKind::Shopify) {
                $permitted = $service === null
                    ? $method->allowsUnlistedServices(PostageSourceKind::Shopify)
                    : ($assumeListed || $this->lists($method, $service)) && $this->shopifySells($service);
            } else {
                $permitted = $service === null
                    || $assumeListed
                    || $this->lists($method, $service)
                    || $method->allowsUnlistedServices($kind);
            }

            if ($permitted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Shopify has a mapping for this service, so can be asked for it.
     */
    private function shopifySells(CarrierService $service): bool
    {
        return SourceServiceMapping::forServices(PostageSourceKind::Shopify, [$service->id])->isNotEmpty();
    }

    /**
     * Whether the method lists this service, active and with an active
     * carrier, as {@see RateSelector} counts it.
     */
    private function lists(ShippingMethod $method, CarrierService $service): bool
    {
        return $method->carrierServices()
            ->active()
            ->withActiveCarrier()
            ->whereKey($service->id)
            ->exists();
    }
}
