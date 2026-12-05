<?php

namespace App\Services\ShippingRules\Actions;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\UnlistedServices;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\ShippingRuleAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * Shared implementation for Service Routing choice actions (`Prefer` and `Require`).
 *
 * Targets are active catalog services (1+) OR an explicit Shopify automatic choice
 * (`config.shopify_auto = true`), never whole carriers. Optional `config.sold_through`
 * narrows which postage source must sell the offer; `Any` ranks priced offers only,
 * and `Shopify` + services allows at most one service because Shopify is a blind
 * purchase.
 */
abstract class RoutingChoiceAction implements ShippingRuleActionHandler
{
    public function group(): ShippingRuleGroup
    {
        return ShippingRuleGroup::Routing;
    }

    abstract protected function phraseVerb(): string;

    public function formSchema(): array
    {
        return [
            Toggle::make('shopify_auto')
                ->label("Shopify's automatic choice")
                ->default(false)
                ->live()
                ->dehydratedWhenHidden()
                ->helperText('Shopify chooses the carrier and service after purchase (blind purchase, undated).')
                ->visible(fn (Get $get): bool => (bool) $get('shopify_auto')
                    || self::allowsShopifyAutoForMethods($get('../../shippingMethods')))
                ->afterStateUpdated(function (Set $set, bool $state): void {
                    if ($state) {
                        $set('target_service_ids', []);
                        $set('sold_through', ShippingRuleSoldThrough::Shopify->value);
                    } else {
                        $set('sold_through', ShippingRuleSoldThrough::Any->value);
                    }
                }),
            Select::make('target_service_ids')
                ->label('Services')
                ->options(fn (): array => PriceLimitAction::serviceOptions())
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->visible(fn (Get $get): bool => ! (bool) $get('shopify_auto'))
                ->helperText(fn (Get $get): string => $get('sold_through') === ShippingRuleSoldThrough::Shopify->value
                    ? 'Shopify Shipping is a blind purchase and can target at most one service.'
                    : "Select one or more services. Active services not on the method's default list are quoted for matching packages."),
            Select::make('sold_through')
                ->label('Sold through')
                ->options(PriceLimitAction::soldThroughOptions())
                ->default(ShippingRuleSoldThrough::Any->value)
                ->selectablePlaceholder(false)
                ->live()
                ->dehydratedWhenHidden()
                ->helperText('Any ranks priced offers only and never buys a Shopify blind purchase. Choosing Shopify allows at most one service.')
                ->visible(fn (Get $get): bool => ! (bool) $get('shopify_auto')
                    && (self::soldThroughShownForRoutingMethods($get('../../shippingMethods'))
                        || (filled($get('sold_through')) && $get('sold_through') !== ShippingRuleSoldThrough::Any->value))),
            TextEntry::make('source_mismatch_warning')
                ->label('Source mismatch')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->state(fn (Get $get): ?string => self::sourceMismatchWarning(
                    $get('../../shippingMethods'),
                    (bool) $get('shopify_auto'),
                    $get('sold_through'),
                ))
                ->visible(fn (Get $get): bool => self::sourceMismatchWarning(
                    $get('../../shippingMethods'),
                    (bool) $get('shopify_auto'),
                    $get('sold_through'),
                ) !== null),
        ];
    }

    public function validate(array $config, array $targets): ?string
    {
        if (! empty($targets['carrier_ids'])) {
            return 'Service Routing rules target services only, not whole carriers.';
        }

        if (! empty($targets['special_service_ids'])) {
            return 'Service Routing rules cannot target special services.';
        }

        $shopifyAuto = $config['shopify_auto'] ?? false;

        if (! is_bool($shopifyAuto)) {
            return "Choose a valid Shopify's automatic choice setting.";
        }

        $serviceCount = count(array_filter($targets['carrier_service_ids'] ?? []));
        $soldThroughRaw = $config['sold_through'] ?? ($shopifyAuto ? ShippingRuleSoldThrough::Shopify->value : ShippingRuleSoldThrough::Any->value);
        $soldThrough = is_string($soldThroughRaw) ? ShippingRuleSoldThrough::tryFrom($soldThroughRaw) : null;

        if ($soldThrough === null) {
            return 'Choose a valid Sold through source.';
        }

        if ($shopifyAuto) {
            if ($serviceCount > 0) {
                return "Shopify's automatic choice cannot be combined with specific services.";
            }

            if (! in_array($soldThrough, [ShippingRuleSoldThrough::Shopify, ShippingRuleSoldThrough::Any], true)) {
                return "Shopify's automatic choice must be sold through Shopify Shipping.";
            }

            return null;
        }

        if ($serviceCount === 0) {
            return 'Choose at least one service.';
        }

        if ($soldThrough === ShippingRuleSoldThrough::Shopify && $serviceCount > 1) {
            return 'Shopify Shipping is a blind purchase and can target at most one service.';
        }

        return null;
    }

