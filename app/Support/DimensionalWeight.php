<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\CarrierPackaging;

/**
 * Reference dimensional-weight (DIM) math using the standard commercial ÷139
 * divisor and whole-inch ceiling rounding (`billable-weight/02`).
 *
 * Distinct from {@see BillableWeight}, which handles carrier-reported billing
 * weights returned by rating APIs: this class computes pre-rate reference DIM
 * figures for Box Sizes, pickers, barcode sheets, and passive packing hints.
 */
final readonly class DimensionalWeight
{
    public const STANDARD_DIVISOR = 139;

    public const USPS_THRESHOLD_CUBIC_INCHES = 1728;

    public function __construct(
        public float $rawLength,
        public float $rawWidth,
        public float $rawHeight,
        public int $roundedLength,
        public int $roundedWidth,
        public int $roundedHeight,
        public int $cubicInches,
        public float $cubicFeet,
        public ?int $dimWeight,
        public bool $exceedsUspsThreshold,
        public bool $isFlatRate,
    ) {}

    /**
     * Compute reference DIM math for the given dimensions and optional carrier
     * packaging. Returns null when any dimension is missing or non-positive.
     *
     * Flat-rate packaging still returns rounded volume measurements so callers
     * can inspect them, while setting {@see $dimWeight} to null.
     */
    public static function fromDimensions(
        mixed $length,
        mixed $width,
        mixed $height,
        ?CarrierPackaging $carrierPackaging = null,
    ): ?self {
        $rawLength = self::parsePositiveFloat($length);
        $rawWidth = self::parsePositiveFloat($width);
        $rawHeight = self::parsePositiveFloat($height);

        if ($rawLength === null || $rawWidth === null || $rawHeight === null) {
            return null;
        }

        $roundedLength = (int) ceil($rawLength);
        $roundedWidth = (int) ceil($rawWidth);
        $roundedHeight = (int) ceil($rawHeight);
        $cubicInches = $roundedLength * $roundedWidth * $roundedHeight;
        $cubicFeet = $cubicInches / self::USPS_THRESHOLD_CUBIC_INCHES;
        $isFlatRate = $carrierPackaging?->isFlatRate() ?? false;
        $dimWeight = $isFlatRate
            ? null
            : intdiv($cubicInches + self::STANDARD_DIVISOR - 1, self::STANDARD_DIVISOR);

        return new self(
            rawLength: $rawLength,
            rawWidth: $rawWidth,
            rawHeight: $rawHeight,
            roundedLength: $roundedLength,
            roundedWidth: $roundedWidth,
            roundedHeight: $roundedHeight,
            cubicInches: $cubicInches,
            cubicFeet: $cubicFeet,
            dimWeight: $dimWeight,
            exceedsUspsThreshold: $cubicInches > self::USPS_THRESHOLD_CUBIC_INCHES,
            isFlatRate: $isFlatRate,
        );
    }

    /**
     * Passive inline hint when the reference ÷139 DIM weight exceeds the
     * whole-pound rounded actual weight; null otherwise or for flat-rate boxes.
     *
     * At or under 1 ft³ USPS bills by actual weight, so the hint says it does
     * not apply to USPS. `<x-dimensional-weight-script>` mirrors this in the
     * browser; keep the two in step.
     */
    public static function passiveHint(
        mixed $length,
        mixed $width,
        mixed $height,
        mixed $actualWeight,
        ?CarrierPackaging $carrierPackaging = null,
    ): ?string {
        $dim = self::fromDimensions($length, $width, $height, $carrierPackaging);

        if ($dim === null || $dim->dimWeight === null) {
            return null;
        }

        $weight = self::parsePositiveFloat($actualWeight);

        if ($weight === null) {
            return null;
        }

        if (! BillableWeight::exceedsActual((float) $dim->dimWeight, $weight)) {
            return null;
        }

        return sprintf(
            'DIM %d lb (÷%d%s)',
            $dim->dimWeight,
            self::STANDARD_DIVISOR,
            $dim->exceedsUspsThreshold ? '' : ', not USPS',
        );
    }

    /**
     * Resolve a raw Filament form state value into a {@see CarrierPackaging}.
     */
    public static function resolveCarrierPackaging(mixed $value): ?CarrierPackaging
    {
        if ($value instanceof CarrierPackaging) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return CarrierPackaging::tryFrom($value);
        }

        return null;
    }

    /**
     * Format an inch measurement without trailing decimal zeros (e.g. `10`, `10.25`).
     */
    public static function formatInches(float $inches): string
    {
        return rtrim(rtrim(number_format($inches, 2, '.', ''), '0'), '.');
    }

    /**
     * Whether any raw dimension has a fractional part that rounds up under
     * carrier ceiling-inch rules.
     */
    public function hasFractionalDimensions(): bool
    {
        return $this->rawLength < $this->roundedLength
            || $this->rawWidth < $this->roundedWidth
            || $this->rawHeight < $this->roundedHeight;
    }

    public function formattedRawDimensions(): string
    {
        return sprintf(
            '%s × %s × %s',
            self::formatInches($this->rawLength),
            self::formatInches($this->rawWidth),
            self::formatInches($this->rawHeight),
        );
    }

    public function formattedRoundedDimensions(): string
    {
        return sprintf('%d × %d × %d', $this->roundedLength, $this->roundedWidth, $this->roundedHeight);
    }

    public function formattedCubicInches(): string
    {
        return number_format($this->cubicInches);
    }

    public function formattedCubicFeet(): string
    {
        return number_format($this->cubicFeet, 2, '.', '');
    }

    private static function parsePositiveFloat(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $amount = (float) $value;

        if (! is_finite($amount) || $amount <= 0) {
            return null;
        }

        return $amount;
    }
}
