<?php

namespace App\Services\CMS;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ExcelArtifactCombiner
{
    private const FILL_GREEN = 'C6EFCE';
    private const FILL_RED = 'FFC7CE';
    public function merge(array $files, string $outputPath): int
    {
        if ($files === []) {
            throw new \RuntimeException('No Excel files to combine.');
        }

        $groups = $this->collectGroups($files);

        if ($groups === []) {
            throw new \RuntimeException('No worksheets were found in the Excel downloads.');
        }

        $workbook = new Spreadsheet();
        $workbook->removeSheetByIndex(0);

        foreach ($groups as $title => $group) {
            $worksheet = $workbook->createSheet();
            $worksheet->setTitle($this->uniqueTitle($workbook, $title));
            $this->writeGroup($worksheet, $group);
        }

        $writer = new Xlsx($workbook);
        $writer->save($outputPath);
        $workbook->disconnectWorksheets();

        return count($groups);
    }

    /**
     * @return array<string, array{headers: array<int, string>, sources: array<int, array{file: string, sheet: int}>}>
     */
    private function collectGroups(array $files): array
    {
        $groups = [];

        foreach ($files as $file) {
            if (!is_string($file) || !is_file($file)) {
                throw new \RuntimeException('An Excel download file is missing.');
            }

            $source = $this->loadWorkbook($file);

            foreach ($source->getAllSheets() as $sheetIndex => $sheet) {
                $title = $this->sheetTitle($sheet);
                $headerRow = $this->findHeaderRow($sheet);
                $headers = $this->headerLabels($sheet, $headerRow);

                if (!isset($groups[$title])) {
                    $groups[$title] = [
                        'headers' => array_values($headers),
                        'sources' => [],
                    ];
                }

                foreach ($headers as $header) {
                    if (!in_array($header, $groups[$title]['headers'], true)) {
                        $groups[$title]['headers'][] = $header;
                    }
                }

                $groups[$title]['sources'][] = [
                    'file' => $file,
                    'sheet' => (int) $sheetIndex,
                ];
            }

            $source->disconnectWorksheets();
        }

        return $groups;
    }

