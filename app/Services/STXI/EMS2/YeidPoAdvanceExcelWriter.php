<?php

namespace App\Services\STXI\EMS2;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class YeidPoAdvanceExcelWriter
{
    private const HEADER_ROW = 4;

    private const SUB_HEADER_ROW = 5;

    private const FIRST_DATA_ROW = 6;

    /**
     * @param  array{meta: array<string, mixed>, columns: array<int, array<string, mixed>>, rows: array<int, array<string, mixed>>, totals: array<string, mixed>}  $report
     */
    public function build(array $report): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Result1');

        $columns = $report['columns'];
        $rows = $report['rows'];
        $totals = $report['totals'];
        $meta = $report['meta'];
        $columnCount = count($columns);
        $lastColumn = Coordinate::stringFromColumnIndex($columnCount);

        $sheet->setCellValue('A1', 'YEID PO Advance');
        $sheet->setCellValue('A2', 'Updated on : ' . now()->format('d-M-y H:i'));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $this->writeHeaders($sheet, $columns);
        $this->writeRows($sheet, $columns, $rows);
        $this->writeTotals($sheet, $columns, $totals, count($rows));

        $lastDataRow = self::FIRST_DATA_ROW + count($rows) - 1;
        $totalsRow = $lastDataRow + 1;

        $this->applyBalanceStockConditionalFormatting($sheet, $columns, $lastDataRow);

