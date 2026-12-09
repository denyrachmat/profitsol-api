<?php

namespace App\Imports\STXI\BIM;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\RegistersEventListeners;
use Maatwebsite\Excel\Events\AfterImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Barryvdh\Snappy\Facades\SnappyPdf as PDF;
use Excel;

use Redis;

use App\Imports\STXI\BIM\ImportTENList;
use App\Models\STXI\BIM\CircularTenList;
use App\Models\STXI\BIM\CircularTenMstr;
use App\Models\STXI\BIM\CircularTenModelDet;

class ImportCircularTen implements ToModel, WithEvents
{
    use RegistersEventListeners;

    public $data, $pdf, $dataForPDF, $tenNo, $tenEpsonNo, $options, $filepathExcel, $username,
        $emptyModelRows, $listCopiedFiles, $nowRows, $statusGetData, $getColsForStart,
        $getRowsForModel, $htmlEpson, $tableBuild, $contentArray;
    /**
     * @param Collection $collection
     */
    public function __construct($tenNo, $htmlEpson, $tenEpsonNo, $options = 0, $filepathExcel = '', $username = '', $year = '', $month = '')
    {
        $this->nowRows = -1;
        $this->statusGetData = '';
        $this->getColsForStart = 0;
        $this->getRowsForModel = 0;
        $this->emptyModelRows = 0;
        $this->data = [
            'model' => [],
            'content' => '',
            'send_data' => []
        ];
        $this->tenNo = $tenNo;
        $this->tenEpsonNo = $tenEpsonNo;
        $this->htmlEpson = $htmlEpson;
        $this->tableBuild = "<table><tbody>";
        $this->contentArray = [];
        $this->options = $options;
        $this->filepathExcel = $filepathExcel;
        $this->username = $username;
        $this->listCopiedFiles = null;
    }

