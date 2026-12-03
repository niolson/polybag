<?php

namespace App\Services\PostageSources;

use App\DataTransferObjects\Shipping\RulePreference;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\SourceServiceMapping;
use App\Services\RateSelector;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a shipping method allows a Try first rule to pick from — ADR-0006
 * decision 12, shipping-rules PRD decision 7.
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
 * names, and for the method page's "does nothing here" warning.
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
     * What a Try first rule names that this method's allowance doesn't permit:
     * services by name, or the source itself when the rule names no service.
     * Empty for any other action, which grants nothing to permit.
     *
     * @return list<string>
     */
    public function unpermittedPreferTargets(ShippingRule $rule, ShippingMethod $method): array
    {
        if ($rule->action !== ShippingRuleAction::TryFirst) {
            return [];
        }

        if ($rule->targetServices->isEmpty()) {
            return $this->permitsTarget($rule->sold_through, null, $method)
                ? []
                : [$rule->describeTargets()];
        }

        return $rule->targetServices
            ->loadMissing('carrier')
            ->toBase()
            ->reject(fn (CarrierService $service): bool => $this->permitsTarget($rule->sold_through, $service, $method))
            ->map(fn (CarrierService $service): string => "{$service->carrier->label()} {$service->name}")
            ->values()
            ->all();
    }

    /**
     * The services this method excludes from rate shopping that no enabled
     * Try first rule in scope here could buy, by name. Automation never buys
     * them on this method (shipping-rules PRD decision 1).
     *
     * A Try first rule covers a service when it names it, or names no service
     * through a priced source, and its Sold through could sell it here. A rule for every method counts, and so does one
     * scoped to particular clients: it buys the service for some shipments.
     *
     * @return list<string>
     */
    public function servicesNoPreferRuleBuys(ShippingMethod $method): array
    {
        $excluded = $method->serviceIdsExcludedFromRateShopping();

        if ($excluded === []) {
            return [];
        }

        // A Try first rule naming no service prefers anything its source sells,
        // so it can buy a flagged service too, except through Shopify, where
        // naming none means Shopify's own choice.
        $preferRules = ShippingRule::query()
            ->active()
            ->forMethod($method->id)
            ->where('action', ShippingRuleAction::TryFirst)
            ->where(fn (Builder $query) => $query
                ->whereHas('targetServices', fn (Builder $query) => $query->whereKey($excluded))
                ->orWhere(fn (Builder $query) => $query
                    ->whereDoesntHave('targetServices')
                    ->where('sold_through', '!=', ShippingRuleSoldThrough::Shopify)))
            ->with('targetServices')
            ->get();

        return CarrierService::query()
            ->whereKey($excluded)
            ->with('carrier')
            ->orderBy('name')
            ->get()
            ->reject(fn (CarrierService $service): bool => $preferRules->contains(
                fn (ShippingRule $rule): bool => ($rule->targetServices->isEmpty() || $rule->targetServices->contains('id', $service->id))
                    && $this->permitsTarget($rule->sold_through, $service, $method),
            ))
            ->map(fn (CarrierService $service): string => "{$service->carrier->label()} {$service->name}")
            ->values()
            ->all();
    }

    /**
     * Whether this method lets automation buy this service — or, with no
     * service, whatever the source sells — through this source.
     */
    private function permitsTarget(ShippingRuleSoldThrough $soldThrough, ?CarrierService $service, ShippingMethod $method): bool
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
                    : $this->lists($method, $service) && $this->shopifySells($service);
            } else {
                $permitted = $service === null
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
