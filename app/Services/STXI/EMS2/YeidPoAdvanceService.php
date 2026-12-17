<?php

namespace App\Services\STXI\EMS2;

use App\Models\DMS\DMSDocMstr;
use App\Models\DMS\DMSFolderMstr;
use App\Traits\DMS\FolderDocumentTraits;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class YeidPoAdvanceService
{
    use FolderDocumentTraits;

    private const BSGRP = 'SME3IIZMRI';

    private const DMS_ROOT = 'ems2_yeid_root';

    private const LEAD_TIME_FORM_ID = 10343;

    private const LEAD_TIME_ITEM_FIELD = 14643;

    private const LEAD_TIME_FIELD = 14642;

    private const REMARK_LT_THRESHOLD = 136;

    private const MAX_FILES = 10;

    private const PO_ETA_OFFSET_DEFAULT = 75;

    public function __construct(
        private GrpForecastParser $parser,
        private StxForecastParser $forecastParser
    ) {
    }

    /**
     * @return array{
     *     meta: array<string, mixed>,
     *     columns: array<int, array<string, mixed>>,
     *     rows: array<int, array<string, mixed>>,
     *     totals: array<string, mixed>
     * }
     */
    public function build(array $input, ?string $username = null): array
    {
        $fcMonth = (int) ($input['fc_month'] ?? 0);
        if ($fcMonth < 1 || $fcMonth > 36) {
            throw ValidationException::withMessages([
                'fc_month' => 'Number of FC Month must be between 1 and 36.',
            ]);
        }

        $asOf = Carbon::parse($input['as_of_date'] ?? now()->toDateString())->startOfDay();
        $mrpReceived = Carbon::parse($input['mrp_received'] ?? $asOf->toDateString())->startOfDay();
        $duplicateStrategy = ($input['duplicate_strategy'] ?? 'latest') === 'sum' ? 'sum' : 'latest';

        $poEtaOffsetDays = $input['po_eta_offset_days'] ?? self::PO_ETA_OFFSET_DEFAULT;
        $poEtaOffsetDays = is_numeric($poEtaOffsetDays)
            ? (int) $poEtaOffsetDays
            : self::PO_ETA_OFFSET_DEFAULT;

        if ($poEtaOffsetDays < 0 || $poEtaOffsetDays > 365) {
            throw ValidationException::withMessages([
                'po_eta_offset_days' => 'PO ETA offset must be between 0 and 365 days.',
            ]);
        }

        $forecastFiles = $this->resolveFiles($input['forecast_files'] ?? [], $username, 'forecast_files');
        $grpFiles = $this->resolveFiles($input['grp_files'] ?? [], $username, 'grp_files');

        if ($forecastFiles === [] && $grpFiles === []) {
            throw ValidationException::withMessages([
                'forecast_files' => 'Select at least one forecast file or GRP file.',
            ]);
        }

        $codes = [];
        $fileMeta = [];
        $warnings = [];
        $forecastItems = [];
        $grpItems = [];
        $forecastMonths = [];
        $fcSource = 'grp';

        if ($forecastFiles !== []) {
            $forecastFile = $this->newestForecastFile($forecastFiles);
            $parsedForecast = $this->forecastParser->parseFile($forecastFile['path']);
            $forecastMonths = $parsedForecast['months'];

            if ($forecastMonths === []) {
                throw ValidationException::withMessages([
                    'forecast_files' => 'No "Latest / Forecast Order to STX" month columns could be read from the selected forecast file. '
                        . implode(' ', $parsedForecast['warnings']),
                ]);
            }

            $forecastItems = $parsedForecast['items'];
            $fileMeta[] = $this->buildFileMeta($forecastFile, $parsedForecast, 'stx_forecast');
            $warnings = array_merge($warnings, $parsedForecast['warnings']);

            foreach ($forecastItems as $normalized => $item) {
                $codes[$normalized] = $item['code'];
            }

            $monthKeys = $this->makeMonthRange($forecastMonths[0], $fcMonth);
            $forecastSet = array_flip($forecastMonths);
            $needsGrp = false;

            foreach ($monthKeys as $monthKey) {
                if (!isset($forecastSet[$monthKey])) {
                    $needsGrp = true;
                    break;
                }
            }

            if ($needsGrp && $grpFiles === []) {
                throw ValidationException::withMessages([
                    'grp_files' => 'The forecast file only provides ' . count($forecastMonths)
                        . ' month(s), but Number of FC Month is ' . $fcMonth
                        . '. Select GRP file(s) for the remaining month(s).',
                ]);
            }

            if ($needsGrp) {
                [$grpItems, $grpMonths, $grpCodes, $grpMeta, $grpWarnings] =
                    $this->readForecast($grpFiles, $duplicateStrategy);

                $fileMeta = array_merge($fileMeta, $grpMeta);
                $warnings = array_merge($warnings, $grpWarnings);

                foreach ($grpCodes as $normalized => $code) {
                    if (!isset($codes[$normalized]) || $codes[$normalized] === '') {
                        $codes[$normalized] = $code;
                    }
                }
            }

            $fcQuantities = [];
            foreach ($forecastItems as $normalized => $item) {
                foreach ($monthKeys as $monthKey) {
                    $fcQuantities[$normalized][$monthKey] = isset($forecastSet[$monthKey])
                        ? $this->number($item['months'][$monthKey] ?? 0)
                        : $this->number($grpItems[$normalized][$monthKey] ?? 0);
                }
            }

            $fcMonthSources = [];
            foreach ($monthKeys as $monthKey) {
                $fcMonthSources[$monthKey] = isset($forecastSet[$monthKey]) ? 'forecast' : 'grp';
            }

            $fcSource = $needsGrp ? 'stx_forecast+grp' : 'stx_forecast';
        } else {
            [$grpItems, $grpMonths, $grpCodes, $grpMeta, $grpWarnings] =
                $this->readForecast($grpFiles, $duplicateStrategy);

            if ($grpMonths === []) {
                throw ValidationException::withMessages([
                    'grp_files' => 'No forecast month columns could be read from the selected GRP files. '
                        . implode(' ', $grpWarnings),
                ]);
            }

            $monthKeys = $this->makeMonthRange($grpMonths[0], $fcMonth);
            $fcMonthSources = array_fill_keys($monthKeys, 'grp');
            $codes = $grpCodes;
            $fileMeta = $grpMeta;
            $warnings = $grpWarnings;
            $warnings[] = 'Forecast file not provided; FC columns were read from GRP files.';
            $forecastItems = $grpItems;
            $fcQuantities = $grpItems;
            $fcSource = 'grp';
        }

        $poMonthKeys = $this->makeShiftedMonthRange($monthKeys[0], $poEtaOffsetDays, $fcMonth);
        $leadTimes = $this->leadTimeMap();
        $master = $this->loadMasterData();

        $itemKeys = [];
        foreach (array_keys($forecastItems) as $normalized) {
            $itemKeys[$normalized] = true;
        }
        foreach ($master as $normalized => $row) {
            if ($row['stx_stock'] > 0 || $row['ost_po'] > 0 || $row['ost_cpo'] > 0) {
                $itemKeys[$normalized] = true;
            }
        }

        $rows = [];
        foreach (array_keys($itemKeys) as $normalized) {
            $masterRow = $master[$normalized] ?? null;
            $fcMonthValues = $fcQuantities[$normalized] ?? [];
            $itemCode = $masterRow['item_code'] ?? ($codes[$normalized] ?? $normalized);

            $supLt = $leadTimes[$normalized] ?? ($masterRow['plt_days'] ?? null);
            $supLt = is_numeric($supLt) ? (int) round((float) $supLt) : null;
            if ($supLt !== null && $supLt <= 0) {
                $supLt = null;
            }

            $stxStock = $this->number($masterRow['stx_stock'] ?? 0);
            $ostPo = $this->number($masterRow['ost_po'] ?? 0);
            $totalStock = $this->number($stxStock + $ostPo);
            $ostCpo = $this->number($masterRow['ost_cpo'] ?? 0);

            $row = [
                'no' => 0,
                'item_code' => $itemCode,
                'maker_pn' => $this->text($masterRow['maker_pn'] ?? ''),
                'description' => $this->text($masterRow['description'] ?? ''),
                'maker_name' => $this->text($masterRow['maker_name'] ?? ''),
                'supplier_name' => $this->text($masterRow['supplier_name'] ?? ''),
                'yield_model_no' => '',
                'yield_model_status' => '',
                'moq' => $this->nullableNumber($masterRow['moq'] ?? null),
                'spq' => $this->nullableNumber($masterRow['spq'] ?? null),
                'sup_lt' => $supLt,
                'issue_po_date' => $supLt !== null
                    ? $asOf->copy()->addDays($supLt)->format('Y-m-d')
                    : null,
                'stx_stock' => $stxStock,
                'ost_po' => $ostPo,
                'total_stock' => $totalStock,
                'ost_cpo' => $ostCpo,
            ];

            $fcTotal = 0.0;
            $fcMonthQuantities = [];
            foreach ($monthKeys as $monthKey) {
                $field = $this->monthField('fc', $monthKey);
                $quantity = $this->number($fcMonthValues[$monthKey] ?? 0);
                $row[$field] = $quantity;
                $fcMonthQuantities[] = $quantity;
                $fcTotal += $quantity;
            }

            $totalCpoFc = $this->number($ostCpo + $fcTotal);
            $row['total_cpo_fc'] = $totalCpoFc;
            $row['bal_stock'] = $this->number($totalStock - $totalCpoFc);

            // PO QTY ETA HHE:
            // 1. Run total stock - OST CPO down through FC months to find the
            //    first month where stock becomes negative.
            // 2. From that month onward, size each PO ETA month from the FC
            //    quantity of the equivalent FC month: MOQ when FC <= MOQ,
            //    otherwise MOQ + SPQ multiples until it covers FC. Stop once
            //    cumulative PO covers the negative BAL STOCK.
            // 3. If the item has no FC in any month but CPO creates a shortage,
            //    put the MOQ/SPQ-adjusted shortage in the first PO ETA month.
            $poValues = array_fill(0, count($poMonthKeys), null);
            $moqValue = is_numeric($row['moq']) ? (float) $row['moq'] : 0.0;
            $spqValue = is_numeric($row['spq']) ? (float) $row['spq'] : 0.0;
            $availableStock = (float) $totalStock - (float) $ostCpo;

            $hasForecastQty = false;
            foreach ($fcMonthQuantities as $quantity) {
                if ($quantity > 0) {
                    $hasForecastQty = true;
                    break;
                }
            }

            if ($hasForecastQty) {
                $firstShortageIndex = null;

                if ($availableStock < 0) {
                    $firstShortageIndex = 0;
                } else {
                    $runningStock = $availableStock;
                    foreach ($fcMonthQuantities as $index => $quantity) {
                        $runningStock -= $quantity;
                        if ($runningStock < 0) {
                            $firstShortageIndex = $index;
                            break;
                        }
                    }
                }

                if ($firstShortageIndex !== null) {
                    $monthCount = count($fcMonthQuantities);
                    $remainingShortage = $row['bal_stock'] < 0 ? abs((float) $row['bal_stock']) : 0.0;

                    for ($index = $firstShortageIndex; $index < $monthCount && $remainingShortage > 0; $index++) {
                        $demand = (float) $fcMonthQuantities[$index];
                        if ($demand <= 0) {
                            continue;
                        }

                        $poQty = $this->calculatePoQuantity($demand, $moqValue, $spqValue);
                        if ($poQty === null) {
                            continue;
                        }

                        $poValues[$index] = $poQty;
                        $remainingShortage -= $poQty;
                    }
                }
            } elseif ($availableStock < 0) {
                $poQty = $this->calculatePoQuantity(abs($availableStock), $moqValue, $spqValue);
                if ($poQty !== null) {
                    $poValues[0] = $poQty;
                }
            }

            $poTotal = 0.0;
            foreach ($poMonthKeys as $index => $poMonthKey) {
                $value = $poValues[$index] ?? null;
                $row[$this->monthField('po', $poMonthKey)] = $value;
                if ($value !== null) {
                    $poTotal += $value;
                }
            }
            $row['total_po'] = $this->number($poTotal);

            $row['remark'] = ($supLt !== null && $supLt > self::REMARK_LT_THRESHOLD)
                ? 'Need to prepare'
                : '';

            $rows[] = $row;
        }

        usort($rows, function (array $a, array $b): int {
            return strcasecmp((string) $a['item_code'], (string) $b['item_code'])
                ?: strcmp((string) $a['item_code'], (string) $b['item_code']);
        });

        foreach ($rows as $index => &$row) {
            $row['no'] = $index + 1;
        }
        unset($row);

        $columns = $this->buildColumns($monthKeys, $poMonthKeys, $fcMonthSources, $asOf, $mrpReceived);
        $totals = $this->buildTotals($rows, $columns);

        return [
            'meta' => [
                'generated_at' => now()->toIso8601String(),
                'as_of_date' => $asOf->toDateString(),
                'as_of_label' => $asOf->format('d M Y'),
                'mrp_received' => $mrpReceived->toDateString(),
                'mrp_received_label' => $mrpReceived->format('d.m.Y'),
                'fc_month' => $fcMonth,
                'duplicate_strategy' => $duplicateStrategy,
                'fc_source' => $fcSource,
                'forecast_months' => count($forecastMonths),
                'po_eta_offset_days' => $poEtaOffsetDays,
                'months' => array_map(fn (string $key) => [
                    'key' => $key,
                    'label' => $this->monthLabel($key),
                    'source' => $fcMonthSources[$key] ?? 'grp',
                ], $monthKeys),
                'po_months' => array_map(fn (string $key) => [
                    'key' => $key,
                    'label' => $this->monthLabel($key),
                ], $poMonthKeys),
                'files' => $fileMeta,
                'warnings' => $warnings,
                'row_count' => count($rows),
                'lead_time_source' => 'form_10343_latest_then_mitm_pltdays',
            ],
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * @param  array<int, mixed>  $entries
     * @return array<int, array{path: string, relative: string, name: string, mtime: int, size: int}>
     */
    public function resolveFiles(array $entries, ?string $username = null, string $field = 'grp_files'): array
    {
        if ($entries === []) {
            return [];
        }

        try {
            $disk = $this->installDisk(self::DMS_ROOT);
        } catch (Throwable $e) {
            throw ValidationException::withMessages([
                $field => 'Unable to access the DMS root: ' . $e->getMessage(),
            ]);
        }

        $root = rtrim(str_replace('\\', '/', $disk->path('')), '/');
        $files = [];

        foreach (array_slice($entries, 0, self::MAX_FILES) as $entry) {
            $resolved = $this->resolveEntry($entry, $disk, $root);

            foreach ($resolved as $file) {
                if (count($files) >= self::MAX_FILES) {
                    break 2;
                }

                $real = realpath($file['path']) ?: $file['path'];
                if (isset($files[$real])) {
                    continue;
                }

                $relative = ltrim(str_replace('\\', '/', $file['relative']), '/');
                $files[$real] = [
                    'path' => $file['path'],
                    'relative' => $relative,
                    'name' => basename($file['path']),
                    'mtime' => (int) (@filemtime($file['path']) ?: 0),
                    'size' => (int) (@filesize($file['path']) ?: 0),
                ];
            }
        }

        $files = array_values($files);

        // Process oldest first: under the "latest" strategy the newest file
        // naturally overwrites duplicate item/month cells.
        usort($files, fn (array $a, array $b) => $a['mtime'] <=> $b['mtime']);

        return $files;
    }

    /**
     * @return array<int, array{path: string, relative: string}>
     */
    private function resolveEntry(mixed $entry, $disk, string $root): array
    {
        if (is_string($entry)) {
            $decoded = json_decode($entry, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $entry = $decoded;
            } else {
                $entry = ['path' => $entry];
            }
        }

        if (!is_array($entry)) {
            return [];
        }

        $path = $entry['path'] ?? $entry['value'] ?? $entry['file'] ?? $entry['file_path'] ?? null;
        $id = $entry['id'] ?? $entry['doc_id'] ?? $entry['dfm_id'] ?? null;

        if ((!is_string($path) || trim($path) === '') && is_numeric($id)) {
            $path = $this->relativePathForId((int) $id);
        }

        if (!is_string($path) || trim($path) === '') {
            return [];
        }

        $path = str_replace('\\', '/', trim($path));

        // Absolute path inside the configured root.
        if (preg_match('/^[A-Za-z]:\//', $path) || str_starts_with($path, '//')) {
            $realRoot = realpath($root) ?: $root;
            $realFile = realpath($path) ?: $path;
            $normalizedRoot = rtrim(str_replace('\\', '/', $realRoot), '/');
            $normalizedFile = str_replace('\\', '/', $realFile);

            if (str_starts_with(strtolower($normalizedFile), strtolower($normalizedRoot))) {
                if (is_file($realFile)) {
                    return [[
                        'path' => $realFile,
                        'relative' => ltrim(substr($normalizedFile, strlen($normalizedRoot)), '/'),
                    ]];
                }
                if (is_dir($realFile)) {
                    return $this->expandDirectory($disk, ltrim(substr($normalizedFile, strlen($normalizedRoot)), '/'));
                }
            }

            // The path may point at the same share through another drive
            // letter or alias. Resolve it against the configured DMS root.
            return $this->resolveBySuffix($disk, $this->normalizeRelativePath($path, $root));
        }

        $relative = $this->normalizeRelativePath($path, $root);

        if ($relative !== '' && $disk->directoryExists($relative)) {
            return $this->expandDirectory($disk, $relative);
        }

        if ($relative !== '' && $disk->exists($relative)) {
            return [[
                'path' => $disk->path($relative),
                'relative' => $relative,
            ]];
        }

        return $this->resolveBySuffix($disk, $relative);
    }

    /**
     * DMS paths can carry an alias/root prefix on some mappings. Drop leading
     * segments until a real file or folder is found inside the configured root.
     *
     * @return array<int, array{path: string, relative: string}>
     */
    private function resolveBySuffix($disk, string $relative): array
    {
        $segments = array_values(array_filter(explode('/', $relative), fn ($part) => $part !== ''));

        for ($index = 1; $index < count($segments); $index++) {
            $candidate = implode('/', array_slice($segments, $index));

            if ($disk->directoryExists($candidate)) {
                return $this->expandDirectory($disk, $candidate);
            }

            if ($disk->exists($candidate)) {
                return [[
                    'path' => $disk->path($candidate),
                    'relative' => $candidate,
                ]];
            }
        }

        return [];
    }

    private function normalizeRelativePath(string $path, string $root): string
    {
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#/+#', '/', $path);
        $root = rtrim(str_replace('\\', '/', $root), '/');

        if (stripos($path, $root) === 0) {
            $path = substr($path, strlen($root));
        }

        $path = trim($path, '/');

        // DMS aliases sometimes prefix the path with the user's alias folder.
        if (str_starts_with(strtoupper($path), '(BIZ) YEID/')) {
            $path = substr($path, strlen('(BIZ) YEID/'));
        }

        return $path;
    }

    /**
     * @return array<int, array{path: string, relative: string}>
     */
    private function expandDirectory($disk, string $relative): array
    {
        $files = [];

        foreach ($disk->allFiles($relative) as $file) {
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!in_array($extension, ['xls', 'xlsx', 'xlsm'], true)) {
                continue;
            }

            $files[] = [
                'path' => $disk->path($file),
                'relative' => $file,
            ];
        }

        return $files;
    }

    private function relativePathForId(int $id): ?string
    {
        $doc = DMSDocMstr::with('folder.parentFolders')->find($id);
        if ($doc !== null) {
            $name = $doc->ddm_doc_real_name ?: $doc->ddm_doc_name;
            $folder = $doc->folder;
            $folderPath = $folder !== null ? $this->pathCreator($folder->toArray()) : '';

            return trim($folderPath . '/' . $name, '/');
        }

        $folder = DMSFolderMstr::with('parentFolders')->find($id);
        if ($folder !== null) {
            return $this->pathCreator($folder->toArray());
        }

        return null;
    }

    /**
     * @param  array<int, array{path: string, relative: string, name: string, mtime: int, size: int}>  $files
     * @return array{0: array<string, array<string, float>>, 1: array<int, string>, 2: array<string, string>, 3: array<int, array<string, mixed>>, 4: array<int, string>}
     */
    private function readForecast(array $files, string $duplicateStrategy): array
    {
        $forecast = [];
        $codes = [];
        $months = [];
        $fileMeta = [];
        $warnings = [];

        foreach ($files as $file) {
            $parsed = $this->parser->parseFile($file['path']);

            $fileMeta[] = $this->buildFileMeta($file, $parsed, 'grp');

            foreach ($parsed['warnings'] as $warning) {
                $warnings[] = $file['name'] . ': ' . $warning;
            }

            foreach ($parsed['months'] as $month) {
                $months[$month] = true;
            }

            foreach ($parsed['items'] as $normalized => $item) {
                if (!isset($codes[$normalized]) || $codes[$normalized] === '') {
                    $codes[$normalized] = $item['code'];
                }

                if (!isset($forecast[$normalized])) {
                    $forecast[$normalized] = [];
                }

                if ($duplicateStrategy !== 'sum') {
                    // The newer file owns its month range; remove older values
                    // for those months before applying the newer quantities.
                    foreach ($parsed['months'] as $month) {
                        unset($forecast[$normalized][$month]);
                    }
                }

                foreach ($item['months'] as $month => $quantity) {
                    if ($duplicateStrategy === 'sum') {
                        $forecast[$normalized][$month] = ($forecast[$normalized][$month] ?? 0) + $quantity;
                    } else {
                        // Files are ordered oldest → newest, so the newest file wins.
                        $forecast[$normalized][$month] = $quantity;
                    }
                }
            }
        }

        $monthKeys = array_keys($months);
        sort($monthKeys);

        return [
            $forecast,
            $monthKeys,
            $codes,
            $fileMeta,
            array_values(array_unique($warnings)),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function makeMonthRange(string $startMonth, int $count): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $startMonth . '-01')->startOfMonth();
        $months = [];

        for ($index = 0; $index < $count; $index++) {
            $months[] = $start->copy()->addMonthsNoOverflow($index)->format('Y-m');
        }

        return $months;
    }

    /**
     * @return array<int, string>
     */
    private function makeShiftedMonthRange(string $startMonth, int $offsetDays, int $count): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $startMonth . '-01')->startOfDay();

        if ($offsetDays > 0) {
            $start->subDays($offsetDays);
        }

        $start->startOfMonth();
        $months = [];

        for ($index = 0; $index < $count; $index++) {
            $months[] = $start->copy()->addMonthsNoOverflow($index)->format('Y-m');
        }

        return $months;
    }

    /**
     * Prefer the date encoded in STX Forecast data_YYYYMMDD.xlsx over the
     * filesystem modification time, which can be newer for an older forecast.
     *
     * @param  array<int, array{path: string, relative: string, name: string, mtime: int, size: int}>  $files
     * @return array{path: string, relative: string, name: string, mtime: int, size: int}
     */
    private function newestForecastFile(array $files): array
    {
        $forecastOnly = array_values(array_filter($files, function (array $file): bool {
            return stripos($file['name'] ?? '', 'STX Forecast') !== false;
        }));

        if ($forecastOnly !== []) {
            $files = $forecastOnly;
        }

        usort($files, function (array $a, array $b): int {
            $aDate = $this->forecastDateFromName($a['name'] ?? '');
            $bDate = $this->forecastDateFromName($b['name'] ?? '');

            if ($aDate !== null && $bDate !== null && $aDate !== $bDate) {
                return $aDate <=> $bDate;
            }

            return ($a['mtime'] ?? 0) <=> ($b['mtime'] ?? 0);
        });

        $newest = end($files);

        return $newest !== false ? $newest : $files[0];
    }

    private function forecastDateFromName(string $name): ?int
    {
        if (preg_match('/_(\d{8})(?:\D|$)/', $name, $match)) {
            return (int) $match[1];
        }

        return null;
    }

    /**
     * @param  array{path: string, relative: string, name: string, mtime: int, size: int}  $file
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildFileMeta(array $file, array $parsed, string $source): array
    {
        return [
            'name' => $file['name'],
            'relative' => $file['relative'],
            'size' => $file['size'],
            'modified_at' => $file['mtime'] > 0 ? date('c', $file['mtime']) : null,
            'sheet' => $parsed['sheet'],
            'layout' => $parsed['layout'],
            'rows' => $parsed['rows'],
            'items' => count($parsed['items']),
            'months' => count($parsed['months']),
            'source' => $source,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function leadTimeMap(): array
    {
        try {
            return Cache::remember(
                'yeid_po_advance:lead_times:' . self::LEAD_TIME_FORM_ID,
                now()->addMinute(),
                fn () => $this->buildLeadTimeMap()
            );
        } catch (Throwable $e) {
            return $this->buildLeadTimeMap();
        }
    }

    /**
     * @return array<string, int>
     */
    private function buildLeadTimeMap(): array
    {
        [$itemField, $ltField] = $this->leadTimeFieldIds();

        try {
            $rows = DB::connection('sqlsrv_cms')->select(
                "SELECT CAST(a.cfaud_batch AS INT) AS batch_id,
                        MAX(CASE WHEN a.cfm_id = ? THEN CAST(a.cfm_val AS NVARCHAR(MAX)) END) AS item_value,
                        MAX(CASE WHEN a.cfm_id = ? THEN CAST(a.cfm_val AS NVARCHAR(MAX)) END) AS lt_value,
                        MAX(a.created_at) AS created_at
                 FROM cms_form_ans_user_det a
                 WHERE a.cfm_id IN (?, ?)
                   AND a.deleted_at IS NULL
                   AND a.cfaud_batch IS NOT NULL
                 GROUP BY a.cfaud_batch
                 ORDER BY MAX(a.created_at) DESC, CAST(a.cfaud_batch AS INT) DESC",
                [$itemField, $ltField, $itemField, $ltField]
            );
        } catch (Throwable $e) {
            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $itemValue = $this->answerValue($row->item_value ?? null);
            $ltValue = $this->answerValue($row->lt_value ?? null);
            $normalized = $this->parser->normalizeItem($itemValue);

            if ($normalized === '' || isset($map[$normalized])) {
                continue;
            }

            $ltValue = str_replace(',', '', $ltValue);
            if (!is_numeric($ltValue)) {
                if (preg_match('/\d+(\.\d+)?/', $ltValue, $match)) {
                    $ltValue = $match[0];
                } else {
                    continue;
                }
            }

            $days = (int) round((float) $ltValue);
            if ($days > 0) {
                $map[$normalized] = $days;
            }
        }

        return $map;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function leadTimeFieldIds(): array
    {
        try {
            return Cache::remember(
                'yeid_po_advance:lead_time_fields:' . self::LEAD_TIME_FORM_ID,
                now()->addDay(),
                fn () => $this->resolveLeadTimeFieldIds()
            );
        } catch (Throwable $e) {
            return $this->resolveLeadTimeFieldIds();
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolveLeadTimeFieldIds(): array
    {
        $itemField = self::LEAD_TIME_ITEM_FIELD;
        $ltField = self::LEAD_TIME_FIELD;

        try {
            $rows = DB::connection('sqlsrv_cms')
                ->table('cms_form_mstr')
                ->where('cfmt_id', self::LEAD_TIME_FORM_ID)
                ->where('cfm_type', 'form')
                ->get(['id', 'cfm_content']);
        } catch (Throwable $e) {
            return [$itemField, $ltField];
        }

        foreach ($rows as $row) {
            $content = json_decode((string) $row->cfm_content, true);
            if (!is_array($content)) {
                continue;
            }

            $label = strtoupper(trim((string) ($content['label'] ?? $content['component']['label'] ?? '')));
            if ($label === '') {
                continue;
            }

            if (str_contains($label, 'LEAD TIME')) {
                $ltField = (int) $row->id;
            } elseif (str_contains($label, 'ITEM CODE')) {
                $itemField = (int) $row->id;
            }
        }

        return [$itemField, $ltField];
    }

    private function answerValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }

        $decoded = json_decode($text, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            if (is_array($decoded)) {
                $candidate = $decoded['value'] ?? $decoded['label'] ?? $decoded['id'] ?? reset($decoded);
                return is_scalar($candidate) ? trim((string) $candidate) : '';
            }

            if (is_scalar($decoded)) {
                return trim((string) $decoded);
            }
        }

        return trim($text, " \t\n\r\0\x0B\"'");
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadMasterData(): array
    {
        $sql = "
            SELECT
                RTRIM(m.MITM_ITMCD) AS item_code,
                RTRIM(m.MITM_SPTNO) AS maker_pn,
                RTRIM(m.MITM_ITMD1) AS description,
                RTRIM(m.MITM_MAKERNM) AS maker_name,
                RTRIM(s.MSUP_SUPNM) AS supplier_name,
                m.MITM_MOQ AS moq,
                m.MITM_SPQ AS spq,
                m.MITM_PLTDAY AS plt_days,
                i.BAL AS stx_stock,
                p.OSPO AS ost_po,
                c.OSCPO AS ost_cpo
            FROM MITM_TBL m
            LEFT JOIN MSUP_TBL s
                ON m.MITM_SUPCD = s.MSUP_SUPCD
               AND m.MITM_SUPCR = s.MSUP_SUPCR
            LEFT JOIN (
                SELECT PPO2_ITMCD, SUM(PPO2_POQTY - PPO2_GRNQT) AS OSPO
                FROM PPO2_TBL
                WHERE PPO2_BSGRP = ?
                  AND PPO2_POQTY > PPO2_GRNQT
                  AND PPO2_COMFG = 0
                GROUP BY PPO2_ITMCD
            ) p ON m.MITM_ITMCD = p.PPO2_ITMCD
            LEFT JOIN (
                SELECT ITRN_ITMCD,
                       SUM(CASE WHEN ITRN_IOFLG = '1' THEN ITRN_TRNQT ELSE 0 - ITRN_TRNQT END) AS BAL
                FROM ITRN_TBL
                WHERE ITRN_BSGRP = ?
                  AND ITRN_LOCCD IN ('PSGL', 'DMISL')
                GROUP BY ITRN_ITMCD
                HAVING SUM(CASE WHEN ITRN_IOFLG = '1' THEN ITRN_TRNQT ELSE 0 - ITRN_TRNQT END) > 0
            ) i ON m.MITM_ITMCD = i.ITRN_ITMCD
            LEFT JOIN (
                SELECT SSO2_MDLCD, SUM(SSO2_ORDQT - SSO2_DELQT) AS OSCPO
                FROM SSO2_TBL
                WHERE SSO2_BSGRP = ?
                  AND SSO2_CPONO <> ''
                  AND SSO2_ORDQT > SSO2_DELQT
                  AND SSO2_COMFG = 0
                GROUP BY SSO2_MDLCD
            ) c ON m.MITM_ITMCD = c.SSO2_MDLCD
            WHERE RTRIM(m.MITM_MODEL) = '0'
        ";

        $rows = DB::connection('sqlsrv_mega_exim')->select($sql, [
            self::BSGRP,
            self::BSGRP,
            self::BSGRP,
        ]);

        $map = [];
        foreach ($rows as $row) {
            $normalized = $this->parser->normalizeItem($row->item_code ?? '');
            if ($normalized === '') {
                continue;
            }

            $map[$normalized] = [
                'item_code' => trim((string) ($row->item_code ?? '')),
                'maker_pn' => $row->maker_pn ?? '',
                'description' => $row->description ?? '',
                'maker_name' => $row->maker_name ?? '',
                'supplier_name' => $row->supplier_name ?? '',
                'moq' => $row->moq ?? null,
                'spq' => $row->spq ?? null,
                'plt_days' => $row->plt_days ?? null,
                'stx_stock' => $row->stx_stock ?? 0,
                'ost_po' => $row->ost_po ?? 0,
                'ost_cpo' => $row->ost_cpo ?? 0,
            ];
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $monthKeys
     * @return array<int, array<string, mixed>>
     */
    private function buildColumns(array $monthKeys, array $poMonthKeys, array $fcMonthSources, Carbon $asOf, Carbon $mrpReceived): array
    {
        $columns = [
            ['key' => 'no', 'label' => 'NO', 'type' => 'index', 'align' => 'center'],
            ['key' => 'item_code', 'label' => 'YEID PN (ITEM CODE)', 'type' => 'text', 'align' => 'left'],
            ['key' => 'maker_pn', 'label' => 'MAKER PN', 'type' => 'text', 'align' => 'left'],
            ['key' => 'description', 'label' => 'DESCRIPTION', 'type' => 'text', 'align' => 'left'],
            ['key' => 'maker_name', 'label' => 'MAKER NAME', 'type' => 'text', 'align' => 'left'],
            ['key' => 'supplier_name', 'label' => 'SUP NAME', 'type' => 'text', 'align' => 'left'],
            ['key' => 'yield_model_no', 'label' => 'YIELD MODEL NO', 'type' => 'text', 'align' => 'center', 'editable' => true],
            ['key' => 'yield_model_status', 'label' => 'YIELD MODEL STATUS', 'type' => 'text', 'align' => 'center', 'editable' => true],
            ['key' => 'moq', 'label' => 'MOQ', 'type' => 'number', 'align' => 'right'],
            ['key' => 'spq', 'label' => 'SPQ', 'type' => 'number', 'align' => 'right'],
            ['key' => 'sup_lt', 'label' => 'SUP LT', 'type' => 'number', 'align' => 'right'],
            ['key' => 'issue_po_date', 'label' => 'ISSUE PO From STXI To SUP', 'type' => 'date', 'align' => 'center'],
            [
                'key' => 'stx_stock',
                'label' => 'STX-I STOCK (As of ' . $asOf->format('d M Y') . ')',
                'type' => 'number',
                'align' => 'right',
            ],
            [
                'key' => 'ost_po',
                'label' => 'OST PO (As of ' . $asOf->format('d M Y') . ') To SUP',
                'type' => 'number',
                'align' => 'right',
            ],
            ['key' => 'total_stock', 'label' => 'TOTAL STOCK', 'type' => 'number', 'align' => 'right'],
            ['key' => 'ost_cpo', 'label' => 'OST CPO', 'type' => 'number', 'align' => 'right'],
        ];

        $fcGroup = 'FC ORDER TO STX (MRP RECEIVED ' . $mrpReceived->format('d.m.Y') . ')';
        foreach ($monthKeys as $monthKey) {
            $columns[] = [
                'key' => $this->monthField('fc', $monthKey),
                'label' => $this->monthLabel($monthKey),
                'type' => 'number',
                'align' => 'right',
                'group' => $fcGroup,
                'month' => $monthKey,
                'kind' => 'fc',
                'source' => $fcMonthSources[$monthKey] ?? 'grp',
            ];
        }

        $columns[] = ['key' => 'total_cpo_fc', 'label' => 'TOTAL CPO + FC', 'type' => 'number', 'align' => 'right'];
        $columns[] = ['key' => 'bal_stock', 'label' => 'BAL STOCK', 'type' => 'number', 'align' => 'right'];

        foreach ($poMonthKeys as $monthKey) {
            $columns[] = [
                'key' => $this->monthField('po', $monthKey),
                'label' => $this->monthLabel($monthKey),
                'type' => 'number',
                'align' => 'right',
                'group' => 'PO QTY ETA HHE',
                'month' => $monthKey,
                'kind' => 'po',
                'editable' => true,
            ];
        }

        $columns[] = ['key' => 'total_po', 'label' => 'TOTAL PO', 'type' => 'number', 'align' => 'right'];
        $columns[] = ['key' => 'remark', 'label' => 'REMARK', 'type' => 'text', 'align' => 'left'];

        foreach ($columns as $index => &$column) {
            $column['letter'] = $this->columnLetter($index + 1);
            $column['order'] = $index + 1;
        }
        unset($column);

        return $columns;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $columns
     * @return array<string, mixed>
     */
    private function buildTotals(array $rows, array $columns): array
    {
        $totals = [];
        $remarkCount = 0;

        foreach ($columns as $column) {
            $key = (string) $column['key'];

            if ($key === 'remark') {
                foreach ($rows as $row) {
                    if (($row['remark'] ?? '') !== '') {
                        $remarkCount++;
                    }
                }
                continue;
            }

            if ($column['type'] !== 'number') {
                continue;
            }

            // Master-planning values are not meaningful sums.
            if (in_array($key, ['moq', 'spq', 'sup_lt'], true)) {
                continue;
            }

            $sum = 0.0;
            foreach ($rows as $row) {
                $value = $row[$key] ?? 0;
                if (is_numeric($value)) {
                    $sum += (float) $value;
                }
            }

            $totals[$key] = $this->number($sum);
        }

        $totals['remark_count'] = $remarkCount;

        return $totals;
    }

    private function monthField(string $kind, string $monthKey): string
    {
        return $kind . '_' . str_replace('-', '_', $monthKey);
    }

    private function monthLabel(string $monthKey): string
    {
        return Carbon::createFromFormat('Y-m-d', $monthKey . '-01')->format('M-y');
    }

    private function columnLetter(int $index): string
    {
        $letters = '';

        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $letters = chr(65 + $remainder) . $letters;
            $index = intdiv($index - 1, 26);
        }

        return $letters;
    }

    private function calculatePoQuantity(float $demand, float $moq, float $spq): int|float|null
    {
        if ($demand <= 0) {
            return null;
        }

        if ($moq <= 0 && $spq <= 0) {
            return null;
        }

        if ($moq <= 0) {
            return $this->number(ceil($demand / $spq) * $spq);
        }

        if ($demand <= $moq) {
            return $this->number($moq);
        }

        // Start from MOQ and add SPQ multiples until the quantity covers demand.
        $step = $spq > 0 ? $spq : $moq;

        return $this->number($moq + ceil(($demand - $moq) / $step) * $step);
    }

    private function number(mixed $value): int|float
    {
        if (!is_numeric($value)) {
            return 0;
        }

        $number = (float) $value;

        return floor($number) == $number ? (int) $number : round($number, 4);
    }

    private function nullableNumber(mixed $value): int|float|null
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return $this->number($value);
    }

    private function text(mixed $value): string
    {
        return trim((string) $value);
    }
}
