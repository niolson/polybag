<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Field;
use Illuminate\Support\Str;

/**
 * The name a field goes by in a validation message. Filament lowercases only a
 * label's first letter, so "Box Size" fails as "The box Size field is required.";
 * this lowercases every word but an acronym, a name written with a second
 * capital, and a proper noun ("HS Code" → "HS code", "FedEx Account Number" →
 * "FedEx account number", "Shopify Location" → "Shopify location").
 */
class ValidationAttribute
{
    /**
     * Words kept capitalized: the names of the services PolyBag connects to.
     */
    private const PROPER_NOUNS = ['Amazon', 'Azure', 'Entra', 'Google', 'Microsoft', 'Shopify'];

    public static function fromLabel(string $label): string
    {
        return preg_replace_callback(
            '/[\p{L}\p{N}]+/u',
            fn (array $word): string => self::keepsCapitals($word[0]) ? $word[0] : Str::lower($word[0]),
            $label,
        );
    }

    private static function keepsCapitals(string $word): bool
    {
        return preg_match('/\p{Lu}.*\p{Lu}/u', $word) === 1 || in_array($word, self::PROPER_NOUNS, true);
    }

    /**
     * For `Field::configureUsing()`: every field without its own validation
     * attribute is named from its label this way.
     */
    public static function configure(Field $field): void
    {
        $field->validationAttribute(function (Field $component): ?string {
            $label = $component->getLabel();

            return is_string($label) && $label !== '' ? self::fromLabel($label) : null;
        });
    }
}
