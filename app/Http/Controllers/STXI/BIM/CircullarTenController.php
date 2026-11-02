<?php

namespace App\Http\Controllers\STXI\BIM;

use App\Http\Controllers\API\PORTAL\BaseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Barryvdh\Snappy\Facades\SnappyPdf as PDF;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Illuminate\Http\File;
use Redis;

use App\Models\STXI\BIM\CircularTenMstr;
use App\Models\STXI\BIM\CircularTenModelDet;
use App\Models\STXI\BIM\CircularTenPathHtm;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Laravel\Dusk\Browser;
use Laravel\Dusk\Chrome\ChromeProcess;
use Laravel\Dusk\ElementResolver;
use Symfony\Component\DomCrawler\Crawler;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7;
use GuzzleHttp\Exception\ClientException;

class CircullarTenController extends BaseController
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        ini_set('max_execution_time', '300');
        $data = Storage::disk('local')->allDirectories('public/circular_ten');

        $hasil = [];
        foreach ($data as $key => $value) {
            $path = $value;

            $totalSize = 0;
            $allFiles = Storage::disk('local')->allFiles($path);
            foreach ($allFiles as $key => $value) {
                $totalSize += Storage::disk('local')->getSize($value);
            }

            $getTenNo = explode('/', $path)[2];
            $cekCreator = CircularTenMstr::where('CIRTEN_NO', $getTenNo)->whereNotNull('CIRTEN_GENDT')->first();

            if (empty($cekCreator)) {
                $cekCirtenMstr = CircularTenMstr::where('CIRTEN_NO', $getTenNo)->first();
                $cekDMS = '';
                if (!empty($cekCirtenMstr)) {
                    $cekDMS = DB::table('DMS.dbo.dms_doc_mstr')->where('doc_id', $cekCirtenMstr->CIRTEN_DMS_DOC_ID)->first();
                }
                $getModelList = $this->generateDocument($getTenNo, false);
                $model = $getModelList['model'];
                $sch = $getModelList['exec_sch'];
                $reason = $getModelList['reason'];
                $content = $getModelList['content'];

                $statusnya = '';

                if (empty($model)) {
                    if (!empty($statusnya)) {
                        $statusnya .= '<br>';
                    }
                    $statusnya .= 'Model not recognized !';
                }

                if (empty($sch)) {
                    if (!empty($statusnya)) {
                        $statusnya .= '<br>';
                    }
                    $statusnya .= 'Schedule not recognized !';
                }

                if (empty($reason)) {
                    if (!empty($statusnya)) {
                        $statusnya .= '<br>';
                    }
                    $statusnya .= 'Reason not recognized !';
                }

                if (empty($content)) {
                    if (!empty($statusnya)) {
                        $statusnya .= '<br>';
                    }
                    $statusnya .= 'Content not recognized !';
                }

                $hasil[] = [
                    'ten_no' => $getTenNo,
                    'path' => $path,
                    'size' => (($totalSize / 1000) > 1024 ? number_format((float) (($totalSize / 1000) / 1000), 2, '.', '') . ' MB' : (($totalSize / 1000)) . ' KB'),
                    'files' => $allFiles,
                    'DMS_DOC_ID' => empty($cekDMS) ? '' : $cekCirtenMstr->CIRTEN_DMS_DOC_ID,
                    'cirten_content' => [
                        'model' => $model,
                        'sch' => $sch,
                        'reason' => $reason,
                        'content ' => $content,
                    ],
                    'status' => $statusnya,
                    'created_at' => $cekCirtenMstr->created_at,
                    'source_data' => $getModelList
                ];
            }
        }
        // return $cekCreator;

        if (count($hasil) > 0) {
            usort($hasil, function ($a, $b) {
                $ad = new \DateTime($a['created_at']);
                $bd = new \DateTime($b['created_at']);

                if ($ad == $bd) {
                    return 0;
                }

                return $ad > $bd ? -1 : 1;
            });

            return $this->handleResponse($hasil, 'Data found !');
        }

        return $this->handleError('Data not found !', []);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        return response(Storage::disk('la_bim')->allFiles());
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }

    public function uploadCirTenFolder(Request $req)
    {
        ini_set('max_execution_time', '300');
        // $nama_file = $req->file->hashName();
        $file = new File($req->file);
        $extNya = $req->file('file')->getClientOriginalExtension();
        $realName = $req->file('file')->getClientOriginalName();
        $filenameOnly = pathinfo($realName, PATHINFO_FILENAME);

        $nama_file = $filenameOnly . '.' . $extNya;
        $req->file->storeAs('/public/circular_ten/' . $req->ten_no . '/', $nama_file);

        if ($extNya === 'htm' || $extNya === 'html') {
            $storedTen = CircularTenMstr::updateOrCreate([
                'CIRTEN_NO' => $req->ten_no
            ], [
                'CIRTEN_NO' => $req->ten_no,
                'CIRTEN_MAILDT' => $req->emailDate,
            ]);

            $getModelList = $this->generateDocument($req->ten_no, false);

            $model = $getModelList['model'];
            $sch = $getModelList['exec_sch'];
            $reason = $getModelList['reason'];
            $content = $getModelList['content'];

            CircularTenMstr::where('CIRTEN_NO', $req->ten_no)->update([
                'CIRTEN_EXEC' => $sch,
                'CIRTEN_RESON' => $content
            ]);

            if (!empty($model) && !empty($sch) && !empty($reason) && !empty($content)) {
                $this->sendToDMS($req->ten_no);

                foreach ($getModelList['list_model'] as $key => $value) {
                    CircularTenModelDet::create([
                        'CM_ID' => $storedTen->id,
                        'CIM_ITMCD' => $value['MDLCD'],
                    ]);
                }
            }
        }

        $hasilRet = $extNya === 'htm' || $extNya === 'html'
            ? [
                'model' => $model,
                'sch' => $sch,
                'reason' => $reason,
                'content ' => $content,
            ] : [];

        return $this->handleResponse($hasilRet, 'Upload Sukses ' . $nama_file);
    }

    public function generateDocument($ten, $isExport = true)
    {
        $data = CircularTenMstr::where('CIRTEN_NO', $ten)->first();
        $files = '';
        $filesData = Storage::disk('local')->files('public/circular_ten/' . $ten);

        // return $filesData;
        foreach ($filesData as $file) {
            if (pathinfo($file, PATHINFO_EXTENSION) == 'htm' || pathinfo($file, PATHINFO_EXTENSION) == 'html') {
                $files = $file;
                break;
            }
        }

        // return $files;

        $getModel = $this->extractCirtenCover($files);
        // return $getModel;
        $hasil = $this->listModelFromHTM($ten)['SUBCONT'];
        // return $hasil;

        $cekDataModel = CircularTenModelDet::where('CM_ID', $data->id)
            ->join('MGSVR.VMI_DB.dbo.Z_STXI_VW_MITM', 'CIM_ITMCD', 'MITM_ITMCD')
            ->get();
        $listModel = [];
        if (count($cekDataModel) > 0) {
            foreach ($cekDataModel as $keyMdl => $valueMdl) {
                $getDataItem = DB::connection('sqlsrv_mega_sme')->table('MITM_TBL')
                    ->where('MITM_ITMCD', 'like', $valueMdl->CIM_ITMCD . '%')
                    ->first();

                $listModel[] = [
                    'MDLCD' => $valueMdl->CIM_ITMCD,
                    'DESC' => $getDataItem->MITM_ITMD1,
                    'PARTNO' => $getDataItem->MITM_SPTNO,
                    'SUBCD' => $getDataItem->MITM_SUPCD,
                ];

                $hasil[(empty($getDataItem->MITM_SUPCD)
                    ? substr($getDataItem->MITM_ITMTY, 0, 3)
                    : substr($getDataItem->MITM_SUPCD, 0, 3))
                ] = (empty($getDataItem->MITM_SUPCD) ? substr($getDataItem->MITM_ITMTY, 0, 3) : substr($getDataItem->MITM_SUPCD, 0, 3));
            }
        } else {
            $listModel = $this->listModelFromHTM($ten)['ITEM'];
        }

        $data = [
            'ten' => $ten,
            'ten_epson' => $data->CIRTEN_TENIEI,
            'mail_date' => $data,
            'ori_list_item' => $getModel['ori_list_item'],
            'model' => array_values($hasil),
            'list_model' => array_values($listModel),
            'content' => isset($getModel['list_content'][0])
                ? (
                    count($getModel['list_content']) > 1
                    ? str_replace(["\n", "\r", "\\"], "", $getModel['list_content'][1])
                    : str_replace(["\n", "\r", "\\"], "", $getModel['list_content'][0])
                )
                : '',
            'real_content' => $getModel,
            'subject' => count($getModel['subject']) > 1
                ? $getModel['subject'][1]
                : (
                    count($getModel['subject']) > 0
                    ? $getModel['subject'][0]
                    : $getModel['subject']
                ),
            'list_files' => $filesData,
            'exec_sch' => count($getModel['exec_sch']) > 2
                ? $getModel['exec_sch'][2]
                : (count($getModel['exec_sch']) == 1
                    ? substr(strstr($getModel['exec_sch'][0], ":"), 1)
                    : ''
                ),
            'reason' => count($getModel['reason']) > 1
                ? $getModel['reason'][1]
                : (count($getModel['reason']) == 1
                    ? $getModel['reason'][0]
                    : ''
                ),
            'registered_model' => $cekDataModel
        ];

        if ($isExport) {
            // return view('STXI/BIM/circularTenLayout', $data);

            $pdf = Pdf::loadView('STXI/BIM/circularTenLayout', $data);

            return $pdf->download($ten . '.pdf');
        }

        return $data;
    }

    public function extractCirtenCover($path)
    {
        // return $path;
        $filenya = Storage::disk('local')->get($path);
        $crawler = new Crawler($filenya);

        $listItem = $crawler->filterXPath('//*[@class="NaiyoTblE1"]/tbody/tr/td/font')->extract(['_text']);

        $getListItem = $crawler->filterXPath('//*[@class="NaiyoCel"]')->each(function ($value) {
            return $value->extract(['_text'])[0];
        });

        $realItem = count($listItem) > 0 ? $listItem : $getListItem;

        $getModel = [];
        foreach ($realItem as $key => $value) {
            if (!empty($value)) {
                $itemCodeFixRemoveArrow = explode(" -> ", $value);
                if (count($itemCodeFixRemoveArrow) > 0) {
                    $itemCodeFixStrip = explode("-", $itemCodeFixRemoveArrow[0]);
                    if (count($itemCodeFixStrip) > 1) {
                        $itemCode = $itemCodeFixStrip[0] . $itemCodeFixStrip[1];

                        $getModel[] = str_replace('*', 'X', $itemCode);
                    }
                }
            }
        }

        $getContent = $crawler->filterXPath('//*[@class="NaiyoTblE2"]')->each(function ($value) {
            return $value->html();
        });

        $getContentWoTable = $crawler->filterXPath("//*[text()[contains(.,'Content')]]")->each(function ($value) {
            return $value->html();
        });

        $subjects = $crawler->filter('tr:contains("Subject")')->each(function (Crawler $node) {
            return $node->filter('div.comment-box')->text();
        });

        $getSubject = $crawler->filterXPath('//table/tbody/tr[@valign="top"]/td[@width="64%"]/b/*')->each(function ($value) {
            return $value->text();
        });

        $getSubject2 = $crawler->filterXPath('//*[@width="64%"]')->each(function ($value) {
            return $value->text();
        });

        $getRevisedDoc = $crawler->filterXPath('//*[@class="NaiyoTblCmt"]')->each(function ($value) {
            return $value->html();
        });

        // $getExecSchedule = $crawler->filterXPath('//table[@style="border:1px solid #333;"]/tbody/tr[@valign="top"]/td[@width="100%"]/*')->each(function ($value) {
        //     return $value->text();
        // });

        $getExecSchedule = $crawler->filterXPath("//*[text()[contains(.,'Exec')]]/parent::td")->each(function ($value) {
            return $value->text();
        });

        $getExecSchedule2 = $crawler->filterXPath('//table[@frame="void"]/tbody/tr[@valign="top"]/td[@width="100%"]/*')->each(function ($value) {
            return $value->text();
        });

        // $getReason = $crawler->filterXPath('//table[@style="border:1px solid #333;border-top-style: hidden;"]/tbody/tr[@valign="top"]/td[@width="100%"]/*')->each(function ($value) {
        //     return $value->text();
        // });

        $getReason = $crawler->filterXPath("//*[text()[contains(.,'Reason')]]/parent::td")->each(function ($value) {
            return $value->text();
        });

        return [
            'list_item' => $getModel,
            'ori_list_item' => $getListItem,
            'list_content' => count($getContent) > 0
                ? $getContent
                : (
                    count($getRevisedDoc) > 0
                    ? $getRevisedDoc
                    : $getContentWoTable
                ),
            'subject' => count($getSubject) === 0
                ? $getSubject2
                : '',
            'exec_sch' => $getExecSchedule,
            'reason' => $getReason,
            'real_subject' => $subjects
        ];
    }

    public function newExtractCirtenCover($path)
    {
        $filenya = Storage::disk('local')->get($path);
        // return $filenya;
        $crawler = new Crawler($filenya);

        $listItem = $crawler->filterXPath('//*[@class="NaiyoTblE1"]/tbody/tr/td/font')->extract(['_text']);

        $getModel = [];
        foreach ($listItem as $key => $value) {
            if (!empty($value)) {
                $itemCodeFixRemoveArrow = explode(" -> ", $value);
                if (count($itemCodeFixRemoveArrow) > 0) {
                    $itemCodeFixStrip = explode("-", $itemCodeFixRemoveArrow[0]);
                    if (count($itemCodeFixStrip) > 1) {
                        $itemCode = $itemCodeFixStrip[0] . $itemCodeFixStrip[1];

                        $getModel[] = $itemCode;
                    }
                }
            }
        }

        $data = CircularTenPathHtm::where('CHR_NMPROP', 'content');
    }

    public function listModelFromHTM($ten)
    {
        $data = CircularTenMstr::where('CIRTEN_NO', $ten)->first();
        $files = '';
        $filesData = Storage::disk('local')->files('public/circular_ten/' . $ten);
        foreach ($filesData as $file) {
            if (pathinfo($file, PATHINFO_EXTENSION) == 'htm' || pathinfo($file, PATHINFO_EXTENSION) == 'html') {
                $files = $file;
                break;
            }
        }

        $getModel = $this->extractCirtenCover($files);

        // return $getModel;

        $hasil = [];
        $hasilItem = [];
        if (count($getModel['list_item']) > 0) {
            foreach ($getModel['list_item'] as $key => $value) {
                $getDataItem = DB::connection('sqlsrv_mega_sme')->table('MITM_TBL')
                    ->where('MITM_ITMCD', 'like', $value . '%')
                    ->first();

                if (!empty($getDataItem)) {
                    $hasilItem[] = [
                        'MDLCD' => $value,
                        'DESC' => trim($getDataItem->MITM_ITMD1),
                        'PARTNO' => trim($getDataItem->MITM_SPTNO)
                    ];
                    $hasil[(empty($getDataItem->MITM_SUPCD) ? substr($getDataItem->MITM_ITMTY, 0, 3) : substr($getDataItem->MITM_SUPCD, 0, 3))] = (empty($getDataItem->MITM_SUPCD) ? substr($getDataItem->MITM_ITMTY, 0, 3) : substr($getDataItem->MITM_SUPCD, 0, 3));
                }
            }
        } else {
            logger('cek item 1 - start');
            $cekDataModel = CircularTenModelDet::where('CM_ID', $data->id)->get();

            if ($ten == 'TEN1060366') {
                logger($data);
                logger($cekDataModel);
            }

            foreach ($cekDataModel as $keyMdl => $valueMdl) {
                $getDataItem = DB::connection('sqlsrv_mega_sme')->table('MITM_TBL')
                    ->where('MITM_ITMCD', 'like', $valueMdl->CIM_ITMCD . '%')
                    ->first();
                // logger([$getDataItem->MITM_ITMD1, $getDataItem->MITM_ITMTY, $getDataItem->MITM_SUPCD]);
                if (!empty($getDataItem)) {
                    $hasil[(empty($getDataItem->MITM_SUPCD)
                        ? substr($getDataItem->MITM_ITMTY, 0, 3)
                        : substr($getDataItem->MITM_SUPCD, 0, 3))
                    ] = (empty($getDataItem->MITM_SUPCD) ? substr($getDataItem->MITM_ITMTY, 0, 3) : substr($getDataItem->MITM_SUPCD, 0, 3));
                    $hasilItem[] = [
                        'MDLCD' => $valueMdl->CIM_ITMCD,
                        'DESC' => trim($getDataItem->MITM_ITMD1),
                        'PARTNO' => trim($getDataItem->MITM_SPTNO),
                        'SUPCD' => trim($getDataItem->MITM_SUPCD),
                        'TEST' => $getDataItem
                    ];
                }
            }
            logger('cek item 1 - end');
        }

        return ['SUBCONT' => $hasil, 'ITEM' => $hasilItem, 'extracted_data' => $getModel];
    }

    public function findItem($item)
    {
        $getDataItem = DB::connection('sqlsrv_mega_sme')->table('MITM_TBL')
            ->where(function ($q) use ($item) {
                $q->where('MITM_ITMCD', 'like', $item . '%')
                    ->orWhere('MITM_ITMCD', 'like', '%' . $item . '%')
                    ->orWhere('MITM_ITMD1', 'like', '%' . $item . '%');
            })
            ->take(50)
            ->get();

        $hasil = [];
        foreach ($getDataItem as $key => $value) {
            $hasil[] = [
                'label' => trim($value->MITM_ITMCD) . ' - ' . trim($value->MITM_ITMD1),
                'value' => trim($value->MITM_ITMCD)
            ];
        }

        return $hasil;
    }

    public function addModelDetail($ten, $item)
    {
        $mainTen = CircularTenMstr::where('CIRTEN_NO', $ten)->first();
        $cekDataModel = CircularTenModelDet::updateOrCreate([
            'CM_ID' => $mainTen->id,
            'CIM_ITMCD' => $item
        ], [
            'CM_ID' => $mainTen->id,
            'CIM_ITMCD' => $item
        ]);

        return $this->handleResponse($cekDataModel, 'Update data Sukses ' . $item . ' on TEN ' . $ten);
    }

    public function savePDFtoLocal($ten)
    {

    }

    public function sendToDMS($ten)
    {
        // Upload PDF to DMS
        $pdf = $this->generateDocument($ten, true);
        $storepdf = Storage::disk('local')->put('/public/circular_ten/' . $ten . '/' . $ten . '.pdf', $pdf);
        $target_url = 'http://192.168.100.32:8081/stx_api/public/api/'; // Write your URL here
        $pathFile = '../storage/app/public/circular_ten/' . $ten . '/' . $ten . '.pdf';

        $client = new Client([
            // Base URI is used with relative requests
            'base_uri' => $target_url,
            // You can set any number of default request options.
            'timeout' => 2.0,
        ]);

        try {
            $getModelList = $this->generateDocument($ten, false);
            $model = $getModelList['model'];
            $sch = $getModelList['exec_sch'];
            $reason = $getModelList['reason'];
            $content = $getModelList['content'];

            if (!empty($model) && !empty($sch) && !empty($reason) && !empty($content)) {
                $res = $client->request('POST', 'dms/docsupload', [
                    'multipart' => [
                        [
                            'name' => 'username',
                            'contents' => 'susi',
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'folder_id',
                            'contents' => '2vxtcJxq4YDBmS5v23cKaWRU4o01LXsUtBPtU9jWm2x9NklzyD',
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'folder_name',
                            'contents' => "New System Cirten (Don't Delete)",
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'file',
                            'contents' => Psr7\Utils::tryFopen($pathFile, 'r'),
                            'headers' => ['Content-Type' => 'application/pdf']
                        ],
                    ],
                ]);

                $uploadResult = $res->getBody();
                $resApproveDoc = $client->request('GET', 'dms/toggleapprovedocflag/' . $uploadResult . '/1');

                CircularTenMstr::where('CIRTEN_NO', $ten)->update([
                    'CIRTEN_DMS_DOC_ID' => $uploadResult
                ]);

                return $this->handleResponse($resApproveDoc, 'TEN has been uploaded to DMS, please check DMS Apps !');
            } else {
                return $this->handleError('Some data for ten is not recognized yet !!', [
                    'model' => $model,
                    'sch' => $sch,
                    'reason' => $reason,
                    'content' => $content,
                ]);
            }
        } catch (ClientException $e) {
            return $this->handleError(Psr7\Message::toString($e->getResponse()));
        }
    }

    public function sendToDMSNew($ten, $emailDate, $username = '')
    {
        logger('send to dms new');
        // Upload PDF to DMS
        $pdf = $this->generateDocument($ten, false);

        return $pdf;
        $dataMstr = CircularTenMstr::where('CIRTEN_TENIEI', $ten)->first();
        $storepdf = Storage::disk('local')->put('/public/circular_ten/' . $dataMstr->CIRTEN_NO . '/' . $ten . '.pdf', $pdf);
        $target_url = 'http://192.168.100.32/api/'; // Write your URL here
        $pathFile = 'http://192.168.100.32/storage/circular_ten/' . $dataMstr->CIRTEN_NO . '/' . $ten . '.pdf';

        // $cekData = DB::connection('sqlsrv_dms_old')->table('dms_doc_mstr')->where('doc_real_name', $ten . '.pdf')->first();

        $client = new Client();
        try {
            $getModelList = $this->generateDocument($ten);

            return $getModelList;
            $model = $getModelList['model'];
            $sch = empty($getModelList['exec_sch']) ? '-' : $getModelList['exec_sch'];
            $reason = empty($getModelList['reason']) ? '-' : $getModelList['reason'];
            $content = $getModelList['content'];

            if (!empty($model) && !empty($sch) && !empty($reason) && !empty($content)) {
                logger('start send to AMS');
                $res = $client->request('POST', 'http://192.168.100.32/api/ams/approveAction', [
                    'multipart' => [
                        [
                            'name' => 'username',
                            'contents' => $username,
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'amsm_id',
                            'contents' => 5,
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'stat',
                            'contents' => 1,
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'remarks',
                            'contents' => 'Sending approval tester!!',
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'data',
                            'contents' => json_encode([
                                'dfm_id' => 5149,
                                'ten_no' => $dataMstr->CIRTEN_NO,
                                'dfm_root_mstr' => 'root_dms',
                                'p_u_username' => $username,
                                'subject' => $getModelList['subject'],
                                'models' => $getModelList['registered_model'],
                            ]),
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'file[]',
                            'contents' => Psr7\Utils::tryFopen($pathFile, 'r'),
                            'headers' => ['Content-Type' => 'application/pdf']
                        ],
                        [
                            'name' => 'downloadLinks[]',
                            'contents' => json_encode([
                                'method' => 'get',
                                'url' => 'http://192.168.100.32/api/dms/documents/{{$id}}',
                            ]),
                            'headers' => ['Content-Type' => 'application/json']
                        ],
                        [
                            'name' => 'msgkey',
                            'contents' => 'ten_no',
                            'headers' => ['Content-Type' => 'application/json']
                        ]
                    ]
                ]);

                $uploadResult = $res->getBody();

                logger($uploadResult);
                CircularTenMstr::where('CIRTEN_TENIEI', $ten)->update([
                    'CIRTEN_DMS_DOC_ID' => $uploadResult
                ]);

                return $uploadResult;
            } else {
                $initMsg = 'TEN ' . $ten . ' : Some data for ten is not recognized yet !!!';

                if (empty($model)) {
                    $initMsg .= '<br>Model not found !!';
                }

                if (empty($sch)) {
                    $initMsg .= '<br>Schedule section not found !!';
                }

                if (empty($reason)) {
                    $initMsg .= '<br>Reason section not found !!';
                }

                if (empty($content)) {
                    $initMsg .= '<br>Content on Excel not found !!';
                }

                return $initMsg;
            }
        } catch (ClientException $e) {
            return $e->getMessage();
        }
    }
}
