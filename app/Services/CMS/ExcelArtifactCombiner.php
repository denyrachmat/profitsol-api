<?php

namespace App\Services\CMS;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ExcelArtifactCombiner
{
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

        $outputHeaderRow = null;
        $outputRow = 1;
        $firstSource = true;

        foreach ($group['sources'] as $sourceInfo) {
            $source = $this->loadWorkbook($sourceInfo['file']);
            $sheet = $source->getSheet($sourceInfo['sheet']);
            $headerRow = $this->findHeaderRow($sheet);
            $sourceHeaders = $this->headerLabels($sheet, $headerRow);
            $sourceColumns = array_flip($sourceHeaders);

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

                $outputRow++;
            }

            $source->disconnectWorksheets();
        }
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
