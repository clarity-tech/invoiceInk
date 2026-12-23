<?php

namespace App\Support;

/**
 * Writes CSV that a spreadsheet opens safely. Excel and Sheets run a cell that
 * starts with =, +, - or @ as a formula, and names and descriptions are free
 * text, so such a cell is written with a leading apostrophe. Numbers, negative
 * ones included, are left as they are.
 */
class Csv
{
    /** Marks the file as UTF-8, without which Excel misreads names in other scripts. */
    public const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * @param  resource  $stream
     * @param  list<string|int|null>  $row
     */
    public static function write($stream, array $row): void
    {
        fputcsv($stream, array_map(self::cell(...), $row), ',', '"', '');
    }

    private static function cell(string|int|null $value): string
    {
        $value = (string) $value;

        if ($value === '' || is_numeric($value) || ! str_contains("=+-@\t\r\n", $value[0])) {
            return $value;
        }

        return "'".$value;
    }
}
