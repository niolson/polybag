<?php

namespace App\Support;

use BackedEnum;
use Stringable;

/**
 * Neutralizes spreadsheet formula injection (CSV / DDE injection) before
 * writing rows with `fputcsv()`.
 *
 * Spreadsheets (Excel, LibreOffice Calc, Google Sheets) interpret string cells
 * beginning with `=`, `+`, `-`, `@`, `\t`, or `\r` (including after leading
 * whitespace) as formulas. Prefixing those string cells with a single quote
 * (`'`) forces text interpretation while leaving native numeric values intact.
 */
final class Csv
{
    /**
     * Neutralize a single CSV cell value against spreadsheet formula injection.
     */
    public static function sanitizeCell(mixed $value): bool|float|int|string|null
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (! is_string($value)) {
            $value = json_encode($value) ?: '';
        }

        if ($value === '') {
            return '';
        }

        if (preg_match('/^[\t\r=+\-@]/', $value) === 1) {
            return "'".$value;
        }

        // Also neutralize formula triggers preceded by ASCII/Unicode whitespace
        // or a UTF-8 BOM (falling back to ASCII trim if invalid UTF-8).
        $utf8Match = @preg_match('/^[\s\x00\x{FEFF}]+[=+\-@]/u', $value);
        if ($utf8Match === 1) {
            return "'".$value;
        }

        if ($utf8Match === false) {
            $trimmed = ltrim($value, " \t\r\n\v\0");
            if ($trimmed !== '' && preg_match('/^[=+\-@]/', $trimmed) === 1) {
                return "'".$value;
            }
        }

        return $value;
    }

    /**
     * Neutralize every cell in a CSV row.
     *
     * @param  array<int|string, mixed>  $row
     * @return list<bool|float|int|string|null>
     */
    public static function sanitizeRow(array $row): array
    {
        return array_values(array_map(self::sanitizeCell(...), $row));
    }

    /**
     * Write a neutralized row to an open CSV stream.
     *
     * @param  resource|false  $handle
     * @param  array<int|string, mixed>  $row
     */
    public static function writeRow(mixed $handle, array $row): int|false
    {
        if (! is_resource($handle)) {
            return false;
        }

        return fputcsv($handle, self::sanitizeRow($row), escape: '');
    }
}