    public function model(array $row)
    {
        // $cekKosong = array_filter($row, function ($f) {
        //     if (!empty($f)) {
        //         return $f;
        //     }
        // });

        // if (count($cekKosong) > 0) {
        // }


        $this->nowRows = $this->nowRows + 1;

        foreach ($row as $key => $value) {
            if (!empty($value)) {
                // $this->titleData = $value;

                if (str_contains(strtolower($value), 'applicable')) {
                    $this->statusGetData = 'getModel';
                    $this->getColsForStart = $key;
                    $this->getRowsForModel = $this->nowRows + 2;
                }

                if (str_contains(strtolower($value), 'contents')) {
                    $this->statusGetData = 'getContent';
                    $this->getColsForStart = $key;
                    $this->getRowsForModel = $this->nowRows + 1;
                }

                if (str_contains(strtolower($value), 'revised')) {
                    $this->statusGetData = 'getRevised';
                    $this->getColsForStart = $key;
                    $this->getRowsForModel = $this->nowRows + 1;
                }
            }
        }

        // For get List model & Subcon Code
        if ($this->nowRows >= $this->getRowsForModel && $this->statusGetData == 'getModel') {
            if (!empty($row[$this->getColsForStart])) {
                $this->emptyModelRows = 0;

                foreach ($row as $keyModel => $valueModel) {
                    $valueModel = trim((string) $valueModel);

                    if ($valueModel === '') {
                        continue;
                    }

                    // Item codes always contain at least 6 digits; this skips
                    // spec/model-name cells that would otherwise query the item
                    // master with meaningless patterns.
                    if (!preg_match('/\d{6,}/', $valueModel)) {
                        continue;
                    }

                    $implodeItem = $this->normalizeItemCode($valueModel);
                    $cekItem = preg_replace('/\s+/', '', $valueModel);
                    if (str_contains($cekItem, '-')) {
                        $cekItem = explode('-', $cekItem)[0];
                    }

                    $cekItemExists = array_filter($this->data['model'], function ($f) use ($cekItem, $implodeItem) {
                        return $f == $cekItem || str_contains(strtolower($implodeItem), strtolower((string) $f));
                    });

                    if (count($cekItemExists) === 0) {
                        $getDataItem = $this->getItemMaster($implodeItem, $cekItem);

                        if (strlen($valueModel) > 4 && count($getDataItem) > 0) {
                            $this->data['ten'] = $this->tenNo;
                            $this->data['model_cek'][$getDataItem['model']] = $getDataItem['model'];
                            $this->data['valmodel'][] = $getDataItem['valmodel'];

                            $listSub = array_values($getDataItem['listSub'] ?? []);
                            if (!empty($listSub)) {
                                // Accumulate across rows; do not let a later item
                                // with no supplier wipe out an earlier match.
                                $this->data['model'] = array_values(array_unique(array_merge(
                                    (array) ($this->data['model'] ?? []),
                                    $listSub
                                )));
                            } else {
                                $this->data['unmapped_items'][] = $getDataItem['model'];
                                $this->data['unmapped_items'] = array_values(array_unique($this->data['unmapped_items']));
                            }
                        } elseif (preg_match('/^\d{6,}(?:\s*-\s*(?:\d{1,3}|\*\*))?(?:\s*->\s*\d{1,3})?$/', $valueModel)) {
                            // Keep the raw code so the status can tell the user
                            // exactly which item could not be matched.
                            $this->data['unmatched_items'][] = $valueModel;
                            $this->data['unmatched_items'] = array_values(array_unique($this->data['unmatched_items']));
                        }
                    }
                }
            } else {
                // Some TEN layouts put an empty row between the header and the
                // first data row, so only stop after a short gap.
                $this->emptyModelRows++;
                if ($this->emptyModelRows >= 3) {
                    $this->statusGetData = '';
                }
            }
        }

        // For get Content
        $this->data['checkRow'][] = [$this->nowRows, $this->getRowsForModel, $this->statusGetData];
        if ($this->nowRows >= $this->getRowsForModel && $this->statusGetData == 'getContent') {
            $hasilCekKosong = [];
            foreach ($row as $keyCekKosongModel => $valueKosongModel) {
                if (!empty(trim($valueKosongModel))) {
                    $hasilCekKosong[] = $valueKosongModel;
                }
            }
            $this->data['contentCek'][] = $hasilCekKosong;
            $this->data['contentCek2'][] = $this->contentArray;

            if (count($hasilCekKosong) > 0) {
                $this->contentArray[] = $hasilCekKosong;
            }

            $this->data['cekContentJuga'][] = [count($hasilCekKosong), $hasilCekKosong, count($this->contentArray)];

            if (count($hasilCekKosong) === 0 && count($this->contentArray) > 0) {

                foreach ($this->contentArray as $keyRow => $valueRow) {
                    $this->tableBuild .= "<tr>";

                    foreach ($valueRow as $keyCol => $valueCol) {
                        $this->tableBuild .= "<td style='padding: 5px'>" . $valueCol . "</td>";
                    }

                    $this->tableBuild .= "</tr>";
                }

                $this->tableBuild .= "</tbody></table>";

                $this->data['content'] = $this->tableBuild;
                $this->statusGetData = '';
            }
        }

        if ($this->nowRows >= $this->getRowsForModel && $this->statusGetData == 'getRevised') {
            foreach ($this->contentArray as $keyRow => $valueRow) {
                $this->tableBuild .= "<tr>";

                foreach ($valueRow as $keyCol => $valueCol) {
                    $this->tableBuild .= "<td style='padding: 5px'>" . $valueCol . "</td>";
                }

                $this->tableBuild .= "</tr>";
            }
            $this->tableBuild .= "</tbody></table>";

            $this->data['content'] = $this->tableBuild;
            $this->statusGetData = '';
        }

        // For Exec Content
        $filenya = '';
        try {
            $filenya = Storage::disk('la_bim')->get($this->htmlEpson);
        } catch (\Throwable $e) {
            logger()->warning('ImportCircularTen: HTML source not readable', [
                'ten' => $this->tenNo,
                'path' => $this->htmlEpson,
                'error' => $e->getMessage(),
            ]);
        }

        if ($filenya !== false && !mb_check_encoding($filenya, 'UTF-8')) {
            $detected = mb_detect_encoding($filenya, ['UTF-8', 'SJIS', 'CP932', 'EUC-JP', 'ISO-8859-1', 'Windows-1252'], true);
            $converted = @mb_convert_encoding($filenya, 'UTF-8', $detected ?: 'SJIS');
            if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
                $filenya = $converted;
            }
        }

        $crawler = new Crawler((string) $filenya);

        $listItem = $crawler->filterXPath('//*[@style="word-wrap: break-word;"]')->extract(['_text']);

        logger(json_encode($listItem));
        $this->data['exec'] = empty($listItem[5]) ? $listItem[3] : $listItem[5];
        $this->data['reason'] = empty($listItem[24]) ? (empty($listItem[25]) ? $listItem[26] : $listItem[25]) : $listItem[24];
        $this->data['cekhtml'] = $listItem;

