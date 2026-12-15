<?php

use App\Enums\CarrierPackaging;
use App\Models\BoxSize;
use App\Support\DimensionalWeight;

it('classifies only USPS flat-rate packaging and FedEx 10kg/25kg boxes as flat rate', function (): void {
    $expectedFlatRate = [
        CarrierPackaging::UspsFlatRateEnvelope,
        CarrierPackaging::UspsLegalFlatRateEnvelope,
        CarrierPackaging::UspsPaddedFlatRateEnvelope,
        CarrierPackaging::UspsSmallFlatRateBox,
        CarrierPackaging::UspsMediumFlatRateBox,
        CarrierPackaging::UspsLargeFlatRateBox,
        CarrierPackaging::UspsExpressFlatRateEnvelope,
        CarrierPackaging::UspsExpressLegalFlatRateEnvelope,
        CarrierPackaging::UspsExpressPaddedFlatRateEnvelope,
        CarrierPackaging::Fedex10kgBox,
        CarrierPackaging::Fedex25kgBox,
    ];

    foreach (CarrierPackaging::cases() as $packaging) {
        expect($packaging->isFlatRate())
            ->toBe(in_array($packaging, $expectedFlatRate, true), "Failed asserting isFlatRate() for {$packaging->value}");
    }
});

it('computes reference ÷139 DIM math with ceiling-inch rounding', function (): void {
    $whole = DimensionalWeight::fromDimensions(10, 8, 6);

    expect($whole)->not->toBeNull()
        ->and($whole->hasFractionalDimensions())->toBeFalse()
        ->and($whole->formattedRoundedDimensions())->toBe('10 × 8 × 6')
        ->and($whole->cubicInches)->toBe(480)
        ->and($whole->formattedCubicFeet())->toBe('0.28')
        ->and($whole->dimWeight)->toBe(4)
        ->and($whole->exceedsUspsThreshold)->toBeFalse()
        ->and($whole->isFlatRate)->toBeFalse();

    // 10.25 × 8 × 6 rounds up to 11 × 8 × 6 = 528 in³ -> ceil(528 / 139) = 4 lb.
    $fractional = DimensionalWeight::fromDimensions('10.25', '8.00', '6.00');

    expect($fractional)->not->toBeNull()
        ->and($fractional->hasFractionalDimensions())->toBeTrue()
        ->and($fractional->formattedRawDimensions())->toBe('10.25 × 8 × 6')
        ->and($fractional->formattedRoundedDimensions())->toBe('11 × 8 × 6')
        ->and($fractional->cubicInches)->toBe(528)
        ->and($fractional->dimWeight)->toBe(4);

    // 12.1 × 10 × 7 rounds up to 13 × 10 × 7 = 910 in³ -> ceil(6.55) = 7 lb;
    // 10.25 × 7 × 8 rounds up to 11 × 7 × 8 = 616 in³ -> ceil(4.43) = 5 lb.
    $roundsTo13 = DimensionalWeight::fromDimensions(12.1, 10, 7);
    $roundsTo11 = DimensionalWeight::fromDimensions(10.25, 7, 8);

    expect($roundsTo13?->cubicInches)->toBe(910)
        ->and($roundsTo13?->dimWeight)->toBe(7)
        ->and($roundsTo11?->cubicInches)->toBe(616)
        ->and($roundsTo11?->dimWeight)->toBe(5);

    // Exact divisor boundary: 139 in³ = 1 lb, 140 in³ = 2 lb.
    expect(DimensionalWeight::fromDimensions(139, 1, 1)?->dimWeight)->toBe(1)
        ->and(DimensionalWeight::fromDimensions(140, 1, 1)?->dimWeight)->toBe(2);
});

it('detects the USPS 1 cubic foot DIM threshold strictly above 1,728 cubic inches', function (): void {
    $atThreshold = DimensionalWeight::fromDimensions(12, 12, 12);
    $justOver = DimensionalWeight::fromDimensions(12.1, 12, 12);

    expect($atThreshold)->not->toBeNull()
        ->and($atThreshold->cubicInches)->toBe(1728)
        ->and($atThreshold->exceedsUspsThreshold)->toBeFalse()
        ->and($atThreshold->dimWeight)->toBe(13)
        ->and($justOver)->not->toBeNull()
        ->and($justOver->cubicInches)->toBe(1872)
        ->and($justOver->exceedsUspsThreshold)->toBeTrue()
        ->and($justOver->dimWeight)->toBe(14);
});

