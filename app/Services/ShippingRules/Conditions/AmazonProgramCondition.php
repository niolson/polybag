<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\AmazonOrderProgram;
use App\Enums\RuleConditionOutcome;
use App\Services\SettingsService;
use Filament\Forms\Components\Select;

/**
 * An Amazon order enrolled in a program. Never matches an order from another
 * channel. Offered only with Amazon features on.
 */
class AmazonProgramCondition implements ShippingRuleCondition
{
    public function __construct(
        private readonly SettingsService $settings,
    ) {}

    public function key(): string
    {
        return 'amazon_program';
    }

    public function label(): string
    {
        return 'Amazon Program';
    }

    public function icon(): string
    {
        return 'heroicon-o-star';
    }

    public function isAvailable(): bool
    {
        return $this->settings->amazonFeaturesEnabled();
    }

    public function formSchema(): array
    {
        return [
            Select::make('program')
                ->label('Amazon order is')
                ->options(AmazonOrderProgram::class)
                ->helperText('Never matches an order from another channel.')
                ->required(),
        ];
    }

    public function summarize(array $data): ?string
    {
        $program = self::program($data);

        return $program ? "Amazon {$program->getLabel()}" : null;
    }

    public function clause(array $data): ?string
    {
        $program = self::program($data);

        return $program ? "the order is Amazon {$program->getLabel()}" : null;
    }

    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $program = self::program($data);

        if ($program === null) {
            return RuleConditionOutcome::Unreadable;
        }

        return RuleConditionOutcome::fromMatch($program->appliesTo($context->shipment));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function program(array $data): ?AmazonOrderProgram
    {
        return is_string($data['program'] ?? null) ? AmazonOrderProgram::tryFrom($data['program']) : null;
    }
}
