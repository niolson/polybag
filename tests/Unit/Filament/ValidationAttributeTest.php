<?php

use App\Filament\Support\ValidationAttribute;

it('lowercases every word of a label but its acronyms', function (string $label, string $attribute): void {
    expect(ValidationAttribute::fromLabel($label))->toBe($attribute);
})->with([
    ['Box Size', 'box size'],
    ['Shipping Method', 'shipping method'],
    ['Country / Region', 'country / region'],
    ['HS Code', 'HS code'],
    ['SKU', 'SKU'],
    ['ZIP Code', 'ZIP code'],
    ['Weight (lbs)', 'weight (lbs)'],
    ['FedEx Account Number', 'FedEx account number'],
    ['Shopify Location', 'Shopify location'],
    ['Google SSO', 'Google SSO'],
    ['Amazon-Fulfilled (FBA) Orders', 'Amazon-fulfilled (FBA) orders'],
    ['Apartment, suite, etc.', 'apartment, suite, etc.'],
]);
