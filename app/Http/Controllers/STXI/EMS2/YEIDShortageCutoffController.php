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

        $this->assertOriginalTemplate($sheet);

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
        foreach (['NOV', 'DEC', 'JAN'] as $month) {
            $forecasts[$month] = isset($monthFiles[$month])
                ? $this->readMonthFile($reader, $disk->path($monthFiles[$month]))
                : null;
        }

        foreach (['U', 'W', 'Y', 'AA'] as $column) {
            $sheet->insertNewColumnBefore($column, 1);
        }

        $meta = $this->resolveMonthMeta($sheet);
        $cpoOpen = $this->openCpoUpTo($meta['OCT']['year'], $meta['OCT']['month']);
        $this->prepareDateColumns($sheet, $meta);

        $lastRow = $sheet->getHighestRow();
        for ($row = self::FIRST_DATA_ROW; $row <= $lastRow; $row++) {
            $item = trim((string) $sheet->getCell('B'.$row)->getValue());
            if ($item === '') {
                continue;
            }

            $itemKey = $this->normalizeItem($item);

            $l = $this->cellNumber($sheet, 'L'.$row);
            $m = $this->cellNumber($sheet, 'M'.$row);
            $n = $this->cellNumber($sheet, 'N'.$row);
            $o = $this->cellNumber($sheet, 'O'.$row);
            $p = $this->cellNumber($sheet, 'P'.$row);
            $q = $this->cellNumber($sheet, 'Q'.$row);
            $r = $this->cellNumber($sheet, 'R'.$row);

            $t = $l - $m;
            $v = $t - ($n + $o);
            $x = $v - $p;
            $z = $x - ($q + $r);

            $balances = ['OCT' => $t, 'NOV' => $v, 'DEC' => $x, 'JAN' => $z];
            $starts = ['OCT' => $l, 'NOV' => $t, 'DEC' => $v, 'JAN' => $x];

            foreach ($meta as $month => $info) {
                $dateCell = $info['dateCol'].$row;

                if ($balances[$month] >= 0) {
                    $sheet->setCellValue($dateCell, '-');

                    continue;
                }

                if ($month === 'OCT') {
                    $daily = $cpoOpen[$item] ?? $cpoOpen[$itemKey] ?? [];

                    if (empty($daily)) {
                        $sheet->setCellValue($dateCell, '-');

                        continue;
                    }

                    $date = $this->cpoCutoffDate($daily, $starts[$month]);

                    if ($date === null) {
                        $sheet->setCellValue($dateCell, '-');

                        continue;
                    }

                    $sheet->setCellValue($dateCell, ExcelDate::PHPToExcel($date));

                    continue;
                }

                $forecast = $forecasts[$month];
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
                    $starts[$month],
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

        $mismatchRows = $this->buildMismatchRows($sheet, $lastRow, $forecasts);
        $this->writeMismatchSheet($spreadsheet, $mismatchRows);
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

    private function assertOriginalTemplate(Worksheet $sheet): void
    {
        $expected = ['T6', 'U6', 'V6', 'W6'];
        $mismatches = [];

        foreach ($expected as $coordinate) {
            $value = trim((string) $sheet->getCell($coordinate)->getValue());

            if (stripos($value, 'BALANCE STOCK') === false) {
                $found = $value === '' ? 'empty' : '"'.$value.'"';
                $mismatches[] = $coordinate.' (expected "BALANCE STOCK", found '.$found.')';
            }
        }

        if (empty($mismatches)) {
            return;
        }

        $lastColumn = max(
            Coordinate::columnIndexFromString($sheet->getHighestColumn()),
            Coordinate::columnIndexFromString('W')
        );
        $foundBalanceColumns = [];

        for ($index = 1; $index <= $lastColumn; $index++) {
            $column = Coordinate::stringFromColumnIndex($index);
            $coordinate = $column.self::HEADER_ROW;
            $value = trim((string) $sheet->getCell($coordinate)->getValue());

            if (
                $value !== ''
                && stripos($value, 'BALANCE STOCK') !== false
                && ! in_array($coordinate, $expected, true)
            ) {
                $foundBalanceColumns[] = $coordinate.' ("'.$value.'")';
            }
        }

        $message = 'Workbook template structure is not the same. Row 6 mismatches: '.implode('; ', $mismatches).'.';

        if (! empty($foundBalanceColumns)) {
            $message .= ' Found "BALANCE STOCK" header in different column(s): '.implode(', ', $foundBalanceColumns).'.';
        }

        $message .= ' Please upload the original YEID shortage workbook using the correct template without the Minus Cutoff Date columns.';

        throw ValidationException::withMessages([
            'file' => $message,
        ]);
    }

    private function resolveMonthMeta(Worksheet $sheet): array
    {
        $meta = [
            'OCT' => ['dateCol' => 'U', 'balanceCol' => 'T', 'month' => 10],
            'NOV' => ['dateCol' => 'W', 'balanceCol' => 'V', 'month' => 11],
            'DEC' => ['dateCol' => 'Y', 'balanceCol' => 'X', 'month' => 12],
            'JAN' => ['dateCol' => 'AA', 'balanceCol' => 'Z', 'month' => 1],
        ];

        $currentYear = (int) date('Y');

        foreach ($meta as $abbr => &$info) {
            $parsed = $this->monthYearFromHeader(
                $sheet->getCell($info['balanceCol'].self::HEADER_ROW)->getValue()
            );

            if ($parsed !== null) {
                $info['year'] = $parsed[1];
                $info['label'] = $parsed[2];
            } else {
                $info['year'] = $abbr === 'JAN' ? $currentYear + 1 : $currentYear;
                $info['label'] = $abbr."'".substr((string) $info['year'], -2);
            }
        }
        unset($info);

        return $meta;
    }

    private function prepareDateColumns(Worksheet $sheet, array $meta): void
    {
        $lastRow = $sheet->getHighestRow();

        foreach ($meta as $info) {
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

    private function buildMismatchRows(Worksheet $sheet, int $lastRow, array $forecasts): array
    {
        $rows = [];

        for ($row = self::FIRST_DATA_ROW; $row <= $lastRow; $row++) {
            $item = trim((string) $sheet->getCell('B'.$row)->getValue());
            if ($item === '') {
                continue;
            }

            $itemKey = $this->normalizeItem($item);
            $maker = (string) $sheet->getCell('C'.$row)->getValue();

            $n = $this->cellNumber($sheet, 'N'.$row);
            $o = $this->cellNumber($sheet, 'O'.$row);
            $p = $this->cellNumber($sheet, 'P'.$row);
            $q = $this->cellNumber($sheet, 'Q'.$row);

            $novForecast = $forecasts['NOV'] ?? null;
            $decForecast = $forecasts['DEC'] ?? null;
            $janForecast = $forecasts['JAN'] ?? null;

            $novDaily = $novForecast['items'][$itemKey] ?? null;
            $decDaily = $decForecast['items'][$itemKey] ?? null;
            $janDaily = $janForecast['items'][$itemKey] ?? null;

            $nov1 = 0.0;
            $nov2 = 0.0;

            if ($novDaily !== null) {
                foreach ($novDaily as $day => $qty) {
                    if ($day <= 15) {
                        $nov1 += $qty;
                    } else {
                        $nov2 += $qty;
                    }
                }
            }

            $decTotal = $decDaily !== null ? array_sum($decDaily) : 0.0;
            $janTotal = $janDaily !== null ? array_sum($janDaily) : 0.0;

            $d1 = $nov1 - $n;
            $d2 = $nov2 - $o;
            $d3 = $decTotal - $p;
            $d4 = $janTotal - $q;

            $remarks = [];

            if ($novForecast === null) {
                if ($n != 0 || $o != 0) {
                    $remarks[] = 'NOV.xls not found';
                }
            } elseif ($novDaily === null && ($n != 0 || $o != 0)) {
                $remarks[] = 'Item not found in NOV.xls';
            }

            if ($decForecast === null) {
                if ($p != 0) {
                    $remarks[] = 'DEC.xls not found';
                }
            } elseif ($decDaily === null && $p != 0) {
                $remarks[] = 'Item not found in DEC.xls';
            }

            if ($janForecast === null) {
                if ($q != 0) {
                    $remarks[] = 'JAN.xls not found';
                }
            } elseif ($janDaily === null && $q != 0) {
                $remarks[] = 'Item not found in JAN.xls';
            }

            if (abs($d1) > 1e-9) {
                $remarks[] = 'NOV 1st bucket mismatch';
            }
            if (abs($d2) > 1e-9) {
                $remarks[] = 'NOV 2nd bucket mismatch';
            }
            if (abs($d3) > 1e-9) {
                $remarks[] = 'DEC mismatch';
            }
            if (abs($d4) > 1e-9) {
                $remarks[] = 'JAN mismatch';
            }

            if (empty($remarks)) {
                continue;
            }

            $rows[] = [
                $item,
                $maker,
                $n,
                $nov1,
                $d1,
                $o,
                $nov2,
                $d2,
                $p,
                $decTotal,
                $d3,
                $q,
                $janTotal,
                $d4,
                implode('; ', $remarks),
            ];
        }

        return $rows;
    }

    private function writeMismatchSheet($spreadsheet, array $rows): void
    {
        $existing = $spreadsheet->getSheetByName(self::MISMATCH_SHEET);
        if ($existing !== null) {
            $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($existing));
        }

        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(self::MISMATCH_SHEET);

        $headers = [
            'Item',
            'Maker P/N',
            'NOV 1st Original',
            'NOV 1st Forecast',
            'NOV 1st Diff',
            'NOV 2nd Original',
            'NOV 2nd Forecast',
            'NOV 2nd Diff',
            'DEC Original',
            'DEC Forecast',
            'DEC Diff',
            'JAN Original',
            'JAN Forecast',
            'JAN Diff',
            'Remarks',
        ];

        $sheet->fromArray($headers, null, 'A1');
        if (! empty($rows)) {
            $sheet->fromArray($rows, null, 'A2');
        }

        $lastRow = 1 + count($rows);

        $sheet->getStyle('A1:O1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A1:O1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setRGB('1F4E78');

        $sheet->getStyle('A1:O'.$lastRow)->getBorders()
            ->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN);

        if ($lastRow >= 2) {
            $sheet->getStyle('C2:N'.$lastRow)
                ->getNumberFormat()
                ->setFormatCode('#,##0;[Red]-#,##0');
        }

        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:O'.$lastRow);

        $widths = [
            'A' => 22,
            'B' => 18,
            'C' => 14,
            'D' => 14,
            'E' => 12,
            'F' => 14,
            'G' => 14,
            'H' => 12,
            'I' => 14,
            'J' => 14,
            'K' => 12,
            'L' => 14,
            'M' => 14,
            'N' => 12,
            'O' => 55,
        ];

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
