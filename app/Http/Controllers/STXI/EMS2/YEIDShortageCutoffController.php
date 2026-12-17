<?php

namespace App\Http\Controllers\STXI\EMS2;

use App\Http\Controllers\Controller;
use App\Services\SpreadsheetReaderService;
use App\Traits\DMS\FolderDocumentTraits;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use ZipArchive;

class YEIDShortageCutoffController extends Controller
{
    use FolderDocumentTraits;

    private const SHEET_NAME = 'Inventory Stock';

    private const MISMATCH_SHEET = 'Cutoff Mismatch';

    private const HEADER_ROW = 6;

    private const FIRST_DATA_ROW = 7;

    private const MONTHS = [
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

    public function export(Request $request)
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(600);

        $request->validate([
            'file' => 'required',
            'folder' => 'required',
        ]);

        $folders = $this->normalizeFolders($request->input('folder'));
        if (empty($folders)) {
            throw ValidationException::withMessages([
                'folder' => 'At least one DMS folder is required.',
            ]);
        }

        [$originalPath, $originalName, $createdInputFile] = $this->resolveInputFile($request);

        if ($createdInputFile) {
            register_shutdown_function(function () use ($originalPath) {
                if (is_file($originalPath)) {
                    @unlink($originalPath);
                }
            });
        }

        try {
            $spreadsheet = IOFactory::load($originalPath);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'file' => 'Unable to read the uploaded workbook: '.$e->getMessage(),
            ]);
        }

        $sheet = $spreadsheet->getSheetByName(self::SHEET_NAME);
        if ($sheet === null) {
            throw ValidationException::withMessages([
                'file' => 'The workbook does not contain the "Inventory Stock" sheet.',
            ]);
        }

        $layout = $this->resolveLayout($sheet);

        try {
            $disk = $this->installDisk('ems2_yeid_root');
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'folder' => 'Unable to access the DMS root: '.$e->getMessage(),
            ]);
        }

        $folders = $this->relativeFolders($disk, $folders);
        $monthFiles = $this->findMonthFiles($disk, $folders);

        $reader = app(SpreadsheetReaderService::class);
        $forecasts = [];
        foreach ($layout['forecastMonths'] as $month) {
            $forecasts[$month] = isset($monthFiles[$month])
                ? $this->readMonthFile($reader, $disk->path($monthFiles[$month]))
                : null;
        }

        $layout = $this->insertDateColumns($sheet, $layout);
        $months = $layout['months'];
        $firstMonth = $months[0];
        $cpoOpen = $this->openCpoUpTo($firstMonth['year'], $firstMonth['month']);
        $this->prepareDateColumns($sheet, $months);

        $lastRow = $sheet->getHighestRow();
        for ($row = self::FIRST_DATA_ROW; $row <= $lastRow; $row++) {
            $item = trim((string) $sheet->getCell('B'.$row)->getValue());
            if ($item === '') {
                continue;
            }

            $itemKey = $this->normalizeItem($item);
            $running = $this->cellNumber($sheet, $layout['logicalStockCol'].$row);

            foreach ($months as $index => $info) {
                $startBalance = $running;
                $demand = 0.0;

                foreach ($info['demandCols'] as $column) {
                    $demand += $this->cellNumber($sheet, $column.$row);
                }

                $endBalance = $startBalance - $demand;
                $running = $endBalance;
                $dateCell = $info['dateCol'].$row;

                if ($endBalance >= 0) {
                    $sheet->setCellValue($dateCell, '-');

                    continue;
                }

                if ($index === 0) {
                    $daily = $cpoOpen[$item] ?? $cpoOpen[$itemKey] ?? [];

                    if (empty($daily)) {
                        $sheet->setCellValue($dateCell, '-');

                        continue;
                    }

                    $date = $this->cpoCutoffDate($daily, $startBalance);

                    if ($date === null) {
                        $sheet->setCellValue($dateCell, '-');

                        continue;
                    }

                    $sheet->setCellValue($dateCell, ExcelDate::PHPToExcel($date));

                    continue;
                }

                $forecast = $forecasts[$info['abbr']] ?? null;
                if ($forecast === null) {
                    $sheet->setCellValue($dateCell, '-');

                    continue;
                }

                if (! isset($forecast['items'][$itemKey])) {
                    $sheet->setCellValue($dateCell, 'No Item Found');

                    continue;
                }

                $date = $this->cutoffDate(
                    $forecast['items'][$itemKey],
                    $startBalance,
                    $info['month'],
                    $info['year']
                );

                if ($date === null) {
                    $sheet->setCellValue($dateCell, '-');

                    continue;
                }

                $sheet->setCellValue($dateCell, ExcelDate::PHPToExcel($date));
            }
        }

        $mismatchRows = $this->buildMismatchRows($sheet, $lastRow, $forecasts, $layout);
        $this->writeMismatchSheet($spreadsheet, $mismatchRows, $layout);
        $spreadsheet->setActiveSheetIndex(0);

        $tempBase = tempnam(sys_get_temp_dir(), 'yeid_shortage_');
        if ($tempBase === false) {
            throw ValidationException::withMessages([
                'file' => 'Unable to create a temporary file.',
            ]);
        }

        @unlink($tempBase);
        $tempPath = $tempBase.'.xlsx';

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($tempPath);

        $this->restoreExternalLinks($tempPath, $originalPath);

        logger()->info('YEIDShortageCutoffController export completed', [
            'folders' => $folders,
            'files' => $monthFiles,
            'mismatch_rows' => count($mismatchRows),
        ]);

        return response()
            ->download($tempPath, $this->downloadName($originalName))
            ->deleteFileAfterSend(true);
    }

    private function normalizeFolders($input): array
    {
        if (is_string($input)) {
            $decoded = json_decode($input, true);
            $input = is_array($decoded) ? $decoded : [$input];
        }

        if (! is_array($input)) {
            return [];
        }

        $folders = [];
        foreach ($input as $folder) {
            if (! is_string($folder)) {
                continue;
            }

            $folder = trim(str_replace('\\', '/', $folder));
            $folder = trim($folder, '/');

            if ($folder !== '') {
                $folders[] = $folder;
            }
        }

        return array_values(array_unique($folders));
    }

    private function resolveInputFile(Request $request): array
    {
        $uploaded = $request->file('file');
        if ($uploaded instanceof UploadedFile) {
            return [$uploaded->getRealPath(), $uploaded->getClientOriginalName(), false];
        }

        $value = $request->input('file')
            ?? $request->input('file_path')
            ?? $request->input('file_url')
            ?? $request->input('original_file');

        if (is_array($value)) {
            $value = $value['data'] ?? $value['base64'] ?? $value['content'] ?? $value['value'] ?? $value['file'] ?? null;
        }

        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([
                'file' => 'The file field is required.',
            ]);
        }

        $value = trim($value);

        $dataUri = $this->parseDataUri($value);
        if ($dataUri !== null) {
            [$mime, $name, $binary] = $dataUri;
            $extension = $this->payloadExtension($mime, $name);
            $path = $this->writeTempFile($binary, $extension);

            return [$path, $name ?: 'uploaded.'.$extension, true];
        }

        if (preg_match('#^https?://#i', $value)) {
            $path = $this->downloadInputFile($value);
            $name = basename(parse_url($value, PHP_URL_PATH) ?: 'uploaded.xlsx');

            return [$path, urldecode($name), true];
        }

        if (preg_match('/^[A-Za-z0-9+\/=\s]+$/', $value) && strlen($value) > 100) {
            $binary = base64_decode(preg_replace('/\s+/', '', $value), true);
            if ($binary !== false) {
                $path = $this->writeTempFile($binary, 'xlsx');

                return [$path, 'uploaded.xlsx', true];
            }
        }

        if (is_file($value)) {
            return [$value, basename($value), false];
        }

        throw ValidationException::withMessages([
            'file' => 'Unable to read the uploaded file payload.',
        ]);
    }

    private function parseDataUri(string $value): ?array
    {
        if (! preg_match('/^data:([^,]*),(.*)$/s', $value, $matches)) {
            return null;
        }

        $meta = $matches[1];
        $data = $matches[2];
        $name = null;

        if (preg_match('/;filename=([^;]+)/i', $meta, $nameMatch)) {
            $name = urldecode(trim($nameMatch[1]));
        }

        $mime = trim((string) preg_replace('/;.*$/', '', $meta));

        if (preg_match('/;base64$/i', $meta)) {
            $binary = base64_decode(rawurldecode($data), true);
        } else {
            $binary = rawurldecode($data);
        }

        if ($binary === false) {
            return null;
        }

        return [$mime, $name, $binary];
    }

    private function writeTempFile(string $binary, string $extension): string
    {
        $base = tempnam(sys_get_temp_dir(), 'yeid_src_');
        if ($base === false) {
            throw ValidationException::withMessages([
                'file' => 'Unable to create a temporary file.',
            ]);
        }

        @unlink($base);
        $path = $base.'.'.$extension;

        if (file_put_contents($path, $binary) === false) {
            throw ValidationException::withMessages([
                'file' => 'Unable to write the uploaded file.',
            ]);
        }

        return $path;
    }

    private function payloadExtension(string $mime, ?string $name): string
    {
        if ($name !== null && preg_match('/\.(xlsx|xls)$/i', $name, $match)) {
            return strtolower($match[1]);
        }

        if (stripos($mime, 'spreadsheetml.sheet') !== false) {
            return 'xlsx';
        }

        if (stripos($mime, 'ms-excel') !== false) {
            return 'xls';
        }

        return 'xlsx';
    }

    private function downloadInputFile(string $url): string
    {
        $base = tempnam(sys_get_temp_dir(), 'yeid_src_');
        if ($base === false) {
            throw ValidationException::withMessages([
                'file' => 'Unable to create a temporary file.',
            ]);
        }

        @unlink($base);
        $path = $base.'.xlsx';

        $client = new Client([
            'timeout' => 120,
            'http_errors' => false,
            'allow_redirects' => true,
        ]);

        $response = $client->get($url, ['sink' => $path]);

        if (
            $response->getStatusCode() < 200
            || $response->getStatusCode() >= 300
            || ! is_file($path)
            || filesize($path) === 0
        ) {
            @unlink($path);

            throw ValidationException::withMessages([
                'file' => 'Unable to download the uploaded file.',
            ]);
        }

        return $path;
    }

    private function relativeFolders($disk, array $folders): array
    {
        $root = rtrim(str_replace('\\', '/', $disk->path('')), '/');
        if ($root === '') {
            return $folders;
        }

        $relative = [];
        foreach ($folders as $folder) {
            $normalized = str_replace('\\', '/', $folder);
            if (stripos($normalized, $root) === 0) {
                $normalized = ltrim(substr($normalized, strlen($root)), '/');
            }

            if ($normalized !== '') {
                $relative[] = $normalized;
            }
        }

        return array_values(array_unique($relative));
    }

    private function resolveLayout(Worksheet $sheet): array
    {
        $lastColIndex = max(
            Coordinate::columnIndexFromString($sheet->getHighestColumn()),
            Coordinate::columnIndexFromString('AA')
        );
        $headers = [];

        for ($index = 1; $index <= $lastColIndex; $index++) {
            $column = Coordinate::stringFromColumnIndex($index);
            $headers[$column] = trim((string) $sheet->getCell($column.self::HEADER_ROW)->getValue());
        }

        foreach ($headers as $header) {
            if (stripos($header, 'MINUS CUTOFF DATE') !== false) {
                throw $this->invalidTemplateException(
                    'The workbook already contains "Minus Cutoff Date" columns.'
                );
            }
        }

        $balanceColumns = [];

        foreach ($headers as $column => $header) {
            if ($header !== '' && stripos($header, 'BALANCE STOCK') !== false) {
                $balanceColumns[] = $column;
            }
        }

        if (empty($balanceColumns)) {
            throw $this->invalidTemplateException(
                'Expected "BALANCE STOCK" headers in row 6 but none were found.'
            );
        }

        $previousIndex = null;
        foreach ($balanceColumns as $column) {
            $index = Coordinate::columnIndexFromString($column);

            if ($previousIndex !== null && $index !== $previousIndex + 1) {
                throw $this->invalidTemplateException(
                    'Balance stock columns must be adjacent in row 6; found in columns '.implode(', ', $balanceColumns).'.'
                );
            }

            $previousIndex = $index;
        }

        $isLegacy = $balanceColumns === ['T', 'U', 'V', 'W'];
        $currentYear = (int) date('Y');
        $legacyAbbrs = ['OCT', 'NOV', 'DEC', 'JAN'];
        $months = [];

        foreach ($balanceColumns as $index => $column) {
            $parsed = $this->monthYearFromHeader($headers[$column]);

            if ($parsed !== null) {
                $months[] = [
                    'abbr' => array_search($parsed[0], self::MONTHS, true),
                    'month' => $parsed[0],
                    'year' => $parsed[1],
                    'label' => $parsed[2],
                    'balanceCol' => $column,
                    'demandCols' => [],
                ];

                continue;
            }

            if (! $isLegacy || ! isset($legacyAbbrs[$index])) {
                throw $this->invalidTemplateException(
                    'Unable to read month/year from BALANCE STOCK header '.$column.self::HEADER_ROW.' ("'.$headers[$column].'").'
                );
            }

            $abbr = $legacyAbbrs[$index];
            $year = $abbr === 'JAN' ? $currentYear + 1 : $currentYear;
            $months[] = [
                'abbr' => $abbr,
                'month' => self::MONTHS[$abbr],
                'year' => $year,
                'label' => $abbr."'".substr((string) $year, -2),
                'balanceCol' => $column,
                'demandCols' => [],
            ];
        }

        $logicalStockCol = null;

        foreach ($headers as $column => $header) {
            if (stripos($header, 'LOGICAL') !== false) {
                $logicalStockCol = $column;
                break;
            }
        }

        if ($logicalStockCol === null) {
            throw $this->invalidTemplateException(
                'Expected a "TOTAL Logical Stock" column header in row 6.'
            );
        }

        $logicalStockIndex = Coordinate::columnIndexFromString($logicalStockCol);
        $totalDemandCol = null;

        foreach ($headers as $column => $header) {
            if (Coordinate::columnIndexFromString($column) <= $logicalStockIndex) {
                continue;
            }

            if (stripos($header, 'TOTAL DEMAND') !== false) {
                $totalDemandCol = $column;
                break;
            }
        }

        if ($totalDemandCol === null) {
            throw $this->invalidTemplateException(
                'Expected a "TOTAL DEMAND" column header in row 6 after '.$logicalStockCol.'6.'
            );
        }

        $demandStartIndex = $logicalStockIndex + 1;
        $demandEndIndex = Coordinate::columnIndexFromString($totalDemandCol) - 1;

        if ($isLegacy) {
            $demandCols = [
                'OCT' => ['M'],
                'NOV' => ['N', 'O'],
                'DEC' => ['P'],
                'JAN' => ['Q', 'R'],
            ];

            foreach ($months as &$month) {
                $month['demandCols'] = $demandCols[$month['abbr']] ?? [];
            }
            unset($month);
            $logicalStockCol = 'L';

            $mismatchParts = [
                ['label' => 'NOV 1st', 'month' => 'NOV', 'originalCols' => ['N'], 'days' => [1, 15], 'remark' => 'NOV 1st bucket mismatch'],
                ['label' => 'NOV 2nd', 'month' => 'NOV', 'originalCols' => ['O'], 'days' => [16, 31], 'remark' => 'NOV 2nd bucket mismatch'],
                ['label' => 'DEC', 'month' => 'DEC', 'originalCols' => ['P'], 'days' => null, 'remark' => 'DEC mismatch'],
                ['label' => 'JAN', 'month' => 'JAN', 'originalCols' => ['Q'], 'days' => null, 'remark' => 'JAN mismatch'],
            ];
        } else {
            $monthLookup = [];

            foreach ($months as $index => $month) {
                $monthLookup[$month['month'].'-'.$month['year']] = $index;
            }

            $demandColumnsByMonth = array_fill(0, count($months), []);

            for ($columnIndex = $demandStartIndex; $columnIndex <= $demandEndIndex; $columnIndex++) {
                $column = Coordinate::stringFromColumnIndex($columnIndex);
                $header = $headers[$column] ?? '';

                if ($header === '') {
                    continue;
                }

                $parsed = $this->lastMonthYearFromHeader($header);

                if ($parsed === null) {
                    throw $this->invalidTemplateException(
                        'Unable to determine month/year for YEID DEMAND column '.$column.self::HEADER_ROW.' ("'.$header.'").'
                    );
                }

                $lookupKey = $parsed[0].'-'.$parsed[1];

                if (! isset($monthLookup[$lookupKey])) {
                    throw $this->invalidTemplateException(
                        'YEID DEMAND column '.$column.self::HEADER_ROW.' ("'.$header.'") does not match any BALANCE STOCK month in row 6.'
                    );
                }

                $demandColumnsByMonth[$monthLookup[$lookupKey]][] = [
                    'col' => $column,
                    'header' => $header,
                ];
            }

            foreach ($months as $index => &$month) {
                if (empty($demandColumnsByMonth[$index])) {
                    throw $this->invalidTemplateException(
                        'No YEID DEMAND column found for '.$month['label'].' between '.$logicalStockCol.self::HEADER_ROW.' and '.$totalDemandCol.self::HEADER_ROW.'.'
                    );
                }

                $month['demandCols'] = array_column($demandColumnsByMonth[$index], 'col');
            }
            unset($month);

            $firstMonthHasCpo = false;

            foreach ($demandColumnsByMonth[0] as $entry) {
                if (stripos($entry['header'], 'CPO') !== false) {
                    $firstMonthHasCpo = true;
                    break;
                }
            }

            if (! $firstMonthHasCpo) {
                throw $this->invalidTemplateException(
                    'Expected a CPO column (e.g. "OST CPO DEC\'26") for '.$months[0]['label'].' in the YEID DEMAND section.'
                );
            }

            $mismatchParts = [];

            foreach ($months as $index => $month) {
                if ($index === 0) {
                    continue;
                }

                $entries = $demandColumnsByMonth[$index];
                $bucketParts = [];
                $allBucketed = count($entries) > 1;

                if ($allBucketed) {
                    foreach ($entries as $entry) {
                        if (preg_match('/1st\s*Bucket|Bucket\s*1/i', $entry['header'])) {
                            $bucketParts[] = [
                                'suffix' => '1st',
                                'days' => [1, 15],
                            ];
                        } elseif (preg_match('/2nd\s*Bucket|Bucket\s*2/i', $entry['header'])) {
                            $bucketParts[] = [
                                'suffix' => '2nd',
                                'days' => [16, 31],
                            ];
                        } else {
                            $allBucketed = false;
                            break;
                        }
                    }
                }

                if ($allBucketed) {
                    foreach ($entries as $entryIndex => $entry) {
                        $suffix = $bucketParts[$entryIndex]['suffix'];
                        $mismatchParts[] = [
                            'label' => $month['abbr'].' '.$suffix,
                            'month' => $month['abbr'],
                            'originalCols' => [$entry['col']],
                            'days' => $bucketParts[$entryIndex]['days'],
                            'remark' => $month['abbr'].' '.$suffix.' bucket mismatch',
                        ];
                    }
                } else {
                    $mismatchParts[] = [
                        'label' => $month['abbr'],
                        'month' => $month['abbr'],
                        'originalCols' => array_column($entries, 'col'),
                        'days' => null,
                        'remark' => $month['abbr'].' mismatch',
                    ];
                }
            }
        }

        $forecastMonths = [];

        foreach ($months as $index => $month) {
            if ($index > 0) {
                $forecastMonths[] = $month['abbr'];
            }
        }

        return [
            'legacy' => $isLegacy,
            'logicalStockCol' => $logicalStockCol,
            'months' => $months,
            'mismatchParts' => $mismatchParts,
            'forecastMonths' => array_values(array_unique($forecastMonths)),
        ];
    }

    private function invalidTemplateException(string $detail = ''): ValidationException
    {
        $message = 'Workbook template structure is not the same.';

        if ($detail !== '') {
            $message .= ' '.$detail;
        }

        $message .= ' Please upload the original YEID shortage workbook using the correct template without the Minus Cutoff Date columns.';

        return ValidationException::withMessages([
            'file' => $message,
        ]);
    }

    private function lastMonthYearFromHeader($value): ?array
    {
        if (! preg_match_all('/(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\s*\'?\s*(\d{2,4})/i', (string) $value, $matches, PREG_SET_ORDER)) {
            return null;
        }

        $match = end($matches);
        $abbr = strtoupper($match[1]);
        $year = (int) $match[2];

        if ($year < 100) {
            $year += 2000;
        }

        return [
            self::MONTHS[$abbr] ?? null,
            $year,
            $abbr."'".substr((string) $year, -2),
        ];
    }

    private function insertDateColumns(Worksheet $sheet, array $layout): array
    {
        foreach ($layout['months'] as $index => &$month) {
            $originalIndex = Coordinate::columnIndexFromString($month['balanceCol']);
            $currentIndex = $originalIndex + $index;
            $insertAt = $currentIndex + 1;

            $sheet->insertNewColumnBefore(Coordinate::stringFromColumnIndex($insertAt), 1);

            $month['balanceCol'] = Coordinate::stringFromColumnIndex($currentIndex);
            $month['dateCol'] = Coordinate::stringFromColumnIndex($insertAt);
        }
        unset($month);

        return $layout;
    }

    private function prepareDateColumns(Worksheet $sheet, array $months): void
    {
        $lastRow = $sheet->getHighestRow();

        foreach ($months as $info) {
            $dateCol = $info['dateCol'];
            $balanceCol = $info['balanceCol'];

            $sheet->setCellValue(
                $dateCol.self::HEADER_ROW,
                'Minus Cutoff Date '.$info['label']
            );

            $sheet->duplicateStyle(
                $sheet->getStyle($balanceCol.self::HEADER_ROW),
                $dateCol.self::HEADER_ROW
            );

            for ($row = self::FIRST_DATA_ROW; $row <= $lastRow; $row++) {
                $sheet->duplicateStyle(
                    $sheet->getStyle($balanceCol.$row),
                    $dateCol.$row
                );
            }

            $sheet->getColumnDimension($dateCol)->setWidth(14);
            $sheet->getStyle($dateCol.self::FIRST_DATA_ROW.':'.$dateCol.$lastRow)
                ->getNumberFormat()
                ->setFormatCode('dd mmm yyyy');
        }
    }

    private function findMonthFiles($disk, array $folders): array
    {
        $found = [];

        foreach ($folders as $folder) {
            $files = $folder === '' ? $disk->allFiles() : $disk->allFiles($folder);

            foreach ($files as $file) {
                $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (! in_array($extension, ['xls', 'xlsx'], true)) {
                    continue;
                }

                $base = strtoupper(trim(pathinfo($file, PATHINFO_FILENAME)));

                foreach (self::MONTHS as $abbr => $number) {
                    if ($base === $abbr || preg_match('/^'.$abbr.'(\b|[\s._-])/', $base)) {
                        if (! isset($found[$abbr]) || $base === $abbr) {
                            $found[$abbr] = $file;
                        }
                    }
                }
            }
        }

        return $found;
    }

    private function readMonthFile(SpreadsheetReaderService $reader, string $path): ?array
    {
        try {
            $sheets = $reader->toArray($path);
        } catch (\Throwable $e) {
            return null;
        }

        $grid = $sheets[0] ?? [];
        if (empty($grid)) {
            return null;
        }

        $headerRow = null;
        $scanRows = min(count($grid), 10);

        for ($row = 0; $row < $scanRows; $row++) {
            foreach ($grid[$row] as $value) {
                if (strtoupper(trim((string) $value)) === 'ITEMNO') {
                    $headerRow = $row;
                    break 2;
                }
            }
        }

        if ($headerRow === null) {
            $headerRow = 0;
        }

        $header = $grid[$headerRow] ?? [];
        $itemCol = 0;
        $dayCols = [];

        foreach ($header as $column => $value) {
            $text = strtoupper(trim((string) $value));

            if ($text === 'ITEMNO') {
                $itemCol = $column;
            }

            if (preg_match('/^DAYQTY0*(\d{1,2})$/', $text, $match)) {
                $day = (int) $match[1];
                if ($day >= 1 && $day <= 31) {
                    $dayCols[$day] = $column;
                }
            }
        }

        if (empty($dayCols)) {
            return null;
        }

        $items = [];

        for ($row = $headerRow + 1; $row < count($grid); $row++) {
            $item = $this->normalizeItem($grid[$row][$itemCol] ?? null);
            if ($item === '') {
                continue;
            }

            if (! isset($items[$item])) {
                $items[$item] = [];
            }

            foreach ($dayCols as $day => $column) {
                $qty = $this->toNumber($grid[$row][$column] ?? null);
                if ($qty == 0.0) {
                    continue;
                }

                $items[$item][$day] = ($items[$item][$day] ?? 0.0) + $qty;
            }
        }

        return ['items' => $items];
    }

    private function monthYearFromHeader($value): ?array
    {
        $pattern = '/(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\s*\'?\s*(\d{2,4})/i';

        if (! preg_match($pattern, (string) $value, $match)) {
            return null;
        }

        $abbr = strtoupper($match[1]);
        $year = (int) $match[2];
        if ($year < 100) {
            $year += 2000;
        }

        return [
            self::MONTHS[$abbr] ?? null,
            $year,
            $abbr."'".substr((string) $year, -2),
        ];
    }

    private function normalizeItem($value): string
    {
        return strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $value));
    }

    private function toNumber($value): float
    {
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        $text = str_replace([',', ' '], '', (string) $value);

        return is_numeric($text) ? (float) $text : 0.0;
    }

    private function cellNumber(Worksheet $sheet, string $coordinate): float
    {
        $cell = $sheet->getCell($coordinate);
        $value = $cell->getValue();

        if (is_string($value) && strlen($value) > 1 && $value[0] === '=') {
            try {
                $value = $cell->getCalculatedValue();
            } catch (\Throwable $e) {
                $value = 0;
            }
        }

        return $this->toNumber($value);
    }

    private function cutoffDate(array $daily, float $startBalance, int $month, int $year): ?\DateTimeImmutable
    {
        ksort($daily);

        if ($startBalance < 0) {
            foreach ($daily as $day => $qty) {
                if ($qty == 0.0) {
                    continue;
                }

                $date = $this->workingDayDate($year, $month, $day);
                if ($date !== null) {
                    return $date;
                }
            }

            return null;
        }

        $running = $startBalance;

        foreach ($daily as $day => $qty) {
            if ($qty == 0.0) {
                continue;
            }

            $running -= $qty;

            if ($running < 0) {
                return $this->workingDayDate($year, $month, $day);
            }
        }

        return null;
    }

    private function workingDayDate(int $year, int $month, int $index): ?\DateTimeImmutable
    {
        if ($index < 1) {
            return null;
        }

        $daysInMonth = (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $workingDay = 0;

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));

            if ((int) $date->format('N') >= 6) {
                continue;
            }

            $workingDay++;

            if ($workingDay === $index) {
                return $date;
            }
        }

        return null;
    }

    protected function openCpoUpTo(int $year, int $month): array
    {
        $cutoffEnd = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
            ->modify('first day of next month')
            ->modify('+1 day')
            ->format('Y-m-d');

        try {
            $rows = DB::connection('sqlsrv_mega_exim')
                ->table('SSO2_TBL')
                ->selectRaw('LTRIM(RTRIM(SSO2_MDLCD)) AS ITEM, CONVERT(date, SSO2_DELDT) AS DELDT, SUM(SSO2_ORDQT - SSO2_DELQT) AS QTY')
                ->whereRaw('SSO2_ORDQT > SSO2_DELQT')
                ->where('SSO2_CPOTYPE', 'CPO')
                ->where('SSO2_BSGRP', 'SME3IIZMRI')
                ->where('SSO2_DELDT', '<', $cutoffEnd)
                ->groupByRaw('LTRIM(RTRIM(SSO2_MDLCD)), CONVERT(date, SSO2_DELDT)')
                ->orderByRaw('CONVERT(date, SSO2_DELDT)')
                ->get();
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'file' => 'Unable to read CPO data: '.$e->getMessage(),
            ]);
        }

        $result = [];

        foreach ($rows as $row) {
            $item = trim((string) $row->ITEM);
            $date = substr((string) $row->DELDT, 0, 10);
            $qty = (float) $row->QTY;

            if ($item === '' || $date === '' || $qty <= 0) {
                continue;
            }

            $result[$item][$date] = ($result[$item][$date] ?? 0.0) + $qty;
        }

        return $result;
    }

    private function cpoCutoffDate(array $daily, float $startBalance): ?\DateTimeImmutable
    {
        ksort($daily);

        if ($startBalance < 0) {
            foreach ($daily as $date => $qty) {
                if ($qty > 0) {
                    return new \DateTimeImmutable($date);
                }
            }

            return null;
        }

        $running = $startBalance;

        foreach ($daily as $date => $qty) {
            $running -= $qty;

            if ($running < 0) {
                return new \DateTimeImmutable($date);
            }
        }

        return null;
    }

    private function buildMismatchRows(Worksheet $sheet, int $lastRow, array $forecasts, array $layout): array
    {
        $parts = $layout['mismatchParts'];
        $partMonths = [];

        foreach ($parts as $part) {
            if (! in_array($part['month'], $partMonths, true)) {
                $partMonths[] = $part['month'];
            }
        }

        $rows = [];

        for ($row = self::FIRST_DATA_ROW; $row <= $lastRow; $row++) {
            $item = trim((string) $sheet->getCell('B'.$row)->getValue());
            if ($item === '') {
                continue;
            }

            $itemKey = $this->normalizeItem($item);
            $maker = (string) $sheet->getCell('C'.$row)->getValue();
            $partValues = [];

            foreach ($parts as $partIndex => $part) {
                $original = 0.0;

                foreach ($part['originalCols'] as $column) {
                    $original += $this->cellNumber($sheet, $column.$row);
                }

                $forecastData = $forecasts[$part['month']] ?? null;
                $daily = $forecastData['items'][$itemKey] ?? null;
                $forecast = 0.0;

                if ($daily !== null) {
                    foreach ($daily as $day => $qty) {
                        if ($part['days'] !== null && ($day < $part['days'][0] || $day > $part['days'][1])) {
                            continue;
                        }

                        $forecast += $qty;
                    }
                }

                $partValues[$partIndex] = [
                    'original' => $original,
                    'forecast' => $forecast,
                    'diff' => $forecast - $original,
                ];
            }

            $remarks = [];

            foreach ($partMonths as $month) {
                $anyOriginal = false;

                foreach ($parts as $partIndex => $part) {
                    if ($part['month'] === $month && $partValues[$partIndex]['original'] != 0.0) {
                        $anyOriginal = true;
                        break;
                    }
                }

                $forecastData = $forecasts[$month] ?? null;
                $daily = $forecastData['items'][$itemKey] ?? null;

                if ($forecastData === null) {
                    if ($anyOriginal) {
                        $remarks[] = $month.'.xls not found';
                    }
                } elseif ($daily === null && $anyOriginal) {
                    $remarks[] = 'Item not found in '.$month.'.xls';
                }
            }

            foreach ($parts as $partIndex => $part) {
                if (abs($partValues[$partIndex]['diff']) > 1e-9) {
                    $remarks[] = $part['remark'];
                }
            }

            if (empty($remarks)) {
                continue;
            }

            $rowValues = [$item, $maker];

            foreach ($partValues as $values) {
                $rowValues[] = $values['original'];
                $rowValues[] = $values['forecast'];
                $rowValues[] = $values['diff'];
            }

            $rowValues[] = implode('; ', $remarks);
            $rows[] = $rowValues;
        }

        return $rows;
    }

    private function writeMismatchSheet($spreadsheet, array $rows, array $layout): void
    {
        $existing = $spreadsheet->getSheetByName(self::MISMATCH_SHEET);
        if ($existing !== null) {
            $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($existing));
        }

        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(self::MISMATCH_SHEET);

        $headers = ['Item', 'Maker P/N'];

        foreach ($layout['mismatchParts'] as $part) {
            $headers[] = $part['label'].' Original';
            $headers[] = $part['label'].' Forecast';
            $headers[] = $part['label'].' Diff';
        }

        $headers[] = 'Remarks';

        $sheet->fromArray($headers, null, 'A1');
        if (! empty($rows)) {
            $sheet->fromArray($rows, null, 'A2');
        }

        $lastRow = 1 + count($rows);
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $lastNumberCol = Coordinate::stringFromColumnIndex(max(3, count($headers) - 1));

        $sheet->getStyle('A1:'.$lastCol.'1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A1:'.$lastCol.'1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setRGB('1F4E78');

        $sheet->getStyle('A1:'.$lastCol.$lastRow)->getBorders()
            ->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN);

        if ($lastRow >= 2 && count($headers) > 3) {
            $sheet->getStyle('C2:'.$lastNumberCol.$lastRow)
                ->getNumberFormat()
                ->setFormatCode('#,##0;[Red]-#,##0');
        }

        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:'.$lastCol.$lastRow);

        $widths = [
            'A' => 22,
            'B' => 18,
        ];

        $columnIndex = 3;
        foreach ($layout['mismatchParts'] as $part) {
            $widths[Coordinate::stringFromColumnIndex($columnIndex++)] = 14;
            $widths[Coordinate::stringFromColumnIndex($columnIndex++)] = 14;
            $widths[Coordinate::stringFromColumnIndex($columnIndex++)] = 12;
        }
        $widths[$lastCol] = 55;

        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $spreadsheet->setActiveSheetIndex(0);
    }

    private function restoreExternalLinks(string $outputPath, string $originalPath): void
    {
        if (! is_file($originalPath) || ! is_file($outputPath)) {
            return;
        }

        $original = new ZipArchive;
        if ($original->open($originalPath) !== true) {
            return;
        }

        $output = new ZipArchive;
        if ($output->open($outputPath) !== true) {
            $original->close();

            return;
        }

        $links = [];

        for ($index = 0; $index < $original->numFiles; $index++) {
            $name = $original->getNameIndex($index);

            if (! preg_match('#^xl/externalLinks/(externalLink\d+\.xml|_rels/externalLink\d+\.xml\.rels)$#', $name)) {
                continue;
            }

            $content = $original->getFromIndex($index);
            if ($output->locateName($name) !== false) {
                $output->deleteName($name);
            }
            $output->addFromString($name, $content);

            if (preg_match('#^xl/externalLinks/externalLink(\d+)\.xml$#', $name, $match)) {
                $links[(int) $match[1]] = $name;
            }
        }

        if (empty($links)) {
            $original->close();
            $output->close();

            return;
        }

        ksort($links);

        $contentTypes = $output->getFromName('[Content_Types].xml');
        foreach ($links as $number => $file) {
            $part = '/xl/externalLinks/externalLink'.$number.'.xml';
            if (strpos($contentTypes, 'PartName="'.$part.'"') === false) {
                $contentTypes = str_replace(
                    '</Types>',
                    '<Override PartName="'.$part.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.externalLink+xml"/></Types>',
                    $contentTypes
                );
            }
        }
        $output->deleteName('[Content_Types].xml');
        $output->addFromString('[Content_Types].xml', $contentTypes);

        $relationships = $output->getFromName('xl/_rels/workbook.xml.rels');
        $relationshipIds = [];

        foreach ($links as $number => $file) {
            $relationshipId = 'rIdExt'.$number;
            $relationshipIds[$number] = $relationshipId;

            if (strpos($relationships, 'Id="'.$relationshipId.'"') === false) {
                $relationships = str_replace(
                    '</Relationships>',
                    '<Relationship Id="'.$relationshipId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/externalLink" Target="externalLinks/externalLink'.$number.'.xml"/></Relationships>',
                    $relationships
                );
            }
        }

        $output->deleteName('xl/_rels/workbook.xml.rels');
        $output->addFromString('xl/_rels/workbook.xml.rels', $relationships);

        $workbook = $output->getFromName('xl/workbook.xml');

        if (strpos($workbook, '<externalReferences') === false) {
            $references = '<externalReferences>';
            foreach ($relationshipIds as $relationshipId) {
                $references .= '<externalReference r:id="'.$relationshipId.'"/>';
            }
            $references .= '</externalReferences>';

            if (strpos($workbook, '<definedNames') !== false) {
                $workbook = preg_replace('/<definedNames/', $references.'<definedNames', $workbook, 1);
            } elseif (strpos($workbook, '<calcPr') !== false) {
                $workbook = preg_replace('/<calcPr/', $references.'<calcPr', $workbook, 1);
            } else {
                $workbook = str_replace('</workbook>', $references.'</workbook>', $workbook);
            }
        }

        $output->deleteName('xl/workbook.xml');
        $output->addFromString('xl/workbook.xml', $workbook);

        $original->close();
        $output->close();
    }

    private function downloadName(string $originalName): string
    {
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        if ($base === '') {
            $base = 'YEID Shortage';
        }

        $result = preg_replace('/\boriginal\b/i', 'Result', $base);

        if ($result === $base) {
            $result .= ' - Result';
        }

        return $result.'.xlsx';
    }
}
