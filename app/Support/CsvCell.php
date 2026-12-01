<?php

namespace App\Support;

/**
 * Spreadsheet formula injection guard for every CSV export (EA-1, S-04).
 *
 * A text cell that starts with = + - @, a TAB or a carriage return can be run as a formula by
 * Excel, Sheets or LibreOffice. Prefixing an apostrophe makes it plain text. Real numbers
 * (including negatives such as -12.50) are left alone so amounts stay numeric.
 */
final class CsvCell
{
    public static function safe(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * @param  array<int|string, mixed>  $row
     * @return array<int|string, mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::safe(...), $row);
    }
}
