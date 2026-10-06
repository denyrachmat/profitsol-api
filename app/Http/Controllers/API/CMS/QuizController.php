<?php

namespace App\Http\Controllers\API\CMS;

use App\Http\Controllers\Controller;
use App\Models\CMS\FormAnswerDet;
use App\Models\CMS\FormMultiDet;
use Illuminate\Http\Request;
use App\Traits\CMS\FormsTraits;
use App\Models\CMS\FormAnswerUserDet;
use App\Models\CMS\FormMasterTitle;
use App\Models\CMS\FormSetupDet;
use App\Models\CMS\FormMaster;
use App\Models\CMS\FormShareDet;
use App\Traits\TOS\TrainingTraits;
use Barryvdh\Snappy\Facades\SnappyPdf as PDF;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Support\SqlDialect;

use Maatwebsite\Excel\Facades\Excel;
use App\Imports\TOS\ImportQuizTemplate;
use App\Services\DocumentParserService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\DMS\DMSDocRootMstr;
use App\Models\DMS\DMSDocMstr;
use App\Models\DMS\DMSShareDet;
use App\Traits\DMS\FolderDocumentTraits;

class QuizController extends Controller
{

    protected $docParser;

    use FormsTraits;
    use FolderDocumentTraits;

    public function __construct(DocumentParserService $docParser)
    {
        // Increase script execution time for heavy queries
        set_time_limit(1800); // 30 minutes, adjust as needed
        ini_set('max_execution_time', 1800);
        $this->docParser = $docParser;
    }

