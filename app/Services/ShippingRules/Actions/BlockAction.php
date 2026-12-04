<?php

namespace App\Services\ShippingRules\Actions;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\ShippingRuleBlockScope;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\ShippingRuleAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

class BlockAction implements ShippingRuleActionHandler
{
    public const KEY = 'block';

    public function key(): string
    {
        return self::KEY;
    }

    public function group(): ShippingRuleGroup
    {
        return ShippingRuleGroup::Guardrail;
    }

    public function label(): string
    {
        return 'Block';
    }

    public function description(): string
    {
        return 'Exclude matching carriers, services, or postage sources from automation or from everyone.';
    }

    public function formSchema(): array
    {
        return [
            Radio::make('applies_to')
                ->label('Applies to')
                ->options(collect(ShippingRuleBlockScope::cases())
                    ->mapWithKeys(fn (ShippingRuleBlockScope $scope): array => [$scope->value => $scope->getLabel()])
                    ->all())
                ->descriptions(collect(ShippingRuleBlockScope::cases())
                    ->mapWithKeys(fn (ShippingRuleBlockScope $scope): array => [$scope->value => $scope->getDescription()])
                    ->all())
                ->default(ShippingRuleBlockScope::Automation->value)
                ->required()
                ->live(),
            Select::make('target_service_ids')
                ->label('Services')
                ->options(fn (): array => PriceLimitAction::serviceOptions())
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->helperText('Matches an offer for any of these services.'),
            Select::make('target_carrier_ids')
                ->label('Carriers')
                ->options(fn (): array => PriceLimitAction::carrierOptions())
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->helperText('Matches every offer a carrier carries, including services nobody has mapped.'),
            Select::make('sold_through')
                ->label('Sold through')
                ->options(PriceLimitAction::soldThroughOptions())
                ->default(ShippingRuleSoldThrough::Any->value)
                ->selectablePlaceholder(false)
                ->live()
                ->dehydratedWhenHidden()
                ->helperText('An offer must also be sold through this. With no services or carriers, this alone is the match.')
                ->visible(fn (Get $get): bool => PriceLimitAction::soldThroughShownForMethods($get('../../shippingMethods'))),
        ];
    }

    public function validate(array $config, array $targets): ?string
    {
        if (! empty($targets['special_service_ids'])) {
            return 'Block cannot target special services.';
        }

        $appliesTo = $config['applies_to'] ?? ShippingRuleBlockScope::Automation->value;

        if (! is_string($appliesTo) || ShippingRuleBlockScope::tryFrom($appliesTo) === null) {
            return 'Choose whether Block applies to Automation only or Everyone.';
        }

        $soldThroughRaw = $config['sold_through'] ?? ShippingRuleSoldThrough::Any->value;
        $soldThrough = is_string($soldThroughRaw) ? ShippingRuleSoldThrough::tryFrom($soldThroughRaw) : null;

        if ($soldThrough === null) {
            return 'Choose a valid Sold through source.';
        }

        $serviceCount = count(array_filter($targets['carrier_service_ids'] ?? []));
        $carrierCount = count(array_filter($targets['carrier_ids'] ?? []));

        if ($serviceCount === 0 && $carrierCount === 0 && $soldThrough === ShippingRuleSoldThrough::Any) {
            return 'Name at least one service or carrier, or a source that sells it.';
        }

        return null;
    }

    public function phrase(ShippingRuleAction $action): string
    {
        $targets = $action->describeTargets('anything');
        $audience = $action->blockScope() === ShippingRuleBlockScope::Everyone
            ? 'for everyone'
            : 'for automation';

        return "block {$targets} {$audience}";
    }
}
