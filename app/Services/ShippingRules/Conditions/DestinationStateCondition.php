<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;
use Filament\Forms\Components\Select;

/**
 * Ported as it was until the Destination condition replaces it
 * (`shipping-rules/07`). A territory is matched by its own code, whichever
 * way the import filed it, as the form's Territories group lists it.
 */
class DestinationStateCondition implements ShippingRuleCondition
{
    public function key(): string
    {
        return 'destination_state';
    }

    public function label(): string
    {
        return 'Destination State';
    }

    public function icon(): string
    {
        return 'heroicon-o-map-pin';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function formSchema(): array
    {
        return [
            Select::make('operator')
                ->options([
                    'in' => 'Is in',
                    'not_in' => 'Is not in',
                ])
                ->default('in')
                ->required(),
            Select::make('states')
                ->multiple()
                ->searchable()
                ->options(self::stateOptions())
                ->required(),
        ];
    }

    public function summarize(array $data): string
    {
        $states = is_array($data['states'] ?? null) ? $data['states'] : [];
        $list = implode(', ', array_slice($states, 0, 5));

        if (count($states) > 5) {
            $list .= '...';
        }

        return ($data['operator'] ?? 'in') === 'not_in' ? "Not in {$list}" : "In {$list}";
    }

    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $operator = $data['operator'] ?? 'in';
        $states = $data['states'] ?? [];

        if (! is_array($states) || $states === [] || ! in_array($operator, ['in', 'not_in'], true)) {
            return RuleConditionOutcome::Unreadable;
        }

        $state = $context->isUsTerritory() ? $context->country : ($context->region ?? '');
        $states = array_map(fn (mixed $code): string => strtoupper(trim((string) $code)), $states);

        return RuleConditionOutcome::fromMatch(in_array($state, $states, true))
            ->negatedWhen($operator === 'not_in');
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function stateOptions(): array
    {
        $groups = [
            'Northeast' => ['CT', 'DE', 'ME', 'MD', 'MA', 'NH', 'NJ', 'NY', 'PA', 'RI', 'VT'],
            'Southeast' => ['AL', 'AR', 'FL', 'GA', 'KY', 'LA', 'MS', 'NC', 'SC', 'TN', 'VA', 'WV'],
            'Midwest' => ['IL', 'IN', 'IA', 'KS', 'MI', 'MN', 'MO', 'NE', 'ND', 'OH', 'SD', 'WI'],
            'West' => ['AZ', 'CO', 'ID', 'MT', 'NV', 'NM', 'OK', 'OR', 'TX', 'UT', 'WA', 'WY'],
            'Pacific' => ['CA'],
            'Non-Continental' => ['AK', 'HI'],
            'Territories' => ['AS', 'DC', 'GU', 'MP', 'PR', 'VI'],
        ];

        return array_map(fn (array $codes): array => array_combine($codes, $codes), $groups);
    }
}