        $listSubject = $crawler->filterXPath('//*[@class="comment-box"]')->extract(['_text']);
        // $this->data['subject'] = $listSubject[1];
        $cekTen = CircularTenList::where('CTT_SECTENNO', $this->tenNo)->first();

        $this->data['cekaja'] = $cekTen;

        $this->data['mail_date'] = $cekTen->CTT_EMLDT ?? null;
        $this->data['subject'] = $cekTen->CTT_SUBJECT ?? null;

        // Copy the source folder only once per import. This used to run on
        // every row and made large TEN folders extremely slow (and it could
        // block on a file that was still open).
        if ($this->listCopiedFiles === null) {
            $this->listCopiedFiles = $this->copySourceFiles();
        }
        $listCopiedFiles = $this->listCopiedFiles;

        // Copy to local storage laravel


        $datas = [];

        // For store new cirten
        if ($this->options === 1) {
            $datas = [
                'ten' => $this->tenNo,
                'ten_epson' => $this->tenEpsonNo,
                'mail_date' => $this->data['mail_date'],
                'subject' => $this->data['subject'],
                'model' => $this->data['model'],
                'content' => $this->data['content'],
                'list_files' => $listCopiedFiles,
                'exec_sch' => $this->data['exec'],
                'reason' => $this->data['reason'],
                'username' => $this->username
            ];
            $this->pdf = $this->generateDocument($this->data['mail_date'], $datas, true);
        }

        // For Update cirten
        if ($this->options === 2) {
            // Save to Cirten Master Table
            $storedTen = CircularTenMstr::updateOrCreate([
                'CIRTEN_NO' => $this->tenNo
            ], [
                'CIRTEN_NO' => $this->tenNo,
                'CIRTEN_MAILDT' => $this->data['mail_date'],
                'CIRTEN_TENIEI' => $this->tenEpsonNo,
                'CIRTEN_FILEPATH' => $this->filepathExcel,
                'CIRTEN_HTMFILEPATH' => $this->htmlEpson,
            ]);

            $getListItemFromTenList = CircularTenList::where('CTT_SECTENNO', $this->tenNo)->first();

            if (!empty($getListItemFromTenList->models) && count($getListItemFromTenList->models) > 0) {
                foreach ($getListItemFromTenList->models as $keyMdl => $valueMdl) {
                    // The TEN list often stores the short new model ("46310"),
                    // while the item master uses the full code ("213463100").
                    $resolvedItem = $this->resolveFullItemCode($valueMdl->CTID_ITEMCDNEW);

                    CircularTenModelDet::updateOrCreate([
                        'CM_ID' => $storedTen->id,
                        'CIM_ITMCD' => $resolvedItem,
                    ], [
                        'CM_ID' => $storedTen->id,
                        'CIM_ITMCD' => $resolvedItem,
                    ]);
                }
            }

            // Cek model kalo kosong ambil dari database
            $cekTenSudahInput = CircularTenMstr::where('CIRTEN_NO', $this->tenNo)->first();
            if (count(value: $this->data['model']) === 0) {
                $cekModel = CircularTenModelDet::where('CM_ID', $cekTenSudahInput->id)->get();

                $hasilSupp = [];
                foreach ($cekModel->pluck('CIM_ITMCD') as $key => $value) {
                    $cekSupp = $this->getItemMaster($value, '');
                    if (count($cekSupp) > 0 && count($cekSupp['listSub']) > 0) {
                        $datanya = array_merge($hasilSupp, array_values($cekSupp['listSub']));
                        // logger(json_encode($cekSupp));
                        $hasilData = $datanya[0];

                        $hasilSupp[count($cekSupp) > 0 ? $hasilData : ''] = count($cekSupp) > 0
                            ? $hasilData
                            : '';
                    }
                }

                if (count($hasilSupp) > 0) {
                    $this->data['model_cek'] = $cekModel->pluck('CIM_ITMCD');
                    $this->data['model'] = array_values($hasilSupp);
                }
            }

            $status = '';
            if (count($this->data['model']) === 0) {
                $status .= 'Missing: model list (Applicable section)';

                if (empty($this->data['content'])) {
                    $status .= '<br>Missing: content table (Contents section)';
                }

                $storedTen = CircularTenMstr::updateOrCreate([
                    'CIRTEN_NO' => $this->tenNo
                ], [
                    'CIRTEN_NO' => $this->tenNo,
                    'CIRTEN_MAILDT' => $this->data['mail_date'],
                    'CIRTEN_STATUS' => $status,
                    'CIRTEN_STATUSFLG' => 1
                ]);
            } elseif (empty($this->data['content'])) {
                $status .= 'Missing: content table (Contents section)';

                $storedTen = CircularTenMstr::updateOrCreate([
                    'CIRTEN_NO' => $this->tenNo
                ], [
                    'CIRTEN_NO' => $this->tenNo,
                    'CIRTEN_MAILDT' => $this->data['mail_date'],
                    'CIRTEN_STATUS' => $status,
                    'CIRTEN_STATUSFLG' => 1
                ]);
            } else {
                $status = '';

                $storedTen = CircularTenMstr::updateOrCreate([
                    'CIRTEN_NO' => $this->tenNo
                ], [
                    'CIRTEN_NO' => $this->tenNo,
                    'CIRTEN_MAILDT' => $this->data['mail_date'],
                    'CIRTEN_STATUS' => $status,
                    'CIRTEN_STATUSFLG' => 1
                ]);

                $datas = [
                    'ten' => $this->tenEpsonNo,
                    'mail_date' => $this->data['mail_date'],
                    'subject' => $this->data['subject'],
                    'model' => $this->data['model'],
                    'content' => $this->data['content'],
                    'list_files' => $listCopiedFiles,
                    'exec_sch' => $this->data['exec'],
                    'reason' => $this->data['reason'],
                    'username' => $this->username,
                ];

                $getListItemFromTenList = CircularTenList::where('CTT_SECTENNO', $this->tenNo)->first();

                if (!empty($getListItemFromTenList->models) && count($getListItemFromTenList->models) > 0) {
                    foreach ($getListItemFromTenList->models as $keyMdl => $valueMdl) {
                        $resolvedItem = $this->resolveFullItemCode($valueMdl->CTID_ITEMCDNEW);

                        CircularTenModelDet::updateOrCreate([
                            'CM_ID' => $storedTen->id,
                            'CIM_ITMCD' => $resolvedItem,
                        ], [
                            'CM_ID' => $storedTen->id,
                            'CIM_ITMCD' => $resolvedItem,
                        ]);
                    }
                } else {
                    foreach ($this->data['model_cek'] as $keyMdl => $valueMdl) {
                        CircularTenModelDet::updateOrCreate([
                            'CM_ID' => $storedTen->id,
                            'CIM_ITMCD' => $valueMdl,
                        ], [
                            'CM_ID' => $storedTen->id,
                            'CIM_ITMCD' => $valueMdl,
                        ]);
                    }
                }

                $this->data['send_data'] = $datas;
            }

            // The cover PDF is generated on demand (DMS/print), not while
            // importing every row. Generating it here is expensive and can
            // fail the whole import before the final status is written.
        }

