<?php

namespace App\Deck\Results\Export;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** One worksheet from rows (first row bold as the header), every cell formula-safe. */
final class Sheet implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithStyles, WithTitle
{
    /** @param list<list<mixed>> $rows */
    public function __construct(private readonly string $title, private readonly array $rows, private readonly bool $header = true) {}

    public function array(): array
    {
        return array_map(fn (array $row) => array_map(fn ($cell) => SpreadsheetCell::safe($cell), $row), $this->rows);
    }

    public function title(): string
    {
        // Excel: at most 31 characters, none of : \ / ? * [ ]
        return mb_substr(preg_replace('/[:\\\\\/?*\[\]]/u', ' ', $this->title) ?: 'Sheet', 0, 31);
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane($this->header ? 'A2' : 'A1');

        return $this->header ? [1 => ['font' => ['bold' => true]]] : ['A' => ['font' => ['bold' => true]]];
    }
}