        $sheet->freezePane('E' . self::FIRST_DATA_ROW);
        $sheet->getStyle('A' . self::HEADER_ROW . ':' . $lastColumn . $totalsRow)
            ->getBorders()
            ->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN);

        for ($row = self::FIRST_DATA_ROW; $row <= $lastDataRow; $row++) {
            $sheet->getRowDimension($row)->setRowHeight(18);
        }

        $sheet->getRowDimension(self::HEADER_ROW)->setRowHeight(54);
        $sheet->getRowDimension(self::SUB_HEADER_ROW)->setRowHeight(20);

        $sheet->getStyle('A' . self::HEADER_ROW . ':' . $lastColumn . self::SUB_HEADER_ROW)
            ->getAlignment()
            ->setWrapText(true)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);

        $sheet->getStyle('A' . self::HEADER_ROW . ':' . $lastColumn . self::SUB_HEADER_ROW)
            ->getFont()
            ->setBold(true);

        $sheet->getStyle('A' . self::FIRST_DATA_ROW . ':' . $lastColumn . $totalsRow)
            ->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER);

        $sheet->getStyle('B' . self::FIRST_DATA_ROW . ':F' . $totalsRow)
            ->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_LEFT);

        $sheet->getStyle('A' . $totalsRow . ':' . $lastColumn . $totalsRow)
            ->getFont()
            ->setBold(true);

        $sheet->getStyle('A' . $totalsRow . ':' . $lastColumn . $totalsRow)
            ->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setARGB('FFF2CC');

        $sheet->getStyle('A' . self::FIRST_DATA_ROW . ':' . $lastColumn . $totalsRow)
            ->getNumberFormat()
            ->setFormatCode('#,##0');

        $this->applyColumnFormats($sheet, $columns);

        foreach ($columns as $index => $column) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->getColumnDimension($letter)->setWidth($this->columnWidth($column));
        }

        $sheet->getStyle('A1:' . $lastColumn . '2')->getFont()->setName('Calibri');

        $sheet->getPageSetup()
            ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0);

        return $spreadsheet;
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     */
    private function writeHeaders(Worksheet $sheet, array $columns): void
    {
        $position = 0;

        while ($position < count($columns)) {
            $column = $columns[$position];
            $letter = Coordinate::stringFromColumnIndex($position + 1);

            if (!isset($column['group'])) {
                $sheet->setCellValue($letter . self::HEADER_ROW, (string) $column['label']);
                $sheet->mergeCells($letter . self::HEADER_ROW . ':' . $letter . self::SUB_HEADER_ROW);
                $this->applyHeaderFill($sheet, $letter, $column);
                $position++;
                continue;
            }

            $group = (string) $column['group'];
            $end = $position;
            while ($end + 1 < count($columns) && ($columns[$end + 1]['group'] ?? null) === $group) {
                $end++;
            }

            $startLetter = Coordinate::stringFromColumnIndex($position + 1);
            $endLetter = Coordinate::stringFromColumnIndex($end + 1);

            $sheet->setCellValue($startLetter . self::HEADER_ROW, $group);
            if ($position !== $end) {
                $sheet->mergeCells($startLetter . self::HEADER_ROW . ':' . $endLetter . self::HEADER_ROW);
            }

            for ($index = $position; $index <= $end; $index++) {
                $monthLetter = Coordinate::stringFromColumnIndex($index + 1);
                $sheet->setCellValue($monthLetter . self::SUB_HEADER_ROW, (string) $columns[$index]['label']);
                $sheet->getStyle($monthLetter . self::HEADER_ROW . ':' . $monthLetter . self::SUB_HEADER_ROW)
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setARGB($this->headerColor($columns[$index]));
            }

            $position = $end + 1;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function writeRows(Worksheet $sheet, array $columns, array $rows): void
    {
        $rowNumber = self::FIRST_DATA_ROW;

        foreach ($rows as $row) {
            foreach ($columns as $index => $column) {
                $key = (string) $column['key'];
                $value = $row[$key] ?? null;
                $letter = Coordinate::stringFromColumnIndex($index + 1);

                if ($value === null) {
                    continue;
                }

                if (($column['type'] ?? null) === 'date' && is_string($value) && trim($value) !== '') {
                    try {
                        $value = ExcelDate::PHPToExcel(new \DateTimeImmutable($value));
                    } catch (\Throwable $e) {
                        // Keep the original value if it is not a parseable date.
                    }
                }

                $sheet->setCellValue($letter . $rowNumber, $value);
            }

            $rowNumber++;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<string, mixed>  $totals
     */
    private function writeTotals(Worksheet $sheet, array $columns, array $totals, int $rowCount): void
    {
        $rowNumber = self::FIRST_DATA_ROW + $rowCount;
        $labelWritten = false;

        foreach ($columns as $index => $column) {
            $key = (string) $column['key'];
            $letter = Coordinate::stringFromColumnIndex($index + 1);

            if (!$labelWritten && $column['type'] === 'text') {
                $sheet->setCellValue($letter . $rowNumber, 'TOTAL');
                $labelWritten = true;
                continue;
            }

            if ($column['type'] !== 'number' || !array_key_exists($key, $totals)) {
                continue;
            }

            $sheet->setCellValue($letter . $rowNumber, $totals[$key]);
        }

        $remarkIndex = null;
        foreach ($columns as $index => $column) {
            if ($column['key'] === 'remark') {
                $remarkIndex = $index;
                break;
            }
        }

        if ($remarkIndex !== null && !empty($totals['remark_count'])) {
            $letter = Coordinate::stringFromColumnIndex($remarkIndex + 1);
            $sheet->setCellValue($letter . $rowNumber, 'Need to prepare: ' . $totals['remark_count']);
        }
    }

    /**
     * Highlight negative balance stock cells with a light red fill and red
     * font, matching the original macro's conditional formatting.
     *
     * @param  array<int, array<string, mixed>>  $columns
     */
    private function applyBalanceStockConditionalFormatting(
        Worksheet $sheet,
        array $columns,
        int $lastDataRow
    ): void {
        if ($lastDataRow < self::FIRST_DATA_ROW) {
            return;
        }

        $balanceIndex = null;
        foreach ($columns as $index => $column) {
            if (($column['key'] ?? null) === 'bal_stock') {
                $balanceIndex = $index;
                break;
            }
        }

        if ($balanceIndex === null) {
            return;
        }

        $letter = Coordinate::stringFromColumnIndex($balanceIndex + 1);
        $range = $letter . self::FIRST_DATA_ROW . ':' . $letter . $lastDataRow;

        $conditional = new Conditional();
        $conditional->setConditionType(Conditional::CONDITION_CELLIS);
        $conditional->setOperatorType(Conditional::OPERATOR_LESSTHAN);
        $conditional->addCondition('0');
        $conditional->getStyle()->getFont()->getColor()->setARGB('FFFF0000');
        $conditional->getStyle()
            ->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setARGB('FFFFEDFB');

        $styles = $sheet->getStyle($range)->getConditionalStyles();
        $styles[] = $conditional;
        $sheet->getStyle($range)->setConditionalStyles($styles);
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     */
    private function applyColumnFormats(Worksheet $sheet, array $columns): void
    {
        $rowCount = $sheet->getHighestDataRow();
        $fillEndRow = max(self::FIRST_DATA_ROW, $rowCount - 1);

        foreach ($columns as $index => $column) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);

            if ($column['type'] === 'date') {
                $sheet->getStyle($letter . self::FIRST_DATA_ROW . ':' . $letter . $rowCount)
                    ->getNumberFormat()
                    ->setFormatCode('DD-MMM-YY');
            }

            if ($column['type'] === 'number') {
                $sheet->getStyle($letter . self::FIRST_DATA_ROW . ':' . $letter . $rowCount)
                    ->getNumberFormat()
                    ->setFormatCode('#,##0');
                $sheet->getStyle($letter . self::FIRST_DATA_ROW . ':' . $letter . $rowCount)
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }

            if ($column['type'] === 'index') {
                $sheet->getStyle($letter . self::FIRST_DATA_ROW . ':' . $letter . $rowCount)
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }

            if (($column['kind'] ?? null) === 'fc') {
                $fill = ($column['source'] ?? '') === 'grp' ? 'DDEBF7' : 'FFFCE7';
                $sheet->getStyle($letter . self::FIRST_DATA_ROW . ':' . $letter . $fillEndRow)
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setARGB($fill);
            }

            if (($column['kind'] ?? null) === 'po') {
                $sheet->getStyle($letter . self::FIRST_DATA_ROW . ':' . $letter . $fillEndRow)
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setARGB('F2F7F8');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private function applyHeaderFill(Worksheet $sheet, string $letter, array $column): void
    {
        $sheet->getStyle($letter . self::HEADER_ROW . ':' . $letter . self::SUB_HEADER_ROW)
            ->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setARGB($this->headerColor($column));
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private function headerColor(array $column): string
    {
        $key = (string) $column['key'];

        if (in_array($key, ['stx_stock', 'ost_po', 'total_stock', 'issue_po_date'], true)) {
            return 'CCFFCC';
        }

        if (($column['kind'] ?? null) === 'fc') {
            return ($column['source'] ?? '') === 'grp' ? 'DDEBF7' : 'FFFCE7';
        }

        if (in_array($key, ['total_cpo_fc', 'ost_cpo'], true)) {
            return 'FFFCE7';
        }

        if ($key === 'bal_stock') {
            return 'FFD9D9';
        }

        if (($column['kind'] ?? null) === 'po' || in_array($key, ['total_po', 'remark'], true)) {
            return 'DDEAEB';
        }

        return 'FFF2DD';
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private function columnWidth(array $column): float
    {
        $key = (string) $column['key'];

        return match ($key) {
            'no' => 6,
            'item_code', 'maker_pn' => 22,
            'description' => 26,
            'maker_name', 'supplier_name' => 30,
            'yield_model_no', 'yield_model_status' => 18,
            'issue_po_date' => 16,
            'remark' => 20,
            default => ($column['kind'] ?? null) !== null ? 11 : 14,
        };
    }
}