    /**
     * @param array{headers: array<int, string>, sources: array<int, array{file: string, sheet: int}>} $group
     */
    private function writeGroup(Worksheet $worksheet, array $group): void
    {
        $outputColumns = [];
        foreach ($group['headers'] as $index => $header) {
            $outputColumns[$header] = $index + 1;
        }

        // Date-bucket columns (e.g. "1 Nov 2026") and the MRP Date column.
        // Used to fill buckets a source sheet does not have with 0 so the
        // combined sheet does not look shifted to the right.
        $bucketColumns = [];
        $mrpHeader = null;
        foreach ($outputColumns as $header => $outputColumn) {
            if (strcasecmp(trim((string) $header), 'MRP Date') === 0) {
                $mrpHeader = $header;
            }

            $date = $this->parseReportDate((string) $header);
            if ($date !== null) {
                $bucketColumns[$outputColumn] = ['header' => $header, 'date' => $date];
            }
        }

        $outputHeaderRow = null;
        $outputRow = 1;
        $firstSource = true;

        foreach ($group['sources'] as $sourceInfo) {
            $source = $this->loadWorkbook($sourceInfo['file']);
            $sheet = $source->getSheet($sourceInfo['sheet']);
            $headerRow = $this->findHeaderRow($sheet);
            $sourceHeaders = $this->headerLabels($sheet, $headerRow);
            $sourceColumns = array_flip($sourceHeaders);
            $sourceMrpColumn = $mrpHeader !== null ? ($sourceColumns[$mrpHeader] ?? null) : null;

            if ($firstSource) {
                $outputHeaderRow = $headerRow;

                for ($row = 1; $row < $headerRow; $row++) {
                    $this->copyRow($sheet, $row, $worksheet, $row);
                }

                foreach ($outputColumns as $header => $outputColumn) {
                    $sourceColumn = $sourceColumns[$header] ?? null;

                    if ($sourceColumn !== null) {
                        $this->copyCell($sheet, $sourceColumn, $headerRow, $worksheet, $outputColumn, $outputHeaderRow);
                        $worksheet->getColumnDimensionByColumn($outputColumn)
                            ->setWidth($sheet->getColumnDimensionByColumn($sourceColumn)->getWidth());
                    } else {
                        $worksheet->setCellValue(
                            Coordinate::stringFromColumnIndex($outputColumn) . $outputHeaderRow,
                            $header
                        );
                    }
                }

                $outputRow = $headerRow + 1;
                $firstSource = false;
            }

            $highestRow = $sheet->getHighestDataRow();

            for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
                $hasValue = false;

                foreach ($sourceHeaders as $sourceColumn => $header) {
                    if ($this->cellValue($sheet, $sourceColumn, $row) !== '') {
                        $hasValue = true;
                        break;
                    }
                }

                if (!$hasValue) {
                    continue;
                }

                foreach ($sourceHeaders as $sourceColumn => $header) {
                    $outputColumn = $outputColumns[$header] ?? null;
                    if ($outputColumn === null) {
                        continue;
                    }

                    $this->copyCell($sheet, $sourceColumn, $row, $worksheet, $outputColumn, $outputRow);
                }

                $this->fillMissingBuckets(
                    $worksheet,
                    $sheet,
                    $row,
                    $outputRow,
                    $sourceColumns,
                    $sourceMrpColumn,
                    $bucketColumns
                );

                $outputRow++;
            }

            $source->disconnectWorksheets();
        }
    }

    /**
     * Fill date-bucket columns that a source sheet does not contain with 0 and
     * the same green/red band used by the individual Delivery Schedule report:
     * green up to the row's MRP cutoff bucket, red after it.
     *
     * @param array<string, int> $sourceColumns source header => source column
     * @param array<int, array{header: string, date: string}> $bucketColumns
     */
    private function fillMissingBuckets(
        Worksheet $target,
        Worksheet $source,
        int $sourceRow,
        int $targetRow,
        array $sourceColumns,
        ?int $sourceMrpColumn,
        array $bucketColumns
    ): void {
        if ($sourceMrpColumn === null || $bucketColumns === []) {
            return;
        }

        $mrpDate = $this->parseReportDate($this->cellValue($source, $sourceMrpColumn, $sourceRow));
        if ($mrpDate === null) {
            return;
        }

        $dates = [];
        foreach ($bucketColumns as $bucket) {
            $dates[] = $bucket['date'];
        }
        sort($dates);

        $cutoff = null;
        foreach ($dates as $date) {
            if ($mrpDate <= $date) {
                $cutoff = $date;
                break;
            }
        }
        if ($cutoff === null) {
            $cutoff = $dates[count($dates) - 1] ?? null;
        }
        if ($cutoff === null) {
            return;
        }

        foreach ($bucketColumns as $targetColumn => $bucket) {
            $sourceColumn = $sourceColumns[$bucket['header']] ?? null;
            if ($sourceColumn !== null && $this->cellValue($source, $sourceColumn, $sourceRow) !== '') {
                continue;
            }

            $coordinate = Coordinate::stringFromColumnIndex($targetColumn) . $targetRow;
            $target->setCellValue($coordinate, 0);
            $target->getStyle($coordinate)->applyFromArray([
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                    ],
                ],
                'fill' => [
                    'fillType' => 'solid',
                    'rotation' => 0,
                    'color' => [
                        'rgb' => $bucket['date'] <= $cutoff ? self::FILL_GREEN : self::FILL_RED,
                    ],
                ],
            ]);
        }
    }

    /**
     * Parse a report date such as "20 Nov 2026" or "1 Nov 2026" as Y-m-d.
     * Returns null for ordinary header labels so non-date columns are ignored.
     */
    private function parseReportDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4}$/', $value) !== 1) {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : date('Y-m-d', $timestamp);
    }

    private function loadWorkbook(string $file): Spreadsheet
    {
        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadDataOnly(false);

        return $reader->load($file);
    }

    private function sheetTitle(Worksheet $sheet): string
    {
        $value = $sheet->getCell('A1')->getValue();
        $title = is_scalar($value) ? trim((string) $value) : '';

        if ($title === '') {
            $title = trim($sheet->getTitle());
        }

        return $title !== '' ? $title : 'Combined';
    }

    private function findHeaderRow(Worksheet $sheet): int
    {
        $highestRow = max(1, $sheet->getHighestDataRow());
        $highestColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $headerRow = 1;
        $bestCount = -1;

        for ($row = 1; $row <= $highestRow; $row++) {
            $count = 0;

            for ($column = 1; $column <= $highestColumn; $column++) {
                if ($this->cellValue($sheet, $column, $row) !== '') {
                    $count++;
                }
            }

            if ($count > $bestCount) {
                $bestCount = $count;
                $headerRow = $row;
            }

            if ($bestCount === $highestColumn) {
                break;
            }
        }

        return $headerRow;
    }

    /**
     * @return array<int, string> column index => header label
     */
    private function headerLabels(Worksheet $sheet, int $headerRow): array
    {
        $highestColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $headers = [];

        for ($column = 1; $column <= $highestColumn; $column++) {
            $label = $this->cellValue($sheet, $column, $headerRow);

            if ($label !== '') {
                $headers[$column] = $label;
            }
        }

        return $headers;
    }

    private function copyRow(Worksheet $source, int $sourceRow, Worksheet $target, int $targetRow): void
    {
        $highestColumn = Coordinate::columnIndexFromString($source->getHighestDataColumn());

        for ($column = 1; $column <= $highestColumn; $column++) {
            $this->copyCell($source, $column, $sourceRow, $target, $column, $targetRow);
        }
    }

    private function copyCell(
        Worksheet $source,
        int $sourceColumn,
        int $sourceRow,
        Worksheet $target,
        int $targetColumn,
        int $targetRow
    ): void {
        $sourceCoordinate = Coordinate::stringFromColumnIndex($sourceColumn) . $sourceRow;
        $targetCoordinate = Coordinate::stringFromColumnIndex($targetColumn) . $targetRow;

        $sourceCell = $source->getCell($sourceCoordinate);
        $target->setCellValue($targetCoordinate, $sourceCell->getValue());

        try {
            $target->getStyle($targetCoordinate)->applyFromArray(
                $source->getStyle($sourceCoordinate)->exportArray()
            );
        } catch (\Throwable $e) {
            // Values are still merged if a source style cannot be copied.
        }
    }

    private function cellValue(Worksheet $sheet, int $column, int $row): string
    {
        $value = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row)->getValue();

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function uniqueTitle(Spreadsheet $workbook, string $sourceTitle): string
    {
        $sourceTitle = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '', $sourceTitle) ?: 'Combined';
        $base = mb_substr(trim($sourceTitle), 0, 31) ?: 'Combined';
        $title = $base;
        $suffix = 2;

        while ($workbook->sheetNameExists($title)) {
            $suffixText = '-' . $suffix;
            $title = mb_substr($base, 0, 31 - mb_strlen($suffixText)) . $suffixText;
            $suffix++;
        }

        return $title;
    }
}