    public function phrase(ShippingRuleAction $action): string
    {
        $verb = $this->phraseVerb();

        if ($action->isShopifyAuto()) {
            return "{$verb} Shopify's automatic choice";
        }

        return "{$verb} {$action->describeTargets('(choose a service)')}";
    }

    /**
     * Whether at least one scoped shipping method allows Shopify's own choice.
     */
    public static function allowsShopifyAutoForMethods(mixed $shippingMethodsState): bool
    {
        $methodIds = self::methodIds($shippingMethodsState);

        if ($methodIds === []) {
            return false;
        }

        return ShippingMethodPostageSource::query()
            ->whereIn('shipping_method_id', $methodIds)
            ->where('source_kind', PostageSourceKind::Shopify)
            ->where('unlisted_services', UnlistedServices::Any)
            ->exists();
    }

    /**
     * Whether at least one scoped shipping method allows Amazon or Shopify
     * (or Amazon only when `$pricedOnly` is true).
     */
    public static function soldThroughShownForRoutingMethods(mixed $shippingMethodsState, bool $pricedOnly = false): bool
    {
        $methodIds = self::methodIds($shippingMethodsState);

        if ($methodIds === []) {
            return false;
        }

        $kinds = $pricedOnly
            ? [PostageSourceKind::Amazon]
            : [PostageSourceKind::Shopify, PostageSourceKind::Amazon];

        return ShippingMethodPostageSource::query()
            ->whereIn('shipping_method_id', $methodIds)
            ->whereIn('source_kind', $kinds)
            ->exists();
    }

    /**
     * Inline warning naming any scoped shipping method(s) whose postage-source
     * rows do not allow the chosen target/source, or null when every method in
     * scope supports it.
     */
    public static function sourceMismatchWarning(mixed $shippingMethodsState, bool $shopifyAuto, mixed $soldThroughRaw): ?string
    {
        $methodIds = self::methodIds($shippingMethodsState);

        if ($methodIds === []) {
            return null;
        }

        $methods = ShippingMethod::query()
            ->whereKey($methodIds)
            ->with('postageSources')
            ->orderBy('name')
            ->get();

        return self::sourceMismatchWarningForMethods($methods, $shopifyAuto, $soldThroughRaw);
    }

    /**
     * Same warning over already-loaded {@see ShippingMethod} models (with
     * `postageSources` loaded), avoiding repeated queries per row.
     *
     * @param  Collection<int, ShippingMethod>  $methods
     */
    public static function sourceMismatchWarningForMethods(Collection $methods, bool $shopifyAuto, mixed $soldThroughRaw): ?string
    {
        if ($methods->isEmpty()) {
            return null;
        }

        if ($shopifyAuto) {
            $unsupported = $methods
                ->reject(fn (ShippingMethod $method): bool => $method->allowsUnlistedServices(PostageSourceKind::Shopify))
                ->pluck('name')
                ->all();

            if ($unsupported === []) {
                return null;
            }

            return "Shopify's automatic choice is not allowed on ".ShippingRule::listed($unsupported, 'and')
                .'. This rule will have no eligible offer on '.(count($unsupported) === 1 ? 'that method.' : 'those methods.');
        }

        $soldThrough = is_string($soldThroughRaw) ? ShippingRuleSoldThrough::tryFrom($soldThroughRaw) : null;

        if ($soldThrough === null) {
            return null;
        }

        if ($soldThrough === ShippingRuleSoldThrough::Any) {
            $unsupported = $methods
                ->reject(fn (ShippingMethod $method): bool => $method->allowsSource(PostageSourceKind::Direct)
                    || $method->allowsSource(PostageSourceKind::Amazon))
                ->pluck('name')
                ->all();

            if ($unsupported === []) {
                return null;
            }

            return 'Sold through Any ranks priced offers only, and neither Direct accounts nor Amazon Buy Shipping is allowed on '
                .ShippingRule::listed($unsupported, 'and')
                .'. This rule will have no eligible offer on '.(count($unsupported) === 1 ? 'that method.' : 'those methods.');
        }

        $kind = $soldThrough->kind();

        if ($kind === null) {
            return null;
        }

        $unsupported = $methods
            ->reject(fn (ShippingMethod $method): bool => $method->allowsSource($kind))
            ->pluck('name')
            ->all();

        if ($unsupported === []) {
            return null;
        }

        return "{$soldThrough->getLabel()} is not allowed on ".ShippingRule::listed($unsupported, 'and')
            .'. This rule will have no eligible offer on '.(count($unsupported) === 1 ? 'that method.' : 'those methods.');
    }

    /**
     * @return list<int>
     */
    private static function methodIds(mixed $shippingMethodsState): array
    {
        return array_values(array_map(intval(...), array_filter((array) $shippingMethodsState, fn (mixed $id): bool => filled($id))));
    }
}
