<?php

use App\Enums\PackageStatus;
use App\Support\Csv;

it('neutralizes strings starting with formula trigger characters', function (string $input, string $expected): void {
    expect(Csv::sanitizeCell($input))->toBe($expected);
})->with([
    'equals formula' => ['=CMD|\' /C calc\'!A0', '\'=CMD|\' /C calc\'!A0'],
    'plus formula' => ['+SUM(A1:A2)', '\'+SUM(A1:A2)'],
    'minus formula' => ['-2+3+cmd|\' /C calc\'!A0', '\'-2+3+cmd|\' /C calc\'!A0'],
    'at formula' => ['@SUM(1+1)*cmd|\' /C calc\'!A0', '\'@SUM(1+1)*cmd|\' /C calc\'!A0'],
    'leading tab' => ["\t=1+1", "'\t=1+1"],
    'leading carriage return' => ["\r=1+1", "'\r=1+1"],
    'leading spaces before equals' => ['  =HYPERLINK("https://evil.example")', '\'  =HYPERLINK("https://evil.example")'],
    'leading newline before plus' => ["\n+1+1", "'\n+1+1"],
    'leading utf-8 bom before equals' => ["\xEF\xBB\xBF=1+1", "'\xEF\xBB\xBF=1+1"],
    'leading nbsp before at' => ["\u{00A0}@SUM(A1)", "'\u{00A0}@SUM(A1)"],
]);

it('leaves safe strings, numbers, booleans, nulls, and enums intact', function (): void {
    expect(Csv::sanitizeCell('ORD-12345'))->toBe('ORD-12345')
        ->and(Csv::sanitizeCell('Jane Doe'))->toBe('Jane Doe')
        ->and(Csv::sanitizeCell(''))->toBe('')
        ->and(Csv::sanitizeCell(null))->toBeNull()
        ->and(Csv::sanitizeCell(42))->toBe(42)
        ->and(Csv::sanitizeCell(-3.5))->toBe(-3.5)
        ->and(Csv::sanitizeCell(true))->toBeTrue()
        ->and(Csv::sanitizeCell(PackageStatus::Shipped))->toBe('shipped');
});

it('writes RFC-4180 neutralized rows to an open stream', function (): void {
    $stream = fopen('php://temp', 'r+');
    Csv::writeRow($stream, ['=1+1', 'ORD-100', 'trailing\\', 12.5, PackageStatus::Shipped]);
    rewind($stream);

    $parsed = fgetcsv($stream, escape: '');
    fclose($stream);

    expect($parsed)->toBe(["'=1+1", 'ORD-100', 'trailing\\', '12.5', 'shipped']);
});
