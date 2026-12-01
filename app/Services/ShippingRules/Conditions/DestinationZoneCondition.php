<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\DestinationZone;
use App\Enums\RuleConditionOutcome;
use Filament\Forms\Components\Select;

/**
 * Ported as it was until the Destination condition replaces it
 * (`shipping-rules/07`). A territory is US Territories, never International,
 * under either import encoding.
 */
class DestinationZoneCondition implements ShippingRuleCondition
{
    public function key(): string
    {
        return 'destination_zone';
    }

    public function label(): string
    {
        return 'Destination Zone';
    }

    public function icon(): string
    {
        return 'heroicon-o-globe-americas';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function formSchema(): array
    {
        return [
            Select::make('zone')
                ->options(DestinationZone::class)
                ->required(),
        ];
    }

    public function summarize(array $data): ?string
    {
        return self::zone($data)?->getLabel();
    }

    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $zone = self::zone($data);

        if ($zone === null || $context->country === null) {
            return RuleConditionOutcome::Unreadable;
        }

        return RuleConditionOutcome::fromMatch(match ($zone) {
            DestinationZone::International => $context->country !== 'US' && ! $context->isUsTerritory(),
            DestinationZone::UsTerritories => $context->isUsTerritory(),
            DestinationZone::ContinentalUs, DestinationZone::NonContinentalUs => $context->country === 'US'
                && in_array($context->region, $zone->states(), true),
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function zone(array $data): ?DestinationZone
    {
        return is_string($data['zone'] ?? null) ? DestinationZone::tryFrom($data['zone']) : null;
    }
}
