<?php

namespace App\Services\STXI\EMS2;

use Illuminate\Support\Facades\Cache;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Reads the first sheet of an "STX Forecast data_YYYYMMDD.xlsx" workbook.
 *
 * The relevant block is the one headed "Latest" / "Forecast Order to STX".
 * Later blocks on the same sheet (Reference, Last, Compare) are ignored.
 */
class StxForecastParser
{
    private const PARSER_VERSION = 4;

    private const MONTH_NAMES = [
        'JAN' => 1,
        'FEB' => 2,
        'MAR' => 3,
        'APR' => 4,
        'MAY' => 5,
        'JUN' => 6,
        'JUL' => 7,
        'AUG' => 8,
        'SEP' => 9,
        'OCT' => 10,
        'NOV' => 11,
        'DEC' => 12,
    ];

    /**
     * @return array{
     *     items: array<string, array{code: string, months: array<string, float>}>,
     *     months: array<int, string>,
     *     sheet: string,
     *     layout: string,
     *     rows: int,
     *     warnings: array<int, string>
     * }
     */
    public function parseFile(string $path): array
    {
        $key = 'yeid_po_advance:stx_forecast:' . sha1(
            $path . '|' . (@filesize($path) ?: 0) . '|' . (@filemtime($path) ?: 0) . '|' . self::PARSER_VERSION
        );

        try {
            return Cache::remember($key, now()->addMinutes(30), function () use ($path) {
                return $this->doParse($path);
            });
        } catch (Throwable $e) {
            return $this->doParse($path);
        }
    }

