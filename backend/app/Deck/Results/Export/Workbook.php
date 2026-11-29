<?php

namespace App\Deck\Results\Export;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** An .xlsx made of Sheets, in order. */
final class Workbook implements WithMultipleSheets
{
    /** @param list<Sheet> $sheets */
    public function __construct(private readonly array $sheets) {}

    public function sheets(): array
    {
        return $this->sheets;
    }
}
