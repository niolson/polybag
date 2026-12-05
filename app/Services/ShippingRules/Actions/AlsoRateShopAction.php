<?php

namespace App\Services\ShippingRules\Actions;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\ShippingRuleAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

class AlsoRateShopAction implements ShippingRuleActionHandler
{
    public const KEY = 'also_rate_shop';

    public function key(): string
    {
        return self::KEY;
    }

    public function group(): ShippingRuleGroup
    {
        return ShippingRuleGroup::Routing;
    }

    public function label(): string
    {
        return 'Also rate-shop';
    }

    public function description(): string
    {
        return "Quote these services and include them in the method's rate-shopping pool (and in the fallback pool if Prefer rules fall through). Priced sources only.";
    }

    public function formSchema(): array
    {
        return [
            Select::make('target_service_ids')
                ->label('Services')
                ->options(fn (): array => PriceLimitAction::serviceOptions())
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->helperText('Select one or more services to add to rate shopping for matching packages.'),
            Select::make('sold_through')
                ->label('Sold through')
                ->options(self::soldThroughOptions())
                ->default(ShippingRuleSoldThrough::Any->value)
                ->selectablePlaceholder(false)
                ->live()
                ->dehydratedWhenHidden()
                ->helperText('Priced sources only. Shopify blind purchases have no price to compare.')
                ->visible(fn (Get $get): bool => RoutingChoiceAction::soldThroughShownForRoutingMethods($get('../../shippingMethods'), pricedOnly: true)
                    || (filled($get('sold_through')) && $get('sold_through') !== ShippingRuleSoldThrough::Any->value)),
            TextEntry::make('source_mismatch_warning')
                ->label('Source mismatch')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->state(fn (Get $get): ?string => RoutingChoiceAction::sourceMismatchWarning(
                    $get('../../shippingMethods'),
                    false,
                    $get('sold_through'),
                ))
                ->visible(fn (Get $get): bool => RoutingChoiceAction::sourceMismatchWarning(
                    $get('../../shippingMethods'),
                    false,
                    $get('sold_through'),
                ) !== null),
        ];
    }

    public function validate(array $config, array $targets): ?string
    {
        if (! empty($targets['carrier_ids'])) {
            return 'Also rate-shop targets services only, not whole carriers.';
        }

        if (! empty($targets['special_service_ids'])) {
            return 'Also rate-shop cannot target special services.';
        }

        if (! empty($config['shopify_auto'])) {
            return "Also rate-shop cannot use Shopify's automatic choice.";
        }

        $soldThroughRaw = $config['sold_through'] ?? ShippingRuleSoldThrough::Any->value;
        $soldThrough = is_string($soldThroughRaw) ? ShippingRuleSoldThrough::tryFrom($soldThroughRaw) : null;

        if ($soldThrough === null || $soldThrough === ShippingRuleSoldThrough::Shopify) {
            return 'Also rate-shop applies to priced sources only (Any, Direct account, or Amazon Buy Shipping).';
        }

        $serviceCount = count(array_filter($targets['carrier_service_ids'] ?? []));

        if ($serviceCount === 0) {
            return 'Choose at least one service.';
        }

        return null;
    }

    public function phrase(ShippingRuleAction $action): string
    {
        return "also rate-shop {$action->describeTargets('(choose a service)')}";
    }

    /**
     * @return array<string, string>
     */
    public static function soldThroughOptions(): array
    {
        return collect([
            ShippingRuleSoldThrough::Any,
            ShippingRuleSoldThrough::Direct,
            ShippingRuleSoldThrough::Amazon,
        ])
            ->mapWithKeys(fn (ShippingRuleSoldThrough $soldThrough): array => [$soldThrough->value => $soldThrough->getLabel()])
            ->all();
    }
}