    private function doParse(string $path): array
    {
        if (!is_file($path)) {
            return $this->emptyResult('', 'Forecast file not found: ' . $path);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, ['xls', 'xlsx', 'xlsm'], true)) {
            return $this->emptyResult('', 'Unsupported forecast file type: ' . $extension);
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $sheetNames = $reader->listWorksheetNames($path);
            $sheetName = $sheetNames[0] ?? null;

            if ($sheetName === null) {
                return $this->emptyResult('', 'The forecast workbook has no sheets.');
            }

            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly([$sheetName]);
            $spreadsheet = $reader->load($path);
            $sheet = $spreadsheet->getSheetByName($sheetName);

            if ($sheet === null) {
                $spreadsheet->disconnectWorksheets();

                return $this->emptyResult('', 'Unable to open the first forecast sheet.');
            }

            $parsed = $this->parseSheet($sheet);
            $spreadsheet->disconnectWorksheets();

            return $parsed;
        } catch (Throwable $e) {
            return $this->emptyResult('', 'Unable to read forecast workbook: ' . $e->getMessage());
        }
    }

    /**
     * @return array{
     *     items: array<string, array{code: string, months: array<string, float>}>,
     *     months: array<int, string>,
     *     sheet: string,
     *     layout: string,
     *     rows: int,
     *     warnings: array<int, string>
     * }
     */
    private function parseSheet($sheet): array
    {
        $sheetName = $sheet->getTitle();
        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = $sheet->getHighestDataColumn();

        if ($highestRow < 2) {
            return $this->emptyResult($sheetName, 'The first forecast sheet is empty.');
        }

        $grid = $sheet->rangeToArray('A1:' . $highestColumn . $highestRow, null, false, false, false);
        $block = $this->findLatestBlock($grid);

        if ($block === null) {
            return $this->emptyResult(
                $sheetName,
                'No "Latest / Forecast Order to STX" block was found on the first sheet.'
            );
        }

        $headerRow = $block['header_row'];
        $titleRow = $block['title_row'];
        $latestRow = $block['latest_row'];
        $startCol = $block['start_col'];
        $width = 0;
        foreach ($grid as $row) {
            $width = max($width, count($row));
        }

        $months = [];
        $startTitle = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($grid[$titleRow][$startCol] ?? ''))));
        $previousMonthNumber = null;

        for ($col = $startCol; $col < $width; $col++) {
            if ($col > $startCol) {
                $title = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($grid[$titleRow][$col] ?? ''))));
                $top = strtoupper(trim((string) ($grid[$latestRow][$col] ?? '')));

                // Stop when a new block starts: a different title, or a
                // "Last"/"Compare" label in the top row.
                if ($title !== '' && $title !== $startTitle) {
                    break;
                }
                if ($top !== '' && $top !== 'LATEST') {
                    break;
                }
            }

            $month = $this->parseMonthHeader($grid[$headerRow][$col] ?? null);
            if ($month === null) {
                break;
            }

            $monthNumber = ($month['year'] * 100) + $month['month'];
            if ($previousMonthNumber !== null && $monthNumber <= $previousMonthNumber) {
                break;
            }
            $previousMonthNumber = $monthNumber;

            $months[$col] = $month;
        }

        if ($months === []) {
            return $this->emptyResult($sheetName, 'No month columns were found in the Latest block.');
        }

        $itemColumn = 0;
        foreach ($grid[$headerRow] ?? [] as $column => $value) {
            $text = strtoupper(trim((string) $value));
            if ($text === 'ITEMNO' || $text === 'ITEM NO' || $text === 'ITEM') {
                $itemColumn = $column;
                break;
            }
        }

        $items = [];
        $availableMonths = [];
        $dataRows = 0;

        for ($row = $headerRow + 1; $row < count($grid); $row++) {
            $rawValue = $grid[$row][$itemColumn] ?? '';
            if (is_float($rawValue)) {
                $rawValue = sprintf('%.0f', $rawValue);
            }
            $rawItem = trim((string) $rawValue);
            $normalized = $this->normalizeItem($rawItem);

            if ($normalized === '' || $normalized === '0' || in_array($normalized, ['ITEMNO', 'ITEM', 'TOTAL', 'NO'], true)) {
                continue;
            }

            $dataRows++;

            if (!isset($items[$normalized])) {
                $items[$normalized] = ['code' => $rawItem, 'months' => []];
            }

            foreach ($months as $column => $month) {
                $monthKey = sprintf('%04d-%02d', $month['year'], $month['month']);
                $availableMonths[$monthKey] = true;

                $quantity = $this->toNumber($grid[$row][$column] ?? null);
                if ($quantity == 0.0) {
                    continue;
                }

                $items[$normalized]['months'][$monthKey] =
                    ($items[$normalized]['months'][$monthKey] ?? 0) + $quantity;
            }
        }

        $monthKeys = array_keys($availableMonths);
        sort($monthKeys);

        if ($items === [] || $monthKeys === []) {
            return $this->emptyResult($sheetName, 'No forecast rows were found in the Latest block.');
        }

        return [
            'items' => $items,
            'months' => $monthKeys,
            'sheet' => $sheetName,
            'layout' => 'stx_latest',
            'rows' => $dataRows,
            'warnings' => [],
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     * @return array{latest_row: int, title_row: int, header_row: int, start_col: int}|null
     */
    private function findLatestBlock(array $grid): ?array
    {
        $limit = min(count($grid), 12);

        for ($row = 0; $row < $limit; $row++) {
            foreach ($grid[$row] ?? [] as $column => $value) {
                if (strtoupper(trim((string) $value)) !== 'LATEST') {
                    continue;
                }

                $titleRow = null;
                for ($title = $row; $title <= min($row + 3, count($grid) - 1); $title++) {
                    foreach ($grid[$title] ?? [] as $titleColumn => $titleValue) {
                        $normalizedTitle = strtoupper(preg_replace('/\s+/', ' ', trim((string) $titleValue)));

                        if (
                            $titleColumn >= $column
                            && str_contains($normalizedTitle, 'FORECAST ORDER TO STX')
                        ) {
                            $titleRow = $title;
                            break 2;
                        }
                    }
                }

                if ($titleRow === null) {
                    continue;
                }

                $width = 0;
                foreach ($grid as $gridRow) {
                    $width = max($width, count($gridRow));
                }

                $headerRow = null;
                for ($header = $titleRow + 1; $header <= min($titleRow + 3, count($grid) - 1); $header++) {
                    $monthCount = 0;
                    for ($columnIndex = $column; $columnIndex < $width; $columnIndex++) {
                        if ($this->parseMonthHeader($grid[$header][$columnIndex] ?? null) !== null) {
                            $monthCount++;
                        }
                    }

                    if ($monthCount >= 2) {
                        $headerRow = $header;
                        break;
                    }
                }

                if ($headerRow === null) {
                    continue;
                }

                return [
                    'latest_row' => $row,
                    'title_row' => $titleRow,
                    'header_row' => $headerRow,
                    'start_col' => $column,
                ];
            }
        }

        return null;
    }

    /**
     * @return array{year: int, month: int}|null
     */
    private function parseMonthHeader(mixed $value): ?array
    {
        if ($value instanceof \DateTimeInterface) {
            return ['year' => (int) $value->format('Y'), 'month' => (int) $value->format('n')];
        }

        if (is_numeric($value)) {
            $number = (float) $value;

            if ($number >= 190001 && $number <= 220012) {
                $year = (int) intdiv((int) $number, 100);
                $month = (int) $number % 100;
                if ($month >= 1 && $month <= 12) {
                    return ['year' => $year, 'month' => $month];
                }
            }

            if ($number >= 20000 && $number <= 80000) {
                try {
                    $date = ExcelDate::excelToDateTimeObject($number);

                    return ['year' => (int) $date->format('Y'), 'month' => (int) $date->format('n')];
                } catch (Throwable $e) {
                    return null;
                }
            }

            return null;
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{4})[-\/]?(\d{2})$/', $text, $match)) {
            $month = (int) $match[2];
            if ($month >= 1 && $month <= 12) {
                return ['year' => (int) $match[1], 'month' => $month];
            }
        }

        if (preg_match('/^(\d{4})[-\/](\d{2})[-\/]\d{1,2}$/', $text, $match)) {
            $month = (int) $match[2];
            if ($month >= 1 && $month <= 12) {
                return ['year' => (int) $match[1], 'month' => $month];
            }
        }

        if (preg_match('/^(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\s*[\-\'\/ ]\s*(\d{2,4})$/i', $text, $match)) {
            $year = (int) $match[2];
            if ($year < 100) {
                $year += 2000;
            }

            return ['year' => $year, 'month' => self::MONTH_NAMES[strtoupper($match[1])]];
        }

        return null;
    }

    public function normalizeItem(mixed $value): string
    {
        return strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim((string) $value)));
    }

    private function toNumber(mixed $value): float
    {
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $text = str_replace([',', ' '], '', trim((string) $value));

        return is_numeric($text) ? (float) $text : 0.0;
    }

    /**
     * @return array{
     *     items: array<string, array{code: string, months: array<string, float>}>,
     *     months: array<int, string>,
     *     sheet: string,
     *     layout: string,
     *     rows: int,
     *     warnings: array<int, string>
     * }
     */
    private function emptyResult(string $sheet, string $warning): array
    {
        return [
            'items' => [],
            'months' => [],
            'sheet' => $sheet,
            'layout' => '',
            'rows' => 0,
            'warnings' => $warning !== '' ? [$warning] : [],
        ];
    }
}
