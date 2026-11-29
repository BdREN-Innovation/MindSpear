<?php

namespace App\Deck\Results\Export;

/** Keeps spreadsheet apps from running a participant's typed text as a formula (CSV and Excel). */
final class SpreadsheetCell
{
    public static function safe(mixed $cell): mixed
    {
        if ($cell === null || is_int($cell) || is_float($cell)) {
            return $cell;
        }
        $cell = (string) $cell;

        return $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $cell : $cell;
    }
}
