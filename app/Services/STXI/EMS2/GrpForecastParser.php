<?php

namespace App\Services\STXI\EMS2;

use Illuminate\Support\Facades\Cache;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Reads a YEID GRP forecast workbook and returns item/month quantities.
 *
 * Supported layouts:
 *  - "STXI (ORIG)" / "STXI (ORIG) (2)": Year | c_supplier | c_itemno | item_name | Jan..Dec
 *  - "STXI (Edit)" and similar: item metadata row followed by month blocks with a year row above
 *  - Generic item + month layouts (month names, Excel serials, YYYYMM, MMM-YY)
 */
class GrpForecastParser
{
    private const PARSER_VERSION = 4;

    private const PREFERRED_SHEETS = [
        'STXI (ORIG) (2)',
        'STXI (ORIG)',
        'STXI (EDIT)',
        'ALL YE FC',
        'COMBINE',
        'STXI (2)',
    ];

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
        $key = 'yeid_po_advance:grp:' . sha1(
            $path . '|' . (@filesize($path) ?: 0) . '|' . (@filemtime($path) ?: 0) . '|' . self::PARSER_VERSION
        );

        try {
            return Cache::remember($key, now()->addMinutes(30), function () use ($path) {
                return $this->doParse($path);
            });
        } catch (Throwable $e) {
            // A cache backend failure must not block report generation.
            return $this->doParse($path);
        }
    }

    private function doParse(string $path): array
    {
        if (!is_file($path)) {
            return $this->emptyResult('', 'File not found: ' . $path);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, ['xls', 'xlsx', 'xlsm'], true)) {
            return $this->emptyResult('', 'Unsupported file type: ' . $extension);
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $sheetNames = $reader->listWorksheetNames($path);
        } catch (Throwable $e) {
            return $this->emptyResult('', 'Unable to read workbook: ' . $e->getMessage());
        }

        $candidates = $this->candidateSheets($sheetNames);
        $best = null;
        $warnings = [];

        foreach ($candidates as $sheetName) {
            try {
                $reader = IOFactory::createReaderForFile($path);
                $reader->setReadDataOnly(true);
                $reader->setLoadSheetsOnly([$sheetName]);
                $spreadsheet = $reader->load($path);
                $sheet = $spreadsheet->getSheetByName($sheetName);

                if ($sheet === null) {
                    continue;
                }

                $parsed = $this->parseSheet($sheet);
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);

                if ($parsed['items'] !== []) {
                    $best = $parsed;
                    break;
                }

                if ($parsed['warnings'] !== []) {
                    $warnings = array_merge($warnings, $parsed['warnings']);
                }
            } catch (Throwable $e) {
                $warnings[] = 'Sheet "' . $sheetName . '": ' . $e->getMessage();
            }
        }

        if ($best === null) {
            return $this->emptyResult(
                '',
                'No usable forecast sheet found. ' . implode(' ', array_unique($warnings))
            );
        }

        // The ORIG layout stores item codes without dashes. When the same
        // workbook also carries the formatted Edit sheet, use it as a light
        // metadata lookup so GRP-only items keep their display part code.
        if ($best['layout'] === 'orig') {
            try {
                $codes = $this->loadEditCodes($path, $sheetNames);
                if ($codes !== []) {
                    foreach ($best['items'] as $normalized => &$item) {
                        if (isset($codes[$normalized])) {
                            $item['code'] = $codes[$normalized];
                        }
                    }
                    unset($item);
                }
            } catch (Throwable $e) {
                $best['warnings'][] = 'Edit code lookup skipped: ' . $e->getMessage();
            }
        }

        $best['warnings'] = array_values(array_unique(array_merge($best['warnings'], $warnings)));

        return $best;
    }

    /**
     * @param  array<int, string>  $sheetNames
     * @return array<int, string>
     */
    private function candidateSheets(array $sheetNames): array
    {
        $byUpper = [];
        foreach ($sheetNames as $name) {
            $byUpper[strtoupper(trim($name))] = $name;
        }

        $ordered = [];
        foreach (self::PREFERRED_SHEETS as $preferred) {
            $key = strtoupper($preferred);
            if (isset($byUpper[$key])) {
                $ordered[] = $byUpper[$key];
                unset($byUpper[$key]);
            }
        }

        foreach ($byUpper as $key => $name) {
            if (preg_match('/REFERENCE|ORIG\s*\(?\d*\)?$|^ORIG/i', $key)) {
                continue;
            }
            if (preg_match('/ORIG|COMBINE|EDIT|FORECAST|ALL\s*YE|STXI/i', $key)) {
                $ordered[] = $name;
            }
        }

        foreach ($byUpper as $name) {
            if (!in_array($name, $ordered, true)) {
                $ordered[] = $name;
            }
        }

        return array_values(array_unique($ordered));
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
    private function parseSheet(Worksheet $sheet): array
    {
        $sheetName = $sheet->getTitle();
        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = $sheet->getHighestDataColumn();

        if ($highestRow < 2) {
            return $this->emptyResult($sheetName, 'Sheet is empty.');
        }

        $grid = $sheet->rangeToArray(
            'A1:' . $highestColumn . $highestRow,
            null,
            false,
            false,
            false
        );

        $header = $this->detectHeader($grid);
        if ($header === null) {
            return $this->emptyResult($sheetName, 'No month header row found.');
        }

        $headerRow = $header['row'];
        $headerCells = $header['cells'];

        $yearColumn = $this->detectColumnByHeader($headerCells, '/^YEAR$/i');
        $typeColumn = $this->detectColumnByHeader($headerCells, '/^TYPE$/i');
        $itemColumn = $this->detectItemColumn($headerCells, $grid, $headerRow);

        if ($itemColumn === null) {
            return $this->emptyResult($sheetName, 'No item column found.');
        }

        $suffixColumn = $this->detectSuffixColumn($grid, $headerRow, $itemColumn);

        $monthColumns = [];
        foreach ($headerCells as $column => $value) {
            if ($column === $itemColumn || $column === $yearColumn) {
                continue;
            }

            $monthInfo = $this->parseMonthHeader(
                $value,
                $this->resolveYearForColumn($sheet, $headerRow, $column, $grid)
            );

            if ($monthInfo !== null) {
                $monthColumns[$column] = $monthInfo;
            }
        }

        if ($monthColumns === []) {
            return $this->emptyResult($sheetName, 'No month columns found.');
        }

        $layout = $yearColumn !== null ? 'orig' : 'wide';
        $items = [];
        $availableMonths = [];
        $dataRows = 0;
        $quantityOnly = $this->isQuantityOnlyLayout($typeColumn, $grid, $headerRow);

        for ($row = $headerRow + 1; $row < count($grid); $row++) {
            $rowValues = $grid[$row] ?? [];

            if ($quantityOnly) {
                $type = strtoupper(trim((string) ($rowValues[$typeColumn] ?? '')));
                if ($type !== '' && strpos($type, 'QUANTITY') === false) {
                    continue;
                }
            }

            $rawItem = trim((string) ($rowValues[$itemColumn] ?? ''));
            if ($suffixColumn !== null) {
                $suffix = trim((string) ($rowValues[$suffixColumn] ?? ''));
                if ($suffix !== '' && $rawItem !== '' && !str_ends_with($rawItem, $suffix)) {
                    $rawItem .= $suffix;
                }
            }
            $normalized = $this->normalizeItem($rawItem);

            if (
                $normalized === ''
                || $normalized === '0'
                || in_array($normalized, ['NO', 'TOTAL', 'YEAR', 'ITEM', 'CITEMNO'], true)
            ) {
                continue;
            }

            $rowYear = null;
            if ($yearColumn !== null) {
                $yearValue = (int) ($rowValues[$yearColumn] ?? 0);
                if ($yearValue >= 1900 && $yearValue <= 2200) {
                    $rowYear = $yearValue;
                }
            }

            $dataRows++;

            if (!isset($items[$normalized])) {
                $items[$normalized] = ['code' => $rawItem, 'months' => []];
            }

            foreach ($monthColumns as $column => $monthInfo) {
                $year = $rowYear ?? $monthInfo['year'];
                $month = $monthInfo['month'];

                if ($year === null || $month === null) {
                    continue;
                }

                $monthKey = sprintf('%04d-%02d', $year, $month);
                $availableMonths[$monthKey] = true;

                $quantity = $this->toNumber($rowValues[$column] ?? null);
                if ($quantity == 0.0) {
                    continue;
                }

                $items[$normalized]['months'][$monthKey] =
                    ($items[$normalized]['months'][$monthKey] ?? 0) + $quantity;
            }
        }

        if ($items === [] && $availableMonths === []) {
            return $this->emptyResult($sheetName, 'No data rows found.');
        }

        $months = array_keys($availableMonths);
        sort($months);

        return [
            'items' => $items,
            'months' => $months,
            'sheet' => $sheetName,
            'layout' => $layout,
            'rows' => $dataRows,
            'warnings' => [],
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     * @return array{row: int, cells: array<int, mixed>}|null
     */
    private function detectHeader(array $grid): ?array
    {
        $limit = min(count($grid), 12);
        $best = null;
        $bestScore = 0;

        for ($row = 0; $row < $limit; $row++) {
            $cells = $grid[$row] ?? [];
            $monthCount = 0;
            $itemHeader = false;
            $yearHeader = false;

            foreach ($cells as $value) {
                if ($this->isMonthLikeHeader($value)) {
                    $monthCount++;
                }

                $text = strtoupper(trim((string) $value));
                if ($text === '') {
                    continue;
                }

                if (preg_match('/C_?ITEMNO|CUSTOMER\s*PART\s*CODE|YEID\s*PN|YEIN\s*P\/?N|PART\s*(NO|CODE)|ITEM\s*(CODE|NO)?$|^ITEM$/i', $text)) {
                    $itemHeader = true;
                }

                if ($text === 'YEAR') {
                    $yearHeader = true;
                }
            }

            $score = ($monthCount * 10) + ($itemHeader ? 6 : 0) + ($yearHeader ? 2 : 0);

            if ($monthCount >= 2 && $score > $bestScore) {
                $bestScore = $score;
                $best = ['row' => $row, 'cells' => $cells];
            }
        }

        return $best;
    }

    /**
     * @param  array<int, mixed>  $headerCells
     * @param  array<int, array<int, mixed>>  $grid
     */
    private function detectItemColumn(array $headerCells, array $grid, int $headerRow): ?int
    {
        $candidates = [];

        foreach ($headerCells as $column => $value) {
            $text = strtoupper(trim((string) $value));
            if ($text === '') {
                continue;
            }

            if (preg_match('/MAKER\s*P|SUPPLIER|DESCRIPTION|TYPE|STATUS|YEAR|TOTAL|AVERAGE/i', $text)) {
                continue;
            }

            if (preg_match('/C_?ITEMNO|CUSTOMER\s*PART\s*CODE|YEID\s*PN|YEIN\s*P\/?N|PART\s*(NO|CODE)|ITEM\s*(CODE|NO)?$|^ITEM$/i', $text)) {
                $candidates[$column] = $this->itemHeaderPriority($text);
            }
        }

        if ($candidates === []) {
            // Fallback: choose the column with the most code-like values.
            $width = count($headerCells);
            $bestColumn = null;
            $bestCount = 0;

            for ($column = 0; $column < $width; $column++) {
                $count = 0;
                $limit = min(count($grid), $headerRow + 40);

                for ($row = $headerRow + 1; $row < $limit; $row++) {
                    $value = trim((string) ($grid[$row][$column] ?? ''));
                    if ($value !== '' && preg_match('/^[A-Z0-9][A-Z0-9\-_.\/() ]{2,}$/i', $value)) {
                        $count++;
                    }
                }

                if ($count > $bestCount) {
                    $bestCount = $count;
                    $bestColumn = $column;
                }
            }

            return $bestColumn;
        }

        arsort($candidates);

        return (int) array_key_first($candidates);
    }

    private function itemHeaderPriority(string $text): int
    {
        if (str_contains($text, 'CUSTOMER PARTCODE')) {
            return 100;
        }
        if (str_contains($text, 'C_ITEMNO')) {
            return 90;
        }
        if (str_contains($text, 'YEIN')) {
            return 85;
        }
        if (str_contains($text, 'YEID')) {
            return 80;
        }
        if (str_contains($text, 'PART')) {
            return 70;
        }

        return 50;
    }

    /**
     * Some layouts split the part code into "PART No." + a "-00-80" suffix
     * column. Detect that suffix column so the normalized code matches MITM.
     *
     * @param  array<int, array<int, mixed>>  $grid
     */
    private function detectSuffixColumn(array $grid, int $headerRow, int $itemColumn): ?int
    {
        $column = $itemColumn + 1;
        $limit = min(count($grid), $headerRow + 30);
        $matches = 0;
        $total = 0;

        for ($row = $headerRow + 1; $row < $limit; $row++) {
            $value = trim((string) ($grid[$row][$column] ?? ''));
            if ($value === '') {
                continue;
            }

            $total++;
            if (preg_match('/^-\d{1,2}-\d{1,2}$/', $value)) {
                $matches++;
            }
        }

        return ($total > 0 && ($matches / $total) >= 0.5) ? $column : null;
    }

    /**
     * @param  array<int, mixed>  $headerCells
     */
    private function detectColumnByHeader(array $headerCells, string $pattern): ?int
    {
        foreach ($headerCells as $column => $value) {
            if (preg_match($pattern, trim((string) $value))) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     */
    private function isQuantityOnlyLayout(?int $typeColumn, array $grid, int $headerRow): bool
    {
        if ($typeColumn === null) {
            return false;
        }

        $limit = min(count($grid), $headerRow + 60);
        for ($row = $headerRow + 1; $row < $limit; $row++) {
            $value = strtoupper(trim((string) ($grid[$row][$typeColumn] ?? '')));
            if (str_contains($value, 'QUANTITY')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     */
    private function resolveYearForColumn(Worksheet $sheet, int $headerRow, int $column, array $grid): ?int
    {
        for ($row = $headerRow - 1; $row >= 0; $row--) {
            $value = $grid[$row][$column] ?? null;

            if (is_numeric($value)) {
                $year = (int) $value;
                if ($year >= 1900 && $year <= 2200) {
                    return $year;
                }
            }

            $text = trim((string) $value);
            if (preg_match('/^(19|20)\d{2}$/', $text)) {
                return (int) $text;
            }

            $merged = $this->mergedValue($sheet, $row, $column);
            if ($merged !== null) {
                $mergedText = trim((string) $merged);
                if (is_numeric($mergedText)) {
                    $year = (int) $mergedText;
                    if ($year >= 1900 && $year <= 2200) {
                        return $year;
                    }
                }
            }
        }

        // Some sheets leave the year only in the first cell of each block and
        // never merge it. Walk left on the year row before giving up.
        for ($row = $headerRow - 1; $row >= 0; $row--) {
            for ($left = $column - 1; $left >= 0; $left--) {
                $value = $grid[$row][$left] ?? null;
                if (is_numeric($value)) {
                    $year = (int) $value;
                    if ($year >= 1900 && $year <= 2200) {
                        return $year;
                    }
                }
            }
        }

        return null;
    }

    private function mergedValue(Worksheet $sheet, int $row, int $column): mixed
    {
        foreach ($sheet->getMergeCells() as $range) {
            [$start, $end] = explode(':', $range);
            [$startColumn, $startRow] = Coordinate::coordinateFromString($start);
            [$endColumn, $endRow] = Coordinate::coordinateFromString($end);

            $startRowIndex = (int) $startRow - 1;
            $endRowIndex = (int) $endRow - 1;
            $startColumnIndex = Coordinate::columnIndexFromString($startColumn) - 1;
            $endColumnIndex = Coordinate::columnIndexFromString($endColumn) - 1;

            if (
                $row >= $startRowIndex && $row <= $endRowIndex
                && $column >= $startColumnIndex && $column <= $endColumnIndex
            ) {
                return $sheet->getCell($start)->getValue();
            }
        }

        return null;
    }

    /**
     * @return array{year: int|null, month: int|null}|null
     */
    private function parseMonthHeader(mixed $value, ?int $yearHint): ?array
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

            if ($yearHint !== null && $number >= 1 && $number <= 12) {
                return ['year' => $yearHint, 'month' => (int) $number];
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

        if (preg_match('/^(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)$/i', $text, $match)) {
            return [
                'year' => $yearHint,
                'month' => self::MONTH_NAMES[strtoupper($match[1])],
            ];
        }

        return null;
    }

    private function isMonthLikeHeader(mixed $value): bool
    {
        if ($value instanceof \DateTimeInterface) {
            return true;
        }

        if (is_numeric($value)) {
            $number = (float) $value;

            if ($number >= 190001 && $number <= 220012) {
                return true;
            }

            return $number >= 20000 && $number <= 80000;
        }

        $text = trim((string) $value);

        return (bool) preg_match(
            '/^(\d{4}[-\/]?\d{2}|(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)(\s*[\-\'\/ ]\s*\d{2,4})?|(19|20)\d{2}-\d{2}-\d{2})$/i',
            $text
        );
    }

    /**
     * @param  array<int, string>  $sheetNames
     * @return array<string, string>
     */
    private function loadEditCodes(string $path, array $sheetNames): array
    {
        $editName = null;
        foreach ($sheetNames as $name) {
            if (strtoupper(trim($name)) === 'STXI (EDIT)') {
                $editName = $name;
                break;
            }
        }

        if ($editName === null) {
            return [];
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$editName]);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getSheetByName($editName);

        if ($sheet === null) {
            $spreadsheet->disconnectWorksheets();
            return [];
        }

        $grid = $sheet->rangeToArray(
            'A1:' . $sheet->getHighestDataColumn() . $sheet->getHighestDataRow(),
            null,
            false,
            false,
            false
        );

        $header = $this->detectHeader($grid);
        if ($header === null) {
            $spreadsheet->disconnectWorksheets();
            return [];
        }

        $headerRow = $header['row'];
        $itemColumn = $this->detectColumnByHeader($header['cells'], '/CUSTOMER\s*PART\s*CODE/i');
        $altColumn = $this->detectColumnByHeader($header['cells'], '/C_?ITEMNO/i');

        if ($itemColumn === null && $altColumn === null) {
            $spreadsheet->disconnectWorksheets();
            return [];
        }

        $codes = [];
        for ($row = $headerRow + 1; $row < count($grid); $row++) {
            $display = trim((string) ($grid[$row][$itemColumn ?? $altColumn] ?? ''));
            $alt = $altColumn !== null ? trim((string) ($grid[$row][$altColumn] ?? '')) : '';

            if ($display !== '') {
                $codes[$this->normalizeItem($display)] = $display;
            }
            if ($alt !== '' && $display !== '' && str_contains($display, '-')) {
                $codes[$this->normalizeItem($alt)] = $display;
            }
        }

        $spreadsheet->disconnectWorksheets();

        return $codes;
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
