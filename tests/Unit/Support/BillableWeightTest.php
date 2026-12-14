<?php

use App\DataTransferObjects\Shipping\RateResponse;
use App\Support\BillableWeight;

it('converts carrier weight units to pounds', function (mixed $value, mixed $unit, ?float $expected): void {
    expect(BillableWeight::toPounds($value, $unit))->toBe($expected);
})->with([
    'pounds LB' => [7, 'LB', 7.0],
    'pounds LBS string' => ['17.0', 'LBS', 17.0],
    'pounds POUND' => [3.5, 'POUND', 3.5],
    'pounds lowercase' => [2.6, ' lbs ', 2.6],
    'kilograms KG' => [1.81437, 'KG', 4.0],
    'kilograms KILOGRAM' => [3.175, 'KILOGRAM', 7.0],
    'grams GRAM' => [1814.37, 'GRAM', 4.0],
    'grams GRAMS' => [453.59, 'GRAMS', 1.0],
    'ounces OZ' => [24, 'OZ', 1.5],
    'ounces OUNCE' => [8, 'OUNCE', 0.5],
    'zero weight' => [0, 'LB', null],
    'negative weight' => [-2, 'LB', null],
    'null weight' => [null, 'LB', null],
    'non-numeric weight' => ['abc', 'LB', null],
    'unknown unit' => [5, 'STONES', null],
    'null unit' => [5, null, null],
]);

it('checks whether billable weight exceeds rounded actual weight', function (float $billable, float $actual, bool $expected): void {
    expect(BillableWeight::exceedsActual($billable, $actual))->toBe($expected);
})->with([
    'normal rounding up does not exceed' => [3.0, 2.55, false],
    'sub-pound rounding to 1 lb does not exceed' => [1.0, 0.35, false],
    'DIM above ceil(actual) exceeds' => [4.0, 2.55, true],
    'FedEx Ground 1.1 lb on 0.35 lb exceeds ceil(0.35)=1' => [1.1, 0.35, true],
    'exact integer match does not exceed' => [5.0, 5.0, false],
]);

it('formats billable weight cleanly without trailing zeros', function (float $pounds, string $expected): void {
    expect(BillableWeight::format($pounds))->toBe($expected);
})->with([
    'whole pounds' => [4.0, '4 lb'],
    'half pound' => [4.5, '4.5 lb'],
    'tenth pound' => [16.6, '16.6 lb'],
    'two decimals' => [2.55, '2.55 lb'],
]);

it('builds a quiet ship notice only when billable weight exceeds rounded actual weight', function (): void {
    expect(BillableWeight::shipNotice(7.0, 2.55))->toBe('Billed as 7 lb (dimensional)')
        ->and(BillableWeight::shipNotice(3.0, 2.55))->toBeNull()
        ->and(BillableWeight::shipNotice(null, 2.55))->toBeNull()
        ->and(BillableWeight::shipNotice(7.0, null))->toBeNull()
        ->and(BillableWeight::shipNotice(1.0, 0.0))->toBeNull();
});

it('preserves billableWeight across RateResponse serialization and copy helpers', function (): void {
    $rate = new RateResponse(
        carrier: 'UPS',
        serviceCode: '03',
        serviceName: 'UPS Ground',
        price: 34.69,
        billableWeight: 7.0,
    );

    $roundTripped = RateResponse::fromArray($rate->toArray());

    expect($roundTripped->billableWeight)->toBe(7.0)
        ->and($rate->withOfferId('01JTEST')->billableWeight)->toBe(7.0)
        ->and($rate->withCatalogIdentity(1, 2)->billableWeight)->toBe(7.0);

    $withoutBillable = RateResponse::fromArray([
        'carrier' => 'USPS',
        'serviceCode' => 'USPS_GROUND_ADVANTAGE',
        'serviceName' => 'USPS Ground Advantage',
        'price' => 10.68,
        'deliveryCommitment' => null,
        'deliveryDate' => null,
        'transitTime' => null,
    ]);

    expect($withoutBillable->billableWeight)->toBeNull();
});
