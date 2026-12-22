<?php

use App\Enums\DutiesTerms;
use App\Enums\ShipmentStatus;
use App\Services\Audit\ShipmentAuditDiff;
use Illuminate\Support\Carbon;

/**
 * `audit-log-coverage/01`: a value that differs only in form is not a change,
 * so an import re-sending the same order logs nothing.
 */
it('treats the same value in another form as no change', function (array $before, array $after): void {
    expect(ShipmentAuditDiff::isEmpty(ShipmentAuditDiff::between($before, $after)))->toBeTrue();
})->with([
    'a decimal as cast and as imported' => [['value' => '12.50'], ['value' => 12.5]],
    'a decimal as a short string' => [['value' => '12.50'], ['value' => '12.5']],
    'a date and its timestamp' => [['ship_by' => Carbon::parse('2026-12-20')], ['ship_by' => '2026-12-20 00:00:00']],
    'an enum and its value' => [['status' => ShipmentStatus::Open], ['status' => 'open']],
    'an ID as a string' => [['channel_id' => 7], ['channel_id' => '7']],
    'blank text and null' => [['export_itn' => null], ['export_itn' => '  ']],
    'an address in another case and spacing' => [['address1' => '123 Main St'], ['address1' => ' 123  MAIN ST']],
    'residential as an integer' => [['residential' => true], ['residential' => 1]],
]);

it('compares only the fields present after', function (): void {
    $diff = ShipmentAuditDiff::between(['value' => '1.00', 'city' => 'Tacoma'], ['duties_terms' => DutiesTerms::Ddp]);

    expect($diff)->toBe([
        'old' => ['duties_terms' => null],
        'new' => ['duties_terms' => 'ddp'],
        'pii_fields_changed' => [],
    ]);
});

it('names a changed recipient field without its value', function (): void {
    $diff = ShipmentAuditDiff::between(['email' => 'a@example.com', 'residential' => null], ['email' => 'b@example.com', 'residential' => false]);

    expect($diff)->toBe(['old' => [], 'new' => [], 'pii_fields_changed' => ['email', 'residential']]);
});
