<?php

namespace App\Http\Controllers\STXI\BIM;

use App\Http\Controllers\API\PORTAL\BaseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Excel;
use Carbon\Carbon;
use PDF;
use GuzzleHttp\Psr7;
use DB;

use App\Models\STXI\BIM\CircularTenMstr;
use App\Models\STXI\BIM\CircularTenModelDet;
use App\Models\STXI\BIM\CircularTenPathHtm;

use App\Imports\STXI\BIM\ImportCircularTen;
use App\Imports\STXI\BIM\ImportTENList;

use App\Jobs\STXI\BIM\SyncCirTentoOldDMS;
use App\Jobs\STXI\BIM\SyncActionCirten;
use Redis;

class CirtenUpdateController extends BaseController
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $data = CircularTenMstr::orderby('created_at', 'desc')->get();

        $hasil = [];
        foreach ($data as $key => $value) {
            $hasil[] = [
                'id' => $value->id,
                'ten_no' => $value->CIRTEN_NO,
                'DMS_DOC_ID' => $value->CIRTEN_DMS_DOC_ID,
                'statusflg' => $value->CIRTEN_STATUSFLG,
                'status' => $value->CIRTEN_STATUS,
                'created_at' => $value->created_at
            ];
        }

        return $this->handleResponse($hasil, 'Data found !');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $hasil = [];

        $requestUsername = $this->normalizeTenUsername($request->input('username'));

        foreach ($request->data as $key => $value) {
            // Prefer the PDF source; fall back to XLSX for older folders.
            $file = $value['path'] . '/' . $value['tenNum'] . '.pdf';
            if (!Storage::disk('la_bim')->exists($file)) {
                $xlsxSource = $value['path'] . '/' . $value['tenNum'] . '.xlsx';
                if (Storage::disk('la_bim')->exists($xlsxSource)) {
                    $file = $xlsxSource;
                }
            }

            $filehtm = $value['path'] . '/' . $value['tenNumEpson'] . '.htm';

            if (!Storage::disk('la_bim')->exists($filehtm)) {
                $filehtm = $value['path'] . '/' . $value['tenNumEpson'] . '.html';
            }

            if (Storage::disk('la_bim')->exists($file) && Storage::disk('la_bim')->exists($filehtm)) {
                // $files = mb_convert_encoding( Storage::disk('la_bim')->get($file), 'UTF-8', 'UTF-8');

                // $submit = SyncActionCirten::dispatch($value['tenNum'], $value['tenNumEpson'], $filehtm, $file)->onQueue('SyncCirTentoOldDMS');

                $importer = new ImportCircularTen(
                    $value['tenNum'],
                    $filehtm,
                    $value['tenNumEpson'],
                    2,
                    $file,
                    $requestUsername
                );

                try {
                    $importer->import($file, 'la_bim');
                } catch (\Throwable $e) {
                    logger()->error("store: source read failed | ten={$value['tenNum']} | " . get_class($e) . ': ' . $e->getMessage());

                    Redis::publish('portalv2', json_encode([
                        'app' => 'cirten',
                        'message' => 'TEN ' . $value['tenNum'] . ' : source read failed (' . $e->getMessage() . ')',
                        'type' => 'red',
                        'status' => 'failed',
                        'data' => [
                            'secTenNo' => $value['tenNum'],
                            'epsTenNo' => $value['tenNumEpson'],
                        ],
                    ]));

                    $hasil[] = [
                        'status' => false,
                        'files' => [],
                        'error' => $e->getMessage(),
                    ];

                    continue;
                }

                // Send To DMS
                if (!empty($importer->data) && isset($importer->data) && isset($importer->data['send_data']) && !empty($importer->data['send_data'])) {
                    SyncCirTentoOldDMS::dispatch($importer->data['send_data'])->onQueue('SyncCirTentoOldDMS');

                    Redis::publish('portalv2', json_encode([
                        'app' => 'cirten',
                        'message' => 'TEN ' . $value['tenNum'] . ' : Upload on progress !',
                        'type' => 'green',
                        'status' => 'start',
                        'data' => [
                            'secTenNo' => $value['tenNum'],
                            'epsTenNo' => $value['tenNumEpson'],
                            'HTMLPath' => $filehtm,
                            'excelPath' => $file
                        ],
                        'cek' => $importer
                    ]));

                    Redis::publish('portalv2', json_encode([
                        'app' => 'cirten',
                        'message' => 'TEN ' . $value['tenNum'] . ' : Upload on progress !',
                        'type' => 'green',
                        'status' => 'start',
                        'data' => [
                            'secTenNo' => $value['tenNum'],
                            'epsTenNo' => $value['tenNumEpson'],
                            'HTMLPath' => $filehtm,
                            'excelPath' => $file
                        ],
                        'cek' => $importer
                    ]));

            } else {
                logger()->warning("resubmitCirten send_data EMPTY, no job dispatched | ten={$id} | data=" . json_encode($importer->data));
                Redis::publish('portalv2', json_encode([
                    'app' => 'cirten',
                        'message' => 'TEN ' . $value['tenNum'] . ' : source data (Excel/PDF) of TEN not found, please check it !',
                        'type' => 'red',
                        'status' => 'failed',
                        'data' => [
                            'secTenNo' => $value['tenNum'],
                            'epsTenNo' => $value['tenNumEpson'],
                            'HTMLPath' => $filehtm,
                            'excelPath' => $file
                        ],
                        'cek' => $importer
                    ]));
                }

                $hasil[] = [
                    'status' => true,
                    'files' => $importer->data['send_data'] ?? []
                ];
            } else {
                Redis::publish('portalv2', json_encode([
                    'app' => 'cirten',
                    'message' => 'TEN ' . $value['tenNum'] . ' : Failed to get source (Excel/PDF) or HTML files !',
                    'type' => 'red',
                    'status' => 'failed',
                    'data' => [
                        'secTenNo' => $value['tenNum'],
                        'epsTenNo' => $value['tenNumEpson'],
                        'HTMLPath' => $filehtm,
                        'excelPath' => $file
                    ]
                ]));

                $hasil[] = [
                    'status' => false,
                    'files' => null
                ];
            }
        }

        return $hasil;
    }

    /**
     * The BIM app gets its username from the URL. Keep an invalid value
     * ("undefined"/"null"/empty) from becoming an AMS sender or a DMS owner.
     */
    private function normalizeTenUsername($username): string
    {
        $username = trim((string) $username);

        if ($username === '' || in_array(strtolower($username), ['undefined', 'null', 'nan'], true)) {
            return env('CIRTEN_DEFAULT_SENDER', 'deny-rachmat@sumitronics.co.jp');
        }

        return $username;
    }

    /**
     * Resolve the real source file for a TEN. Older rows can point to an
     * .xlsx that was replaced by a .pdf, and the share can also be reorganised
     * (e.g. "2026/11/folder" moved to "2026/folder").
     */
    private function resolveCirtenSourcePath(string $tenNo, ?string $storedPath, string $disk = 'la_bim'): ?string
    {
        return $this->resolveCirtenFile($tenNo, $storedPath, ['pdf', 'xlsx'], 'CIRTEN_FILEPATH', $disk, true);
    }

    private function resolveCirtenHtmlPath(string $tenNo, ?string $storedPath, string $disk = 'la_bim'): ?string
    {
        return $this->resolveCirtenFile($tenNo, $storedPath, ['html', 'htm'], 'CIRTEN_HTMFILEPATH', $disk);
    }

    private function resolveCirtenFile(
        string $tenNo,
        ?string $storedPath,
        array $extensions,
        string $column,
        string $disk,
        bool $preferFirstExtension = false
    ): ?string {
        $storage = Storage::disk($disk);
        $extensions = array_map('strtolower', $extensions);
        $preferredExtension = $extensions[0] ?? '';

        if (empty($storedPath)) {
            return null;
        }

        // Prefer the new PDF even when the old XLSX still exists.
        if ($preferFirstExtension && $preferredExtension !== '') {
            $storedBase = preg_replace('/\.[^.]+$/', '', $storedPath);
            $preferred = $storedBase . '.' . $preferredExtension;
            if ($preferred !== $storedPath && $storage->exists($preferred)) {
                return $this->switchCirtenPath($tenNo, $column, $storedPath, $preferred);
            }

            $monthlessStored = preg_replace('#^(\d{4})/\d{1,2}/(.+)$#', '$1/$2', $storedPath);
            if ($monthlessStored !== $storedPath) {
                $monthlessPreferred = preg_replace('/\.[^.]+$/', '', $monthlessStored) . '.' . $preferredExtension;
                if ($storage->exists($monthlessPreferred)) {
                    return $this->switchCirtenPath($tenNo, $column, $storedPath, $monthlessPreferred);
                }
            }
        }

        if ($storage->exists($storedPath)) {
            return $storedPath;
        }

        $base = preg_replace('/\.[^.]+$/', '', $storedPath);
        $folder = pathinfo($storedPath, PATHINFO_DIRNAME);
        $folderName = basename($folder);
        $inner = strtolower($tenNo);
        $outer = strtolower(explode(' ', $folderName)[0] ?? '');

        $candidates = [];
        foreach ($extensions as $extension) {
            $candidates[] = $base . '.' . $extension;
        }

        // Same folder, different extension.
        foreach ($candidates as $candidate) {
            if ($candidate !== $storedPath && $storage->exists($candidate)) {
                return $this->switchCirtenPath($tenNo, $column, $storedPath, $candidate);
            }
        }

        // The month folder may have been removed: 2026/11/folder -> 2026/folder.
        $monthless = preg_replace('#^(\d{4})/\d{1,2}/(.+)$#', '$1/$2', $storedPath);
        if ($monthless !== $storedPath) {
            if ($storage->exists($monthless)) {
                return $this->switchCirtenPath($tenNo, $column, $storedPath, $monthless);
            }

            $monthlessBase = preg_replace('/\.[^.]+$/', '', $monthless);
            foreach ($extensions as $extension) {
                $candidate = $monthlessBase . '.' . $extension;
                if ($storage->exists($candidate)) {
                    return $this->switchCirtenPath($tenNo, $column, $storedPath, $candidate);
                }
            }
        }

        // Search under the year for a folder named after the inner/outer TEN.
        $year = substr($storedPath, 0, 4);
        try {
            $yearDirs = $storage->directories($year);
        } catch (\Throwable $e) {
            $yearDirs = [];
        }

        $folderMatches = array_values(array_filter($yearDirs, function ($dir) use ($inner, $outer) {
            $name = strtolower(basename($dir));

            return ($inner !== '' && str_contains($name, $inner))
                || ($outer !== '' && str_contains($name, $outer));
        }));

        foreach ($folderMatches as $dir) {
            foreach ($extensions as $extension) {
                $candidate = $dir . '/' . basename($base) . '.' . $extension;
                if ($storage->exists($candidate)) {
                    return $this->switchCirtenPath($tenNo, $column, $storedPath, $candidate);
                }
            }

            try {
                $files = $storage->files($dir);
            } catch (\Throwable $e) {
                $files = [];
            }

            foreach ($files as $file) {
                $fileExt = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (!in_array($fileExt, $extensions, true)) {
                    continue;
                }

                $fileBase = strtolower(pathinfo($file, PATHINFO_FILENAME));
                if (($inner !== '' && str_contains($fileBase, $inner))
                    || ($outer !== '' && str_contains($fileBase, $outer))) {
                    return $this->switchCirtenPath($tenNo, $column, $storedPath, $file);
                }
            }
        }

        logger()->warning('Cirten file not resolved', [
            'ten' => $tenNo,
            'column' => $column,
            'stored' => $storedPath,
            'root' => config("filesystems.disks.{$disk}.root"),
            'folder' => $folder,
            'monthless' => $monthless,
            'year_dirs' => $yearDirs,
            'folder_matches' => $folderMatches,
        ]);

        return null;
    }

    private function switchCirtenPath(string $tenNo, string $column, string $from, string $to): string
    {
        CircularTenMstr::where('CIRTEN_NO', $tenNo)->update([
            $column => $to,
        ]);

        logger()->info('Cirten path switched', [
            'ten' => $tenNo,
            'column' => $column,
            'from' => $from,
            'to' => $to,
        ]);

        return $to;
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        return 'show';
    }

    /**
     * Show the form for editing the specified resource.
     * For Resubmit Data
     */
    public function resubmitCirten(string $id, string $username = '')
    {
        $username = $this->normalizeTenUsername($username);

        $cirtenMstr = CircularTenMstr::where('CIRTEN_NO', $id)->first();

        if (!empty($cirtenMstr)) {
            // $submit = SyncActionCirten::dispatch($id, $cirtenMstr->CIRTEN_TENIEI, $cirtenMstr->CIRTEN_HTMFILEPATH, $cirtenMstr->CIRTEN_FILEPATH)->onQueue('SyncCirTentoOldDMS');

            $sourcePath = $this->resolveCirtenSourcePath($id, $cirtenMstr->CIRTEN_FILEPATH);
            $htmlPath = $this->resolveCirtenHtmlPath($id, $cirtenMstr->CIRTEN_HTMFILEPATH)
                ?: $cirtenMstr->CIRTEN_HTMFILEPATH;

            if (empty($sourcePath)) {
                $storedPath = $cirtenMstr->CIRTEN_FILEPATH;
                $pdfCandidate = $storedPath ? preg_replace('/\.xlsx$/i', '.pdf', $storedPath) : null;

                $message = 'Missing: source file ' . ($storedPath ?: '(CIRTEN_FILEPATH empty)');
                if ($pdfCandidate && $pdfCandidate !== $storedPath) {
                    $message .= ' (PDF fallback ' . $pdfCandidate . ' not found)';
                }
                $message = mb_substr($message, 0, 255);

                CircularTenMstr::where('CIRTEN_NO', $id)->update([
                    'CIRTEN_STATUS' => $message,
                    'CIRTEN_STATUSFLG' => 1,
                ]);

                Redis::publish('portalv2', json_encode([
                    'app' => 'cirten',
                    'message' => 'TEN ' . $id . ' : ' . $message,
                    'type' => 'red',
                    'status' => 'failed',
                    'data' => [
                        'secTenNo' => $id,
                        'epsTenNo' => $cirtenMstr->CIRTEN_TENIEI,
                    ],
                ]));

                return $this->handleError('Re-sync TEN ' . $id . ' Failed: ' . $message, [
                    'path' => $sourcePath,
                ]);
            }

            $importer = new ImportCircularTen(
                $id,
                $htmlPath,
                $cirtenMstr->CIRTEN_TENIEI,
                2,
                $sourcePath,
                $username
            );

            try {
                $importer->import($sourcePath, 'la_bim');
            } catch (\Throwable $e) {
                logger()->error("resubmitCirten source read failed | ten={$id} | " . get_class($e) . ': ' . $e->getMessage());

                Redis::publish('portalv2', json_encode([
                    'app' => 'cirten',
                    'message' => 'TEN ' . $id . ' : source read failed (' . $e->getMessage() . ')',
                    'type' => 'red',
                    'status' => 'failed',
                    'data' => [
                        'secTenNo' => $id,
                        'epsTenNo' => $cirtenMstr->CIRTEN_TENIEI,
                    ],
                ]));

                return $this->handleError('Re-sync TEN ' . $id . ' Failed', [
                    'path' => $sourcePath,
                    'error' => $e->getMessage(),
                ]);
            }

            // return $this->handleError('Re-sync TEN ' . $id . ' Failed', $importer);
            // return $importer->data;
            if (!empty($importer->data) && isset($importer->data) && isset($importer->data['send_data']) && !empty($importer->data['send_data'])) {
                logger()->info("resubmitCirten dispatching SyncCirTentoOldDMS | ten={$id} | send_data=" . json_encode($importer->data['send_data']));
                SyncCirTentoOldDMS::dispatch($importer->data['send_data'])->onQueue('SyncCirTentoOldDMS');

                Redis::publish('portalv2', json_encode([
                    'app' => 'cirten',
                    'message' => 'TEN ' . $id . ' : Upload on progress !',
                    'type' => 'green',
                    'status' => 'start',
                    'data' => [
                        'secTenNo' => $id,
                        'epsTenNo' => $cirtenMstr->CIRTEN_TENIEI,
                        'HTMLPath' => $htmlPath,
                        'excelPath' => $cirtenMstr->CIRTEN_FILEPATH
                    ],
                    'cek' => $importer
                ]));

                return $this->handleResponse($importer->data, 'Re-sync TEN ' . $id . ' On progress');
            } else {
                Redis::publish('portalv2', json_encode([
                    'app' => 'cirten',
                    'message' => 'TEN ' . $id . ' : source data (Excel/PDF) of TEN not found, please check it !',
                    'type' => 'red',
                    'status' => 'failed',
                    'data' => [
                        'secTenNo' => $id,
                        'epsTenNo' => $cirtenMstr->CIRTEN_TENIEI,
                        'HTMLPath' => $htmlPath,
                        'excelPath' => $cirtenMstr->CIRTEN_FILEPATH
                    ],
                    'cek' => json_encode($importer)
                ]));

                return $this->handleError('Re-sync TEN ' . $id . ' Failed', json_encode($importer));
            }
        } else {
            return $this->handleError('TEN ' . $id . ' not found !!!', []);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function showByDateTen($date)
    {
        $getYear = date('Y', strtotime($date));
        $getMonth = date('m', strtotime($date));

        // Support both YYYY/MM/<folder> and YYYY/<folder> share layouts.
        try {
            $monthDirs = Storage::disk('la_bim')->directories($getYear . '/' . $getMonth);
        } catch (\Throwable $e) {
            $monthDirs = [];
        }

        try {
            $yearDirs = Storage::disk('la_bim')->directories($getYear);
        } catch (\Throwable $e) {
            $yearDirs = [];
        }

        $listData = array_values(array_unique(array_merge($monthDirs, $yearDirs)));

        $hasil = [];
        foreach ($listData as $key => $value) {
            preg_match('#\((.*?)\)#', $value, $tenNum);

            $getListFolderName = explode('/', $value);
            $getFolderName = $getListFolderName[count($getListFolderName) - 1];

            if (isset($tenNum[1])) {
                $cekData = CircularTenMstr::where(function ($query) use ($tenNum, $getFolderName) {
                        $query->where('CIRTEN_NO', $tenNum[1])
                            ->orWhere('CIRTEN_NO', explode(' ', $getFolderName)[0]);
                    })
                    ->whereNotNull('CIRTEN_DMS_DOC_ID')
                    ->first();

                if (empty($cekData)) {
                    $hasil[] = [
                        'foldername' => $getFolderName,
                        'tenNum' => $tenNum[1],
                        'tenNumEpson' => explode(' ', $getFolderName)[0],
                        'path' => $value,
                    ];
                }
            }
        }

        return $hasil;
    }

    public function syncTenList($year)
    {
        $fileName = 'TECHNICAL NOTICE LIST - PRINTER IEI.xlsx';
        $disk = 'la_bim_ten_list';
        $root = config("filesystems.disks.{$disk}.root");

        // PhpSpreadsheet loads the whole workbook into memory while parsing, so
        // the limit must be raised BEFORE Excel::import (raising it inside the
        // row callback is far too late -> "Allowed memory size exhausted").
        $previousLimit = ini_get('memory_limit');
        @ini_set('memory_limit', env('TEN_LIST_MEMORY_LIMIT', '1024M'));

        try {
            if (!Storage::disk($disk)->exists($fileName)) {
                logger()->error('syncTenList: source Excel not found', [
                    'disk' => $disk,
                    'root' => $root,
                    'file' => $fileName,
                ]);

                return $this->handleError('TEN list Excel not found', [
                    'disk' => $disk,
                    'root' => $root,
                    'file' => $fileName,
                    'hint' => 'Check that the drive/UNC path is mapped for the web service account and the file name still matches.',
                ]);
            }

            try {
                // Only the second sheet holds the data.
                Excel::import(new ImportTENList($year, 1), $fileName, $disk);
            } catch (\Maatwebsite\Excel\Exceptions\SheetNotFoundException $e) {
                logger()->warning('syncTenList: sheet index 1 not found, falling back to sheet 0', [
                    'file' => $fileName,
                ]);

                Excel::import(new ImportTENList($year, 0), $fileName, $disk);
            }

            logger()->info('syncTenList done', [
                'year' => $year,
                'memory_limit' => ini_get('memory_limit'),
                'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            ]);

            return 'Sync !!';
        } catch (\Throwable $e) {
            logger()->error('syncTenList failed', [
                'year' => $year,
                'disk' => $disk,
                'root' => $root,
                'file' => $fileName,
                'error' => get_class($e) . ': ' . $e->getMessage(),
                'line' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Sync TEN list failed: ' . $e->getMessage(),
            ], 500);
        } finally {
            if ($previousLimit !== false && $previousLimit !== '') {
                @ini_set('memory_limit', $previousLimit);
            }
        }
    }

    public function generateDocument($ten, $username = '')
    {
        $getData = CircularTenMstr::where('CIRTEN_NO', $ten)
            ->whereNotNull('CIRTEN_HTMFILEPATH')
            ->whereNotNull('CIRTEN_FILEPATH')
            ->whereNotNull('CIRTEN_TENIEI')
            ->first();

        if (!empty($getData)) {
            $sourcePath = $this->resolveCirtenSourcePath($ten, $getData->CIRTEN_FILEPATH);
            $htmlPath = $this->resolveCirtenHtmlPath($ten, $getData->CIRTEN_HTMFILEPATH)
                ?: $getData->CIRTEN_HTMFILEPATH;

            if (empty($sourcePath)) {
                return $this->handleError('Source file not found for TEN ' . $ten, [
                    'path' => $getData->CIRTEN_FILEPATH,
                ]);
            }

            $importer = new ImportCircularTen(
                $ten,
                $htmlPath,
                $getData->CIRTEN_TENIEI,
                3,
                $sourcePath,
                $username
            );

            $importer->import($sourcePath, 'la_bim');

            $pdf = Pdf::loadView('STXI/BIM/circularTenLayout', $importer->dataForPDF);

            return $pdf->download($ten . '.pdf');
        } else {
            return $this->handleError('Data not found !', []);
        }
    }

    public function cekViewPrint($ten)
    {
        $getData = CircularTenMstr::where('CIRTEN_NO', $ten)
            ->whereNotNull('CIRTEN_HTMFILEPATH')
            ->whereNotNull('CIRTEN_FILEPATH')
            ->whereNotNull('CIRTEN_TENIEI')
            ->first();

        if (!empty($getData)) {
            $sourcePath = $this->resolveCirtenSourcePath($ten, $getData->CIRTEN_FILEPATH);
            $htmlPath = $this->resolveCirtenHtmlPath($ten, $getData->CIRTEN_HTMFILEPATH)
                ?: $getData->CIRTEN_HTMFILEPATH;

            if (empty($sourcePath)) {
                return $this->handleError('Source file not found for TEN ' . $ten, [
                    'path' => $getData->CIRTEN_FILEPATH,
                ]);
            }

            $importer = new ImportCircularTen($ten, $htmlPath, $getData->CIRTEN_TENIEI, 3, $sourcePath);

            $importer->import($sourcePath, 'la_bim');

            return View('STXI/BIM/circularTenLayout', $importer->dataForPDF);
        } else {
            return $this->handleError('Data not found !', []);
        }
    }

    public function cekFilePDF($ten)
    {
        $url = 'http://192.168.100.32/storage/circular_ten/' . $ten . '/' . $ten . '.pdf';

        return Psr7\Utils::tryFopen($url, 'r');
    }

    public function viewListItemDesc($ten)
    {
        $data = CircularTenMstr::select(
            DB::raw('CIM_ITMCD as MDLCD'),
            DB::raw('MITM_ITMD1 as [DESC]'),
            DB::raw('MITM_ITMD2'),
            DB::raw('MITM_STKUOM'),
            DB::raw('MITM_SPTNO as PARTNO'),
            'MITM_ITMTY',
            'MITM_SUPCD'
        )
            ->where('CIRTEN_NO', base64_decode($ten))
            ->join('CIRTEN_ITM_DET', 'CIRTEN_ITM_DET.CM_ID', 'CIRTEN_MSTR.id')
            ->join('MGSVR.VMI_SME.dbo.MITM_TBL', 'MITM_ITMCD', 'CIM_ITMCD')
            ->orderby('CIRTEN_MSTR.created_at', 'desc')
            ->get();


        return $data;
    }

    public function deleteSelectedModel($id, $model) {
        $deleted = CircularTenModelDet::where('CM_ID', $id)->where('CIM_ITMCD', $model)->delete();

        return $this->handleResponse($deleted, 'Model has been deleted !!');
    }
}
