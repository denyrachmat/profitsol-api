<?php

namespace App\Exports\PORTAL;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

class PageVisitExport implements FromArray, WithHeadings
{
    public $headerRow = [];
    public $rows = [];

    public function __construct(array $headings, array $rows)
    {
        $this->headerRow = $headings;
        $this->rows = $rows;
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return $this->headerRow;
    }
}
