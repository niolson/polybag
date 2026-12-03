<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;
use Filament\Forms\Components\Select;

/**
 * Residential or commercial. An address nobody has classified counts as
 * residential, the way {@see AddressData::isResidential()}
 * and rating already treat it: the rule judges the shipment as it is quoted.
 * PO Box and military are a fast follow (shipping-rules PRD, Deferred).
 */
class AddressTypeCondition implements ShippingRuleCondition
{
    private const TYPES = [
        'residential' => 'Residential',
        'commercial' => 'Commercial',
    ];

    public function key(): string
    {
        return 'address_type';
    }

    public function label(): string
    {
        return 'Address Type';
    }

    public function icon(): string
    {
        return 'heroicon-o-home';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function formSchema(): array
    {
        return [
            Select::make('type')
                ->label('Address is')
                ->options(self::TYPES)
                ->default('residential')
                ->required(),
        ];
    }

    public function summarize(array $data): ?string
    {
        return self::TYPES[$data['type'] ?? ''] ?? null;
    }

    public function clause(array $data): ?string
    {
        $type = self::TYPES[$data['type'] ?? ''] ?? null;

        return $type === null ? null : 'the address is '.strtolower($type);
    }

    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $type = $data['type'] ?? null;

        if (! is_string($type) || ! array_key_exists($type, self::TYPES)) {
            return RuleConditionOutcome::Unreadable;
        }

        $actual = $context->address->isResidential() ? 'residential' : 'commercial';

        return RuleConditionOutcome::fromMatch($actual === $type);
    }
}
