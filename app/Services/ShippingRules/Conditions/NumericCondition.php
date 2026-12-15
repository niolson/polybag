<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;

/**
 * A number compared with `<=`, `>=` or `between`. There is no negation: the
 * operators already say both sides.
 */
abstract class NumericCondition implements ShippingRuleCondition
{
    /**
     * The number the rule compares, or null when the shipment cannot say.
     */
    abstract protected function actual(RuleContext $context): float|int|null;

    /**
     * The word the summary starts with: "Weight".
     */
    abstract protected function summaryLabel(): string;

    /**
     * What the clause is about: "the weight".
     */
    abstract protected function clauseSubject(): string;

    abstract protected function valueLabel(): string;

    abstract protected function maxValueLabel(): string;

    protected function unit(): string
    {
        return '';
    }

    protected function unitIsPrefix(): bool
    {
        return false;
    }

    protected function valueHelperText(): ?string
    {
        return null;
    }

    /**
     * Outcome when {@see actual()} returns null (missing package/shipment data).
     * Defaults to {@see RuleConditionOutcome::Unreadable} to fail safe;
     * conditions whose inputs are legitimately absent before packing (such as
     * box dimensions) may return {@see RuleConditionOutcome::NotMatched}.
     */
    protected function missingValueOutcome(): RuleConditionOutcome
    {
        return RuleConditionOutcome::Unreadable;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function formSchema(): array
    {
        return [
            Grid::make(3)->schema([
                Select::make('operator')
                    ->options([
                        '<=' => 'Less than or equal (<=)',
                        '>=' => 'Greater than or equal (>=)',
                        'between' => 'Between',
                    ])
                    ->default('>=')
                    ->required()
                    ->live(),
                TextInput::make('value')
                    ->label($this->valueLabel())
                    ->helperText($this->valueHelperText())
                    ->numeric()
                    ->required(),
                TextInput::make('max_value')
                    ->label($this->maxValueLabel())
                    ->numeric()
                    ->visible(fn (Get $get): bool => $get('operator') === 'between')
                    ->requiredIf('operator', 'between'),
            ]),
        ];
    }

    public function summarize(array $data): ?string
    {
        $label = $this->summaryLabel();
        $unit = $this->unit();
        $operator = $data['operator'] ?? '>=';
        $value = $data['value'] ?? 0;

        if ($operator === 'between') {
            $max = $data['max_value'] ?? $value;

            return $this->unitIsPrefix()
                ? "{$label} {$unit}{$value}–{$unit}{$max}"
                : "{$label} {$value}–{$max}{$unit}";
        }

        return $this->unitIsPrefix()
            ? "{$label} {$operator} {$unit}{$value}"
            : "{$label} {$operator} {$value}{$unit}";
    }

    public function clause(array $data): ?string
    {
        $operator = $data['operator'] ?? '>=';
        $value = $data['value'] ?? null;
        $max = $data['max_value'] ?? $value;

        if (! is_numeric($value) || ($operator === 'between' && ! is_numeric($max))) {
            return null;
        }

        $amount = fn (mixed $number): string => $this->unitIsPrefix()
            ? $this->unit().$number
            : trim("{$number} {$this->unit()}");

        $comparison = match ($operator) {
            '>=' => 'is at least '.$amount($value),
            '<=' => 'is at most '.$amount($value),
            'between' => "is between {$amount($value)} and {$amount($max)}",
            default => null,
        };

        return $comparison === null ? null : "{$this->clauseSubject()} {$comparison}";
    }

    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $operator = $data['operator'] ?? '>=';

        if (! is_numeric($data['value'] ?? null)) {
            return RuleConditionOutcome::Unreadable;
        }

        $value = (float) $data['value'];
        $max = $data['max_value'] ?? $value;

        if ($operator === 'between' && ! is_numeric($max)) {
            return RuleConditionOutcome::Unreadable;
        }

        if (! in_array($operator, ['<=', '>=', 'between'], true)) {
            return RuleConditionOutcome::Unreadable;
        }

        $actual = $this->actual($context);

        if ($actual === null) {
            return $this->missingValueOutcome();
        }

        return RuleConditionOutcome::fromMatch(match ($operator) {
            '<=' => $actual <= $value,
            '>=' => $actual >= $value,
            'between' => $actual >= $value && $actual <= (float) $max,
        });
    }
}