    /**
     * Upload file to DMS and get shareable link
     */
    private function uploadToDmsAndGetLink($file, $username)
    {
        try {
            // Get or create default DMS root
            $dmsRoot = DMSDocRootMstr::first();
            if (!$dmsRoot) {
                // Create a default local root if none exists
                $dmsRoot = DMSDocRootMstr::create([
                    'ddrm_name' => 'default',
                    'ddrm_driver' => 'local',
                    'ddrm_root' => storage_path('app/public/dms'),
                    'ddrm_desc' => 'Default DMS Storage',
                ]);
            }

            $rootName = $dmsRoot->ddrm_name;
            $disk = $this->installDisk($rootName);

            // Generate unique filename
            $originalName = $file->getClientOriginalName();
            $extension = $file->getClientOriginalExtension();
            $docName = 'DMS_' . Str::random(50) . '.' . $extension;

            // Upload path (root level)
            $uploadPath = $docName;

            // Store file
            $contents = file_get_contents($file->getRealPath());
            $disk->put($uploadPath, $contents);

            // Create database record
            $docRecord = DMSDocMstr::create([
                'p_u_username' => $username,
                'dfm_id' => null, // Root level
                'ddm_doc_name' => $docName,
                'ddm_doc_real_name' => $originalName,
                'ddm_doc_size' => $file->getSize(),
                'ddm_doc_flag' => 0,
                'dfm_root_mstr' => $rootName,
            ]);

            // Share to all users
            $token = Str::random(30);
            DMSShareDet::create([
                'p_u_username' => $username,
                'ddm_id' => $docRecord->id,
                'dfm_id' => null,
                'ddfus_p_u_username' => 'all',
                'ddfus_read' => 1,
                'ddfus_write' => 0,
                'ddfus_token' => $token,
            ]);

            // Generate shareable link
            $baseUrl = config('app.url');
            $shareLink = $baseUrl . '/dms/show/' . $token . '/' . $docRecord->id;

            return [
                'success' => true,
                'doc_id' => $docRecord->id,
                'doc_name' => $originalName,
                'share_token' => $token,
                'share_link' => $shareLink,
            ];
        } catch (\Exception $e) {
            \Log::error('DMS Upload Error: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        //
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

        // return $request;
        FormAnswerUserDet::where('cfm_id', $request->id)
            ->where('p_u_username', $request->header('username'))
            ->delete();
        $created = [];
        foreach ($request->ans as $key => $value) {
            $getID = FormAnswerUserDet::where('cfm_id', $request->id)
                ->where('p_u_username', $request->header('username'))
                ->orderBy('created_at', 'desc')
                ->first();
            if (empty($getID)) {
                $getDeletedID = FormAnswerUserDet::withTrashed()->where('cfm_id', $request->id)
                    ->orderBy('created_at', 'desc')
                    ->first();
                $nextID = empty($getDeletedID) ? 1 : $getDeletedID['cfaud_batch'] + 1;
            } else {
                $nextID = $getID['cfaud_batch'];
            }

            if (is_array($value)) {
                sort($value);
            }

            $created[] = FormAnswerUserDet::create([
                'p_u_username' => $request->header('username'),
                'cfaud_batch' => $nextID,
                'cfm_id' => $request->id,
                'cfmd_id' => $request->questId[$key],
                'cfm_val' => is_array($value) ? json_encode($value) : $value,
            ]);
        }

        return response([
            'status' => true,
            'message' => 'Answers successfully submited !',
            'data' => $created
        ]);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request, $id, $idDet = '')
    {
        $dataAnswersHead = FormAnswerDet::select('cms_form_ans_det.*', 'cfm_seq_name')
            ->where('cms_form_ans_det.cfm_id', $id)
            ->leftjoin('cms_form_mstr', function ($join) {
                $join->on('cms_form_ans_det.cfmd_id', '=', 'cms_form_mstr.id');
            })
            ->orderBy(DB::raw('CAST(cfm_seq_name AS int)'), 'asc');
        $dataHeader = FormMasterTitle::where('id', $id)->with([
            'formMaster' => function ($f2) {
                $f2->where('cfm_parent_id', 0);
                // $f2->where('cfm_type', '=', 'form');
                $f2->with('formDetail.formAnswer');
                $f2->with('allChildrenContent');
                // $f2->orderBy(DB::raw('CAST(cfm_seq_name AS int)'), 'asc');
            }
        ])->first();

        // return $dataAnswersHead->get()->toArray();

        $cekSetup = FormSetupDet::where('cfmt_id', $id)->first();
        if ($cekSetup && $cekSetup->cfsd_quest_limit !== null && $cekSetup->cfsd_quest_limit > 0) {
            $dataAnswers = (clone $dataAnswersHead)
                ->join('cms_form_ans_user_det', function ($f) {
                    $f->on('cms_form_ans_det.cfm_id', 'cms_form_ans_user_det.cfm_id');
                    $f->on('cms_form_ans_det.cfmd_id', 'cms_form_ans_user_det.cfmd_id');
                })
                ->where('cms_form_ans_user_det.deleted_at', null)
                ->where('cms_form_ans_user_det.p_u_username', $request->header('username'))
                ->get();
        } else {
            $dataAnswers = (clone $dataAnswersHead)->get();
        }

        // return $dataHeader->toArray();
        $dataOri = $this->getHeaderAllForms([$dataHeader->toArray()])[0]['forms'];

        // return $dataOri;

        // return $dataAnswers;
        $hasil = [];
        $hasilOri = [];
        $startKey = 0;
        foreach ($dataAnswers as $key => $value) {
            $answers = is_array(json_decode($value['cfm_val'])) ? json_decode($value['cfm_val']) : $value['cfm_val'];
            if (is_array($answers)) {
                sort($answers);
            }

            $data = FormAnswerUserDet::where('p_u_username', $request->header('username'))
                ->where('cfm_id', (int) $id)
                ->where('cfmd_id', $value['cfmd_id'])
                ->first();

            if (!empty($data)) {
                $cekOri = array_values(array_filter($dataOri, function ($f) use ($value) {
                    return $f['id'] == $value['cfmd_id'];
                }));

                if (count($cekOri) > 0) {
                    $hasilOri[] = $cekOri[0];
                }

                // return $hasilOri;

                $answersUser = !empty($data)
                    ? (is_array(json_decode($data->cfm_val)) ? json_decode($data->cfm_val) : $data->cfm_val)
                    : (is_array(json_decode($value['cfm_val'])) ? [] : "");

                $getLabelCek = FormMultiDet::select('cfmd_label')
                    ->where('cfm_id', $data->cfmd_id)
                    ->whereIn('cfmd_value', is_array(json_decode($value['cfm_val'])) ? json_decode($value['cfm_val']) : [$value['cfm_val']]);

                if (!empty($idDet)) {
                    $getLabelCek->where('cfmd_id', $idDet);
                }

                $getLabel = $getLabelCek->pluck('cfmd_label');

                $hasil[$startKey] = [
                    'status' => $answers === $answersUser,
                    'users' => $answersUser,
                    'ans' => $answers,
                    'ans_value' => $getLabel,
                    'exp' => $value['cfm_exp']
                ];

                $startKey++;
            }
        }

        $getGrade = array_filter($hasil, function ($f) {
            return $f['status'];
        });

        if ($cekSetup && $cekSetup->cfsd_quest_limit !== null && intval($cekSetup->cfsd_quest_limit) > 0) {
            $totalGrade = round((count($getGrade) / intval($cekSetup->cfsd_quest_limit)) * 100, 2);
        } else {
            $totalGrade = round((count($getGrade) / count($dataAnswers)) * 100, 2);
        }

        $cekStatGrade = FormSetupDet::where('cfmt_id', $id)->first();

        return response([
            'status' => true,
            'data' => $hasil,
            'grade' => $totalGrade,
            'is_pass' => $totalGrade >= ($cekStatGrade->cfsd_min_pass ?? 0),
            'data_ori' => $hasilOri,
            'data_ans' => $dataAnswers,
            'setup' => $cekSetup
        ]);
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
        try {
            $quiz = FormMasterTitle::find($id);
            
            if (!$quiz) {
                return response()->json([
                    'status' => false,
                    'message' => 'Quiz not found'
                ], 404);
            }

            // Delete related records
            FormMaster::where('cfmt_id', $id)->delete();
            FormSetupDet::where('cfmt_id', $id)->delete();
            FormShareDet::where('cfmt_id', $id)->delete();
            FormAnswerUserDet::where('cfm_id', $id)->delete();
            
            // Delete the quiz title
            $quiz->delete();

            return response()->json([
                'status' => true,
                'message' => 'Quiz deleted successfully'
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete quiz: ' . $e->getMessage()
            ], 500);
        }
    }

    public function migrationHRMS()
    {
        $data = DB::select("
            SELECT
                '' as id,
                'deny-rachmat@sumitronics.co.jp' as p_u_username,
                cfmt.id as cfmt_id,
                'form' as cfm_type,
                hfcm.div_content,
                (
                    select count(*) from HRMS.dbo.hrms_form_mstr_det hfmd
                    where hfmd.form_mstr_id = hfcm.div_content
                ) as totForms
            FROM STX_CMS.dbo.cms_form_mstr_title cfmt
            INNER JOIN HRMS.dbo.hrms_form_content_mapping hfcm ON hfcm.form_name = cfmt.cfmt_title
            where cfmt.cfmt_quiz_flag = 1
            --and hfcm.div_id = 'FRM-2209120002'
            order by hfcm.id
        ");

        $hasil = [];
        foreach ($data as $key => $value) {
            $getAnswersTest = DB::table('HRMS.dbo.hrms_form_key_answers as hfka')
                ->where('hfka.form_id', $value->div_content)
                ->get();

            $hasilConvert = [
                'component' => [
                    'label' => count($getAnswersTest) > 1 ? 'Multiple Checkbox (Multiple choice)' : 'Multiple Choice',
                    'category' => 'multiple',
                    'value' => [
                        'type' => count($getAnswersTest) > 1 ? 'multiple-checkbox' : 'multiple-radio',
                        'comp' => count($getAnswersTest) > 1 ? 'q-checkbox' : 'q-radio'
                    ]
                ],
                'detail_data' => [],
                'label' => ''
            ];
            if ($value->totForms > 0) {
                $dataDet = DB::table('HRMS.dbo.hrms_form_mstr_det as hfmd')->where('hfmd.form_mstr_id', $value->div_content)->get();
                $getLabel = DB::table('HRMS.dbo.hrms_form_mstr as hfm')->where('hfm.form_id', $value->div_content)->first();
                foreach ($dataDet as $keyDet => $valueDet) {
                    $hasilConvert['detail_data'][] = [
                        'col_det_id' => $valueDet->form_var_id,
                        'col_det_label' => '',
                        'value' => $keyDet + 1,
                        'label' => $valueDet->form_option_label
                    ];
                }

                $hasilConvert['label'] = $getLabel->form_label;
            }

            $hasil[] = [
                'ori_id' => $value->div_content,
                'id' => $value->id,
                'p_u_username' => $value->p_u_username,
                'cfmt_id' => $value->cfmt_id,
                'cfm_type' => $value->totForms > 0 ? 'form' : 'html',
                'cfm_seq_name' => null,
                'cfm_content' => $value->totForms > 0 ? $hasilConvert : $value->div_content,
                'cfm_parent_id' => 0,
                'cfm_required' => 0
            ];
        }

        foreach ($hasil as $keyHasil => $valueHasil) {
            if ($valueHasil['cfm_type'] === 'form') {
                $master = FormMaster::create([
                    'p_u_username' => $valueHasil['p_u_username'],
                    'cfmt_id' => $valueHasil['cfmt_id'],
                    'cfm_type' => $valueHasil['cfm_type'],
                    'cfm_seq_name' => $valueHasil['cfm_seq_name'],
                    'cfm_content' => is_array($valueHasil['cfm_content']) ? json_encode($valueHasil['cfm_content']) : $valueHasil['cfm_content'],
                    'cfm_parent_id' => $valueHasil['cfm_parent_id'],
                    'cfm_required' => $valueHasil['cfm_required'],
                ]);

                $getLabelList = [];
                foreach ($valueHasil['cfm_content']['detail_data'] as $key => $valueContent) {
                    $insertFormDet = FormMultiDet::create([
                        'cfm_id' => $master->id,
                        'cfmd_value' => $valueContent['value'],
                        'cfmd_label' => $valueContent['label'],
                    ]);

                    $getLabelList[]['value'] = $valueContent['value'];
                    $getLabelList[]['label'] = $valueContent['label'];
                }

                $getAnswers = DB::table('HRMS.dbo.hrms_form_key_answers as hfka')
                    ->where('hfka.form_id', $valueHasil['ori_id'])
                    // ->where('hfka.ans_val', 'like', '%'.$valueContent['label'].'%')
                    ->get();

                if (count($getAnswers) > 0) {
                    $getAnswersFilter = array_values(array_filter($getAnswers->toArray(), function ($f) use ($valueHasil) {
                        $listLabel = [];
                        foreach ($valueHasil['cfm_content']['detail_data'] as $key => $valueLabelDet) {
                            $listLabel[] = $valueLabelDet['label'];
                        }

                        return in_array($f->ans_val, $listLabel);
                    }));

                    if (count($getAnswersFilter) === 1) {
                        FormAnswerDet::create([
                            'p_u_username' => 'deny-rachmat@sumitronics.co.jp',
                            'cfm_id' => $valueHasil['cfmt_id'],
                            'cfmd_id' => $master->id,
                            'cfm_val' => FormMultiDet::where(DB::raw(SqlDialect::castText('cfmd_label', 'sqlsrv_cms')), $getAnswersFilter[0]->ans_val)->first()->cfmd_value,
                            'cfm_exp' => !empty($getAnswersFilter[0]->ans_remark) ? $getAnswersFilter[0]->ans_remark : ''
                        ]);
                    } else {

                        $hasilValAns = [];
                        foreach ($getAnswersFilter as $keyAns => $valueAns) {
                            $hasilValAns[] = $valueAns->ans_val;
                        }

                        FormAnswerDet::create([
                            'p_u_username' => 'deny-rachmat@sumitronics.co.jp',
                            'cfm_id' => $valueHasil['cfmt_id'],
                            'cfmd_id' => $master->id,
                            'cfm_val' => json_encode(FormMultiDet::whereIn(DB::raw(SqlDialect::castText('cfmd_label', 'sqlsrv_cms')), $hasilValAns)->get()->pluck('cfmd_value')),
                            'cfm_exp' => !empty($getAnswersFilter[0]->ans_remark) ? $getAnswersFilter[0]->ans_remark : ''
                        ]);
                    }
                }
            }
        }

        return $hasil;
    }

    public function migrateUsersAnswers()
    {
        ini_set('memory_limit', '2G');
        $getUsers = DB::table('HRMS.dbo.hrms_user_mstr as hum')
            ->select('hum.email', 'hum.first_name', 'hum.last_name', 'hum.username')
            ->join(DB::raw('HRMS.dbo.hrms_form_hist hfh'), 'hum.username', 'hfh.form_hist_username')
            ->join(DB::raw('HRMS.dbo.hrms_form_content_mapping hfcm'), 'hfcm.div_id', 'hfh.form_id')
            //->where('hum.email', 'muhammad-zubir@sumitronics.co.jp')
            ->groupBy('hum.email', 'hum.first_name', 'hum.last_name', 'hum.username')
            ->get();

        // return $getUsers;
        // Migrate users

        $hasil = [];
        foreach ($getUsers as $key => $value) {
            $userCheck = User::where('email', $value->email)->first();
            if (empty($userCheck)) {
                $user = User::create([
                    'username' => $value->email,
                    'email' => $value->email,
                    'email_verified_at' => date('Y-m-d H:i:s'),
                    'password' => bcrypt('123456'),
                ]);

                $user->det()->create([
                    'u_username' => $value->email,
                    'pud_first_name' => $value->first_name,
                    'pud_last_name' => $value->last_name,
                ]);
            } else {
                $user = $userCheck;
            }

            $dataJawabanDraft = DB::table('HRMS.dbo.hrms_user_mstr as hum')
                ->join(DB::raw('HRMS.dbo.hrms_form_hist hfh'), 'hum.username', 'hfh.form_hist_username')
                ->join(DB::raw('HRMS.dbo.hrms_form_content_mapping hfcm'), function ($j) {
                    $j->on('hfh.form_id', 'hfcm.div_id');
                    $j->on('hfh.form_hist_id', 'hfcm.div_content');
                })
                ->join(DB::raw('STX_CMS.dbo.cms_form_mstr_title cfmt'), 'cfmt.cfmt_title', 'hfcm.form_name')
                ->where('hfh.form_hist_username', $value->username);

            $dataJawaban = (clone $dataJawabanDraft)
                ->select(
                    'hum.*',
                    'hfh.*',
                    'hfcm.form_name',
                    'cfmt.id as cfmt_id'
                )
                // ->where('hfh.form_id', 'FRM-2209120002')
                ->orderBy('hfh.created_at')
                ->get();

            $userAns = [];
            foreach ($dataJawaban as $key => $valueJawaban) {
                $cekIDJawaban = FormMultiDet::whereIn(DB::raw(SqlDialect::castText('cfmd_label', 'sqlsrv_cms')), json_decode($valueJawaban->form_hist_value))
                    ->orderBy('cfm_id', 'asc');

                $getIDJawaban = (clone $cekIDJawaban)->get()->pluck('cfmd_value');
                $getIDJawabanAll = (clone $cekIDJawaban)->get();

                // FormAnswerUserDet::where('p_u_username', $valueJawaban->email)
                //     ->where('cfm_id', $getIDJawabanFirst->cfm_id)
                //     ->where('cfmd_id', $getIDJawabanFirst->cfmd_id)
                //     ->forceDelete();

                $groupJawaban = [];
                foreach ($getIDJawaban as $key => $value) {
                    $groupJawaban[$value] = $value;
                }

                if (count($getIDJawabanAll) > 0) {
                    $cekJawabanExists = FormAnswerUserDet::where('cfm_id', $valueJawaban->cfmt_id)
                        // ->whereIn('cfmd_id', (clone $getIDJawabanAll)->pluck('cfm_id'))
                        ->where('p_u_username', $valueJawaban->email)
                        // ->where('cfm_val', count(array_values($groupJawaban)) > 1 ? json_encode(array_values($groupJawaban)) : array_values($groupJawaban)[0])
                        ->get()
                        ->pluck('cfmd_id')
                        ->toArray();

                    $viewDataJawaban = (clone $getIDJawabanAll)->pluck('cfm_id')->toArray();
                    $filterDataAnsExists = array_values(array_filter($viewDataJawaban, function ($f) use ($cekJawabanExists) {
                        return !in_array($f, $cekJawabanExists);
                    }));

                    if (count($filterDataAnsExists) > 0) {
                        if (count($filterDataAnsExists) > 1) {
                            // logger([$valueJawaban->cfmt_id, $viewDataJawaban, $cekJawabanExists, $filterDataAnsExists]);
                        }

                        $cekBatch = FormAnswerUserDet::select('cfaud_batch')->where('p_u_username', $valueJawaban->email)
                            ->where('cfm_id', $valueJawaban->cfmt_id)
                            ->where('cfmd_id', $filterDataAnsExists[0])
                            ->withTrashed()
                            ->first();

                        $cekLatestBatch = FormAnswerUserDet::select('cfaud_batch')->where('p_u_username', $valueJawaban->email)
                            ->where('cfm_id', $valueJawaban->cfmt_id)
                            ->first();

                        $userAja = FormAnswerUserDet::create([
                            'p_u_username' => $valueJawaban->email,
                            'cfm_id' => $valueJawaban->cfmt_id,
                            'cfmd_id' => $filterDataAnsExists[0],
                            'cfm_val' => count(array_values($groupJawaban)) > 1 ? json_encode(array_values($groupJawaban)) : array_values($groupJawaban)[0],
                            'cfaud_batch' => empty($cekBatch) ? (empty($cekLatestBatch) ? 1 : $cekLatestBatch->cfaud_batch) : $cekBatch->cfaud_batch + 1
                        ]);

                        if (!empty($valueJawaban->deleted_at)) {
                            FormAnswerUserDet::where('p_u_username', $valueJawaban->email)
                                ->where('cfm_id', $valueJawaban->cfmt_id)
                                ->where('cfmd_id', $filterDataAnsExists[0])
                                ->where('cfm_val', count(array_values($groupJawaban)) > 1 ? json_encode(array_values($groupJawaban)) : array_values($groupJawaban)[0])
                                ->delete();
                        } else {
                            $userAns[] = $userAja;
                        }
                    }
                }
            }

            $dataJawabanForRegUserShare = (clone $dataJawabanDraft)
                ->select(
                    'cfmt.id as cfmt_id'
                )
                ->groupBy('cfmt.id')
                ->get();

            foreach ($dataJawabanForRegUserShare as $key => $valueReg) {
                $cekData = FormShareDet::where('cfmt_id', $valueReg->cfmt_id)
                    ->where('cfsd_to', $user->username)
                    ->first();

                if (empty($cekData)) {
                    FormShareDet::create([
                        'cfmt_id' => $valueReg->cfmt_id,
                        'p_u_username' => 'deny-rachmat@sumitronics.co.jp',
                        'cfsd_to' => $user->username,
                        'cfsd_gen_link' => \Illuminate\Support\Str::random(40)
                    ]);
                }
            }

            foreach ($userAns as $keyAnsRevision => $valueAnsRevision) {
                $cekJawaban = FormAnswerDet::where('cfm_id', $valueAnsRevision->cfm_id)
                    ->where('cfmd_id', $valueAnsRevision->cfmd_id)
                    // ->where('p_u_username', $valueAnsRevision->p_u_username)
                    ->first();

                // logger($cekJawaban);

                if (!empty($cekJawaban)) {
                    FormAnswerUserDet::where('cfm_id', $valueAnsRevision->cfm_id)
                        ->where('cfmd_id', $valueAnsRevision->cfmd_id)
                        ->where('p_u_username', $valueAnsRevision->p_u_username)
                        ->update([
                            'cfm_val' => $cekJawaban->cfm_val
                        ]);
                }
            }

            $hasil[] = [
                'data' => $dataJawaban,
                'insertAns' => $userAns
            ];
        }

        return $hasil;
    }

    public function getHTMLList($id)
    {
        return FormMaster::where('cfmt_id', $id)->where('cfm_type', 'html')->get()->toArray();
    }

    public function downloadHTMLMaterial($id)
    {
        // $pdf = PDF::loadFile("http://192.168.100.32:8081/portal_v2/#/showHTMLTraining?data={$id}");
        // $pdf = PDF::loadFile("http://localhost:8080/#/showHTMLTraining?data={$id}");
        $pdf = PDF::loadView("CMS.HTMLMaterial", ['data' => $this->getHTMLList($id)]);

        return base64_encode($pdf->inline('download.pdf'));
    }

    public function uploadQuizTemplate(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv|max:2048'
        ]);

        try {
            $import = new ImportQuizTemplate();
            Excel::import($import, $request->file('file'));

            // Mengembalikan struktur JSON nested yang siap di-render dinamis oleh Quasar
            return response()->json($import->parsedData, 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memproses skema form: ' . $e->getMessage()
            ], 500);
        }
    }

