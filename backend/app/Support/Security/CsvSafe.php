<?php

namespace App\Support\Security;

/**
 * CSV exports open in Excel / Google Sheets. A cell that starts with
 * = + - @ (or a tab / line break) is run there as a formula, so a visitor who
 * types a "name" like =HYPERLINK("https://evil","Click") into a public form
 * gets a live link, or worse, into the staff member's spreadsheet.
 * put() writes the row with such text cells starting with ' (shown as text).
 * Numbers, including negative amounts, are left as numbers.
 */
class CsvSafe
{
    /** @param resource $handle */
    public static function put($handle, array $row): int|false
    {
        return fputcsv($handle, array_map([self::class, 'cell'], $row));
    }

    public static function cell(mixed $v): mixed
    {
        if (! is_string($v) || $v === '' || is_numeric($v)) {
            return $v;
        }

        return in_array($v[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true) ? "'".$v : $v;
    }
}
