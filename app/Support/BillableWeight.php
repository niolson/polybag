<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Unit conversion, DIM-threshold comparison, and formatting for carrier-reported
 * billable weight (`billable-weight/01`).
 *
 * Every carrier adapter converts through {@see toPounds()} rather than assuming
 * pounds: Amazon Shipping v2 normalizes to metric internally and returns
 * kilograms or grams even when the rate request was sent in pounds.
 */
final class BillableWeight
{
    private const POUNDS_PER_KILOGRAM = 2.20462262185;

    private const GRAMS_PER_POUND = 453.59237;

    private const OUNCES_PER_POUND = 16.0;

    /**
     * Convert a carrier-reported weight and unit into pounds, rounded to two
     * decimal places. Returns null when the value is missing, non-positive, or
     * carries an unrecognized unit — never guessing a unit or inventing a weight.
     */
    public static function toPounds(mixed $value, mixed $unit): ?float
    {
        if (! is_numeric($value) || ! is_string($unit)) {
            return null;
        }

        $amount = (float) $value;

        if (! is_finite($amount) || $amount <= 0) {
            return null;
        }

        $pounds = match (strtoupper(trim($unit))) {
            'LB', 'LBS', 'POUND', 'POUNDS' => $amount,
            'KG', 'KGS', 'KILOGRAM', 'KILOGRAMS' => $amount * self::POUNDS_PER_KILOGRAM,
            'G', 'GM', 'GRAM', 'GRAMS' => $amount / self::GRAMS_PER_POUND,
            'OZ', 'OZS', 'OUNCE', 'OUNCES' => $amount / self::OUNCES_PER_POUND,
            default => null,
        };

        if ($pounds === null) {
            return null;
        }

        $rounded = round($pounds, 2);

        return $rounded > 0 ? $rounded : null;
    }

    /**
     * Whether a carrier's billed weight exceeds the normal whole-pound rounded
     * actual weight, meaning dimensional weight drove the price.
     */
    public static function exceedsActual(float $billableWeight, float $actualWeight): bool
    {
        return $billableWeight > ceil($actualWeight);
    }

    /**
     * Format a billable weight in pounds without trailing decimal zeros
     * (e.g. `4 lb`, `4.5 lb`, `16.6 lb`).
     */
    public static function format(float $pounds): string
    {
        $formatted = rtrim(rtrim(number_format($pounds, 2, '.', ''), '0'), '.');

        return $formatted.' lb';
    }

    /**
     * Quiet inline copy for the Ship page rate row when dimensional weight
     * exceeds the rounded actual weight; null otherwise.
     */
    public static function shipNotice(?float $billableWeight, ?float $actualWeight): ?string
    {
        // Without an actual weight, any billed weight (even a carrier's
        // 1 lb minimum) would look dimensional.
        if ($billableWeight === null || $actualWeight === null || $actualWeight <= 0) {
            return null;
        }

        if (! self::exceedsActual($billableWeight, $actualWeight)) {
            return null;
        }

        return 'Billed as '.self::format($billableWeight).' (dimensional)';
    }
}
