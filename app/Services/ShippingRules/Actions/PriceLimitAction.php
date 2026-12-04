<?php

namespace App\Services\ShippingRules\Actions;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRuleAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;

class PriceLimitAction implements ShippingRuleActionHandler
{
    public const KEY = 'price_limit';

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
        return 'Price limit';
    }

    public function description(): string
    {
        return 'Automation skips rates whose quoted total exceeds this amount (and unknown-price rates or blind purchases in scope). Packers can still buy them.';
    }

    public function formSchema(): array
    {
        return [
            TextInput::make('price_limit')
                ->label('Maximum price')
                ->prefix('$')
                ->suffix('USD')
                ->numeric()
                ->step(0.01)
                ->required()
                ->maxValue(99999999.99)
                ->rule('decimal:0,2')
                ->validationMessages(['decimal' => 'Enter the limit in dollars and cents, with at most two decimal places.'])
                ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                    if (blank($value)) {
                        return;
                    }

                    if (! is_numeric($value) || (float) $value <= 0) {
                        $fail('Set a price limit above $0.');
                    }
                })
                ->live(onBlur: true)
                ->helperText("Compared with each package's quoted total. A rate with no price counts as over it, and so does Shopify's own choice unless Sold through rules out Shopify."),
            Select::make('target_service_ids')
                ->label('Services (optional)')
                ->options(fn (): array => self::serviceOptions())
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->placeholder('Any service')
                ->helperText('Optional. Leave blank alongside Carriers to cap any rate.'),
            Select::make('target_carrier_ids')
                ->label('Carriers (optional)')
                ->options(fn (): array => self::carrierOptions())
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->placeholder('Any carrier')
                ->helperText('Optional. Caps every offer a carrier carries, including unmapped services.'),
            Select::make('sold_through')
                ->label('Sold through')
                ->options(self::soldThroughOptions())
                ->default(ShippingRuleSoldThrough::Any->value)
                ->selectablePlaceholder(false)
                ->live()
                ->dehydratedWhenHidden()
                ->helperText('Optional. Caps only rates sold through this source.')
                ->visible(fn (Get $get): bool => self::soldThroughShownForMethods($get('../../shippingMethods'))),
        ];
    }

    public function validate(array $config, array $targets): ?string
    {
        if (! empty($targets['special_service_ids'])) {
            return 'Price limit cannot target special services.';
        }

        $limit = $config['price_limit'] ?? null;

        if ($limit === null || $limit === '' || ! is_numeric($limit) || (float) $limit <= 0) {
            return 'Set a price limit above $0.';
        }

        if ((float) $limit > 99999999.99) {
            return 'Price limit may not be greater than 99999999.99.';
        }

        if (is_string($limit) && ! preg_match('/^\d+(\.\d{1,2})?$/', trim($limit))) {
            return 'Enter the limit in dollars and cents, with at most two decimal places.';
        }

        if (! is_string($limit) && round((float) $limit, 2) !== (float) $limit) {
            return 'Enter the limit in dollars and cents, with at most two decimal places.';
        }

        $soldThrough = $config['sold_through'] ?? ShippingRuleSoldThrough::Any->value;

        if (! is_string($soldThrough) || ShippingRuleSoldThrough::tryFrom($soldThrough) === null) {
            return 'Choose a valid Sold through source.';
        }

        return null;
    }

    public function phrase(ShippingRuleAction $action): string
    {
        $limit = $action->priceLimit();

        if ($limit === null) {
            return 'skip rates over an unreadable price limit';
        }

        $targets = $action->describeTargets('any rate');

        return "skip {$targets} over \$".number_format($limit, 2);
    }

    /**
     * @return array<int, string>
     */
    public static function serviceOptions(): array
    {
        return CarrierService::query()
            ->with('carrier')
            ->orderBy('carrier_id')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (CarrierService $service): array => [$service->id => "{$service->carrier->label()} — {$service->name}"])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function carrierOptions(): array
    {
        return Carrier::query()
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Carrier $carrier): array => [$carrier->id => $carrier->label()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function soldThroughOptions(): array
    {
        return collect(ShippingRuleSoldThrough::cases())
            ->mapWithKeys(fn (ShippingRuleSoldThrough $soldThrough): array => [$soldThrough->value => $soldThrough->getLabel()])
            ->all();
    }

    public static function soldThroughShownForMethods(mixed $shippingMethodsState): bool
    {
        $methodIds = array_values(array_map(intval(...), array_filter((array) $shippingMethodsState, fn (mixed $id): bool => filled($id))));

        return ShippingMethodPostageSource::query()
            ->whereIn('source_kind', [PostageSourceKind::Shopify, PostageSourceKind::Amazon])
            ->when($methodIds !== [], fn (Builder $query) => $query->whereIn('shipping_method_id', $methodIds))
            ->exists();
    }
}
