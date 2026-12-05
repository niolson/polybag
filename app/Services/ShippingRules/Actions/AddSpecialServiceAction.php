<?php

namespace App\Services\ShippingRules\Actions;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\ShippingRuleGroup;
use App\Enums\SpecialServiceMode;
use App\Models\ShippingRuleAction;
use App\Models\SpecialService;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;

/**
 * Adds a wired delivery special service (`signature_required`,
 * `adult_signature_required`, `declared_value`, `saturday_delivery`) to
 * matching packages in either Required or When supported (`default`) mode
 * (shipping-rules-redesign PRD decision 2).
 */
class AddSpecialServiceAction implements ShippingRuleActionHandler
{
    public const KEY = 'add_special_service';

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
        return 'Add special service';
    }

    public function description(): string
    {
        return 'Add a delivery special service to matching packages. Applies to both automation and attended Ship page purchases.';
    }

    public function formSchema(): array
    {
        return [
            Select::make('target_special_service_id')
                ->label('Special service')
                ->options(fn (): array => self::specialServiceOptions())
                ->searchable()
                ->preload()
                ->required()
                ->live()
                ->helperText('Only active non-compliance delivery services can be added by rules. Alcohol and hazmat stay product-driven.'),
            Radio::make('mode')
                ->label('Mode')
                ->options([
                    SpecialServiceMode::Required->value => 'Required',
                    SpecialServiceMode::Default->value => 'When supported',
                ])
                ->descriptions([
                    SpecialServiceMode::Required->value => "Exclude carrier services that can't support it.",
                    SpecialServiceMode::Default->value => 'Add where available without excluding unsupported services.',
                ])
                ->default(SpecialServiceMode::Required->value)
                ->required()
                ->live(),
        ];
    }

    public function validate(array $config, array $targets): ?string
    {
        if (! empty($targets['carrier_service_ids']) || ! empty($targets['carrier_ids'])) {
            return 'Add special service cannot target carriers or carrier services.';
        }

        $modeRaw = $config['mode'] ?? null;
        $mode = is_string($modeRaw) ? SpecialServiceMode::tryFrom($modeRaw) : null;

        if (! in_array($mode, [SpecialServiceMode::Required, SpecialServiceMode::Default], true)) {
            return 'Choose whether the special service is Required or When supported.';
        }

        $specialServiceIds = array_values(array_filter($targets['special_service_ids'] ?? []));

        if (count($specialServiceIds) === 0) {
            return 'Choose a special service.';
        }

        if (count($specialServiceIds) > 1) {
            return 'Choose only one special service per action.';
        }

        $service = SpecialService::query()->find($specialServiceIds[0]);

        if ($service === null) {
            return 'Choose a valid special service.';
        }

        if ($service->category === 'compliance') {
            return 'Compliance special services are driven by products and cannot be added by a shipping rule.';
        }

        if (! $service->active) {
            return 'Choose an active delivery special service.';
        }

        return null;
    }

    public function phrase(ShippingRuleAction $action): string
    {
        $service = $action->targetSpecialServices->first();

        if ($service === null) {
            return 'add an unreadable special service';
        }

        return $action->specialServiceMode() === SpecialServiceMode::Required
            ? "require {$service->name}"
            : "add {$service->name} when supported";
    }

    /**
     * Active non-compliance special services available in the rule picker.
     *
     * @return array<int, string>
     */
    public static function specialServiceOptions(): array
    {
        return SpecialService::query()
            ->where('active', true)
            ->where('category', '!=', 'compliance')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
