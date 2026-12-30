<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/** One sheet of the data pack: headings on the first line, every box text so Excel keeps phone numbers and matricules as typed. */
class PackSheet implements FromArray, ShouldAutoSize, WithEvents, WithTitle
{
    public function __construct(private string $title, private array $headings, private array $rows) {}

    public function array(): array
    {
        return $this->headings ? array_merge([$this->headings], $this->rows) : $this->rows;
    }

    public function title(): string
    {
        // Excel refuses these in a sheet name.
        return trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $this->title)) ?: 'Sheet';
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $sheet = $event->sheet->getDelegate();
            if ($this->headings) {
                $sheet->getStyle('1:1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
                if ($this->rows === []) {
                    // Boxes to fill: text, so 677123456 stays 677123456 and 0457 stays 0457.
                    $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($this->headings));
                    $sheet->getStyle("A2:{$last}500")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
                }
            } else {
                $sheet->getStyle('A1:A4')->getFont()->setBold(true);
            }
        }];
    }
}