        // For reprint
        if ($this->options === 3) {
            $datas = [
                'ten' => $this->tenNo,
                'ten_epson' => $this->tenEpsonNo,
                'mail_date' => $this->data['mail_date'],
                'subject' => $this->data['subject'],
                'model' => $this->data['model'],
                'content' => $this->data['content'],
                'list_files' => $listCopiedFiles,
                'exec_sch' => $this->data['exec'],
                'reason' => $this->data['reason'],
                'username' => $this->username
            ];

            $this->dataForPDF = $datas;
        }
    }

    /**
     * Copy the source folder (HTML, XLSX/PDF, attachments) to local storage
     * once per import. Returns the file names used by the cover PDF.
     */
    private function copySourceFiles(): array
    {
        $directoryPath = pathinfo($this->htmlEpson, PATHINFO_DIRNAME);
        $filesData = Storage::disk('la_bim')->files($directoryPath);

        $listCopiedFiles = [];
        foreach ($filesData as $file) {
            try {
                Storage::writeStream(
                    'public/circular_ten/' . $this->tenEpsonNo . '/' . basename($file),
                    Storage::disk('la_bim')->readStream($file)
                );
                $listCopiedFiles[] = basename($file);
            } catch (\Throwable $e) {
                logger()->warning('ImportCircularTen: failed to copy source file', [
                    'ten' => $this->tenNo,
                    'file' => $file,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $listCopiedFiles;
    }

    /**
     * Normalize item codes coming from the Excel/PDF source.
     *
     * "2233110-03"    -> "223311003"
     * "2214362 -01"   -> "221436201"
     * "2242452-**"    -> "2242452"
     * "2247019-00->01" -> "224701900"
     */
    private function normalizeItemCode(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/\s+/', '', $value);
        $value = explode('->', $value)[0];
        $value = preg_replace('/-\*\*$/', '', $value);

        return str_replace('-', '', $value);
    }

    /**
     * Finalize the row status once the whole file has been read.
     *
     * Previously the status was written on every row, so an early row could
     * leave a stale "not found" message even when later rows supplied the
     * data. This also makes the message say exactly what is missing.
     */
    public function afterImport(AfterImport $event): void
    {
        $this->finalizeStatus();
    }

    /**
     * Import an XLSX or PDF source. Controllers should use this instead of
     * Excel::import() so a PDF CIRTEN_FILEPATH also works.
     */
    public function import(string $path, string $disk = 'la_bim'): void
    {
        try {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf') {
                $this->importFromPdf($path, $disk);

                return;
            }

            Excel::import($this, $path, $disk);
        } catch (\Throwable $e) {
            $this->data['source_error'] = $e->getMessage();
            $this->finalizeStatus();

            throw $e;
        }
    }

    public function importFromPdf(string $path, string $disk = 'la_bim'): void
    {
        $absolute = Storage::disk($disk)->path($path);
        $temporary = null;

        // pdftotext may not be able to read a UNC/network path directly, so
        // copy the PDF to a local temp file when needed.
        if (!is_readable($absolute)) {
            $temporary = tempnam(sys_get_temp_dir(), 'cirten_pdf_');
            if ($temporary === false || file_put_contents($temporary, Storage::disk($disk)->get($path)) === false) {
                throw new \RuntimeException('Unable to read PDF source: ' . $path);
            }
            $absolute = $temporary;
        }

        try {
            $rows = (new CircularTenPdfReader())->rowsFromFile($absolute);
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }

        foreach ($rows as $row) {
            $this->model($row);
        }

        $this->finalizeStatus();
    }

    public function finalizeStatus(): void
    {
        if ($this->options !== 2) {
            return;
        }

        $issues = $this->collectStatusIssues();
        $status = implode('<br>', $issues);

        // CIRTEN_STATUS is nvarchar(255); keep a long issue list from failing
        // the update (the full list is written to the log).
        if (mb_strlen($status) > 255) {
            $status = mb_substr($status, 0, 252) . '...';
        }

        CircularTenMstr::updateOrCreate([
            'CIRTEN_NO' => $this->tenNo,
        ], [
            'CIRTEN_NO' => $this->tenNo,
            'CIRTEN_MAILDT' => $this->data['mail_date'] ?? null,
            'CIRTEN_STATUS' => $status,
            'CIRTEN_STATUSFLG' => 1,
        ]);
    }

    private function collectStatusIssues(): array
    {
        $issues = [];

        if (!empty($this->data['source_error'])) {
            $issues[] = 'Source read error: ' . $this->data['source_error'];
        }

        if (empty($this->data['model'])) {
            $issues[] = 'Missing: model list (Applicable section)';
        }

        if (empty($this->data['content'])) {
            $issues[] = 'Missing: content table (Contents section)';
        }

        if (empty($this->data['subject'])) {
            $issues[] = 'Missing: subject (TEN list)';
        }

        if (empty($this->data['mail_date'])) {
            $issues[] = 'Missing: email date (TEN list)';
        }

        if (empty($this->data['exec'])) {
            $issues[] = 'Missing: execution schedule (HTML)';
        }

        if (empty($this->data['reason'])) {
            $issues[] = 'Missing: reason (HTML)';
        }

        $unmapped = array_values(array_unique(array_filter((array) ($this->data['unmapped_items'] ?? []))));
        if (!empty($unmapped)) {
            logger()->warning('ImportCircularTen: item code(s) without supplier mapping', [
                'ten' => $this->tenNo,
                'items' => $unmapped,
            ]);

            $preview = array_slice($unmapped, 0, 5);
            $more = count($unmapped) > 5 ? ' (+' . (count($unmapped) - 5) . ' more)' : '';
            $issues[] = 'Warning: item code has no supplier mapping: ' . implode(', ', $preview) . $more;
        }

        $unmatched = array_values(array_unique(array_filter((array) ($this->data['unmatched_items'] ?? []))));

        // Drop short base fragments when the longer code is already listed
        // (e.g. "2227132" is only the prefix of "22271320").
        usort($unmatched, fn($a, $b) => strlen($b) <=> strlen($a));
        $filtered = [];
        foreach ($unmatched as $code) {
            $digits = preg_replace('/[^\d]/', '', $code);
            foreach ($filtered as $kept) {
                if (str_starts_with(preg_replace('/[^\d]/', '', $kept), $digits)) {
                    continue 2;
                }
            }
            $filtered[] = $code;
        }
        $unmatched = $filtered;

        if (!empty($unmatched)) {
            logger()->warning('ImportCircularTen: item code(s) not matched', [
                'ten' => $this->tenNo,
                'items' => $unmatched,
            ]);

            $preview = array_slice($unmatched, 0, 5);
            $more = count($unmatched) > 5 ? ' (+' . (count($unmatched) - 5) . ' more)' : '';
            $issues[] = 'Warning: item code not matched: ' . implode(', ', $preview) . $more;
        }

        return $issues;
    }

    function generateDocument($emailDate, $datas, $isExport = false)
    {
        if ($isExport) {
            $pdf = Pdf::loadView('STXI/BIM/circularTenLayout', $datas);

            return $pdf->download($this->tenNo . '.pdf');
        }

        return $datas;
    }

    function getItemMaster($item, $itemAlt)
    {
        if (empty($item)) {
            return [];
        }

        $selectCols = [
            'MITM_ITMCD',
            'MITM_ITMD1',
            'MITM_STKUOM',
            'MITM_SPTNO',
            'MITM_SUPCD',
            'MITM_ITMTY'
        ];

        $getDataItem = DB::connection('sqlsrv_mega_sme')->table('MITM_TBL')
            ->select($selectCols)
            ->where('MITM_ITMCD', 'like', $item . '%')
            ->whereNotNull('MITM_ITMTY')
            ->get();

        // Short model codes (e.g. TEN new code "46310") are not a full item
        // prefix; the actual item is "213463100". Fall back to a contains
        // match and prefer SMT/VST/KAI suppliers below.
        if (count($getDataItem) === 0) {
            $getDataItem = DB::connection('sqlsrv_mega_sme')->table('MITM_TBL')
                ->select($selectCols)
                ->where('MITM_ITMCD', 'like', '%' . $item . '%')
                ->whereNotNull('MITM_ITMTY')
                ->get();
        }

        if (count($getDataItem) > 0) {
            $listSubcon = [];
            $items = [];
            $model = null;

            foreach ($getDataItem as $keyItem => $value) {
                $items[] = trim($value->MITM_ITMCD);
                $getSubcon = empty($value->MITM_SUPCD)
                    ? substr(trim($value->MITM_ITMTY), 0, 3)
                    : substr(trim($value->MITM_SUPCD), 0, 3);

                if (in_array($getSubcon, ['SMT', 'VST', 'KAI'], true)) {
                    $listSubcon[$getSubcon] = $getSubcon;
                    $model = $model ?? trim($value->MITM_ITMCD);
                }
            }

            return [
                'model' => $model ?? $items[0],
                'valmodel' => $item,
                'cekItem' => $getDataItem,
                'listSub' => $listSubcon
            ];
        }

        if (!empty($itemAlt)) {
            return $this->getItemMaster($itemAlt, '');
        }

        return [];
    }

    /**
     * Resolve a short TEN model code to a full STX item code.
     * "46310" -> "213463100" (SMT/VST/KAI items in MITM_TBL_STX).
     */
    private function resolveFullItemCode($item)
    {
        $item = trim((string) $item);

        if ($item === '') {
            return $item;
        }

        try {
            $alreadyFull = DB::connection('sqlsrv_mega_sme')->table('MITM_TBL')
                ->where('MITM_ITMCD', 'like', $item . '%')
                ->exists();

            if ($alreadyFull) {
                return $item;
            }

            $candidate = DB::connection('sqlsrv_psi_eng')->table('MITM_TBL_STX')
                ->select('MITM_ITMCD')
                ->where('MITM_ITMCD', 'like', '%' . $item . '%')
                ->where('MITM_ACTIVE', 'A')
                ->orderByRaw('LEN(MITM_ITMCD) asc')
                ->first();

            return !empty($candidate) ? trim($candidate->MITM_ITMCD) : $item;
        } catch (\Throwable $e) {
            logger()->warning('resolveFullItemCode failed', ['item' => $item, 'error' => $e->getMessage()]);

            return $item;
        }
    }
}