it('returns null DIM weight for flat-rate packaging and incomplete dimensions, but computes DIM for weight-rated carrier packaging', function (): void {
    $uspsFlatRate = DimensionalWeight::fromDimensions(11.25, 8.75, 6, CarrierPackaging::UspsMediumFlatRateBox);
    $fedex10kg = DimensionalWeight::fromDimensions(15.81, 12.94, 10.19, CarrierPackaging::Fedex10kgBox);
    $fedexMedium = DimensionalWeight::fromDimensions(11.25, 8.75, 4.38, CarrierPackaging::FedexMediumBox);
    $upsExpress = DimensionalWeight::fromDimensions(15, 11, 3, CarrierPackaging::UpsExpressBoxMedium);

    expect($uspsFlatRate)->not->toBeNull()
        ->and($uspsFlatRate->isFlatRate)->toBeTrue()
        ->and($uspsFlatRate->dimWeight)->toBeNull()
        ->and($fedex10kg)->not->toBeNull()
        ->and($fedex10kg->isFlatRate)->toBeTrue()
        ->and($fedex10kg->dimWeight)->toBeNull()
        ->and($fedexMedium)->not->toBeNull()
        ->and($fedexMedium->isFlatRate)->toBeFalse()
        ->and($fedexMedium->dimWeight)->toBe(4)
        ->and($upsExpress)->not->toBeNull()
        ->and($upsExpress->isFlatRate)->toBeFalse()
        ->and($upsExpress->dimWeight)->toBe(4)
        ->and(DimensionalWeight::fromDimensions(null, 8, 6))->toBeNull()
        ->and(DimensionalWeight::fromDimensions(10, 0, 6))->toBeNull()
        ->and(DimensionalWeight::fromDimensions(10, -2, 6))->toBeNull()
        ->and(DimensionalWeight::fromDimensions('abc', 8, 6))->toBeNull();
});

it('builds a passive hint only when reference DIM weight exceeds rounded actual weight', function (): void {
    expect(DimensionalWeight::passiveHint(10, 8, 6, 2.55))->toBe('DIM 4 lb (÷139, not USPS)')
        ->and(DimensionalWeight::passiveHint(10, 8, 6, 3.0))->toBe('DIM 4 lb (÷139, not USPS)')
        ->and(DimensionalWeight::passiveHint(10, 8, 6, 3.01))->toBeNull()
        ->and(DimensionalWeight::passiveHint(10, 8, 6, 4.0))->toBeNull()
        ->and(DimensionalWeight::passiveHint(10, 8, 6, 0))->toBeNull()
        ->and(DimensionalWeight::passiveHint(10, 8, 6, ''))->toBeNull()
        ->and(DimensionalWeight::passiveHint(11.25, 8.75, 6, 1.0, CarrierPackaging::UspsMediumFlatRateBox))->toBeNull()
        ->and(DimensionalWeight::passiveHint(11.25, 8.75, 4.38, 1.0, CarrierPackaging::FedexMediumBox))->toBe('DIM 4 lb (÷139, not USPS)');
});

it('drops the not-USPS note only above the 1 cubic foot USPS DIM threshold', function (): void {
    // 12 × 12 × 12 = 1,728 in³: USPS still bills actual weight.
    expect(DimensionalWeight::passiveHint(12, 12, 12, 5))->toBe('DIM 13 lb (÷139, not USPS)')
        // 14 × 12 × 12 = 2,016 in³: USPS applies DIM too.
        ->and(DimensionalWeight::passiveHint(14, 12, 12, 5))->toBe('DIM 15 lb (÷139)');
});

it('formats box picker and barcode labels with reference DIM weight except on flat-rate packaging', function (): void {
    $own = new BoxSize([
        'label' => 'Medium Box',
        'length' => '10.00',
        'width' => '8.00',
        'height' => '6.00',
        'carrier_packaging' => null,
    ]);

    $flatRate = new BoxSize([
        'label' => 'USPS Small Flat Rate Box',
        'length' => '8.69',
        'width' => '5.44',
        'height' => '1.75',
        'carrier_packaging' => CarrierPackaging::UspsSmallFlatRateBox,
    ]);

    $fedexBox = new BoxSize([
        'label' => 'FedEx Medium Box (deep)',
        'length' => '11.25',
        'width' => '8.75',
        'height' => '4.38',
        'carrier_packaging' => CarrierPackaging::FedexMediumBox,
    ]);

    expect($own->dimensionsWithDimLabel())->toBe('10" × 8" × 6" · 4 lb DIM')
        ->and($own->pickerLabel())->toBe('Medium Box (10" × 8" × 6" · 4 lb DIM)')
        ->and($flatRate->dimensionsWithDimLabel())->toBe('8.69" × 5.44" × 1.75"')
        ->and($flatRate->pickerLabel())->toBe('USPS Small Flat Rate Box (8.69" × 5.44" × 1.75")')
        ->and($fedexBox->dimensionsWithDimLabel())->toBe('11.25" × 8.75" × 4.38" · 4 lb DIM')
        ->and($fedexBox->pickerLabel())->toBe('FedEx Medium Box (deep) (11.25" × 8.75" × 4.38" · 4 lb DIM)');
});
