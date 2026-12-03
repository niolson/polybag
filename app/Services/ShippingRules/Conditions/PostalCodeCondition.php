<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;

/**
 * The destination postal code starts with, or is one of, a list (shipping-rules
 * PRD decision 9). Stored as `{operator: starts_with|not_starts_with|in|not_in,
 * codes: ['995', '996']}`.
 *
 * Both sides are compared uppercased with spaces removed, so `sw1a 1aa` is
 * `SW1A1AA`. A US ZIP+4 is compared on its first five digits: the destination's
 * when it is in the US or a territory, and a listed one always, since nothing
 * else is written that way.
 */
class PostalCodeCondition implements ShippingRuleCondition
{
    private const OPERATORS = [
        'starts_with' => 'Starts with',
        'not_starts_with' => "Doesn't start with",
        'in' => 'Is one of',
        'not_in' => 'Is not one of',
    ];

    private const SUMMARY_LIMIT = 5;

    public function key(): string
    {
        return 'postal_code';
    }

    public function label(): string
    {
        return 'Postal Code';
    }

    public function icon(): string
    {
        return 'heroicon-o-hashtag';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function formSchema(): array
    {
        return [
            Select::make('operator')
                ->options(self::OPERATORS)
                ->default('starts_with')
                ->selectablePlaceholder(false)
                ->required(),
            TagsInput::make('codes')
                ->label('Postal codes')
                ->placeholder('Add a code or prefix')
                ->helperText('Matches any of these. Case and spaces are ignored, and a ZIP+4 is compared on its first five digits.')
                ->required(),
        ];
    }

    /**
     * "Postal code starts with 995, 996", "Postal code is not one of 10001 +3 more".
     */
    public function summarize(array $data): ?string
    {
        $operator = $data['operator'] ?? null;
        $codes = self::codes($data['codes'] ?? null);

        if (! is_string($operator) || ! array_key_exists($operator, self::OPERATORS) || $codes === []) {
            return null;
        }

        $more = count($codes) - self::SUMMARY_LIMIT;

        return 'Postal code '.lcfirst(self::OPERATORS[$operator]).' '
            .implode(', ', array_slice($codes, 0, self::SUMMARY_LIMIT))
            .($more > 0 ? " +{$more} more" : '');
    }

    public function clause(array $data): ?string
    {
        $operator = $data['operator'] ?? null;
        $codes = self::codes($data['codes'] ?? null);

        if (! is_string($operator) || ! array_key_exists($operator, self::OPERATORS) || $codes === []) {
            return null;
        }

        $more = count($codes) - self::SUMMARY_LIMIT;

        return 'the postal code '.lcfirst(self::OPERATORS[$operator]).' '
            .implode(', ', array_slice($codes, 0, self::SUMMARY_LIMIT))
            .($more > 0 ? " +{$more} more" : '');
    }

    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $operator = $data['operator'] ?? null;
        $codes = self::codes($data['codes'] ?? null);

        if (! is_string($operator) || ! array_key_exists($operator, self::OPERATORS) || $codes === [] || $context->postalCode === null) {
            return RuleConditionOutcome::Unreadable;
        }

        $postalCode = self::normalize($context->postalCode);

        if ($context->country === 'US' || $context->isUsTerritory()) {
            $postalCode = self::zipFive($postalCode);
        }

        $matched = in_array($operator, ['starts_with', 'not_starts_with'], true)
            ? array_any($codes, fn (string $prefix): bool => str_starts_with($postalCode, $prefix))
            : in_array($postalCode, $codes, true);

        return RuleConditionOutcome::fromMatch($matched)
            ->negatedWhen(in_array($operator, ['not_starts_with', 'not_in'], true));
    }

    /**
     * The listed codes, normalized, with blanks dropped.
     *
     * @return list<string>
     */
    private static function codes(mixed $codes): array
    {
        if (! is_array($codes)) {
            return [];
        }

        $normalized = [];

        foreach ($codes as $code) {
            $code = is_string($code) || is_int($code) ? self::zipFive(self::normalize((string) $code)) : '';

            if ($code !== '') {
                $normalized[] = $code;
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $code));
    }

    /**
     * `12345-6789` or `123456789` as `12345`; anything else unchanged.
     */
    private static function zipFive(string $code): string
    {
        return preg_match('/^(\d{5})-?\d{4}$/', $code, $matches) === 1 ? $matches[1] : $code;
    }
}