    public function downloadQuizTemplate()
    {
        $filePath = storage_path('app/Quiz template.xlsx');

        if (!file_exists($filePath)) {
            return response()->json([
                'status' => false,
                'message' => 'File not found'
            ], 404);
        }

        $filename = 'Quiz template.xlsx';
        return response()->download($filePath, $filename);
    }

    public function parseDocumentForAI(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:pdf,docx|max:5120', // Max 5MB
            'aiInstruction' => 'nullable|string|max:2000',
        ]);

        try {
            $file = $request->file('file');
            $text = $this->docParser->extractText($file->getPathname(), $file->getClientOriginalExtension());

            // Instruksi tambahan opsional dari kotak teks pengguna.
            $extraInstruction = trim((string) $request->input('aiInstruction', ''));

            // Panggil fungsi untuk menembak 9router
            $aiResponse = $this->askAIToParse($text, $extraInstruction);

            return response()->json($aiResponse, 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memproses AI Parser: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Chat interaktif (stateless per panggilan) untuk mengubah kuis yang sedang
     * diedit. Frontend mengirim riwayat percakapan + snapshot kuis + (opsional)
     * dokumen sumber. Backend mengembalikan balasan AI + patch kuis/setup/share.
     */
    public function chatQuizAi(Request $request)
    {
        $request->validate([
            'file' => 'nullable|mimes:pdf,docx|max:10240',
            'messages' => 'nullable|string',
            'quiz' => 'nullable|string',
            'instruction' => 'nullable|string|max:2000',
            'uploadType' => 'nullable|string|in:questions,material',
        ]);

        try {
            $messages = json_decode($request->input('messages', '[]'), true);
            $messages = is_array($messages) ? $messages : [];

            $quiz = json_decode($request->input('quiz', '{}'), true);
            $quiz = is_array($quiz) ? $quiz : [];

            $instruction = trim((string) $request->input('instruction', ''));
            $uploadType = $request->input('uploadType', 'questions');

            // Dokumen sumber opsional: kalau user masih melampirkan file, teksnya
            // diekstrak ulang (stateless, tanpa menyimpan state di server).
            $documentText = '';
            $dmsLink = null;
            $dmsInfo = null;
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $documentText = $this->docParser->extractText($file->getPathname(), $file->getClientOriginalExtension());
                
                // Upload to DMS and get shareable link
                $username = $request->header('username', 'system');
                $dmsResult = $this->uploadToDmsAndGetLink($file, $username);
                
                if ($dmsResult['success']) {
                    $dmsLink = $dmsResult['share_link'];
                    $dmsInfo = [
                        'doc_id' => $dmsResult['doc_id'],
                        'doc_name' => $dmsResult['doc_name'],
                        'share_link' => $dmsResult['share_link'],
                    ];
                }
            }

            $aiResponse = $this->askAIToChat($documentText, $quiz, $messages, $instruction, $dmsLink, $uploadType);
            
            // Add DMS info to response if available
            if ($dmsInfo) {
                $aiResponse['dms'] = $dmsInfo;
            }

            return response()->json($aiResponse, 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memproses AI Chat: ' . $e->getMessage()
            ], 500);
        }
    }

    private function askAIToParse(string $documentText, string $extraInstruction = '')
    {
        // STRATEGI DIET PAYLOAD: Minta format minimalis ke AI untuk menghemat token hingga 70%
        $prompt = "Berikut adalah teks mentah dari dokumen kuis yang harus kamu analisis:\n"
            . "=========================================\n"
            . $documentText . "\n"
            . "=========================================\n\n"
            . "Tugasmu: Transformasikan dan isi dokumen di atas menjadi objek JSON minimalis dengan skema kaku berikut:\n\n"
            . "{\n"
            . "  \"title\": \"[Judul Kuis]\",\n"
            . "  \"quizzes\": [\n"
            . "    {\n"
            . "      \"q\": \"[Teks Pertanyaan. Jika bilingual, gabungkan ID & EN dengan spasi atau garis miring, atau escape enter sebagai \\\\n]\",\n"
            . "      \"options\": {\n"
            . "        \"[Key_Huruf]\": \"[Teks Opsi]\"\n"
            . "      },\n"
            . "      \"exp\": \"[Penjelasan singkat jawaban, atau kosongkan jika tidak ada]\",\n"
            . "      \"ans\": \"[Huruf Kunci Jawaban tunggal (misal: \\\"C\\\") atau array jika jawaban banyak contoh [\\\"A\\\",\\\"C\\\"]]\"\n"
            . "    }\n"
            . "  ]\n"
            . "}\n\n"
            . "ATURAN KETAT FORMAT & TEKNIS:\n"
            . "1. JUMLAH OPSI DINAMIS: Buat kunci objek ('A', 'B', 'C', 'D', 'E', dst.) sesuai jumlah pilihan di dokumen asli.\n"
            . "2. ATURAN BILINGUAL & STRINGS:\n"
            . "   - Jika teks memiliki 2 bahasa (Indonesia & Inggris), tulis dalam SATU field q/options/exp dengan PEMISAH BARIS BARU memakai escape JSON yang valid: \\n (backslash-n), contoh: \"Apakah itu benar?\\nIs that correct?\". Baris pertama = Bahasa Indonesia, baris kedua = Bahasa Inggris. DILARANG menggunakan enter mentah (line break fisik) di dalam string JSON; hanya boleh memakai escape \\n.\n"
            . "   - JANGAN pakai pemisah ' / ' atau ' - ' lagi; pemisah baris adalah \\n.\n"
            . "   - FORMAT ITALIC BAHASA INGGRIS (HANYA JIKA BILINGUAL, HANYA DI FIELD q DAN exp): Tag HTML <i>...</i> hanya untuk field 'q' dan 'exp'. Bagian Bahasa Inggris (setelah \\n) di q dan exp dibungkus <i>...</i> agar miring, contoh: \"Apakah itu benar?\\n<i>Is that correct?</i>\". Bahasa Indonesia tetap polos (tanpa tag). DI LARANG KERAS memasang <i> atau </i> di field 'options'; options cukup 'ID\\nEN' polos tanpa tag apa pun.\n"
            . "   - JIKA TEKS HANYA SATU BAHASA, JANGAN pakai \\n atau tag <i> sama sekali.\n"
            . "   - Semua teks harus berada dalam satu baris atau menggunakan escape karakter string JSON yang valid (\\\\n jika benar-benar butuh baris baru).\n"
            . "3. SANITASI KARAKTER: Bersihkan semua control character, tab tersembunyi, atau karakter aneh dari dokumen asli agar JSON murni valid.\n\n"
            . "PERINGATAN: Sediakan output murni JSON mentah yang valid tanpa teks pembuka, penutup, atau markdown ```json!";

        // Instruksi bebas dari pengguna (kotak teks tambahan) ditempel di akhir agar
        // tetap diprioritaskan tanpa boleh merusak skema JSON & aturan format di atas.
        if ($extraInstruction !== '') {
            $prompt .= "\n\nINSTRUKSI TAMBAHAN DARI PENGGUNA (UTAMAKAN ini selama TIDAK melanggar skema JSON & aturan format di atas):\n"
                . $extraInstruction;
        }

        $aiData = $this->askNineRouterJson($prompt);

        return $this->buildQuizFromAi($aiData);
    }

    /**
     * Tembak 9router (model combo) dan kembalikan isi JSON asisten yang sudah di-decode.
     * Menyatukan logika transport + pembersihan + decode agar dipakai bersama oleh
     * parser upload maupun chat interaktif.
     */
    private function askNineRouterJson(string $prompt): array
    {
        $apiKey = config('ninerouter.api_key');
        $apiUrl = config('ninerouter.url');

        if (empty($apiKey) || empty($apiUrl)) {
            throw new \Exception("Konfigurasi NINEROUTER_API_KEY atau NINEROUTER_URL belum diset.");
        }

        $response = Http::withHeaders([
            'Authorization' => "Bearer {$apiKey}",
            'Content-Type' => 'application/json',
        ])
            ->timeout(180)
            ->connectTimeout(15)
            ->post($apiUrl, [
                "model" => "profitsol-document-extractor-combo",
                "messages" => [
                    [
                        "role" => "user",
                        "content" => $prompt
                    ]
                ],
                "response_format" => [
                    "type" => "json_object"
                ],
                "max_tokens" => 8192,
                "temperature" => 0.1
            ]);

        if ($response->failed()) {
            throw new \Exception("9router API Error (HTTP " . $response->status() . "): " . $response->body());
        }

        $rawBody = trim($response->body());

        if (str_contains($rawBody, 'data: [DONE]')) {
            $rawBody = trim(str_replace('data: [DONE]', '', $rawBody));
        }

        $result = json_decode($rawBody, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);

        if (is_null($result) or !is_array($result)) {
            throw new \Exception("Response dari 9router bukan format JSON yang valid.");
        }

        $jsonString = null;
        if (isset($result['choices'][0]['message']['content'])) {
            $jsonString = $result['choices'][0]['message']['content'];
        } elseif (isset($result['candidates'][0]['content']['parts'][0]['text'])) {
            $jsonString = $result['candidates'][0]['content']['parts'][0]['text'];
        }

        if (empty($jsonString)) {
            throw new \Exception("AI memproses, tapi kata kunci content tidak ditemukan.");
        }

        $jsonString = trim($jsonString);
        if (str_starts_with($jsonString, '```')) {
            $jsonString = preg_replace('/^```json\s*/i', '', $jsonString);
            $jsonString = preg_replace('/```$/', '', $jsonString);
            $jsonString = trim($jsonString);
        }

        $jsonString = preg_replace('/^[\x{FEFF}\x{200B}-\x{200D}]/u', '', $jsonString) ?? $jsonString;

        // Bersihkan control character mentah. PENTING: regex byte-safe (tanpa modifier
        // /u) agar tidak pernah return null ketika string mengandung UTF-8 tidak valid
        // (sering muncul dari campuran teks bilingual/emoji yang disalin dokumen).
        // json_decode gagal dengan JSON_ERROR_CTRL_CHAR kalau ada karakter ini.
        // CR/LF/tab dinormalisasi jadi spasi dulu (teks jadi tidak dempet), lalu yang
        // tersisa (C0 \x00-\x1F, DEL \x7F, C1 via 0xC2 0x80-0x9F) dihapus total.
        $jsonString = str_replace(["\r\n", "\r", "\n", "\t"], " ", $jsonString);
        $jsonString = preg_replace('/[\x00-\x1F\x7F]/', '', $jsonString);
        $jsonString = preg_replace('/[\xC2][\x80-\x9F]/', '', $jsonString);
        $jsonString = preg_replace('/\xc2\xa0/u', ' ', $jsonString) ?? $jsonString;

        // Decode JSON Ringkas dari AI. Jaring pengaman: kalau masih ada control char
        // yang lolos, bersihkan agresif (hapus SEMUA byte non-printable) lalu coba lagi.
        $aiData = $this->decodeAiJson($jsonString);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // "Control character error" di PHP = string JSON tidak ditutup
            // (respons AI terpotong oleh max_tokens), bukan benar-benar ada control char.
            $hint = json_last_error() === JSON_ERROR_CTRL_CHAR
                ? " (kemungkinan respons AI terpotong: max_tokens terlalu kecil/JSON tidak lengkap)"
                : "";
            $badBytes = preg_replace('/[^\\x20-\\x7E]/', '?', $jsonString);
            \Log::error("Gagal Decode JSON Utama Kuis dari AI. Detail Error: " . json_last_error_msg() . $hint);
            \Log::error("Payload yang bermasalah: " . $badBytes);
            throw new \Exception("Format JSON kuis rusak (" . json_last_error_msg() . ")" . $hint);
        }

        if (!is_array($aiData)) {
            throw new \Exception("Struktur JSON dari AI tidak sesuai (bukan objek).");
        }

        return $aiData;
    }

    /**
     * Rakit struktur akhir kuis Quasar dari format minimalis AI.
     * Di sini Laravel yang menyusun skema kaku, menghemat beban token AI secara ekstrem!
     * 
     * @param bool $addNumbering If true, adds "N.\t" prefix to questions without numbering.
     *                           Set to false for chat to respect AI's formatting choices.
     */
    private function buildQuizFromAi(array $aiData, bool $addNumbering = true): array
    {
        $finalData = [
            "id" => null,
            "title" => $aiData['title'] ?? 'AI Generated Quiz',
            "desc" => "",
            "isQuiz" => "1",
            "forms" => [],
            "exp" => [],
            "ans" => []
        ];

        $quizzes = $aiData['quizzes'] ?? [];

        foreach ($quizzes as $index => $quiz) {
            $seq = $index + 1;
            
            // Generate unique ID for each question to prevent index tracking issues
            $uniqueId = 'ai-q-' . uniqid() . '-' . $index;

            // 1. Rakit Form Kuis Kaku
            $detailData = [];
            if (isset($quiz['options']) && is_array($quiz['options'])) {
                foreach ($quiz['options'] as $flag => $desc) {
                    $detailData[] = [
                        "col_det_id" => "opt-" . rand(8000, 8999),
                        "col_det_label" => "",
                        "value" => trim($flag),
                        "label" => trim($flag) . ".\t" . $this->cleanOptionLabel($desc)
                    ];
                }
            }

            // Use the AI's label as-is for chat (no automatic numbering)
            // For upload, add numbering if not present
            $questionText = $quiz['q'] ?? '';
            if ($addNumbering) {
                $hasNumbering = preg_match('/^\s*\d+[\.\)]\s*/', $questionText);
                $label = $hasNumbering 
                    ? $this->italicizeSecondLang($questionText)
                    : $seq . ".\t" . $this->italicizeSecondLang($questionText);
            } else {
                $label = $this->italicizeSecondLang($questionText);
            }

            $finalData['forms'][] = [
                "id" => $uniqueId,
                "type" => "form",
                "required" => false,
                "seq_name" => 1,
                "content" => [
                    "label" => $label,
                    "component" => [
                        "label" => "Multiple Choice",
                        "category" => "multiple",
                        "value" => [
                            "type" => "multiple-radio",
                            "comp" => "q-radio"
                        ]
                    ],
                    "detail_data" => $detailData
                ],
                "logics" => []
            ];

            // 2. Petakan Explanation (bahasa kedua di-italic jika bilingual)
            $finalData['exp'][] = $this->italicizeSecondLang(!empty($quiz['exp']) ? trim($quiz['exp']) : "-");

            // 3. Petakan Jawaban (ans)
            $finalData['ans'][] = $quiz['ans'] ?? "";
        }

        return $finalData;
    }

    /**
     * Ubah snapshot kuis dari frontend menjadi format minimalis yang sama dengan
     * output parser, supaya AI tidak perlu menerima payload Quasar yang boros token.
     */
    private function compactQuizContext(array $quiz): array
    {
        $quizzes = [];
        $forms = $quiz['forms'] ?? [];
        $ans = $quiz['ans'] ?? [];
        $exp = $quiz['exp'] ?? [];

        foreach ($forms as $i => $form) {
            if (($form['type'] ?? '') === 'html') {
                continue;
            }

            $options = [];
            foreach (($form['content']['detail_data'] ?? []) as $opt) {
                $key = $opt['value'] ?? '';
                if ($key === '') {
                    continue;
                }
                $label = (string) ($opt['label'] ?? '');
                $label = preg_replace('/^\s*[A-Za-z]\.\s*/', '', $label);
                $label = preg_replace('/<\/?(i|em|b|strong|br|span)[^>]*>/i', '', $label);
                $options[$key] = trim($label);
            }

            $q = (string) ($form['content']['label'] ?? '');
            // Keep the full label (including numbering like "1.\t") so AI can control it
            $q = str_replace(['<br>', '<br/>', '<br />'], "\n", $q);
            $q = preg_replace('/<\/?(i|em|b|strong|br|span)[^>]*>/i', '', $q);

            $expText = (string) ($exp[$i] ?? '');
            $expText = str_replace(['<br>', '<br/>', '<br />'], "\n", $expText);
            $expText = preg_replace('/<\/?(i|em|b|strong|br|span)[^>]*>/i', '', $expText);

            $quizzes[] = [
                'q' => trim($q),
                'options' => $options,
                'exp' => trim($expText) === '-' ? '' : trim($expText),
                'ans' => $ans[$i] ?? '',
            ];
        }

        return [
            'title' => $quiz['title'] ?? '',
            'quizzes' => $quizzes,
        ];
    }

    /**
     * Chat interaktif stateless: kirim riwayat + snapshot kuis ke AI, terima balasan
     * + patch kuis / setup / usulan share. Share TIDAK pernah diubah otomatis.
     */
    private function askAIToChat(string $documentText, array $quiz, array $messages, string $instruction, ?string $dmsLink = null, string $uploadType = 'questions'): array
    {
        $context = $this->compactQuizContext($quiz);
        $contextJson = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $transcript = '';
        foreach ($messages as $m) {
            $role = (($m['role'] ?? 'user') === 'assistant') ? 'ASSISTANT' : 'USER';
            $content = trim((string) ($m['content'] ?? ''));
            if ($content !== '') {
                $transcript .= $role . ": " . $content . "\n";
            }
        }

        $prompt = "Kamu adalah asisten pembuat bank soal kuis (question bank). Bantu pengguna "
            . "menyusun, mengubah, menerjemahkan, dan mengatur kuis.\n\n";

        // Handle document based on upload type
        if ($documentText !== '') {
            if ($uploadType === 'material') {
                $prompt .= "Dokumen berikut adalah MATERI REFERENSI/PEMBELAJARAN (bukan untuk dikonversi langsung menjadi soal):\n"
                    . "=========================================\n"
                    . $documentText . "\n"
                    . "=========================================\n\n"
                    . "PENTING: Dokumen ini adalah materi referensi. JANGAN otomatis mengkonversinya menjadi soal kuis. "
                    . "Gunakan konten ini sebagai konteks/referensi saat pengguna meminta perubahan pada kuis. "
                    . "Hanya buat soal jika pengguna secara eksplisit memintanya.\n\n";
            } else {
                // uploadType === 'questions'
                $prompt .= "Teks dokumen sumber kuis (untuk dikonversi menjadi soal):\n"
                    . "=========================================\n"
                    . $documentText . "\n"
                    . "=========================================\n\n"
                    . "Dokumen ini dimaksudkan untuk dikonversi menjadi soal kuis jika sesuai dengan instruksi pengguna.\n\n";
            }
        }

        // Include DMS link if file was uploaded
        if ($dmsLink) {
            $prompt .= "Dokumen sumber telah diunggah ke DMS dan dapat diakses di: " . $dmsLink . "\n";
            $prompt .= "Jika pengguna meminta link dokumen, gunakan link di atas.\n\n";
        }

        $prompt .= "Kondisi kuis SAAT INI (format minimalis JSON):\n"
            . $contextJson . "\n\n";

        $currentSetup = $quiz['setupTraining'] ?? null;
        if (is_array($currentSetup) && !empty($currentSetup)) {
            $prompt .= "Pengaturan kuis SAAT INI (setupTraining):\n"
                . json_encode($currentSetup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        }

        if ($transcript !== '') {
            $prompt .= "Riwayat percakapan sejauh ini:\n" . $transcript . "\n";
        }

        $prompt .= "Instruksi terbaru pengguna:\n" . ($instruction !== '' ? $instruction : '(tidak ada)') . "\n\n"
            . "Kembalikan HANYA JSON valid dengan struktur berikut (field opsional boleh dihilangkan):\n"
            . "{\n"
            . "  \"reply\": \"balasan singkat & ramah untuk pengguna, pakai bahasa yang sama dengan pengguna\",\n"
            . "  \"title\": \"judul kuis (hanya jika berubah)\",\n"
            . "  \"quizzes\": [\n"
            . "    { \"q\": \"[Label lengkap soal, termasuk penomoran jika ada, contoh: \\\"1.\\\\tApa itu X?\\\" atau tanpa nomor]\", \"options\": { \"A\": \"[opsi]\" }, \"exp\": \"[penjelasan atau kosong]\", \"ans\": \"[Huruf kunci atau array huruf]\" }\n"
            . "  ],\n"
            . "  \"setupTraining\": { \"[key pengaturan]\": \"[nilai]\" },\n"
            . "  \"share\": { \"summary\": \"usulan berbagi dalam bahasa manusia\", \"emails\": [], \"isMainMenu\": false, \"selectedSharedMenu\": \"\", \"menuIcon\": \"\" }\n"
            . "}\n\n"
            . "ATURAN KETAT:\n"
            . "1. Selalu sertakan \"reply\". Jika tidak ada perubahan soal, JANGAN sertakan \"quizzes\" (biar tidak menimpa yang ada).\n"
            . "2. Field \"q\" berisi LABEL LENGKAP soal (termasuk penomoran seperti \"1.\\t\" jika ada). Pengguna bisa meminta Anda mengubah format label (misal: hapus penomoran, ganti format, dll). Pertahankan format yang diminta pengguna.\n"
            . "3. \"quizzes\" mengikuti aturan yang sama dengan ekstraksi dokumen: kunci opsi dinamis (A,B,C,...), bilingual dipisah escape \\n (baris 1 = Indonesia, baris 2 = Inggris), dan HANYA field q & exp yang boleh memakai tag <i>...</i> untuk baris Inggris. Options harus teks polos.\n"
            . "4. \"setupTraining\" hanya boleh berisi key berikut: defaultTypeChoice (\"multiple-radio\"|\"multiple-checkbox\"), defaultNumberOfChoice, showResult (bool), randomizeQuestion (bool), maxQuestionCount (int), skipNextButtonMedia (bool), showRightKeysAnswer (bool), showRightKeysAnswerLocation (\"end\"|\"each\"), setUpTimer (bool), timerEveryQuestion (bool), hourTimer (int), minTimer (int), secTimer (int), minPass (int), startQuiz, endQuiz.\n"
            . "5. \"share\" SIFATNYA USULAN saja. Jangan pernah mengubah soal/setup karena permintaan berbagi. Untuk peran (roles) cukup jelaskan di \"summary\".\n"
            . "6. Output JSON mentah tanpa markdown atau teks tambahan.\n";

        // Add specific instruction for material type
        if ($uploadType === 'material') {
            $prompt .= "7. Karena dokumen adalah materi referensi, JANGAN sertakan \"quizzes\" kecuali pengguna secara eksplisit meminta untuk membuat soal dari materi tersebut.\n";
        }

        $aiData = $this->askNineRouterJson($prompt);

        $response = [
            'reply' => $aiData['reply'] ?? 'Permintaan diproses.',
            'quiz' => null,
            'setupTraining' => null,
            'share' => null,
        ];

        // Only apply quiz changes if uploadType is 'questions' OR if AI explicitly returned quizzes
        // (user might have asked to generate questions from material)
        if (!empty($aiData['quizzes']) && is_array($aiData['quizzes'])) {
            $patched = $this->buildQuizFromAi([
                'title' => $aiData['title'] ?? ($quiz['title'] ?? 'AI Generated Quiz'),
                'quizzes' => $aiData['quizzes'],
            ], false);

            // Pertahankan blok HTML (materi/teks pengantar) pada posisi semula,
            // karena konteks minimalis tidak menyertakannya sehingga AI tidak
            // bisa mengembalikannya. ans/exp ikut disisipkan agar tetap selaras
            // dengan indeks forms (frontend mengindeks jawaban per posisi form).
            $htmlRows = [];
            foreach (($quiz['forms'] ?? []) as $i => $form) {
                if (($form['type'] ?? '') === 'html') {
                    $htmlRows[] = ['index' => $i, 'row' => $form];
                }
            }
            $offset = 0;
            foreach ($htmlRows as $html) {
                $pos = min($html['index'] + $offset, count($patched['forms']));
                array_splice($patched['forms'], $pos, 0, [$html['row']]);
                array_splice($patched['ans'], $pos, 0, [""]);
                array_splice($patched['exp'], $pos, 0, ["-"]);
                $offset++;
            }

            $response['quiz'] = $patched;
        }

        if (!empty($aiData['setupTraining']) && is_array($aiData['setupTraining'])) {
            $response['setupTraining'] = $aiData['setupTraining'];
        }

        if (!empty($aiData['share']) && is_array($aiData['share'])) {
            $response['share'] = $aiData['share'];
        }

        return $response;
    }

    /**
     * Decode JSON hasil AI dengan jaring pengaman: jika ada control character yang
     * belum tertangkap sehingga decode gagal dengan JSON_ERROR_CTRL_CHAR, bersihkan
     * semua byte non-printable (\x00-\x1F, \x7F-\x9F) lalu retry. Retry juga terapkan
     * pembersihan BOM & nbsp untuk kasus input yang lolos.
     */
    private function decodeAiJson(string $jsonString)
    {
        $decoded = json_decode($jsonString, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (json_last_error() !== JSON_ERROR_CTRL_CHAR) {
            return $decoded;
        }

        // Self-sufficient cleanup: decodeAiJson membersihkan sendiri (tidak bergantung
        // kode pemanggil) agar kalau jalan pada versi/servis lama pun tetap aman.
        $aggressive = $jsonString;
        $aggressive = str_replace(["\r\n", "\r", "\n", "\t"], " ", $aggressive);
        $aggressive = preg_replace('/[\x00-\x1F\x7F]/', '', $aggressive);
        $aggressive = preg_replace('/[\xC2][\x80-\x9F]/', '', $aggressive);
        \Log::warning("JSON AI mengandung control character, dilakukan aggressive cleanup.");

        $retry = json_decode($aggressive, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $retry;
        }

        // Bintang terakhir: buang SETIAP byte di luar printable-ASCII (0x20-0x7E).
        // Byte control/UTF-8 multibyte yang tersisa dihapus; strukturnya ({}:,")
        // adalah printable-ASCII sehingga JSON tetap bisa didecode.
        $final = str_replace(["\r\n", "\r", "\n", "\t"], " ", $jsonString);
        $final = preg_replace('/[\x00-\x1F\x7F-\xFF]/', '', $final);
        \Log::warning("JSON AI masih berisi byte bermasalah, dilakukan byte-level cleanup (ASCII-only).");

        $retry2 = json_decode($final, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $retry2;
        }

        // Diagnostik definitif: tampilkan HEX byte tersisa yang masih salah, agar
        // root cause terlihat persis, bukan menebak.
        $hex = bin2hex($final);
        \Log::error("PayLoad_hex: " . $hex);
        return $retry2;
    }

    /**
     * Bersihkan label opsi untuk dirender sebagai teks polos (q-option-group TIDAK
     * render HTML). Buang tag <i>/</i><br> (jika model kadung memakainya), dan ubah
     * newline rill hasil decode \n menjadi pemisah teks ' / ' agar tampil rapi.
     */
    private function cleanOptionLabel($text): string
    {
        $s = trim((string) $text);
        $s = preg_replace('/<\/?(i|em|b|strong|br|span)[^>]*>/i', '', $s);
        $s = preg_replace('/\s*\n+\s*/', ' / ', $s);
        return $s;
    }

    /**
     * Pisahkan teks bilingual ID \\n EN (baris kedua = EN setelah escape \\n yang sudah
     * jadi newline rill hasil json_decode). Baris kedua dibungkus <i>...</i> dan dipisah
     * <br>. Hanya untuk field yang dirender via v-html (pertanyaan & penjelasan).
     * Tidak menyentuh teks satu bahasa dan tidak mengubah yang sudah punya <i>.
     */
    private function italicizeSecondLang(string $text): string
    {
        if ($text === '' || str_contains($text, '<i>')) {
            return $text;
        }
        // Baris kedua ditandai newline rill (0x0A) hasil decode escape \n.
        if (preg_match('/^([^\n]*)\n+(.*)$/us', $text, $m)) {
            return $m[1] . '<br><i>' . $m[2] . '</i>';
        }
        return $text;
    }
}
