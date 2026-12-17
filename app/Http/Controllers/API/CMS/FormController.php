<?php

namespace App\Http\Controllers\API\CMS;

use App\Http\Controllers\API\PORTAL\BaseController as BaseController;
use App\Models\CMS\FormAnswerUserDet;
use App\Models\CMS\FormLogicsDet;
use App\Models\PORTAL\PortalApp;
use App\Models\PORTAL\PortalRoleAppMap;
use App\Models\PORTAL\PortalRoleUserMap;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Excel;

use App\Models\CMS\FormMaster;
use App\Models\CMS\FormMultiDet;
use App\Models\CMS\FormAnswerDet;
use App\Models\CMS\FormMasterTitle;
use App\Models\CMS\FormSetupDet;
use App\Models\CMS\CmsFormDraft;
use App\Models\CMS\FormShareDet;
use App\Models\CMS\FormAMSMapDet;
use App\Models\CMS\FormSubmission;
use App\Models\CMS\FormSubmissionItem;
use App\Models\CMS\FormSubmissionArtifact;
use App\Models\TICKETING\Ticket;
use App\Services\CMS\FormApprovalReconciler;
use App\Services\TICKETING\TicketService;
use App\Models\PORTAL\PortalNotif;
use App\Models\PORTAL\PortalGencode;
use App\Models\MRS\MRSReportMstr;
use App\Support\SqlDialect;

use App\Http\Requests\MRS\ReportCreateRequest;
use App\Traits\CMS\FormsTraits;
use App\Traits\AMS\ApprovalActionTraits;
use App\Http\Requests\AMS\ApprovalRunningApproveActionRequest;
use App\imports\CMS\importBulkAnswers;

class FormController extends BaseController
{
    use FormsTraits, ApprovalActionTraits;
    public function __construct()
    {
        // Increase script execution time for heavy queries
        set_time_limit(1800); // 30 minutes, adjust as needed
        ini_set('max_execution_time', 1800);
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
     * Lightweight list of forms/quizzes by type. Returns only headers (id, title,
     * status, tags, created_at) without the heavy forms/details data. Use this
     * for list dialogs; fetch full details via viewByID when an item is selected.
     */
    public function indexByType($type = 'forms')
    {
        $flag = 0;
        if ($type === 'quiz') {
            $flag = 1;
        } elseif ($type === 'page') {
            $flag = 2;
        } elseif ($type === 'post') {
            $flag = 3;
        }

        $data = FormMasterTitle::where('cfmt_quiz_flag', $flag)
            ->orderBy('created_at', 'desc')
            ->get(['id', 'cfmt_title', 'cfmt_status', 'cfmt_year', 'created_at']);

        $data = $this->attachFormTags($data);

        $hasil = [];
        foreach ($data as $item) {
            $hasil[] = [
                'label' => $item->cfmt_title,
                'value' => [
                    'id' => $item->id,
                    'title' => $item->cfmt_title,
                    'status' => $item->cfmt_status ?: 'draft',
                    'year' => $item->cfmt_year,
                    'created_at' => $item->created_at,
                    'tags' => $item->tags ?? [],
                ],
                'status' => $item->cfmt_status ?: 'draft',
                'year' => $item->cfmt_year,
                'created_at' => $item->created_at,
            ];
        }

        return response([
            'status' => count($hasil) > 0,
            'type' => $type,
            'flag' => $flag,
            'data' => $hasil,
        ]);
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
        $data = $request->forms;

        $insertMaster = FormMasterTitle::updateOrCreate([
            'id' => $request->idRef
        ], [
            'p_u_username' => $request->header('username'),
            'cfmt_title' => $request->title,
            'cfmt_quiz_flag' => (int) $request->isQuiz,
            'cfmt_status' => $request->input('status', 'draft'),
            'cfmt_year' => $request->input('year', null),
        ]);

        // This is for Frontpage posts and pages
        if ($request->isQuiz == 2 || $request->isQuiz == 3) {
            PortalGencode::updateOrCreate([
                'pgm_code' => 'URL_PAGE_GEN',
                'pgm_value' => $insertMaster->id,
            ], [
                'pgm_code' => 'URL_PAGE_GEN',
                'pgm_value' => $insertMaster->id,
                'pgm_desc' => $this->resolvePageSlug($request->slug ?? null, $request->title, $insertMaster->id),
                'pgm_desc2' => $request->desc ?? '',
                'pgm_created_by' => $request->header('username'),
            ]);
        }

        // Page-as-post (option 2): a Page (flag 2) can opt into the posts feed
        // while remaining a Page. Needs the FP_INCLUDE_IN_FEED marker, its
        // categories (FP_TAGS_LIST) and a publish date (FP_PUBLISH_POSTS).
        if ((int) $request->isQuiz === 2 && $request->has('feedInclude')) {
            $pageId = $insertMaster->id;

            if ($request->boolean('feedInclude')) {
                PortalGencode::where('pgm_code', 'FP_INCLUDE_IN_FEED')
                    ->where('pgm_value', $pageId)
                    ->forceDelete();

                PortalGencode::create([
                    'pgm_code' => 'FP_INCLUDE_IN_FEED',
                    'pgm_value' => $pageId,
                    'pgm_value2' => '1',
                    'pgm_desc' => 'Include page in posts feed',
                    'pgm_created_by' => $request->header('username'),
                ]);
            } else {
                PortalGencode::where('pgm_code', 'FP_INCLUDE_IN_FEED')
                    ->where('pgm_value', $pageId)
                    ->forceDelete();
            }

            // Categories for the feed (same table posts use).
            PortalGencode::where('pgm_code', 'FP_TAGS_LIST')
                ->where('pgm_value', $pageId)
                ->forceDelete();

            $feedCategories = array_values(array_unique(array_filter(
                (array) $request->input('feedCategories', []),
                function ($cat) {
                    return $cat !== null && $cat !== '' && $cat !== 'all';
                }
            )));

            foreach ($feedCategories as $cat) {
                PortalGencode::create([
                    'pgm_code' => 'FP_TAGS_LIST',
                    'pgm_value' => $pageId,
                    'pgm_value2' => $cat,
                    'pgm_desc' => 'Tags assignment',
                    'pgm_created_by' => $request->header('username'),
                ]);
            }

            // Publishing is intentionally NOT automatic. A newly included page
            // has no FP_PUBLISH_POSTS row, so it starts UNPUBLISHED and hidden
            // from published feeds. Publishing is done from the "Published"
            // toggle in Post Management (fpmanager/publishPost), which writes
            // FP_PUBLISH_POSTS and sends the subscriber notifications. Saving a
            // page here does not change an existing publish state (avoids
            // unpublishing a live post / duplicate notifications on re-publish).
        }

        // Form-level category tags (Create Forms Content). Forms keep their own
        // vocabulary (CMS_FORM_TAGS) and assignment list (CMS_FORM_TAGS_LIST),
        // fully separate from the front page's FP_POST_TAGS/FP_TAGS_LIST.
        if ($request->has('tags') && is_array($request->tags)) {
            PortalGencode::where('pgm_code', 'CMS_FORM_TAGS_LIST')
                ->where('pgm_value', $insertMaster->id)
                ->delete();

            $cleanTags = array_values(array_unique(array_filter($request->tags, function ($tag) {
                return $tag !== null && $tag !== '';
            })));

            foreach ($cleanTags as $tag) {
                PortalGencode::create([
                    'pgm_code' => 'CMS_FORM_TAGS_LIST',
                    'pgm_value' => $insertMaster->id,
                    'pgm_value2' => $tag,
                    'pgm_desc' => 'Form tags assignment',
                    'pgm_created_by' => $request->header('username'),
                ]);
            }
        }

        if (isset($request->idRef) && !empty($request->idRef)) {
            // FormMaster::where('cfmt_id', $request->idRef)->delete();
        }

        $persistSetup = isset($request->setupTraining) && is_array($request->setupTraining);

        if ($persistSetup) {
            // Pages/posts and quizes have different setup stores. The newly
            // created master id is used — older code required `idRef`, which
            // meant setup chosen on a brand-new page was never persisted.
            $setupId = !empty($request->idRef) ? $request->idRef : $insertMaster->id;

            // If a field was deleted/recreated, its ID changes. Reconcile the
            // saved history columns by label/type before persisting the setup
            // or rebuilding the MRS history report.
            $this->reconcileHistoryTableList($request, $setupId);

            // FormSetupDet::where('cfmt_id', $setupId)->delete();
            $cekSetup = FormSetupDet::where('cfmt_id', $setupId)->first();

            if ($request->isQuiz == 1 && !empty($request->setupTraining)) {
                FormSetupDet::updateOrCreate([
                    'cfmt_id' => $setupId,
                ], [
                    'cfmt_id' => $setupId,
                    'cfsd_res_show' => $request->setupTraining['showResult'],
                    'cfsd_ans_show' => $request->setupTraining['showRightKeysAnswer'],
                    'cfsd_rand_quest' => $request->setupTraining['randomizeQuestion'],
                    'cfsd_ans_loc' => $request->setupTraining['showRightKeysAnswerLocation'],
                    'cfsd_timer' => $request->setupTraining['setUpTimer'],
                    'cfsd_timer_quest' => $request->setupTraining['timerEveryQuestion'],
                    'cfsd_hours' => $request->setupTraining['hourTimer'],
                    'cfsd_min' => $request->setupTraining['minTimer'],
                    'cfsd_sec' => $request->setupTraining['secTimer'],
                    'cfsd_min_pass' => $request->setupTraining['minPass'],
                    'cfsd_start_quiz' => $request->setupTraining['startQuiz'],
                    'cfsd_end_quiz' => $request->setupTraining['endQuiz'],
                    'cfsd_real_start_quiz' => empty($cekSetup) ? $request->setupTraining['startQuiz'] : $cekSetup->cfsd_real_start_quiz,
                    'cfsd_real_end_quiz' => empty($cekSetup) ? $request->setupTraining['endQuiz'] : $cekSetup->cfsd_real_end_quiz,
                    'cfsd_quest_limit' => $request->setupTraining['maxQuestionCount'],
                    'cfsd_skip_next_btn_media_done' => $request->setupTraining['maxQuestionCount']
                ]);

                    if ($request->isQuiz == 2) {
                        PortalGencode::updateOrCreate([
                            'pgm_code' => 'URL_PAGE_GEN',
                            'pgm_value' => $setupId,
                        ], [
                            'pgm_code' => 'URL_PAGE_GEN',
                            'pgm_value' => $setupId,
                            'pgm_desc' => $this->resolvePageSlug($request->slug ?? null, $request->title, $setupId),
                            'pgm_created_by' => $request->header('username'),
                        ]);
                    }
            } else {
                foreach ($request->setupTraining as $key => $valueSetup) {
                    PortalGencode::updateOrCreate([
                        'pgm_code' => 'FORMS_SETUP',
                        'pgm_value' => $setupId,
                        'pgm_desc' => $key,
                    ], [
                        'pgm_code' => 'FORMS_SETUP',
                        'pgm_value' => $setupId,
                        'pgm_value2' => is_array($valueSetup) ? json_encode($valueSetup) : $valueSetup,
                        'pgm_desc' => $key,
                        'pgm_desc2' => $request->desc ?? '',
                        'pgm_created_by' => $request->header('username'),
                    ]);

                    if ($key === 'isHistory' && $valueSetup == true) {
                        // If isHistory is true, then we need to create a new table for history
                        $cekDefID = PortalGencode::where('pgm_code', 'MRS_DB_MSTR_DEF_ID')
                            ->first();

                        $getReport = MRSReportMstr::where('mrm_url_gen', 'cms')
                            // ->where('mrm_name', $request->title . ' History')
                            ->whereRaw(SqlDialect::castText('mrm_query', 'sqlsrv_mrs') . ' = ' . SqlDialect::castText('?', 'sqlsrv_mrs'), [$setupId])
                            ->where('mrm_url_gen', 'cms')
                            ->first();

                        $checkSetup = $this->getSetupFormsForForm($setupId);
                        // return $checkSetup;
                        if (($checkSetup['isRPA'] ?? 0) == 1) {
                            $descUrl = 'rpa';
                        } else {
                            $descUrl = 'cms';
                        }

                        if (($checkSetup['isApproval'] ?? 0) == 1) {
                            $descUrl .= '|approval';
                        }

                        $header = [
                            'p_u_username' => $request->header('username'),
                            'mdm_id' => $cekDefID->pgm_value,
                            'mrm_name' => $request->title . ' History',
                            'mrm_db' => 'STX_CMS',
                            'mrm_table' => 'cms_form_ans_user_det',
                            'mrm_query' => strval($request->idRef),
                            'mrm_url_gen' => $descUrl,
                        ];

                        if ($getReport) {
                            $header['id'] = $getReport->id;
                        }

                        $getDataForDet = $this->showHistory(new Request([
                            'histTableList' => $request->setupTraining['historyTableList']
                        ]), $request->idRef);
                        // Decode the response content to access data
                        $responseData = json_decode($getDataForDet->getContent(), true);

                        $det = [];
                        if (isset($responseData['data']['columns'])) {
                            foreach ($request->setupTraining['historyTableList'] as $keyCol => $valueCol) {
                                $det[] = [
                                    'field' => $valueCol['name'],
                                    'label' => $valueCol['label'],
                                    'active' => $valueCol['isVisible'],
                                    'sortable' => $valueCol['isSortable'],
                                    'filterable' => $valueCol['isFiltered'],
                                    'exported' => $valueCol['isExportable'] ?? false,
                                    'type' => 'text',
                                ];
                            }
                        }

                        app('App\Http\Controllers\API\MRS\ReportController')->directStore(new Request(['header' => $header, 'det' => $det]));
                    }
                }
            }
        }

        // Setup Share forms - fixed: support role IDs, allow main-menu without shareForms, and create role mappings - keep link stable
        $isMainMenu = !empty($request->shareFormsIsMainMenu) && $request->shareFormsIsMainMenu;
        $existingLink = null;
        if (!empty($request->idRef)) {
            $existingLink = FormShareDet::where('cfmt_id', $request->idRef)->value('cfsd_gen_link');
            if (!$existingLink) {
                $existingApp = PortalApp::where('am_app_code', 'FRM-' . $request->idRef)->first();
                if ($existingApp && preg_match('/linkID=([A-Za-z0-9]+)/', $existingApp->am_app_url, $m)) $existingLink = $m[1];
            }
        }
        $randomString = $existingLink ?: Str::random(30);
        $roleIdsForMenu = [];
        if (isset($request->shareFormsRoleID) && is_array($request->shareFormsRoleID) && count($request->shareFormsRoleID) > 0) {
            $roleIdsForMenu = array_values(array_unique(array_filter($request->shareFormsRoleID)));
        } elseif ($isMainMenu && isset($request->shareForms) && is_array($request->shareForms)) {
            // Menu access is role-based. If users were shared directly, map
            // their roles too; otherwise the PortalApp exists but nobody sees
            // it in the Apps menu.
            foreach ($request->shareForms as $u) {
                $map = PortalRoleUserMap::where('u_username', $u)->first();
                if ($map && !in_array($map->rm_role_id, $roleIdsForMenu)) $roleIdsForMenu[] = $map->rm_role_id;
            }
        }

        if ($isMainMenu && empty($roleIdsForMenu)) {
            $ownerRole = PortalRoleUserMap::where('u_username', $request->header('username'))->first();
            if ($ownerRole && !in_array($ownerRole->rm_role_id, $roleIdsForMenu)) {
                $roleIdsForMenu[] = $ownerRole->rm_role_id;
            }
        }

        if (isset($request->shareForms) && !empty($request->idRef) && is_array($request->shareForms) && count($request->shareForms) > 0) {
            foreach ($request->shareForms as $keyShare => $valueShare) {
                $cekIDRoles = PortalRoleUserMap::where('u_username', $valueShare)->first();
                $roleIdForShare = '';
                if (!empty($request->shareFormsIsRoles) && $request->shareFormsIsRoles) {
                    if (!empty($roleIdsForMenu)) {
                        $roleIdForShare = $roleIdsForMenu[0];
                    } else {
                        $roleIdForShare = $cekIDRoles ? $cekIDRoles->rm_role_id : '';
                    }
                }
                FormShareDet::updateOrCreate([
                    'cfmt_id' => $request->idRef,
                    'cfsd_to' => $valueShare,
                ], [
                    'cfmt_id' => $request->idRef,
                    'p_u_username' => $request->header('username'),
                    'cfsd_to' => $valueShare,
                    'cfsd_gen_link' => $randomString,
                    'cfsd_role_id' => $roleIdForShare,
                    'cfsd_is_menu' => $isMainMenu ? 1 : 0
                ]);

                if (!$isMainMenu) {
                    $notifPayload = [
                        'p_u_username' => $request->header('username'),
                        'pnm_to_users' => $valueShare,
                        'pnm_title' => $request->isQuiz == true ? 'Training / Quiz' : 'Important Notice',
                        'pnm_content' => $request->isQuiz == true
                            ? 'You have a new Training / Quiz : <b>' . $request->title . '</b>, please do it before expired !'
                            : 'You have new information about <b>' . $request->title . '</b>',
                        'pnm_action_url' => $request->isQuiz == true
                            ? 'TOS/Quiz/showLiveForms'
                            : 'TOS/Quiz/showLiveForms',
                        'pnm_hash_id_location' => $randomString,
                        'pnm_start_date' => is_array($request->setupTraining)
                            ? ($request->setupTraining['startQuiz'] ?? date('Y-m-d'))
                            : date('Y-m-d'),
                        'pnm_end_date' => is_array($request->setupTraining)
                            ? ($request->setupTraining['endQuiz'] ?? null)
                            : null,
                        'pnm_notif_loc' => 'portal',
                    ];

                    // Idempotent: exactly one portal notification per recipient +
                    // shared form link. Re-saving a quiz must UPDATE the existing
                    // notification, not create a new one (was PortalNotif::create
                    // on every save -> duplicates on the Training List).
                    $existingNotifs = PortalNotif::where('pnm_to_users', $valueShare)
                        ->where('pnm_hash_id_location', $randomString)
                        ->where(function ($q) {
                            $q->where('pnm_notif_loc', 'portal')
                                ->orWhereNull('pnm_notif_loc');
                        })
                        ->orderByDesc('id')
                        ->get();

                    if ($existingNotifs->isNotEmpty()) {
                        $keep = $existingNotifs->first();
                        $keep->update($notifPayload);

                        // Remove duplicates left behind by previous saves.
                        $duplicateIds = $existingNotifs->skip(1)->pluck('id')->all();
                        if (!empty($duplicateIds)) {
                            PortalNotif::whereIn('id', $duplicateIds)->delete();
                        }
                    } else {
                        PortalNotif::create($notifPayload);
                    }
                }
            }
        }

        if ($isMainMenu && !empty($request->idRef)) {
            $appInsert = PortalApp::updateOrCreate([
                'am_app_code' => 'FRM-' . $request->idRef,
            ], [
                'u_username' => $request->header('username'),
                'am_app_code' => 'FRM-' . $request->idRef,
                'am_app_name' => $request->title,
                'am_app_desc' => $request->title,
                'am_app_url' => 'CMS/formsAsApps?linkID=' . $randomString,
                'am_app_icon' => $request->shareFormsMenuIcon,
                'am_app_parent' => $request->selectedSharedMenu,
                'am_local_form' => 1
            ]);

            $menuCode = $request->selectedSharedMenu ?: null;
            $ancestorApps = [];
            $cursorCode = $menuCode;
            $guard = 0;
            while (!empty($cursorCode) && $guard < 20) {
                $cursor = PortalApp::where('am_app_code', $cursorCode)->first();
                if (!$cursor) {
                    break;
                }
                $ancestorApps[] = $cursor;
                $cursorCode = $cursor->am_app_parent;
                $guard++;
            }

            foreach ($roleIdsForMenu as $rid) {
                // Preserve the real menu hierarchy for every ancestor. The old
                // code forced the selected menu to am_app_parent = null, which
                // flattened that app in the role's tree and scrambled its
                // mappings.
                foreach ($ancestorApps as $ancestor) {
                    PortalRoleAppMap::updateOrCreate([
                        'rm_role_id' => $rid,
                        'am_app_id' => $ancestor->am_app_code,
                    ], [
                        'u_username' => $request->header('username'),
                        'rm_role_id' => $rid,
                        'am_app_id' => $ancestor->am_app_code,
                        'am_app_parent' => $ancestor->am_app_parent
                    ]);
                }

                PortalRoleAppMap::updateOrCreate([
                    'rm_role_id' => $rid,
                    'am_app_id' => $appInsert->am_app_code,
                ], [
                    'u_username' => $request->header('username'),
                    'rm_role_id' => $rid,
                    'am_app_id' => $appInsert->am_app_code,
                    'am_app_parent' => $menuCode
                ]);
            }

            // Saving the share dialog is authoritative for this form's app:
            // roles that are no longer selected must lose access instead of
            // accumulating stale mappings.
            if (!empty($roleIdsForMenu)) {
                PortalRoleAppMap::where('am_app_id', $appInsert->am_app_code)
                    ->whereNotIn('rm_role_id', $roleIdsForMenu)
                    ->delete();
            }
            if (!FormShareDet::where('cfsd_gen_link', $randomString)->exists()) {
                FormShareDet::updateOrCreate([
                    'cfmt_id' => $request->idRef,
                    'cfsd_to' => $request->header('username'),
                ], [
                    'cfmt_id' => $request->idRef,
                    'p_u_username' => $request->header('username'),
                    'cfsd_to' => $request->header('username'),
                    'cfsd_gen_link' => $randomString,
                    'cfsd_role_id' => $roleIdsForMenu[0] ?? '',
                    'cfsd_is_menu' => 1
                ]);
            }
        }

        if (!empty($request->idRef)) {
            // Collect ids that correspond to REAL FormMaster rows for this page:
            // top-level items, plus children of 'row' (the only type that
            // stores children as separate rows). Nested children of
            // columns/carousel live inside the parent's JSON content, so they
            // must NOT be treated as rows — otherwise a stale nested id can
            // keep a deleted top-level row alive.
            $formsForExtract = json_decode(json_encode($request->forms), true);

            $getListUpdatedID = [];
            $collectRowIds = function ($items) use (&$getListUpdatedID, &$collectRowIds) {
                if (!is_array($items)) {
                    return;
                }
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    if (isset($item['id']) && is_numeric($item['id'])) {
                        $getListUpdatedID[] = (int) $item['id'];
                    }
                    if (($item['type'] ?? '') === 'row' && isset($item['content']) && is_array($item['content'])) {
                        $collectRowIds($item['content']);
                    }
                }
            };
            $collectRowIds($formsForExtract);

            if (count($getListUpdatedID) > 0) {
                FormMaster::where('cfmt_id', $insertMaster->id)
                    ->whereNotIn('id', $getListUpdatedID)
                    ->delete();
                FormAnswerDet::where('cfm_id', $insertMaster->id)
                    ->whereNotIn('cfmd_id', $getListUpdatedID)
                    ->delete();

                FormLogicsDet::where('cfm_id', $insertMaster->id)
                    ->whereNotIn('id', $getListUpdatedID)
                    ->delete();
            }
        }

        $hasil = [];
        $listPage = [];

        $position = 0;
        foreach ($data as $key => $value) {
            // $listPage[] = $value['seq_name'];
            // The forms array order is authoritative after drag/reorder or
            // insertion. Renumber every top-level block so reordering actually
            // persists and a newly inserted row never shares a seq_name with
            // its neighbour.
            $value['seq_name'] = ++$position;

            $hasil[] = $this->storingForms(
                $value,
                $request->header('username'),
                isset($request->ans) ? $request->ans : [],
                isset($request->exp) ? $request->exp : [],
                $insertMaster->id,
                0,
                $key,
            );

            $listValForSubscribers = [];
            if ($request->has('tags') && !empty($request->tags)) {
                app('App\Http\Controllers\API\PORTAL\FrontPageController')->saveTags(new Request([
                    'id' => $insertMaster->id,
                    'tags' => $request->tags,
                    'username' => $request->header('username'),
                ]));

                foreach ($request->tags as $key => $valueCat) {
                    $listValForSubscribers[] = ['type' => 'categories', 'value' => $valueCat, 'user_id' => $request->header('username')];
                }
            }

            if ($request->has('hashtags') && !empty($request->hashtags)) {
                app('App\Http\Controllers\API\PORTAL\FrontPageController')->saveHashTags(new Request([
                    'id' => $insertMaster->id,
                    'hashtags' => $request->hashtags,
                    'username' => $request->header('username'),
                ]));

                foreach ($request->tags as $key => $valueCat) {
                    $listValForSubscribers[] = ['type' => 'tags', 'value' => $valueCat, 'user_id' => $request->header('username')];
                }
            }

            $listValForSubscribers[] = ['type' => 'users', 'value' => $request->header('username'), 'user_id' => $request->header('username')];
        }

        return $this->handleResponse([
            'insert' => $hasil,
            'id' => $insertMaster->id,
        ], 'Data Found !');
        // return response($hasil);
    }

    public function storeAnswers(Request $request)
    {
        $formTitle = FormMasterTitle::find($request->id);
        $username = $request->has('username') ? $request->username : $request->header('username');
        $status = $formTitle->cfmt_status ?? null;

        $setup = $this->getSetupFormsForForm($request->id);
        $listOn = in_array(
            $setup['specificUserSetViewHistory'] ?? null,
            [true, 1, '1', 'true'],
            true
        );

        $memberBypass = false;
        if ($listOn) {
            $list = is_array($setup['listSpecificUserRoleSetViewHistory'] ?? null)
                ? $setup['listSpecificUserRoleSetViewHistory']
                : [];

            if (($setup['userView'] ?? 'user') === 'role') {
                $roleId = $request->header('roleid');
                $memberBypass = collect($list)->contains(function ($r) use ($roleId) {
                    return (string) $r === (string) $roleId;
                });
            } else {
                $memberBypass = collect($list)->contains(function ($u) use ($username) {
                    return strtolower(trim((string) $u)) === strtolower(trim((string) $username));
                });
            }
        }

        if ($formTitle && ($status === 'draft' || $status === 'closed') && !$memberBypass) {
            return $this->handleError('This form is ' . ($status ?: 'draft') . ' and not accepting responses.', []);
        }

        if (!$memberBypass) {
            $connectedMRS = $this->getConnectedMRS((string) $request->id);
            if (!empty($connectedMRS) && !empty($connectedMRS->id)) {
                $periodRow = PortalGencode::where('pgm_code', 'MRS_FORM_PERIOD')
                    ->whereRaw(SqlDialect::castText('pgm_value', 'sqlsrv') . ' = ?', [(string) $connectedMRS->id])
                    ->whereRaw(SqlDialect::castText('pgm_value2', 'sqlsrv') . ' = ?', [(string) $username])
                    ->first();
                if (!empty($periodRow) && !empty($periodRow->pgm_value3)) {
                    $period = json_decode($periodRow->pgm_value3, true);
                    if (!empty($period['from']) && !empty($period['to'])) {
                        $now = now()->format('Y-m-d H:i');
                        $toBound = strlen($period['to']) <= 10 ? $period['to'] . ' 23:59:59' : $period['to'];
                        if ($now < $period['from'] || $now > $toBound) {
                            return $this->handleError('This form is outside the active period.', []);
                        }
                    }
                }
            }
        }

        if ((int) ($setup['isApproval'] ?? 0) === 1) {
            $awaitingSubmission = FormSubmission::query()
                ->where('cfm_id', (int) $request->id)
                ->where('username', $username)
                ->where('status', FormSubmission::STATUS_AWAITING_APPROVAL)
                ->exists();

            if ($awaitingSubmission) {
                return $this->handleError(
                    'This submission is waiting for approval. You cannot edit or resubmit it until it is approved or rejected.',
                    [],
                    422
                );
            }
        }

        if ($formTitle && $formTitle->cfmt_quiz_flag !== 1) {
            $checkSetup = $this->getSetupFormsForForm($request->id);
            $addPeriod = isset($checkSetup['addPeriod']) && ($checkSetup['addPeriod'] === true || $checkSetup['addPeriod'] == 1 || $checkSetup['addPeriod'] === '1');

            if ($addPeriod) {
                $now = now()->format('Y-m-d H:i');
                $start = $checkSetup['startQuiz'] ?? null;
                $end = $checkSetup['endQuiz'] ?? null;

                if (!empty($start) && $now < $start) {
                    return $this->handleError('This form is not yet available.', []);
                }
                if (!empty($end) && $now > $end) {
                    return $this->handleError('This form is no longer available. The deadline has passed.', []);
                }
            }
        }

        $submitUsername = $request->has('username')
            ? $request->username
            : $request->header('username');

        $maxBatch = FormAnswerUserDet::withTrashed()
            ->where('cfm_id', $request->id)
            ->where('p_u_username', $submitUsername)
            ->max('cfaud_batch');

        $needStores = true;

        $nextID = empty($maxBatch) ? 1 : ((int) $maxBatch) + 1;

        // Explicit batch_id is reserved for editing an existing submission.
        if ($request->has('batch_id') && !empty($request->batch_id)) {
            $nextID = $request->batch_id;
        } elseif ($request->filled('reuse_batch_id')) {
            // Retrying a draft (after a failed/rejected attempt) reuses the same
            // batch instead of stacking duplicate rows in the history table.
            $nextID = (int) $request->reuse_batch_id;
        }

        $checkSetup = $this->getSetupFormsForForm($request->id);
        $ans = $request->ans;
        if (!is_array($ans)) {
            $ans = [];
        }

        // Build canonical → live ID mapping from historyTableList (by label)
        $canonicalToLive = [];
        if (isset($checkSetup['historyTableList']) && is_array($checkSetup['historyTableList'])) {
            $liveFormFields = FormMaster::where('cfmt_id', $request->id)
                ->where('cfm_type', 'form')
                ->get();
            foreach ($checkSetup['historyTableList'] as $histField) {
                if (!isset($histField['forms']['id'])) continue;
                $canonicalId = $histField['forms']['id'];
                $canonicalLabel = trim($histField['forms']['content']['label'] ?? $histField['label'] ?? '');
                if (!$canonicalLabel) continue;

                // Find matching live field by label
                $liveField = $liveFormFields->first(function ($field) use ($canonicalLabel) {
                    $content = json_decode($field->cfm_content, true);
                    $liveLabel = trim($content['label'] ?? '');
                    return $liveLabel === $canonicalLabel;
                });

                if ($liveField) {
                    $canonicalToLive[$canonicalId] = $liveField->id;
                }
            }
        }

        // Collect all filled field IDs (accept both canonical and live IDs for validation)
        $allFilledIds = [];
        foreach ($ans as $rowAnswers) {
            if (is_array($rowAnswers)) {
                foreach ($rowAnswers as $fieldId => $value) {
                    $allFilledIds[] = $fieldId; // canonical ID from frontend
                    // Also add corresponding live ID if mapped
                    if (isset($canonicalToLive[$fieldId])) {
                        $allFilledIds[] = $canonicalToLive[$fieldId];
                    }
                }
            }
        }

        $cekForm = FormMaster::where('cfmt_id', $request->id)->where('cfm_type', 'form')->where('cfm_required', 1)->get()->toArray();
        $hasilError = [];
        foreach ($cekForm as $valueCekForms) {
            if (!in_array($valueCekForms['id'], $allFilledIds)) {
                $getContent = json_decode($valueCekForms['cfm_content']);
                $hasilError[$valueCekForms['id']] = [$getContent->label . ' is required'];
            }
        }

        if (count($hasilError) > 0) {
            return $this->handleError('There is required field not filled yet !', $hasilError);
        }

        // Flatten first row for API param lookup (backward compatible)
        $spreadAnswer = [];
        foreach ($ans as $rowAnswers) {
            if (is_array($rowAnswers)) {
                foreach ($rowAnswers as $fieldId => $value) {
                    $spreadAnswer[$fieldId] = $value;
                }
            }
        }

        $bulkMode = $checkSetup['bulkMode'] ?? 'once';
        $isBulk = is_array($ans) && count($ans) > 1;

        // Store answers first and commit before any side effect runs. This
        // guarantees submitted data is never lost if RPA/Approval/Notification/
        // API fails afterwards.
        // Store answers — batch strategy depends on renderMode:
        // - "multiple": each row = separate instance → separate batch (nextID + rowIdx)
        // - "disabled" / wizard: all rows = same submission → single batch (nextID)
        $renderMode = $checkSetup['renderMode'] ?? 'disabled';
        $isMultipleMode = $renderMode === 'multiple';

        $hasil = [];
        $batchAnswers = [];
        $dispatchCandidates = [];
        $syncCandidates = [];
        $submissionSummaries = [];
        $hasQueueItems = false;
        $persistenceFailure = false;
        $transactionFailure = false;

        // When approval is enabled, submit actions are persisted but not
        // dispatched until AMS reports the approval result. Editing an
        // already-approved record re-runs the approval workflow, unless the
        // form configures edit-mode approval as "none".
        $isEditSubmission = $request->has('batch_id') && !empty($request->batch_id);
        $editApprovalMode = strtolower(trim((string) ($checkSetup['approvalEditMode'] ?? '')));
        $approvalSkippedOnEdit = $isEditSubmission && $editApprovalMode === 'none';
        $holdForApproval = ((int) ($checkSetup['isApproval'] ?? 0) === 1)
            && !$approvalSkippedOnEdit
            && !($isBulk && $bulkMode === 'skip');
        $awaitingSubmissionIds = [];

        // Editing a completed submission is an explicit "run it again" action:
        // the target API is not idempotent, so the previous run's items must not
        // be reused. Without this, re-submitting the same folder list (or only
        // changing inc/dec/bg) finds the old successful items by idempotency key
        // and silently dispatches nothing.
        if ($isEditSubmission) {
            $editParent = FormSubmission::query()
                ->where('cfm_id', (int) $request->id)
                ->where('username', $username)
                ->where('cfaud_batch', (int) $nextID)
                ->first();

            if ($editParent !== null && $editParent->status === FormSubmission::STATUS_PROCESSING) {
                return $this->handleError(
                    'This submission is still processing. Please wait for it to finish before editing and resubmitting.',
                    [],
                    422
                );
            }
        }

        try {
            DB::connection('sqlsrv_cms')->transaction(function () use (&$hasil, &$batchAnswers, &$dispatchCandidates, &$syncCandidates, &$submissionSummaries, &$hasQueueItems, &$persistenceFailure, &$awaitingSubmissionIds, $holdForApproval, $ans, $isMultipleMode, $nextID, $request, $checkSetup, $username, $isEditSubmission) {
                foreach ($ans as $rowIdx => $rowAnswers) {
                    if (!is_array($rowAnswers)) continue;

                    $rowBatchId = $isMultipleMode ? ($nextID + $rowIdx) : $nextID;

                    foreach ($rowAnswers as $fieldId => $value) {
                        if ($fieldId === 'undefined' || $fieldId === 'null' || $fieldId === '' || $fieldId === null) {
                            continue;
                        }
                        if (!is_numeric($fieldId)) {
                            continue;
                        }
                        $result = FormAnswerUserDet::updateOrCreate([
                            'p_u_username' => $request->has('username') ? $request->username : $request->header('username'),
                            'cfaud_batch' => $rowBatchId,
                            'cfm_id' => $request->id,
                            'cfmd_id' => $fieldId,
                        ], [
                            'p_u_username' => $request->has('username') ? $request->username : $request->header('username'),
                            'cfaud_batch' => $rowBatchId,
                            'cfm_id' => $request->id,
                            'cfmd_id' => $fieldId,
                            'cfm_val' => is_array($value) || is_object($value) ? json_encode($value) : (string) $value,
                        ])->toArray();

                        $hasil[] = $result;
                        $batchAnswers[$rowBatchId][$fieldId] = $value;
                    }
                }

                $dispatcher = new \App\Services\CMS\FormSubmissionDispatcher();
                $store = new \App\Services\CMS\EloquentFormSubmissionPlanStore();
                $persister = new \App\Services\CMS\FormSubmissionPlanPersister($store);

                foreach ($batchAnswers as $batchId => $batchAnswer) {
                    $plan = $dispatcher->plan($checkSetup, [
                        'cfm_id' => (int) $request->id,
                        'cfaud_batch' => (int) $batchId,
                        'username' => $username,
                        'user_id' => $username,
                        'answers' => $batchAnswer,
                    ]);

                    if (($plan['engine'] ?? null) !== 'cms') {
                        continue;
                    }

                    // Edit/resubmit: drop the previous run of this batch (items
                    // and combined artifact) so the persisted plan creates fresh
                    // rows and actually dispatches again.
                    if ($isEditSubmission) {
                        $editParent = FormSubmission::query()
                            ->where('cfm_id', (int) $request->id)
                            ->where('username', $username)
                            ->where('cfaud_batch', (int) $batchId)
                            ->first();

                        if ($editParent !== null) {
                            FormSubmissionArtifact::query()
                                ->where('submission_id', $editParent->id)
                                ->delete();
                            FormSubmissionItem::query()
                                ->where('submission_id', $editParent->id)
                                ->delete();

                            $editParent->update([
                                'status' => FormSubmission::STATUS_PENDING,
                                'total_items' => 0,
                                'completed_items' => 0,
                                'failed_items' => 0,
                                'started_at' => null,
                                'completed_at' => null,
                                'last_error' => null,
                            ]);
                        }
                    }

                    try {
                        $persisted = $persister->persist($plan);
                    } catch (\Illuminate\Database\QueryException $e) {
                        if ((string) $e->getCode() !== '23000') {
                            $persistenceFailure = true;
                            break;
                        }

                        try {
                            $persisted = $persister->persist($plan);
                        } catch (\Throwable $retry) {
                            $persistenceFailure = true;
                            break;
                        }
                    } catch (\Throwable $e) {
                        $persistenceFailure = true;
                        break;
                    }

                    $parent = $persisted['parent'] ?? null;
                    if (!is_array($parent) || empty($parent['id'])) {
                        $persistenceFailure = true;
                        break;
                    }

                    $heldForApproval = $holdForApproval && count($plan['items'] ?? []) > 0;

                    if ($heldForApproval) {
                        // Re-opening a previously failed submission (e.g. retry
                        // after "quota empty") must override the plan store's
                        // guard that refuses to move a "failed" parent out of
                        // failed — otherwise the AMS callback has nothing to
                        // release and the approval appears to "do nothing".
                        FormSubmission::where('id', (int) $parent['id'])->update([
                            'status' => FormSubmission::STATUS_AWAITING_APPROVAL,
                            'last_error' => null,
                            'started_at' => null,
                            'completed_at' => null,
                            'failed_items' => 0,
                        ]);

                        // Reset held items that failed before dispatch (approval
                        // couldn't start) so they run once the approval is done.
                        FormSubmissionItem::where('submission_id', (int) $parent['id'])
                            ->where('status', FormSubmissionItem::STATUS_FAILED)
                            ->whereNull('dispatched_at')
                            ->update([
                                'status' => FormSubmissionItem::STATUS_PENDING,
                                'last_error' => null,
                                'completed_at' => null,
                                'attempts' => 0,
                            ]);

                        $parent['status'] = 'awaiting_approval';
                        $parent['failed_items'] = 0;
                        $awaitingSubmissionIds[] = (int) $parent['id'];
                    }

                    $submissionSummaries[] = [
                        'submission_key' => $parent['submission_key'] ?? null,
                        'batch_id' => (int) ($parent['cfaud_batch'] ?? $batchId),
                        'status' => (string) ($parent['status'] ?? 'pending'),
                        'total_items' => (int) ($parent['total_items'] ?? 0),
                        'completed_items' => (int) ($parent['completed_items'] ?? 0),
                        'failed_items' => (int) ($parent['failed_items'] ?? 0),
                    ];

                    if ($heldForApproval) {
                        // Do not dispatch; updateAMSMapping releases these once
                        // the approval is approved (or cancels on rejection).
                        continue;
                    }

                    $queueKeys = [];
                    $syncKeys = [];
                    foreach (($plan['items'] ?? []) as $planItem) {
                        if (empty($planItem['idempotency_key'])) {
                            continue;
                        }

                        if (($planItem['effective_execution'] ?? null) === 'queue') {
                            $queueKeys[] = (string) $planItem['idempotency_key'];
                        } elseif (($planItem['effective_execution'] ?? null) === 'sync') {
                            $syncKeys[] = (string) $planItem['idempotency_key'];
                        }
                    }

                    if ($queueKeys !== []) {
                        $hasQueueItems = true;
                        $dispatchCandidates[] = [
                            'parent_id' => (int) $parent['id'],
                            'idempotency_keys' => $queueKeys,
                        ];
                    }

                    if ($syncKeys !== []) {
                        $syncCandidates[] = [
                            'parent_id' => (int) $parent['id'],
                            'idempotency_keys' => $syncKeys,
                        ];
                    }
                }
            });
        } catch (\Throwable $e) {
            $transactionFailure = true;
        }

        if ($transactionFailure) {
            return $this->handleError('Form submission could not be completed; processing was not queued.', ['tracking' => 'failed'], 500);
        }

        if ($persistenceFailure) {
            return $this->handleError('Form answers may have been saved, but submission tracking failed; processing was not queued.', ['tracking' => 'failed'], 500);
        }

        if (count($hasil) === 0 && count($ans) > 0) {
            return $this->handleError('No valid answers to store (invalid field IDs).', $ans);
        }

        foreach ($submissionSummaries as $summary) {
            app(\App\Services\CMS\FormSubmissionProgressPublisher::class)->publish($summary);
        }

        $dispatchFailure = false;

        foreach ($dispatchCandidates as $candidate) {
            $items = \App\Models\CMS\FormSubmissionItem::query()
                ->where('submission_id', $candidate['parent_id'])
                ->whereIn('idempotency_key', $candidate['idempotency_keys'])
                ->whereNull('dispatched_at')
                ->get();

            foreach ($items as $item) {
                try {
                    \App\Jobs\CMS\ProcessFormSubmissionItem::dispatch($item->id)->onQueue('cms_submissions');
                    $item->update(['dispatched_at' => now()]);
                } catch (\Throwable $e) {
                    $dispatchFailure = true;
                    break 2;
                }
            }
        }

        if ($dispatchFailure) {
            return $this->handleError('Form answers and tracking were saved, but queue dispatch failed; processing was not queued.', ['dispatch' => 'failed'], 500);
        }

        foreach ($syncCandidates as $candidate) {
            $syncItems = \App\Models\CMS\FormSubmissionItem::query()
                ->where('submission_id', $candidate['parent_id'])
                ->whereIn('idempotency_key', $candidate['idempotency_keys'])
                ->whereIn('status', ['pending', 'retrying'])
                ->orderBy('id')
                ->get();

            foreach ($syncItems as $syncItem) {
                try {
                    (new \App\Jobs\CMS\ProcessFormSubmissionItem((int) $syncItem->id, false))->handle();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('CMS sync submission item failed', [
                        'submission_item_id' => (int) $syncItem->id,
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        }

        // RPA - bulk aware
        if (($checkSetup['isRPA'] ?? 0) == 1 && !empty(($checkSetup['rpaId'] ?? [])['id'])) {
            if ($isBulk && $bulkMode === 'skip') {
                // skip RPA for bulk
            } elseif ($isBulk && $bulkMode === 'perRow') {
                foreach ($ans as $rowIdx => $rowAns) {
                    $rowBatchId = $nextID + $rowIdx;
                    $params = $this->buildNestedParams($checkSetup['rpaParams'] ?? [], $request->id, $rowBatchId);
                    app('App\Http\Controllers\API\RPA\RPAHistController')->store(new Request([
                        'prh_prmid' => ($checkSetup['rpaId'] ?? [])['id'] ?? null,
                        'prh_robotnm' => ($checkSetup['rpaId'] ?? [])['prm_name'] ?? null,
                        'prh_command' => json_encode($params),
                        'prh_flag' => 0,
                        'prh_result' => 'Starting RPA',
                        'prh_cfaud_id' => $request->id,
                        'prh_cfaud_batch_id' => $rowBatchId,
                    ]));
                }
            } else {
                $getRPAId = $checkSetup['rpaId'] ?? [];
                $params = $this->buildNestedParams($checkSetup['rpaParams'] ?? [], $request->id, $nextID);
                app('App\Http\Controllers\API\RPA\RPAHistController')->store(new Request([
                    'prh_prmid' => $getRPAId['id'] ?? null,
                    'prh_robotnm' => $getRPAId['prm_name'] ?? null,
                    'prh_command' => json_encode($params),
                    'prh_flag' => 0,
                    'prh_result' => 'Starting RPA',
                    'prh_cfaud_id' => $request->id,
                    'prh_cfaud_batch_id' => $nextID,
                ]));
            }
        }

        $approvalStartOk = true;
        $approvalErrorMessage = null;

        if ((($checkSetup['isApproval'] ?? 0) == 1) && !$approvalSkippedOnEdit) {
            $approvalResponses = [];
            $approvalAction = $isEditSubmission ? 'edit' : 'submit';

            if ($isBulk && $bulkMode === 'skip') {
                // skip approval for bulk
            } elseif ($isBulk && $bulkMode === 'perRow') {
                foreach ($ans as $rowIdx => $rowAns) {
                    $approvalResponses[] = $this->sendApproval(new Request([
                        'idRef' => $request->id,
                        'username' => $request->has('username') ? $request->username : $request->header('username'),
                        'batch_id' => $nextID + $rowIdx,
                        'action' => $approvalAction,
                    ]));
                }
            } else {
                $approvalResponses[] = $this->sendApproval(new Request([
                    'idRef' => $request->id,
                    'username' => $request->has('username') ? $request->username : $request->header('username'),
                    'batch_id' => $nextID,
                    'action' => $approvalAction,
                ]));
            }

            foreach ($approvalResponses as $approvalResponse) {
                $approvalPayload = $approvalResponse instanceof \Illuminate\Http\JsonResponse
                    ? json_decode($approvalResponse->getContent(), true)
                    : $approvalResponse;

                if (!is_array($approvalPayload) || ($approvalPayload['status'] ?? false) !== true) {
                    $approvalStartOk = false;
                    $approvalErrorMessage = is_array($approvalPayload)
                        ? (string) ($approvalPayload['message'] ?? '')
                        : '';
                    break;
                }
            }
        }

        $approvalFailureReason = $approvalErrorMessage !== null && $approvalErrorMessage !== ''
            ? $approvalErrorMessage
            : 'Approval could not be started.';

        if (!$approvalStartOk && $awaitingSubmissionIds !== []) {
            FormSubmission::whereIn('id', $awaitingSubmissionIds)->update([
                'status' => FormSubmission::STATUS_FAILED,
                'last_error' => $approvalFailureReason,
                'completed_at' => now(),
            ]);
            FormSubmissionItem::whereIn('submission_id', $awaitingSubmissionIds)->update([
                'status' => FormSubmissionItem::STATUS_FAILED,
                'last_error' => $approvalFailureReason,
                'completed_at' => now(),
            ]);
        }

        if ($awaitingSubmissionIds !== []) {
            return response()->make([
                'status' => true,
                'data' => $hasil,
                'message' => $approvalStartOk
                    ? 'Form submitted. Waiting for approval before running submit actions.'
                    : 'Form submitted, but the approval could not be started: '
                        . $approvalFailureReason
                        . ' Submit actions were not run.',
                'submissions' => $submissionSummaries,
                'awaiting_approval' => $approvalStartOk,
            ], 200);
        }

        if (isset($checkSetup['isNotif']) && $checkSetup['isNotif'] == 1) {
            if ($isBulk && $bulkMode === 'skip') {
                // skip notif for bulk
            } elseif ($isBulk && $bulkMode === 'perRow') {
                foreach ($ans as $rowIdx => $rowAns) {
                    $this->sendNotifFormsSubmitted(new Request([
                        'idRef' => $request->id,
                        'username' => $request->has('username') ? $request->username : $request->header('username'),
                        'batch_id' => $nextID + $rowIdx,
                    ]));
                }
            } else {
                $this->sendNotifFormsSubmitted(new Request([
                    'idRef' => $request->id,
                    'username' => $request->has('username') ? $request->username : $request->header('username'),
                ]));
            }
        }

        $hasilAPICall = [];
        if (($checkSetup['isAPI'] ?? 0) == 1 && !empty($checkSetup['apiOpt'])) {
            if ($isBulk && $bulkMode === 'skip') {
                // skip API for bulk
            } elseif ($isBulk && $bulkMode === 'perRow') {
                foreach ($ans as $rowIdx => $rowAns) {
                    foreach ($checkSetup['apiOpt'] as $keyApi => $valueApi) {
                        $buildParams = [];
                        foreach ($valueApi['params'] as $keyParam => $valueParam) {
                            // Params may be bound to a form field (`form_id`) or be
                            // static (e.g. `patterns`); cast by `param_type` and fall
                            // back to the configured default when unbound.
                            $buildParams[$valueParam['param_name']] = $this->resolveApiParamValue($valueParam, $rowAns);
                        }
                        $hasilAPICall[] = $this->sendAPIFormsSubmitted(new Request([
                            'idRef' => $request->id,
                            'username' => $request->has('username') ? $request->username : $request->header('username'),
                            'apiUrl' => $valueApi['apiUrl'],
                            'method' => $valueApi['method'],
                            'headers' => $valueApi['headers'],
                            'isDownload' => isset($valueApi['isDownload']) ? $valueApi['isDownload'] : false,
                            'params' => $buildParams,
                        ]));
                    }
                }
            } else {
                foreach ($checkSetup['apiOpt'] as $keyApi => $valueApi) {
                    $buildParams = [];
                    foreach ($valueApi['params'] as $keyParam => $valueParam) {
                        // Params may be bound to a form field (`form_id`) or be
                        // static (e.g. `patterns`); cast by `param_type` and fall
                        // back to the configured default when unbound.
                        $buildParams[$valueParam['param_name']] = $this->resolveApiParamValue($valueParam, $spreadAnswer);
                    }
                    $hasilAPICall[] = $this->sendAPIFormsSubmitted(new Request([
                        'idRef' => $request->id,
                        'username' => $request->has('username') ? $request->username : $request->header('username'),
                        'apiUrl' => $valueApi['apiUrl'],
                        'method' => $valueApi['method'],
                        'headers' => $valueApi['headers'],
                        'isDownload' => isset($valueApi['isDownload']) ? $valueApi['isDownload'] : false,
                        'params' => $buildParams,
                    ]));
                }
            }

            $apiCallsList = array_map(function ($index) use ($hasilAPICall, $checkSetup) {
                $item = $hasilAPICall[$index];
                $data = $item;
                if ($item instanceof \Illuminate\Http\JsonResponse) {
                    $data = json_decode($item->getContent(), true);
                }
                if (is_array($item)) {
                    $data = $item['original'] ?? $item;
                }

                return array_merge($data, [
                    'opt' => $checkSetup['apiOpt'][$index]
                ]);
            }, array_keys($hasilAPICall));

            $failedApiCalls = array_values(array_filter($apiCallsList, function ($item) {
                return !(isset($item['status']) && $item['status'] === true);
            }));

            if ($failedApiCalls !== []) {
                $firstFailed = $failedApiCalls[0] ?? [];
                $failureMessage = trim((string) ($firstFailed['message'] ?? ''));
                if ($failureMessage === '') {
                    $failureMessage = 'One or more API calls failed during form submission, cancel the operation.';
                }

                return $this->handleError($failureMessage, [
                    'apiCalls' => $apiCallsList
                ]);
            }
        }

        if ($hasQueueItems) {
            return response()->make([
                'status' => true,
                'data' => $hasil,
                'message' => 'Form submitted for processing.',
                'submissions' => $submissionSummaries,
            ], 202);
        }

        if ($submissionSummaries !== []) {
            return response()->make([
                'status' => true,
                'data' => $hasil,
                'message' => 'Form submited !',
                'submissions' => $submissionSummaries,
            ], 200);
        }

        return $this->handleResponse(($checkSetup['isAPI'] ?? 0) == 1 && !empty($checkSetup['apiOpt']) ? $apiCallsList : $hasil, 'Form submited !');
    }

    /**
     * V1 status lookup uses the existing CMS header/body username trust boundary.
     * No CMS-wide admin bypass for submissions is established in the current CMS
     * code, so only the owning username is accepted. Header-supplied username is
     * not strong authentication.
     */
    /**
     * Stream an upload answer that is stored inline as a data URI.
     *
     * History rows expose uploads as a `file:cms/openFiles/{cfm_id}/{batch}`
     * marker, so this route is the server-side counterpart of that marker.
     */
    public function openFiles($id, $batch)
    {
        $query = FormAnswerUserDet::query()
            ->where('cfm_id', (int) $id)
            ->where('cfaud_batch', (int) $batch)
            ->where('cfm_val', 'like', 'data:%');

        if (request()->filled('field')) {
            $query->where('cfmd_id', (int) request()->input('field'));
        }

        $row = $query->orderBy('id')->first();

        if ($row === null) {
            return $this->handleError('File not found.', [], 404);
        }

        $parsed = $this->parseFilePayload((string) $row->cfm_val);

        if ($parsed === null) {
            return $this->handleError('Unable to read the stored file.', [], 422);
        }

        [$mime, $name, $binary] = $parsed;
        $safeName = str_replace(['"', "\r", "\n"], '', basename($name));

        return response($binary)
            ->header('Content-Type', $mime !== '' ? $mime : 'application/octet-stream')
            ->header('Content-Length', (string) strlen($binary))
            ->header(
                'Content-Disposition',
                'attachment; filename="'.$safeName.'"; filename*=UTF-8\'\''.rawurlencode($safeName)
            );
    }

    /**
     * Keep saved history columns aligned with the form's current field IDs.
     *
     * When a field is deleted and recreated its database ID changes. The
     * builder can keep the old ID in historyTableList, which leaves the
     * history column blank. Reconcile by ID first, then by normalized label,
     * then by a close label match, and finally by field type.
     */
    private function reconcileHistoryTableList(Request $request, $formId): void
    {
        $setupTraining = $request->input('setupTraining');
        if (!is_array($setupTraining) || empty($setupTraining['historyTableList'])) {
            return;
        }

        $history = $setupTraining['historyTableList'];
        if (is_string($history)) {
            $decoded = json_decode($history, true);
            if (!is_array($decoded)) {
                return;
            }
            $history = $decoded;
        }

        if (!is_array($history) || $formId === null || $formId === '') {
            return;
        }

        $liveFields = FormMaster::where('cfmt_id', $formId)
            ->where('cfm_type', 'form')
            ->get(['id', 'cfm_content', 'cfm_seq_name', 'cfm_required']);

        if ($liveFields->isEmpty()) {
            return;
        }

        $live = [];
        foreach ($liveFields as $field) {
            $content = json_decode((string) $field->cfm_content, true);
            $label = is_array($content) ? trim((string) ($content['label'] ?? '')) : '';
            $type = is_array($content) ? (string) ($content['component']['value']['type'] ?? '') : '';
            $comp = is_array($content) ? (string) ($content['component']['value']['comp'] ?? '') : '';

            $live[] = [
                'id' => (int) $field->id,
                'label' => $label,
                'norm' => $this->normalizeHistoryLabel($label),
                'type' => $type,
                'comp' => $comp,
                'content' => $content,
                'seq_name' => $field->cfm_seq_name,
                'required' => (int) $field->cfm_required,
            ];
        }

        usort($live, fn (array $a, array $b) => $a['id'] <=> $b['id']);

        $used = [];
        $result = [];
        $changes = [];

        foreach ($history as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $value = $entry['value'] ?? $entry['forms']['id'] ?? null;
            $forms = isset($entry['forms']) && is_array($entry['forms']) ? $entry['forms'] : [];

            // created_by/action and similar non-field columns are not form
            // fields and must be preserved untouched.
            if (!is_numeric($value)) {
                $result[] = $entry;
                continue;
            }

            $oldId = (int) $value;
            $oldLabel = trim((string) ($entry['label'] ?? $forms['content']['label'] ?? ''));
            $oldType = (string) ($forms['content']['component']['value']['type'] ?? '');
            $oldComp = (string) ($forms['content']['component']['value']['comp'] ?? '');

            $match = $this->findLiveHistoryField($live, $used, $oldId, $oldLabel, $oldType, $oldComp);

            if ($match === null) {
                // The field no longer exists and cannot be matched safely.
                // Dropping it avoids a permanently blank history column.
                $changes[] = ['old' => $oldId, 'new' => null, 'label' => $oldLabel];
                continue;
            }

            $used[$match['id']] = true;

            if ($match['id'] !== $oldId) {
                $changes[] = ['old' => $oldId, 'new' => $match['id'], 'label' => $match['label']];
            }

            $entry['value'] = $match['id'];
            $entry['name'] = 'CMS_REPORT_' . $match['id'];
            $entry['field'] = 'CMS_REPORT_' . $match['id'];
            if ($match['label'] !== '') {
                $entry['label'] = $match['label'];
            }

            if (!isset($entry['forms']) || !is_array($entry['forms'])) {
                $entry['forms'] = [];
            }

            $entry['forms']['id'] = $match['id'];
            $entry['forms']['type'] = 'form';
            $entry['forms']['required'] = (bool) $match['required'];
            $entry['forms']['seq_name'] = $match['seq_name'];
            $entry['forms']['content'] = $match['content'];
            if (!isset($entry['forms']['logics'])) {
                $entry['forms']['logics'] = [];
            }

            $result[] = $entry;
        }

        if ($result === $history && empty($changes)) {
            return;
        }

        $setupTraining['historyTableList'] = $result;
        $request->merge(['setupTraining' => $setupTraining]);

        if (!empty($changes)) {
            \Illuminate\Support\Facades\Log::info('CMS history columns reconciled', [
                'form_id' => $formId,
                'changes' => $changes,
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $live
     * @param  array<int, bool>  $used
     * @return array<string, mixed>|null
     */
    private function findLiveHistoryField(
        array $live,
        array $used,
        int $oldId,
        string $oldLabel,
        string $oldType,
        string $oldComp
    ): ?array {
        foreach ($live as $field) {
            if ($field['id'] === $oldId && !isset($used[$field['id']])) {
                return $field;
            }
        }

        $normalized = $this->normalizeHistoryLabel($oldLabel);
        if ($normalized === '') {
            return null;
        }

        foreach ($live as $field) {
            if (!isset($used[$field['id']]) && $field['norm'] === $normalized) {
                return $field;
            }
        }

        $best = null;
        $bestScore = 0;
        foreach ($live as $field) {
            if (isset($used[$field['id']]) || $field['norm'] === '') {
                continue;
            }

            similar_text($normalized, $field['norm'], $score);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $field;
            }
        }

        if ($best !== null && $bestScore >= 80) {
            return $best;
        }

        if ($oldType !== '') {
            $candidates = array_values(array_filter($live, function (array $field) use ($used, $oldType, $oldComp) {
                return !isset($used[$field['id']])
                    && $field['type'] === $oldType
                    && ($oldComp === '' || $field['comp'] === $oldComp);
            }));

            if (count($candidates) === 1) {
                return $candidates[0];
            }
        }

        return null;
    }

    private function normalizeHistoryLabel(string $label): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim($label)));
    }

    private function parseFilePayload(string $value): ?array
    {
        if (! preg_match('/^data:([^;,]*)((?:;[^,]*)?),(.*)$/s', $value, $match)) {
            return null;
        }

        $mime = trim($match[1]);
        $meta = $match[2];
        $data = $match[3];

        $binary = preg_match('/;base64/i', $meta)
            ? base64_decode(rawurldecode($data), true)
            : rawurldecode($data);

        if ($binary === false) {
            return null;
        }

        $name = 'download';
        if (preg_match('/;filename=([^;]+)/i', $meta, $nameMatch)) {
            $decoded = urldecode(trim($nameMatch[1]));
            if ($decoded !== '') {
                $name = $decoded;
            }
        }

        return [$mime, $name, $binary];
    }

    public function submissionStatus(Request $request, string $submissionKey)
    {
        if (!\Illuminate\Support\Str::isUlid($submissionKey)) {
            return $this->handleError('Invalid submission key.', [], 422);
        }

        $submission = \App\Models\CMS\FormSubmission::query()
            ->where('submission_key', $submissionKey)
            ->first();

        if ($submission === null) {
            return $this->handleError('Submission not found.', [], 404);
        }

        // The AMS onDone callback is best-effort; reconcile from AMS state so
        // a lost callback does not leave the submission stuck awaiting forever.
        if ($submission->status === \App\Models\CMS\FormSubmission::STATUS_AWAITING_APPROVAL) {
            try {
                app(FormApprovalReconciler::class)
                    ->reconcileForm((int) $submission->cfm_id, (int) $submission->cfaud_batch);
                $submission->refresh();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('CMS approval reconciliation failed', [
                    'submission_key' => $submissionKey,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $username = (string) ($request->header('username') ?? '');
        if ($username === '') {
            $username = (string) ($request->input('username') ?? '');
        }

        if ($username === '' || (string) $submission->username !== $username) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $items = \App\Models\CMS\FormSubmissionItem::query()
            ->where('submission_id', $submission->id)
            ->orderBy('id')
            ->get(['action_key', 'source_field', 'status', 'attempts', 'item_reference', 'result', 'last_error']);

        $itemPayload = [];
        $downloads = [];

        foreach ($items as $item) {
            $result = null;
            if (is_string($item->result) && $item->result !== '') {
                $decoded = json_decode($item->result, true);
                if (is_array($decoded)) {
                    $result = $decoded;
                }
            }

            $download = null;
            if (is_array($result) && !empty($result['file_path'])) {
                $download = [
                    'file_name' => $result['file_name'] ?? null,
                    'file_path' => (string) $result['file_path'],
                    'content_type' => $result['content_type'] ?? null,
                    'size' => $result['size'] ?? null,
                ];

                $downloads[] = array_merge($download, [
                    'action_key' => (string) $item->action_key,
                ]);
            }

            $itemPayload[] = [
                'action_key' => (string) $item->action_key,
                'source_field' => $item->source_field,
                'status' => (string) $item->status,
                'attempts' => (int) $item->attempts,
                'reference' => $item->item_reference,
                'last_error' => $item->last_error,
                'download' => $download,
            ];
        }

        $artifactPayload = [];

        try {
            if (\Illuminate\Support\Facades\Schema::connection('sqlsrv_cms')->hasTable('cms_form_submission_artifacts')) {
                $artifacts = \App\Models\CMS\FormSubmissionArtifact::query()
                    ->where('submission_id', $submission->id)
                    ->orderBy('id')
                    ->get([
                        'action_key',
                        'format',
                        'status',
                        'file_name',
                        'file_path',
                        'item_count',
                        'error',
                    ]);

                foreach ($artifacts as $artifact) {
                    $artifactPayload[] = [
                        'action_key' => (string) $artifact->action_key,
                        'format' => (string) $artifact->format,
                        'status' => (string) $artifact->status,
                        'file_name' => $artifact->file_name,
                        'file_path' => $artifact->file_path,
                        'item_count' => (int) $artifact->item_count,
                        'error' => $artifact->error,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $artifactPayload = [];
        }

        $combine = false;

        try {
            $setup = $this->getSetupFormsForForm((string) $submission->cfm_id);
            $parsed = (new \App\Support\CMS\SubmitConfigParser())->parse($setup);

            foreach ($parsed['actions'] as $action) {
                if (filter_var($action['config']['combine'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $combine = true;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $combine = false;
        }

        return $this->handleResponse([
            'submission_key' => (string) $submission->submission_key,
            'batch_id' => (int) $submission->cfaud_batch,
            'cfm_id' => (int) $submission->cfm_id,
            'status' => (string) $submission->status,
            'combine' => $combine,
            'total_items' => (int) $submission->total_items,
            'completed_items' => (int) $submission->completed_items,
            'failed_items' => (int) $submission->failed_items,
            'last_error' => $submission->last_error,
            'created_at' => optional($submission->created_at)->toIso8601String(),
            'started_at' => optional($submission->started_at)->toIso8601String(),
            'completed_at' => optional($submission->completed_at)->toIso8601String(),
            'items' => $itemPayload,
            'downloads' => $downloads,
            'artifacts' => $artifactPayload,
        ], 'Submission status found.');
    }

    public function listDrafts(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);

        $actor = (string) ($request->user()?->username ?? $request->header('username', ''));
        $drafts = CmsFormDraft::query()
            ->where('cfm_id', (int) $request->id)
            ->where('p_u_username', $actor)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (CmsFormDraft $draft) => [
                'id' => (int) $draft->id,
                'answers' => $draft->cfd_answers ?: [],
                'source_form_id' => $draft->cfd_source_form_id,
                'source_batch_id' => $draft->cfd_source_batch_id,
                'status' => $draft->cfd_status ?: 'draft',
                'reject_reason' => $draft->cfd_reject_reason,
                'submission_key' => $draft->cfd_submission_key,
                'batch_id' => $draft->cfd_cfaud_batch,
                'updated_at' => optional($draft->updated_at)->toIso8601String(),
            ])
            ->values();

        return $this->handleResponse($drafts, 'Drafts found.');
    }

    public function saveDraft(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'ans' => 'required|array',
            'draft_id' => 'nullable|integer',
            'source_form_id' => 'nullable|integer',
            'source_batch_id' => 'nullable|integer',
        ]);

        $actor = (string) ($request->user()?->username ?? $request->header('username', ''));

        if ($actor === '') {
            return $this->handleError('Username is required.', [], 422);
        }

        $sourceFormId = $request->filled('source_form_id') ? (int) $request->source_form_id : null;
        $sourceBatchId = $request->filled('source_batch_id') ? (int) $request->source_batch_id : null;

        $attributes = [
            'cfm_id' => (int) $request->id,
            'p_u_username' => $actor,
            'cfd_answers' => $request->ans,
        ];

        if ($sourceBatchId !== null) {
            $attributes['cfd_source_form_id'] = $sourceFormId ?? (int) $request->id;
            $attributes['cfd_source_batch_id'] = $sourceBatchId;
        }

        $draft = null;

        if ($request->filled('draft_id')) {
            $draft = CmsFormDraft::query()
                ->where('id', (int) $request->draft_id)
                ->where('cfm_id', (int) $request->id)
                ->where('p_u_username', $actor)
                ->first();
        } elseif ($sourceBatchId !== null) {
            // Re-editing the same submitted record reuses its existing edit-draft
            // instead of stacking duplicates in "My drafts".
            $draft = CmsFormDraft::query()
                ->where('cfm_id', (int) $request->id)
                ->where('p_u_username', $actor)
                ->where('cfd_source_form_id', $attributes['cfd_source_form_id'])
                ->where('cfd_source_batch_id', $sourceBatchId)
                ->first();
        }

        if ($draft && $draft->cfd_status === 'pending_approval') {
            return $this->handleError(
                'This draft is waiting for approval and cannot be edited.',
                [],
                422
            );
        }

        // Saving again returns a rejected/normal draft to plain editable state.
        $attributes['cfd_status'] = null;
        $attributes['cfd_reject_reason'] = null;

        if ($draft) {
            $draft->update($attributes);
        } else {
            $draft = CmsFormDraft::create($attributes);
        }

        return $this->handleResponse([
            'draft' => [
                'id' => (int) $draft->id,
                'answers' => $draft->cfd_answers ?: [],
                'source_form_id' => $draft->cfd_source_form_id,
                'source_batch_id' => $draft->cfd_source_batch_id,
                'status' => $draft->cfd_status ?: 'draft',
                'reject_reason' => $draft->cfd_reject_reason,
                'updated_at' => optional($draft->updated_at)->toIso8601String(),
            ],
        ], 'Draft saved.');
    }

    public function deleteDraft(Request $request, $draftId)
    {
        $actor = (string) ($request->user()?->username ?? $request->header('username', ''));
        $draft = CmsFormDraft::query()
            ->where('id', (int) $draftId)
            ->where('p_u_username', $actor)
            ->first();

        if (!$draft) {
            return $this->handleError('Draft not found.', [], 404);
        }

        if ($draft->cfd_status === 'pending_approval') {
            return $this->handleError(
                'This draft is waiting for approval and cannot be deleted.',
                [],
                422
            );
        }

        $draft->delete();

        return $this->handleResponse([], 'Draft deleted.');
    }

    public function submitDrafts(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'draft_ids' => 'required|array|min:1',
            'draft_ids.*' => 'integer',
        ]);

        $actor = (string) ($request->user()?->username ?? $request->header('username', ''));
        $drafts = CmsFormDraft::query()
            ->where('cfm_id', (int) $request->id)
            ->where('p_u_username', $actor)
            ->whereIn('id', $request->draft_ids)
            ->orderBy('id')
            ->get();

        $submitted = [];
        $failed = [];

        foreach ($drafts as $draft) {
            if ($draft->cfd_status === 'pending_approval') {
                $failed[] = [
                    'draft_id' => (int) $draft->id,
                    'message' => 'This draft is waiting for approval.',
                ];
                continue;
            }

            $setup = $this->getSetupFormsForForm((int) $draft->cfm_id);
            $isApproval = ((int) ($setup['isApproval'] ?? 0) === 1);

            $payload = [
                'id' => (int) $draft->cfm_id,
                'username' => $actor,
                'ans' => $draft->cfd_answers ?: [],
            ];

            // Edit-drafts update the original submitted batch and re-run its
            // approval flow instead of creating a separate batch.
            if ($draft->cfd_source_batch_id !== null) {
                $payload['batch_id'] = (int) $draft->cfd_source_batch_id;
            } elseif ($draft->cfd_cfaud_batch !== null) {
                // Retry of the same draft: reuse the batch created previously
                // instead of stacking duplicate rows in the history table.
                $payload['reuse_batch_id'] = (int) $draft->cfd_cfaud_batch;
            }

            $subRequest = new Request($payload);

            $response = $this->storeAnswers($subRequest);
            $payload = json_decode($response->getContent(), true) ?: [];
            $success = (bool) ($payload['status'] ?? false);

            if (!$success) {
                $failed[] = [
                    'draft_id' => (int) $draft->id,
                    'message' => (string) ($payload['message'] ?? 'Submit failed.'),
                ];
                continue;
            }

            // Approval forms: keep the draft in "My drafts" and lock it until
            // AMS resolves. On approval it is removed; on rejection it stays
            // with the reason (handled by FormApprovalReconciler).
            if ($isApproval) {
                $awaiting = (bool) ($payload['awaiting_approval'] ?? false);

                if ($awaiting) {
                    $summary = $payload['submissions'][0] ?? null;

                    $draft->update([
                        'cfd_status' => 'pending_approval',
                        'cfd_submission_key' => $summary['submission_key'] ?? null,
                        'cfd_cfaud_batch' => isset($summary['batch_id'])
                            ? (int) $summary['batch_id']
                            : ($draft->cfd_source_batch_id ?: null),
                        'cfd_reject_reason' => null,
                    ]);

                    $submitted[] = (int) $draft->id;
                    continue;
                }

                // Approval could not be started: keep the draft, show the reason.
                $summary = $payload['submissions'][0] ?? null;
                $batchId = isset($summary['batch_id'])
                    ? (int) $summary['batch_id']
                    : ($draft->cfd_cfaud_batch ?: ($draft->cfd_source_batch_id ?: null));

                $draft->update([
                    'cfd_status' => 'rejected',
                    'cfd_reject_reason' => (string) ($payload['message'] ?? 'Approval could not be started.'),
                    'cfd_cfaud_batch' => $batchId,
                ]);

                $failed[] = [
                    'draft_id' => (int) $draft->id,
                    'message' => (string) ($payload['message'] ?? 'Approval could not be started.'),
                ];
                continue;
            }

            // Non-approval forms keep the original behavior (draft consumed).
            $draft->delete();
            $submitted[] = (int) $draft->id;
        }

        if ($submitted === []) {
            return $this->handleError('No drafts were submitted.', ['failed' => $failed]);
        }

        return $this->handleResponse([
            'submitted' => $submitted,
            'failed' => $failed,
        ], count($submitted) . ' draft(s) submitted.');
    }

    public function storeBulkAnswers(Request $request)
    {
        $request->validate([
            'files' => 'required|string',
        ]);

        $base64File = $request->input('files');
        if (strpos($base64File, ',') !== false) {
            list($type, $base64File) = explode(',', $base64File, 2);
        }

        // Decode base64 string and create temporary file
        $fileContent = base64_decode($base64File, true);
        if ($fileContent === false) {
            return $this->handleError('Invalid base64 file format', []);
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'excel_');
        file_put_contents($tempPath, $fileContent);

        $dataMRS = $this->getConnectedMRS($request->id);

        $cekReport = MRSReportMstr::select(
            'mrs_report_mstr.*'
        )
            ->where('mrs_report_mstr.id', $dataMRS->id)
            ->first();

        $checkSetup = $this->getSetupFormsForForm($request->id);
        $importer = new importBulkAnswers($request->header('username'), $cekReport->id, $request->id, $checkSetup);
        Excel::import($importer, $tempPath);

        // Clean up temporary file
        unlink($tempPath);

        return $this->handleResponse($importer, 'Bulk Form submited !');
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id, $tags = '', $showMax = 0, $orderBy = [], $isPublisedOnly = false, $isPaginated = false, $page = 1, $users = '', $filter = [], $includePages = true)
    {
        // return [$id, $tags, $showMax, $orderBy, $isPublisedOnly, $isPaginated, $page];
        $dataBuild = formMasterTitle::with(['quizSetup', 'shared']);
        $normalizeFilterValue = function ($filterValue) {
            if (!is_string($filterValue)) {
                return $filterValue;
            }

            $trimmed = trim($filterValue);
            if ($trimmed === '') {
                return $filterValue;
            }

            // Keep SQL wildcard searches intact (e.g. 2026-07-09%)
            $tryDate = str_replace('%', '', $trimmed);
            if ($tryDate === '') {
                return $filterValue;
            }

            $timestamp = strtotime($tryDate);
            if ($timestamp === false) {
                return $filterValue;
            }

            return date('Y-m-d', $timestamp);
        };

        if (!empty($users)) {
            $dataBuild->where('cms_form_mstr_title.p_u_username', $users);
        }

        if ($id === 'quiz') {
            $data = (clone $dataBuild)->select('cms_form_mstr_title.*')->with([
                'formMaster' => function ($f) {
                    $f->where('cfm_parent_id', 0);
                    $f->with('formDetail.formAnswer');
                    $f->with('allChildrenContent.formDetail.formAnswer');
                    $f->orderBy('cfm_seq_name', 'asc');
                }
            ])->where('cfmt_quiz_flag', 1)
                ->get();
        } elseif ($id === 'page' || $id === 'post') {
            $dataBuild->select('cms_form_mstr_title.*');

            if ($id === 'post' && $includePages) {
                // Posts (flag 3) plus Pages (flag 2) that opted into the feed.
                $dataBuild->where(function ($q) {
                    $q->where(DB::raw('cms_form_mstr_title.cfmt_quiz_flag'), 3)
                        ->orWhere(function ($q2) {
                            $q2->where(DB::raw('cms_form_mstr_title.cfmt_quiz_flag'), 2)
                                ->whereExists(function ($sub) {
                                    $sub->select(DB::raw(1))
                                        ->from('STX_PORTAL.dbo.portal_gencode_mstr as feedMark')
                                        ->whereColumn('feedMark.pgm_value', 'cms_form_mstr_title.id')
                                        ->where('feedMark.pgm_code', 'FP_INCLUDE_IN_FEED')
                                        ->whereNull('feedMark.deleted_at');
                                });
                        });
                });
            } elseif ($id === 'post') {
                // Posts only (includePages = false).
                $dataBuild->where(DB::raw('cms_form_mstr_title.cfmt_quiz_flag'), 3);
            } else {
                $dataBuild->where(DB::raw('cms_form_mstr_title.cfmt_quiz_flag'), 2);
            }

            // `publish_date` / `published_at` sort by the FP_PUBLISH_POSTS date
            // (so opted-in pages land by their chosen publish date). Everything
            // else sorts on the cms_form_mstr_title column. Note: no fan-out
            // join is used, so an ordinary ORDER BY is fine without DISTINCT.
            $orderByPublishDate = false;
            if (count($orderBy) > 0) {
                foreach ($orderBy as $order) {
                    foreach ($order as $field => $direction) {
                        // Remove quotes from field and direction if they exist
                        $cleanField = trim($field, '"');
                        $cleanDirection = trim($direction, '"');

                        if (in_array($cleanField, ['publish_date', 'published_at', 'published'])) {
                            $orderByPublishDate = true;
                            $dataBuild->orderBy(DB::raw('pg.pgm_value2'), $cleanDirection);
                        } else {
                            $dataBuild->orderBy(DB::raw('cms_form_mstr_title.' . $cleanField), $cleanDirection);
                        }
                    }
                }
            }

            if ($isPublisedOnly || $orderByPublishDate) {
                $data = $dataBuild->join(DB::raw('STX_PORTAL.dbo.portal_gencode_mstr as pg'), function ($join) {
                    $join->on(DB::raw('STX_CMS.dbo.cms_form_mstr_title.id'), '=', 'pg.pgm_value')
                        ->where('pg.pgm_code', 'FP_PUBLISH_POSTS')
                        ->whereNotNull('pg.pgm_value2')
                        ->whereNull('pg.deleted_at');
                });
            }

            if (!empty($tags)) {
                $decodedTagsArray = json_decode(base64_decode($tags), true);
                if (!is_array($decodedTagsArray)) {
                    $decodedTagsArray = [];
                }

                // Keep only real tag values. "all", empty, or blank entries mean
                // "no tag filter" — otherwise whereIn([...]) with no values
                // would match nothing and the feed would always be empty.
                $decodedTagsArray = array_values(array_filter($decodedTagsArray, function ($tag) {
                    return $tag !== null && $tag !== '' && $tag !== 'all';
                }));

                if (count($decodedTagsArray) > 0) {
                    $dataBuild->whereExists(function ($sub) use ($decodedTagsArray) {
                        $sub->select(DB::raw(1))
                            ->from('STX_PORTAL.dbo.portal_gencode_mstr as pgFilter')
                            ->whereColumn('pgFilter.pgm_value', 'cms_form_mstr_title.id')
                            ->where('pgFilter.pgm_code', 'FP_TAGS_LIST')
                            ->whereIn('pgFilter.pgm_value2', $decodedTagsArray)
                            ->whereNull('pgFilter.deleted_at');
                    });
                }

                // Category mapping: hide posts that belong to a category the
                // viewer is not allowed to see (fail closed).
                $hiddenCategories = \App\Support\CategoryAccess::hiddenCategories(request()->header('username'));

                if (!empty($hiddenCategories)) {
                    $dataBuild->whereNotExists(function ($sub) use ($hiddenCategories) {
                        $sub->select(DB::raw(1))
                            ->from('STX_PORTAL.dbo.portal_gencode_mstr as pgHidden')
                            ->whereColumn('pgHidden.pgm_value', 'cms_form_mstr_title.id')
                            ->where('pgHidden.pgm_code', 'FP_TAGS_LIST')
                            ->whereIn('pgHidden.pgm_value2', $hiddenCategories)
                            ->whereNull('pgHidden.deleted_at');
                    });
                }
            }

            if (count($filter) > 0) {
                foreach ($filter as $value) {
                    $column = $value['cols'] ?? $value['field'] ?? null;
                    $operator = $value['param'] ?? $value['params'] ?? '=';
                    $filterValue = $value['value'] ?? null;

                    if (!$column || $filterValue === null) {
                        continue;
                    }

                    if ($column === 'created_at' || $column === 'updated_at') {
                        $column = 'cms_form_mstr_title.' . $column;
                        $filterValue = $normalizeFilterValue($filterValue);
                        $dataBuild->whereBetween($column, [$filterValue . ' 00:00:00', $filterValue . ' 23:59:59']);
                    } else {
                        $filterValue = $normalizeFilterValue($filterValue);
                        $dataBuild->where($column, $operator, $filterValue);
                    }
                }
            }

            if ($isPaginated && $showMax > 0) {
                $data = $dataBuild->paginate((int) $showMax, ['*'], 'page', $page);
            } else {
                if ($showMax > 0 && !$isPaginated) {
                    $dataBuild->limit($showMax);
                }
                $data = $dataBuild->get();
            }

            $hasil = [];
            $items = $data;

            $hasil = $items->map(function ($value) use ($id, $tags, $isPublisedOnly, $orderBy, $isPaginated) {
                $getDataGencode = $this->getDataGencode(
                    'URL_PAGE_GEN',
                    ['pgm_value' => $value['id']],
                    [
                        'url' => 'pgm_desc|string',
                        'desc' => 'pgm_desc2|string',
                        'is_main' => 'pgm_value2|string',
                    ],
                    [],
                    true,
                    false
                );

                // return $value;

                $getPublished = $this->getDataGencode(
                    'FP_PUBLISH_POSTS',
                    ['pgm_value' => $value['id']],
                    [
                        'is_published' => 'pgm_value2|date',
                    ],
                    [],
                    true,
                    false
                );

                $getCategoriesUsers = $this->getDataGencode(
                    'FP_CATEGORY_USERS_POSTS',
                    ['pgm_value' => $value['p_u_username']],
                    [
                        'users_posts' => 'pgm_value|string',
                        'note' => 'pgm_desc|string',
                    ],
                    [],
                    true,
                    false
                );

                $getTagsData = $this->getDataGencode(
                    'FP_TAGS_LIST',
                    ['pgm_value' => (string) $value['id']],
                    [
                        'tags' => 'pgm_value2',
                    ],
                    [],
                );

                $getHashTagsData = $this->getDataGencode(
                    'FP_HASHTAGS_LIST',
                    ['pgm_value' => (string) $value['id']],
                    [
                        'hashtags' => 'pgm_value2',
                    ],
                    [],
                );

                $getTags = [];
                if (!empty($getTagsData)) {
                    foreach ($getTagsData as $tagItem) {
                        if (isset($tagItem['tags'])) {
                            $getTags[] = $tagItem['tags'];
                        }
                    }
                }

                $getHashTags = [];
                if (!empty($getHashTagsData)) {
                    foreach ($getHashTagsData as $hashTagItem) {
                        if (isset($hashTagItem['hashtags'])) {
                            $getHashTags[] = $hashTagItem['hashtags'];
                        }
                    }
                }

                return array_merge($value->toArray(), [
                    'url' => $getDataGencode['url'] ?? '',
                    'desc' => $getDataGencode['desc'] ?? '',
                    'is_main' => !empty($getDataGencode['is_main']) ? $getDataGencode['is_main'] : '0',
                    'is_published' => !empty($getPublished) && !empty($getPublished['is_published']) ? 1 : 0,
                    'publish_date' => !empty($getPublished['is_published']) ? $getPublished['is_published'] : '',
                    'categories_users' => $getCategoriesUsers ?? null,
                    'tags' => $getTags ?? [],
                    'hashtags' => $getHashTags ?? [],
                ]);
            })->filter();

            if ($isPaginated) {
                return [
                    'data' => array_values($hasil->toArray()),
                    'pagination' => [
                        'current_page' => $items->currentPage(),
                        'last_page' => $items->lastPage(),
                        'per_page' => $items->perPage(),
                        'total' => $items->total(),
                        'from' => $items->firstItem(),
                        'to' => $items->lastItem(),
                    ]
                ];
            }

            return array_values($hasil->toArray());
        } else {
            if (count($filter) > 0) {
                foreach ($filter as $value) {
                    $column = $value['cols'] ?? $value['field'] ?? null;
                    $operator = $value['param'] ?? $value['params'] ?? '=';
                    $filterValue = $value['value'] ?? null;

                    if (!$column || $filterValue === null) {
                        continue;
                    }

                    $filterValue = $normalizeFilterValue($filterValue);
                    $dataBuild->where($column, $operator, $filterValue);
                }
            }

            $data = (clone $dataBuild)->with([
                'formMaster' => function ($f) {
                    $f->where('cfm_parent_id', 0);
                    $f->with('formDetail.formAnswer');
                    $f->with('allChildrenContent.formDetail.formAnswer');
                    $f->orderBy('cfm_seq_name', 'asc');
                }
            ])->where('cfmt_quiz_flag', 0)
                ->orderBy('cms_form_mstr_title.created_at', 'desc')
                ->get();

            // Attach the form-level category tags so the list can show them.
            $data = $this->attachFormTags($data);
        }

        $hasilHeader = $this->getHeaderAllForms($data->toArray());

        // return $hasilHeader;
        $hasil = [];
        foreach ($hasilHeader as $key => $value) {
            $hasil[] = [
                'label' => $value['title'] . ' (' . count($value['forms']) . ' Rows Content)',
                'value' => $value
            ];
        }

        return response([
            'status' => count($hasil) > 0,
            'data' => $hasil
        ]);
    }

    public function showDetail(Request $request)
    {
        return $this->show(
            $request->id,
            $request->tags ?? '',
            $request->limit ?? 5,
            $request->orderBy ?? [],
            $request->isPublisedOnly ?? false,
            $request->isPaginated ?? false,
            $request->page ?? 1,
            $request->users ?? '',
            $request->filter ?? [],
            $request->input('includePages', true)
        );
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

    public function updateStatus(Request $request)
    {
        $formTitle = FormMasterTitle::find($request->id);
        if (!$formTitle) {
            return response(['status' => false, 'message' => 'Form not found'], 404);
        }

        $formTitle->cfmt_status = $request->input('status', 'draft');
        $formTitle->save();

        return response(['status' => true, 'message' => 'Status updated successfully']);
    }

    public function saveSetupTraining(Request $request)
    {
        $idRef = $request->idRef;
        if (!$idRef || !$request->has('setupTraining')) {
            return response(['status' => false, 'message' => 'Missing idRef or setupTraining'], 400);
        }

        $this->reconcileHistoryTableList($request, $idRef);

        foreach ($request->setupTraining as $key => $valueSetup) {
            PortalGencode::updateOrCreate([
                'pgm_code' => 'FORMS_SETUP',
                'pgm_value' => $idRef,
                'pgm_desc' => $key,
            ], [
                'pgm_code' => 'FORMS_SETUP',
                'pgm_value' => $idRef,
                'pgm_value2' => is_array($valueSetup) ? json_encode($valueSetup) : $valueSetup,
                'pgm_desc' => $key,
                'pgm_created_by' => $request->header('username'),
            ]);
        }

        return response(['status' => true, 'message' => 'Setup training saved successfully']);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $form = FormMasterTitle::withTrashed()->find($id);
        if (!$form) {
            return response(['status' => false, 'message' => 'Form not found'], 404);
        }

        $form->delete();

        return response([
            'status' => true,
            'message' => 'Form moved to trash successfully.'
        ]);
    }

    public function restore($id)
    {
        $form = FormMasterTitle::withTrashed()->find($id);
        if (!$form) {
            return response(['status' => false, 'message' => 'Form not found'], 404);
        }

        $form->restore();

        return response([
            'status' => true,
            'message' => 'Form restored successfully.'
        ]);
    }

    public function trashed()
    {
        $forms = FormMasterTitle::onlyTrashed()
            ->with(['formMaster', 'quizSetup', 'shared'])
            ->get();

        return response([
            'status' => true,
            'data' => $forms
        ]);
    }

    public function destroyAnswers($id, $batchID)
    {
        if (FormSubmission::query()
            ->where('cfm_id', (int) $id)
            ->where('cfaud_batch', (int) $batchID)
            ->where('status', FormSubmission::STATUS_AWAITING_APPROVAL)
            ->exists()) {
            return $this->handleError(
                'This submission is waiting for approval and cannot be deleted.',
                [],
                422
            );
        }

        // Delete approval (per-action AMS): when configured, the answers are
        // only removed once the AMS approval is approved.
        $setup = $this->getSetupFormsForForm((string) $id);
        $deleteApprovalMode = trim((string) ($setup['approvalDeleteMode'] ?? ''));
        if ($deleteApprovalMode !== '' && strtolower($deleteApprovalMode) !== 'none') {
            if ($this->hasPendingDeleteApproval($id, $batchID)) {
                return $this->handleError(
                    'A delete request for this submission is already waiting for approval.',
                    [],
                    422
                );
            }

            $approval = $this->sendApproval(new Request([
                'idRef' => (int) $id,
                'username' => (string) (request()->header('username') ?? 'CMS'),
                'batch_id' => (int) $batchID,
                'action' => 'delete',
            ]));

            $payload = $approval instanceof \Illuminate\Http\JsonResponse
                ? json_decode($approval->getContent(), true)
                : $approval;

            if (is_array($payload) && ($payload['status'] ?? false) === true) {
                return $this->handleResponse([], 'Deletion request sent for approval.');
            }

            return $this->handleError('Failed to send deletion approval request.', [], 422);
        }

        $delete = FormAnswerUserDet::where('cfm_id', $id)
            ->where('cfaud_batch', $batchID)
            ->delete();

        if ($delete) {
            $this->cancelLinkedTicketsForBatch(
                $id,
                $batchID,
                (string) (request()->header('username') ?? 'CMS')
            );

            return $this->handleResponse([], 'Form answers deleted successfully.');
        } else {
            return $this->handleError('Failed to delete form answers.', []);
        }
    }

    private function cancelLinkedTicketsForBatch($formId, $batchId, string $actor): void
    {
        $submissionIds = FormSubmission::query()
            ->where('cfm_id', (int) $formId)
            ->where('cfaud_batch', (int) $batchId)
            ->pluck('id');

        if ($submissionIds->isEmpty()) {
            return;
        }

        $references = FormSubmissionItem::query()
            ->whereIn('submission_id', $submissionIds)
            ->whereNotNull('item_reference')
            ->pluck('item_reference')
            ->filter()
            ->unique()
            ->values();

        if ($references->isEmpty()) {
            return;
        }

        $service = app(TicketService::class);

        foreach (Ticket::query()->whereIn('tktt_number', $references)->get() as $ticket) {
            try {
                $service->cancelFromCms(
                    $ticket,
                    $actor,
                    'CMS form submission deleted. Ticket cancelled automatically.'
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('CMS ticket cancellation failed', [
                    'ticket_id' => (int) $ticket->id,
                    'form_id' => $formId,
                    'batch_id' => $batchId,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    private function hasPendingDeleteApproval($formId, $batchId): bool
    {
        return FormAMSMapDet::query()
            ->where('cfamd_cfm_id', (int) $formId)
            ->where('cfamd_cfaud_batch', (int) $batchId)
            ->where('cfamd_desc', 'delete')
            ->exists();
    }

    private function approveDeleteAnswers($formId, $batchId, string $actor = 'AMS'): int
    {
        $deleted = FormAnswerUserDet::where('cfm_id', $formId)
            ->where('cfaud_batch', $batchId)
            ->delete();

        if ($deleted > 0) {
            $this->cancelLinkedTicketsForBatch($formId, $batchId, $actor);
        }

        return $deleted;
    }

    /**
     * Delete many form answer batches in one request.
     *
     * Accepts either:
     *   { items: [{ form_id, batch_id }, ...] }
     *   { ids: ["formId:batchId", ...] }
     */
    public function destroyAnswersBulk(Request $request)
    {
        $items = $request->input('items', []);
        $ids = $request->input('ids', []);

        $pairs = [];

        if (is_array($items)) {
            foreach ($items as $item) {
                if (is_array($item) && isset($item['form_id'], $item['batch_id'])) {
                    $pairs[] = [(string) $item['form_id'], (string) $item['batch_id']];
                }
            }
        }

        if (empty($pairs) && is_array($ids)) {
            foreach ($ids as $id) {
                if (is_string($id) && strpos($id, ':') !== false) {
                    [$formId, $batchId] = explode(':', $id, 2);
                    $pairs[] = [(string) $formId, (string) $batchId];
                }
            }
        }

        if (empty($pairs)) {
            return $this->handleError('No rows provided for deletion.', []);
        }

        $blocked = [];
        foreach ($pairs as [$formId, $batchId]) {
            if (FormSubmission::query()
                ->where('cfm_id', (int) $formId)
                ->where('cfaud_batch', (int) $batchId)
                ->where('status', FormSubmission::STATUS_AWAITING_APPROVAL)
                ->exists()) {
                $blocked[] = ['form_id' => $formId, 'batch_id' => $batchId];
            }
        }

        if ($blocked !== []) {
            return $this->handleError(
                'One or more submissions are waiting for approval and cannot be deleted.',
                $blocked,
                422
            );
        }

        $deleted = 0;
        $pendingApproval = 0;
        $actor = (string) (request()->header('username') ?? 'CMS');
        foreach ($pairs as [$formId, $batchId]) {
            $setup = $this->getSetupFormsForForm((string) $formId);
            $deleteApprovalMode = trim((string) ($setup['approvalDeleteMode'] ?? ''));

            if ($deleteApprovalMode !== '' && strtolower($deleteApprovalMode) !== 'none') {
                if ($this->hasPendingDeleteApproval($formId, $batchId)) {
                    continue;
                }

                $approval = $this->sendApproval(new Request([
                    'idRef' => (int) $formId,
                    'username' => $actor,
                    'batch_id' => (int) $batchId,
                    'action' => 'delete',
                ]));

                $payload = $approval instanceof \Illuminate\Http\JsonResponse
                    ? json_decode($approval->getContent(), true)
                    : $approval;

                if (is_array($payload) && ($payload['status'] ?? false) === true) {
                    $pendingApproval++;
                }

                continue;
            }

            $deletedRows = FormAnswerUserDet::where('cfm_id', $formId)
                ->where('cfaud_batch', $batchId)
                ->delete();

            if ($deletedRows > 0) {
                $this->cancelLinkedTicketsForBatch($formId, $batchId, $actor);
            }

            $deleted += $deletedRows;
        }

        $message = $pendingApproval > 0
            ? ($deleted > 0
                ? 'Form answers deleted; the rest were sent for approval.'
                : 'Deletion request(s) sent for approval.')
            : 'Form answers deleted successfully.';

        return $this->handleResponse([
            'deleted' => $deleted,
            'pending_approval' => $pendingApproval,
            'requested' => count($pairs),
        ], $message);
    }

    public function viewByLinkForm(Request $request, $link)
    {
        $getID = FormShareDet::where('cfsd_gen_link', $link)->first();
        if (!$getID) {
            $app = PortalApp::where('am_app_url', 'like', '%' . $link . '%')->first();
            if ($app && str_starts_with($app->am_app_code, 'FRM-')) {
                $formId = substr($app->am_app_code, 4);
                $getID = (object) ['cfmt_id' => $formId];
            } else {
                return response(['status' => false, 'message' => 'Form link not found'], 404);
            }
        }

        $data = formMasterTitle::with([
            'formMaster' => function ($f) {
                $f->where('cfm_parent_id', 0);
                $f->with('formDetail.formAnswer');
                $f->with('allChildrenContent.formDetail.formAnswer');
            }
        ])->with(['quizSetup', 'shared'])->where('cfmt_quiz_flag', 0)
            ->where('id', $getID->cfmt_id)
            ->get();

        $hasilHeader = $this->getHeaderAllForms($data->toArray());

        if (empty($hasilHeader)) {
            return response([
                'status' => false,
                'message' => 'Form not found'
            ], 404);
        }

        $formData = $hasilHeader[0];

        if (($formData['status'] ?? 'draft') === 'closed') {
            return response([
                'status' => false,
                'message' => 'This form is no longer accepting responses.'
            ], 403);
        }

        $setup = $formData['setupTraining'] ?? [];
        $memberBypass = false;
        $isMainMenuLink = isset($getID->cfsd_is_menu) && $getID->cfsd_is_menu == 1;
        if (!$isMainMenuLink) {
            $appFallback = PortalApp::where('am_app_url', 'like', '%' . $link . '%')->first();
            $isMainMenuLink = $appFallback && str_starts_with($appFallback->am_app_code, 'FRM-');
        }
        if (!$isMainMenuLink) {
            $listOn = in_array($setup['specificUserSetViewHistory'] ?? null, [true, 1, '1', 'true'], true);
            if ($listOn) {
                $list = is_array($setup['listSpecificUserRoleSetViewHistory'] ?? null) ? $setup['listSpecificUserRoleSetViewHistory'] : [];
                $username = $request->header('username') ?? '';
                $roleId = $request->header('roleid') ?? '';
                if (($setup['userView'] ?? 'user') === 'role') {
                    $memberBypass = collect($list)->contains(fn($r) => (string) $r === (string) $roleId);
                } else {
                    $memberBypass = collect($list)->contains(fn($u) => strtolower(trim((string) $u)) === strtolower(trim((string) $username)));
                }
            }
        } else {
            $memberBypass = true;
        }
        $addPeriod = isset($setup['addPeriod']) && ($setup['addPeriod'] === true || $setup['addPeriod'] == 1 || $setup['addPeriod'] === '1');

        if (!$memberBypass && $addPeriod) {
            $now = now()->format('Y-m-d H:i');
            $start = $setup['startQuiz'] ?? null;
            $end = $setup['endQuiz'] ?? null;

            if (!empty($start) && $now < $start) {
                return response([
                    'status' => false,
                    'message' => 'This form is not yet available. It will open on ' . $start . '.'
                ], 403);
            }

            if (!empty($end) && $now > $end) {
                return response([
                    'status' => false,
                    'message' => 'This form is no longer available. The deadline was ' . $end . '.'
                ], 403);
            }
        }

        $connectedMRS = $this->getConnectedMRS((string) $getID->cfmt_id);
        if (!$memberBypass && !empty($connectedMRS) && !empty($connectedMRS->id)) {
            $periodUsername = $request->header('username');
            if (!empty($periodUsername)) {
                $periodRow = PortalGencode::where('pgm_code', 'MRS_FORM_PERIOD')
                    ->whereRaw(SqlDialect::castText('pgm_value', 'sqlsrv') . ' = ?', [(string) $connectedMRS->id])
                    ->whereRaw(SqlDialect::castText('pgm_value2', 'sqlsrv') . ' = ?', [(string) $periodUsername])
                    ->first();
                if (!empty($periodRow) && !empty($periodRow->pgm_value3)) {
                    $period = json_decode($periodRow->pgm_value3, true);
                    if (!empty($period['from']) && !empty($period['to'])) {
                        $periodNow = now()->format('Y-m-d H:i');
                        $toBound = strlen($period['to']) <= 10 ? $period['to'] . ' 23:59:59' : $period['to'];
                        if ($periodNow < $period['from'] || $periodNow > $toBound) {
                            return response([
                                'status' => false,
                                'message' => 'This form is outside the active period.'
                            ], 403);
                        }
                    }
                }
            }
        }

        $hasil = [
            'label' => $formData['title'] . ' (' . count($formData['forms']) . ' Rows Content)',
            'value' => $formData
        ];

        return response([
            'status' => count($hasil) > 0,
            'data' => $hasil
        ]);
    }

    public function cloneForm(Request $request)
    {
        $sourceId = $request->input('id');
        $newYear = $request->input('year', null);
        $newTitle = $request->input('title', null);

        $source = FormMasterTitle::with([
            'formMaster' => function ($f) {
                $f->where('cfm_parent_id', 0);
                $f->with('formDetail');
                $f->with('allChildrenContent');
            }
        ])->find($sourceId);

        if (!$source) {
            return $this->handleError('Source form not found.', []);
        }

        $newTitle = $newTitle ?? $source->cfmt_title . ' (Copy)';

        $newMaster = FormMasterTitle::create([
            'p_u_username' => $request->header('username'),
            'cfmt_title' => $newTitle,
            'cfmt_quiz_flag' => $source->cfmt_quiz_flag,
            'cfmt_status' => 'draft',
            'cfmt_year' => $newYear,
        ]);

        $idMap = [];

        foreach ($source->formMaster as $block) {
            $newBlock = FormMaster::create([
                'p_u_username' => $request->header('username'),
                'cfmt_id' => $newMaster->id,
                'cfm_type' => $block->cfm_type,
                'cfm_seq_name' => $block->cfm_seq_name,
                'cfm_content' => $block->cfm_content,
                'cfm_parent_id' => 0,
                'cfm_required' => $block->cfm_required,
            ]);

            $idMap[$block->id] = $newBlock->id;

            foreach ($block->formDetail as $detail) {
                FormMultiDet::create([
                    'cfm_id' => $newBlock->id,
                    'cfmd_value' => $detail->cfmd_value,
                    'cfmd_name' => $detail->cfmd_name,
                ]);
            }

            foreach ($block->allChildrenContent as $child) {
                $newChild = FormMaster::create([
                    'p_u_username' => $request->header('username'),
                    'cfmt_id' => $newMaster->id,
                    'cfm_type' => $child->cfm_type,
                    'cfm_seq_name' => $child->cfm_seq_name,
                    'cfm_content' => $child->cfm_content,
                    'cfm_parent_id' => $newBlock->id,
                    'cfm_required' => $child->cfm_required,
                ]);

                $idMap[$child->id] = $newChild->id;

                foreach ($child->formDetail as $childDetail) {
                    FormMultiDet::create([
                        'cfm_id' => $newChild->id,
                        'cfmd_value' => $childDetail->cfmd_value,
                        'cfmd_name' => $childDetail->cfmd_name,
                    ]);
                }
            }
        }

        if ($source->cfmt_quiz_flag === 1 && $source->quizSetup) {
            FormSetupDet::create([
                'cfmt_id' => $newMaster->id,
                'cfsd_res_show' => $source->quizSetup->cfsd_res_show,
                'cfsd_ans_show' => $source->quizSetup->cfsd_ans_show,
                'cfsd_rand_quest' => $source->quizSetup->cfsd_rand_quest,
                'cfsd_ans_loc' => $source->quizSetup->cfsd_ans_loc,
                'cfsd_timer' => $source->quizSetup->cfsd_timer,
                'cfsd_timer_quest' => $source->quizSetup->cfsd_timer_quest,
                'cfsd_hours' => $source->quizSetup->cfsd_hours,
                'cfsd_min' => $source->quizSetup->cfsd_min,
                'cfsd_sec' => $source->quizSetup->cfsd_sec,
                'cfsd_min_pass' => $source->quizSetup->cfsd_min_pass,
                'cfsd_start_quiz' => '',
                'cfsd_end_quiz' => '',
                'cfsd_real_start_quiz' => '',
                'cfsd_real_end_quiz' => '',
                'cfsd_quest_limit' => $source->quizSetup->cfsd_quest_limit,
            ]);
        } else {
            $sourceSetup = $this->getSetupFormsForForm($sourceId);
            if (!empty($sourceSetup)) {
                foreach ($sourceSetup as $key => $value) {
                    if (in_array($key, ['isRPA', 'rpaId', 'rpaParams', 'isApproval', 'isAPI', 'apiOpt', 'isNotif', 'connectedMRS'])) {
                        continue;
                    }
                    PortalGencode::updateOrCreate([
                        'pgm_code' => 'FORMS_SETUP',
                        'pgm_value' => $newMaster->id,
                        'pgm_desc' => $key,
                    ], [
                        'pgm_code' => 'FORMS_SETUP',
                        'pgm_value' => $newMaster->id,
                        'pgm_value2' => is_array($value) ? json_encode($value) : $value,
                        'pgm_desc' => $key,
                        'pgm_created_by' => $request->header('username'),
                    ]);
                }
            }
        }

        // Pages/posts store their URL slug, description and main-page flag in the
        // URL_PAGE_GEN gencode (not in the form blocks), so copy that row too —
        // otherwise the clone has no URL and falls off the page/post list.
        if (in_array((int) $source->cfmt_quiz_flag, [2, 3], true)) {
            $sourceUrlGen = PortalGencode::where('pgm_code', 'URL_PAGE_GEN')
                ->where('pgm_value', $sourceId)
                ->first();

            PortalGencode::create([
                'pgm_code' => 'URL_PAGE_GEN',
                'pgm_value' => $newMaster->id,
                'pgm_desc' => Str::slug($newTitle),
                'pgm_desc2' => $sourceUrlGen->pgm_desc2 ?? '',
                // Never duplicate the "main page" designation.
                'pgm_value2' => '0',
                'pgm_created_by' => $request->header('username'),
            ]);
        }

        return $this->handleResponse([
            'id' => $newMaster->id,
            'title' => $newMaster->cfmt_title,
        ], 'Form cloned successfully!');
    }

    /**
     * Build page blocks from a natural-language description using the AI router.
     *
     * The model is constrained (json_object) to return the page builder's own
     * block schema. Everything it returns is re-validated and sanitized here
     * before reaching the client — never trust model output.
     *
     * @return \Illuminate\Http\JsonResponse|array
     */
    public function buildPageWithAi(Request $request)
    {
        $request->validate([
            'description' => 'required|string|max:6000',
            'blocks' => 'nullable|array',
            'mode' => 'nullable|in:replace,append',
        ]);

        $apiKey = config('ninerouter.api_key');
        $apiUrl = config('ninerouter.url');

        if (empty($apiKey) || empty($apiUrl)) {
            return [
                'status' => false,
                'message' => 'AI router is not configured (NINEROUTER_URL / NINEROUTER_API_KEY).',
            ];
        }

        $description = trim((string) $request->input('description'));
        $mode = $request->input('mode', 'replace');
        $current = $mode === 'append' && is_array($request->input('blocks'))
            ? $request->input('blocks')
            : [];

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}",
                'Content-Type' => 'application/json',
            ])
                ->timeout(120)
                ->connectTimeout(15)
                ->post($apiUrl, [
                    'model' => config('ninerouter.page_builder_model') ?: 'profitsol-document-extractor-combo',
                    'messages' => [
                        ['role' => 'system', 'content' => $this->pageBuilderSystemPrompt()],
                        ['role' => 'user', 'content' => $this->pageBuilderUserPrompt($description, $current)],
                    ],
                    'response_format' => ['type' => 'json_object'],
                    'max_tokens' => 8192,
                    'temperature' => 0.3,
                ]);
        } catch (\Throwable $e) {
            return [
                'status' => false,
                'message' => 'AI request failed: ' . $e->getMessage(),
            ];
        }

        if ($response->failed()) {
            $body = (string) $response->body();
            \Log::error('aiPageBuild: AI router returned an error.', [
                'status' => $response->status(),
                'body' => $body,
                'model' => config('ninerouter.page_builder_model'),
            ]);

            return [
                'status' => false,
                'message' => 'AI router error (HTTP ' . $response->status() . '): ' . Str::limit($body, 600),
            ];
        }

        $aiData = $this->decodeAiJsonContent($response->body());
        if (!is_array($aiData)) {
            return [
                'status' => false,
                'message' => 'AI response was not valid JSON. Please try rephrasing your request.',
            ];
        }

        $rawBlocks = $aiData['blocks'] ?? ($aiData['forms'] ?? null);

        // Some models return the block list directly as a top-level array.
        if (!is_array($rawBlocks) && array_is_list($aiData)) {
            $rawBlocks = $aiData;
        }

        // A single block returned on its own.
        if (!is_array($rawBlocks) && isset($aiData['type']) && is_string($aiData['type'])) {
            $rawBlocks = [$aiData];
        }

        // Last-ditch search: dig through nested keys and find a list that
        // looks like blocks. This catches responses such as
        // { "page": { "title": ..., "sections": [ ...blocks... ] } }
        if (!is_array($rawBlocks)) {
            $rawBlocks = $this->findAiBlocks($aiData);
        }

        if (!is_array($rawBlocks)) {
            $topKeys = is_array($aiData)
                ? implode(', ', array_map('strval', array_keys($aiData)))
                : get_debug_type($aiData);

            return [
                'status' => false,
                'message' => 'AI response did not contain any blocks (envelope keys: ' . $topKeys . ').',
            ];
        }

        $count = 0;
        $blocks = $this->normalizeAiBlockList($rawBlocks, 0, $count);

        if ($mode === 'append') {
            $existingCount = 0;
            $existing = $this->normalizeAiBlockList($current, 0, $existingCount);
            $blocks = array_merge($existing, $blocks);
        }

        if (empty($blocks)) {
            return [
                'status' => false,
                'message' => 'AI did not produce any usable blocks. Try describing the page differently.',
            ];
        }

        return [
            'status' => true,
            'message' => 'Page generated successfully.',
            'data' => [
                'title' => isset($aiData['title']) && is_string($aiData['title']) ? trim($aiData['title']) : null,
                'blocks' => $blocks,
                'mode' => $mode,
            ],
        ];
    }

    /**
     * The contract handed to the AI: allowed widget types and their content
     * fields, plus the rules it must follow.
     */
    private function pageBuilderSystemPrompt(): string
    {
        return <<<'PROMPT'
You are the page-builder assistant for the STX-I Portal. Given a user's description, return a JSON object describing the page as a list of content blocks.

OUTPUT FORMAT (strict JSON, no markdown, no commentary):
{
  "title": "short page title",
  "blocks": [ <block>, ... ]
}

A <block> is:
{
  "type": "<one of the allowed types>",
  "width": <integer 1-12, default 12>,
  "content": { ...type-specific fields... }
}

ALLOWED TYPES AND CONTENT FIELDS (use ONLY these):
- text:       { "body": "<HTML: <p>, <strong>, <em>, <ul>/<li>, <a href>" }
- html:       { "body": "<raw HTML>", "padding": "", "customCss": "" }
- image:      { "src": "<image URL>", "alt": "", "caption": "", "width": "100", "height": null, "fit": "contain|cover|fill", "fillHeight": false }
- button:     { "label": "...", "url": "...", "color": "primary|secondary|accent|positive|negative|info|warning|dark", "variant": "flat|outline|unelevated|push|round|square", "size": "sm|md|lg|xl", "align": "left|center|right", "icon": null, "iconPosition": "left|right", "menuItems": [ { "type": "url", "label": "...", "icon": null, "url": "..." } ] }  (menuItems optional; when non-empty the button becomes a dropdown. AI must only use type "url")
- divider:    { "style": "solid|dashed|dotted", "thickness": 1, "color": "#e0e0e0", "marginY": 16 }
- spacer:     { "height": 40 }
- columns:    { "columns": [ { "size": <1-12>, "children": [ <block>, ... ] }, ... ], "gap": "none|sm|md|lg", "rowGap": "none|sm|md|lg" }
- container:  { "children": [ <block>, ... ], "background": "#ffffff", "padding": "16px", "borderRadius": "8px", "contentAlign": "left|center|right", "maxWidth": "", "rowGap": "none|sm|md|lg", "bgFullWidth": false, "bgScrim": "" }
  Container background layers: a CHILD image or html with "pinBackground": true renders behind the container's other content (set that image's "fillHeight": true and "fit": "cover"). Only ONE pinned layer per container. "bgScrim" is an overlay tint over pinned backgrounds (e.g. "rgba(0,0,0,0.35)") so text stays readable; leave "" otherwise.
- carousel:   { "slides": [ { "children": [ <block>, ... ] }, ... ], "height": "300px", "navigation": true, "arrows": true, "autoplay": false, "autoplaySpeed": 5, "infinite": true, "transition": "slide-right" }
- card:       { "title": "...", "subtitle": "...", "image": "<url>", "imageHeight": "160px", "icon": "<material icon name>", "buttonLabel": "", "buttonUrl": "", "background": "#0b3d2e", "textColor": "#ffffff", "borderRadius": "16px", "padding": "20px 16px", "align": "left|center|right" }
- list:       { "items": [ { "icon": "<material icon>", "title": "...", "desc": "...", "url": "" } ], "dividers": true, "showIcon": true }
- accordion:  { "items": [ { "title": "...", "body": "<p>...</p>" } ] }
- tabs:       { "tabs": [ { "title": "...", "body": "<p>...</p>" } ] }
- countdown:  { "label": "Coming Soon", "targetDate": "YYYY-MM-DD HH:mm", "theme": "light|dark" }
- qrcode:     { "text": "<url or text>", "size": 200, "foreground": "#000000", "background": "#ffffff" }
- posts:      { "title": "", "layout": "list|grid", "category": [], "maxShow": 5 }
- files:      { "title": "", "layout": "grid", "maxShow": 5 }
- embed:      { "url": "<embed URL>", "ratio": "16:9", "objectFit": "cover", "borderRadius": "8px" }
- sharepoint: { "title": "", "source": "onedrive", "siteName": "", "folderPath": "", "layout": "list" }

RULES:
1. Return ONLY the JSON object. No markdown fences, no prose.
2. The JSON MUST have exactly this shape: { "title": "<string>", "blocks": [ ...block objects... ] }. "blocks" MUST be a top-level key and MUST be an array of block objects. Never omit it.
3. Use ONLY the types and fields listed above. Never invent types or fields.
4. "width" is the 12-column grid span (default 12). Use "columns" to place content side by side.
5. Blocks may be nested inside columns[].children, container.children and carousel.slides[].children (max 4 levels).
6. You do not know real assets: for image "src" use "" or "https://placehold.co/600x400" so the user can replace it.
7. Write all user-facing copy in the SAME language as the user's description (Indonesian or English).
8. Keep the page focused: a hero/title area, a few meaningful sections and a call to action. Avoid many empty blocks.
9. Never include internal fields such as "id", "seq_name", "_dbId", "databases".
10. Output COMPACT JSON: no indentation, no line breaks and no spaces outside strings. The response size is limited, so pretty-printing can truncate it and make it invalid.
11. Use at most about 30 blocks in total (including nested ones). Prefer concise copy over many blocks.
12. Every block may also carry "anchorId" (e.g. "hero", "agenda", "register"): a section name that buttons can scroll to via url "#<anchorId>". Give distinctive sections an anchorId and point buttons at "#<anchorId>" instead of "#". Keep ids unique per page.

EXAMPLE — a valid response for "company gathering landing page" (copy this structure exactly):
{
  "title": "Company Gathering 2026",
  "blocks": [
    {
      "type": "container",
      "width": 12,
      "content": {
        "background": "#0b3d2e",
        "padding": "32px",
        "borderRadius": "12px",
        "children": [
          { "type": "text", "width": 12, "content": { "body": "<h2>Company Gathering 2026</h2><p>Join us for a day of fun and team building.</p>" } },
          { "type": "button", "width": 12, "content": { "label": "Register", "url": "#", "color": "primary", "variant": "unelevated", "align": "center" } }
        ]
      }
    },
    {
      "type": "columns",
      "width": 12,
      "content": {
        "columns": [
          { "size": 6, "children": [ { "type": "text", "width": 12, "content": { "body": "<p>Agenda: opening, games, dinner.</p>" } } ] },
          { "size": 6, "children": [ { "type": "qrcode", "width": 12, "content": { "text": "https://maps.example.com", "size": 200 } } ] }
        ]
      }
    }
  ]
}
PROMPT;
    }

    /**
     * The user message: the description plus, for append mode, the existing
     * block tree as context.
     */
    private function pageBuilderUserPrompt(string $description, array $current): string
    {
        $prompt = "Build a page from this description:\n\n" . $description;

        if (!empty($current)) {
            $prompt .= "\n\nThe page already contains these blocks (JSON). Add new blocks that fit naturally with them, and do not repeat what is already there:\n"
                . json_encode($current, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $prompt;
    }

    /**
     * Extract and decode the assistant's JSON from an OpenAI/Gemini-style router
     * response, tolerating markdown fences and stray control characters.
     */
    private function decodeAiJsonContent(string $rawBody): ?array
    {
        $rawBody = trim($rawBody);
        // trim() does not remove a UTF-8 BOM / zero-width chars; json_decode
        // rejects them, so strip them before anything else.
        $rawBody = preg_replace('/^[\x{FEFF}\x{200B}-\x{200D}]+/u', '', $rawBody) ?? $rawBody;

        \Log::info('aiPageBuild: raw router body', ['body' => Str::limit($rawBody, 4000)]);

        // Assistant text pulled from the envelope. Kept separate from $directs so
        // a failed content parse never falls back to the envelope itself.
        $contentTexts = [];
        // Payloads that might already be the final object.
        $directs = [];

        $outer = json_decode($rawBody, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_array($outer)) {
            $content = $outer['choices'][0]['message']['content']
                ?? $outer['candidates'][0]['content']['parts'][0]['text']
                ?? $outer['content']
                ?? $outer['data']['content']
                ?? null;

            if (is_array($content)) {
                $directs[] = $content;
            } elseif (is_string($content) && $content !== '') {
                $contentTexts[] = $content;
            } else {
                // No envelope content field: the body may already be the payload.
                $directs[] = $outer;
            }
        } else {
            // Possibly a Server-Sent Events stream: collect every `data:` payload.
            $sawData = false;
            foreach (preg_split('/\r?\n/', $rawBody) as $line) {
                $line = trim($line);
                if (stripos($line, 'data:') !== 0) {
                    continue;
                }
                $payload = trim(substr($line, 5));
                if ($payload === '' || $payload === '[DONE]') {
                    continue;
                }
                $decoded = json_decode($payload, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
                if (is_array($decoded)) {
                    $sawData = true;
                    $directs[] = $decoded;
                    $delta = $decoded['choices'][0]['delta']['content']
                        ?? $decoded['choices'][0]['message']['content']
                        ?? null;
                    if (is_string($delta) && $delta !== '') {
                        $contentTexts[] = $delta;
                    }
                }
            }

            if (!$sawData) {
                // If the body isn't an SSE stream, it may still be a malformed
                // envelope with a valid escaped content string. Try to grab that
                // content directly rather than parsing the whole broken body.
                $regexContent = $this->extractEnvelopeContent($rawBody);
                if ($regexContent !== null) {
                    $contentTexts[] = $regexContent;
                } else {
                    $contentTexts[] = $rawBody;
                }
            }
        }

        // 1) A payload that already carries blocks/forms is the answer.
        foreach ($directs as $direct) {
            if (is_array($direct) && (isset($direct['blocks']) || isset($direct['forms']))) {
                return $direct;
            }
        }

        // 2) Parse the assistant content (and, when truncated, its repair).
        foreach ($contentTexts as $text) {
            $decoded = $this->decodeJsonLoose($text);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        \Log::warning('aiPageBuild: could not decode any JSON from the router response.', [
            'content_tail' => Str::limit((string) end($contentTexts), 300),
        ]);

        return null;
    }

    /**
     * Extract the escaped "content" value from an OpenAI/Gemini-style envelope
     * via a targeted scan, then unescape it. Works even when the rest of the
     * body is malformed JSON (something json_decode never recovers from).
     */
    private function extractEnvelopeContent(string $body): ?string
    {
        $positions = [];
        $offset = 0;

        while (($pos = strpos($body, '"content"', $offset)) !== false) {
            $positions[] = $pos;
            $offset = $pos + 9;
        }

        // Later matches win: choices[0].message.content is usually the last one.
        foreach (array_reverse($positions) as $pos) {
            $i = $pos + 9;
            $length = strlen($body);

            while ($i < $length && ctype_space($body[$i])) {
                $i++;
            }
            if ($i >= $length || $body[$i] !== ':') {
                continue;
            }
            $i++;

            while ($i < $length && ctype_space($body[$i])) {
                $i++;
            }
            if ($i >= $length || $body[$i] !== '"') {
                continue;
            }

            // Scan to the matching closing quote, skipping escaped quotes.
            $start = $i;
            $i++;
            $escape = false;

            for (; $i < $length; $i++) {
                $ch = $body[$i];
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;
                    continue;
                }
                if ($ch === '"') {
                    break;
                }
            }

            if ($i >= $length) {
                continue; // Unterminated string; let other paths handle it.
            }

            // Includes both quotes; json_decode does the unescaping for us.
            $escaped = substr($body, $start, $i - $start + 1);
            $decoded = json_decode($escaped, true);

            if (is_string($decoded) && trim($decoded) !== '') {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Decode a string that may contain prose, markdown fences, control chars
     * and/or a JSON value embedded in surrounding text.
     */
    private function decodeJsonLoose(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```[a-z]*\s*/i', '', $text) ?? $text;
            $text = preg_replace('/```\s*$/', '', $text) ?? $text;
            $text = trim($text);
        }

        $text = preg_replace('/^[\x{FEFF}\x{200B}-\x{200D}]/u', '', $text) ?? $text;

        $decoded = json_decode($text, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_array($decoded)) {
            return $decoded;
        }

        $candidates = [$text];

        // Control characters often make the JSON invalid.
        $clean = str_replace(["\r\n", "\r", "\n", "\t"], " ", $text);
        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', $clean) ?? $clean;
        $clean = preg_replace('/[\xC2][\x80-\x9F]/', '', $clean) ?? $clean;
        $candidates[] = $clean;

        // Trailing commas before } or ] are a common model mistake.
        $candidates[] = preg_replace('/,\s*([}\]])/', '$1', $clean) ?? $clean;

        foreach ($candidates as $candidate) {
            $decoded = json_decode($candidate, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_array($decoded)) {
                return $decoded;
            }

            $fragment = $this->extractFirstJsonObject($candidate);
            if ($fragment !== null) {
                $decoded = json_decode($fragment, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }

            $repaired = $this->repairTruncatedJson($candidate);
            if ($repaired !== null) {
                $decoded = json_decode($repaired, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    /**
     * Best-effort repair of a truncated JSON string. Returns null when no JSON
     * start is found.
     */
    private function repairTruncatedJson(string $text): ?string
    {
        $start = strpos($text, '{');
        if ($start === false) {
            $start = strpos($text, '[');
            if ($start === false) {
                return null;
            }
        }

        $text = substr($text, $start);
        $length = strlen($text);
        $stack = [];
        $inString = false;
        $escape = false;
        $lastComplete = null;

        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];

            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inString = false;
                    $lastComplete = $i;
                }
                continue;
            }

            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{' || $ch === '[') {
                $stack[] = $ch;
            } elseif ($ch === '}' || $ch === ']') {
                if (empty($stack)) {
                    continue;
                }
                array_pop($stack);
                if (empty($stack)) {
                    $lastComplete = $i;
                }
            }
        }

        if ($lastComplete !== null) {
            return substr($text, 0, $lastComplete + 1);
        }

        if (empty($stack)) {
            return $text;
        }

        $repaired = $text;
        if ($inString) {
            $repaired .= '"';
        }

        // Remove a dangling comma or half-written key/value before closing.
        $repaired = preg_replace('/,\s*$/', '', $repaired) ?? $repaired;
        $repaired = preg_replace('/:\s*$/', ': null', $repaired) ?? $repaired;
        $repaired = preg_replace('/"[^"]*$/', '"', $repaired) ?? $repaired;

        foreach (array_reverse($stack) as $open) {
            $repaired .= $open === '{' ? '}' : ']';
        }

        return $repaired;
    }

    /**
     * Return the first balanced {...} JSON object found in a string, ignoring
     * braces that live inside strings.
     */
    private function extractFirstJsonObject(string $text): ?string
    {
        $length = strlen($text);
        $start = strpos($text, '{');
        if ($start === false) {
            return null;
        }

        $depth = 0;
        $inString = false;
        $escape = false;

        for ($i = $start; $i < $length; $i++) {
            $ch = $text[$i];

            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    /**
     * Allowed content fields per widget type. Keys are the block types the AI
     * (and this validator) may use.
     *
     * @return array<string, string[]>
     */
    private function aiBlockFieldWhitelist(): array
    {
        return [
            'text' => ['body'],
            'html' => ['body', 'padding', 'customCss'],
            'image' => ['src', 'alt', 'caption', 'width', 'height', 'fit', 'fillHeight'],
            'button' => [
                'label', 'url', 'color', 'customColor', 'labelColor', 'customLabelColor',
                'variant', 'size', 'align', 'btnWidth', 'customWidth', 'customHeight',
                'icon', 'iconPosition', 'padding', 'borderRadius', 'customCss', 'menuItems',
                'linkType', 'linkPostUrl', 'linkPostTitle', 'linkCategory', 'linkCategoryTitle', 'linkTagsDisplay', 'linkPerPage',
            ],
            'divider' => ['style', 'thickness', 'color', 'marginY'],
            'spacer' => ['height'],
            'columns' => ['count', 'columns', 'gap', 'rowGap', 'colPadding'],
            'carousel' => [
                'slides', 'slideCount', 'height', 'navigation', 'arrows', 'swipeable',
                'autoplay', 'autoplaySpeed', 'infinite', 'transition', 'slideBackground',
                'controlColor', 'padding', 'class',
            ],
            'posts' => ['title', 'desc', 'category', 'mode', 'layout', 'orderBy', 'order', 'maxShow', 'perSlide'],
            'files' => ['title', 'layout', 'orderBy', 'order', 'maxShow'],
            'embed' => ['url', 'ratio', 'height', 'objectFit', 'borderRadius', 'customCss', 'customClass'],
            'accordion' => ['items'],
            'tabs' => ['tabs'],
            'countdown' => ['label', 'targetDate', 'theme'],
            'qrcode' => ['text', 'size', 'foreground', 'background'],
            'sharepoint' => ['title', 'source', 'siteName', 'folderPath', 'layout'],
            'container' => [
                'background', 'padding', 'borderRadius', 'children', 'contentAlign',
                'containerAlign', 'maxWidth', 'rowGap', 'bgFullWidth', 'bgScrim', 'position',
                'top', 'left', 'right', 'bottom', 'zIndex', 'width',
            ],
            'list' => [
                'items', 'dividers', 'showIcon', 'bgColor', 'iconColor', 'titleColor',
                'descColor', 'dense', 'bordered', 'padding', 'striped', 'dark',
                'clickable', 'highlight', 'lines', 'itemPadding',
            ],
            'card' => [
                'image', 'imageHeight', 'icon', 'title', 'subtitle', 'buttonLabel',
                'buttonUrl', 'background', 'textColor', 'borderRadius', 'padding', 'align',
            ],
        ];
    }

    /**
     * Recursively search decoded AI output for something that looks like a
     * block list: the first array whose entries carry a recognizable "type".
     */
    private function findAiBlocks($node, int $depth = 0): ?array
    {
        if ($depth > 6) {
            return null;
        }

        if (is_array($node)) {
            $whitelist = $this->aiBlockFieldWhitelist();

            foreach ($node as $value) {
                if (is_array($value)
                    && isset($value['type'])
                    && isset($whitelist[(string) $value['type']])
                ) {
                    return $node;
                }
            }

            // Keys models commonly use to hold the block list.
            $blockListKeys = [
                'blocks', 'forms', 'sections', 'components', 'widgets',
                'layout', 'children', 'slides', 'content', 'items',
            ];
            foreach ($node as $key => $value) {
                if (!is_string($key) || !in_array($key, $blockListKeys, true) || !is_array($value)) {
                    continue;
                }

                foreach ($value as $item) {
                    if (is_array($item)
                        && isset($item['type'])
                        && isset($whitelist[(string) $item['type']])
                    ) {
                        return $value;
                    }
                }

                $candidate = $this->findAiBlocks($value, $depth + 1);
                if ($candidate !== null) {
                    return $candidate;
                }
            }

            // Generic recursion into nested objects.
            foreach ($node as $value) {
                if (!is_array($value)) {
                    continue;
                }
                $candidate = $this->findAiBlocks($value, $depth + 1);
                if ($candidate !== null) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Validate/sanitize a list of AI blocks, enforcing count and depth limits.
     */
    private function normalizeAiBlockList(array $blocks, int $depth, int &$count): array
    {
        if ($depth > 8 || $count >= 300) {
            return [];
        }

        $out = [];
        foreach ($blocks as $block) {
            if ($count >= 300) {
                break;
            }

            $normalized = $this->normalizeAiBlock($block, $depth, $count);
            if ($normalized !== null) {
                $count++;
                $out[] = $normalized;
            }
        }

        return $out;
    }

    /**
     * Validate/sanitize one AI block. Unknown types are dropped.
     */
    private function normalizeAiBlock($block, int $depth, int &$count): ?array
    {
        if (!is_array($block)) {
            return null;
        }

        $type = $block['type'] ?? null;
        $whitelist = $this->aiBlockFieldWhitelist();
        if (!is_string($type) || !isset($whitelist[$type])) {
            return null;
        }

        $width = isset($block['width']) && is_numeric($block['width']) ? (int) $block['width'] : 12;
        $width = max(1, min(12, $width));

        $content = isset($block['content']) && is_array($block['content']) ? $block['content'] : [];
        $content = $this->normalizeAiContent($type, $content, $depth, $count);

        return [
            'type' => $type,
            'width' => $width,
            'content' => $content,
        ];
    }

    /**
     * Keep only whitelisted content keys, sanitize strings/URLs and recurse into
     * the nested block containers.
     */
    private function normalizeAiContent(string $type, array $content, int $depth, int &$count): array
    {
        $allowed = $this->aiBlockFieldWhitelist()[$type] ?? [];
        // anchorId is deliberately not in the per-type whitelist; it is a
        // builder-level field allowed on every block type (scroll targets).
        $allowed[] = 'anchorId';
        // pinBackground is likewise builder-level: a container child with it
        // set renders behind the container's other content (bg layer).
        $allowed[] = 'pinBackground';
        $filtered = array_intersect_key($content, array_flip($allowed));

        // Nested block containers.
        if ($type === 'columns') {
            $columns = [];
            foreach ((array) ($content['columns'] ?? []) as $col) {
                $col = is_array($col) ? $col : [];
                $size = isset($col['size']) && is_numeric($col['size']) ? (int) $col['size'] : 6;
                $columns[] = [
                    'size' => max(1, min(12, $size)),
                    'children' => $this->normalizeAiBlockList(
                        is_array($col['children'] ?? null) ? $col['children'] : [],
                        $depth + 1,
                        $count
                    ),
                ];
            }
            if (empty($columns)) {
                $columns = [
                    ['size' => 6, 'children' => []],
                    ['size' => 6, 'children' => []],
                ];
            }
            $filtered['columns'] = $columns;
            $filtered['count'] = count($columns);
        } elseif ($type === 'container') {
            $filtered['children'] = $this->normalizeAiBlockList(
                is_array($content['children'] ?? null) ? $content['children'] : [],
                $depth + 1,
                $count
            );
        } elseif ($type === 'carousel') {
            $slides = [];
            foreach ((array) ($content['slides'] ?? []) as $slide) {
                $slide = is_array($slide) ? $slide : [];
                $slides[] = [
                    'children' => $this->normalizeAiBlockList(
                        is_array($slide['children'] ?? null) ? $slide['children'] : [],
                        $depth + 1,
                        $count
                    ),
                ];
            }
            if (empty($slides)) {
                $slides = [['children' => []]];
            }
            $filtered['slides'] = $slides;
            $filtered['slideCount'] = count($slides);
        } elseif ($type === 'accordion') {
            $items = [];
            foreach ((array) ($content['items'] ?? []) as $item) {
                $item = is_array($item) ? $item : [];
                $items[] = [
                    'title' => $this->sanitizePlainText($item['title'] ?? ''),
                    'body' => $this->sanitizeRichHtml($item['body'] ?? ''),
                ];
            }
            $filtered['items'] = $items;
        } elseif ($type === 'tabs') {
            $tabs = [];
            foreach ((array) ($content['tabs'] ?? []) as $tab) {
                $tab = is_array($tab) ? $tab : [];
                $tabs[] = [
                    'title' => $this->sanitizePlainText($tab['title'] ?? ''),
                    'body' => $this->sanitizeRichHtml($tab['body'] ?? ''),
                ];
            }
            $filtered['tabs'] = $tabs;
        } elseif ($type === 'list') {
            $items = [];
            foreach ((array) ($content['items'] ?? []) as $item) {
                $item = is_array($item) ? $item : [];
                $items[] = [
                    'icon' => $this->sanitizePlainText($item['icon'] ?? ''),
                    'title' => $this->sanitizePlainText($item['title'] ?? ''),
                    'desc' => $this->sanitizePlainText($item['desc'] ?? ''),
                    'url' => $this->sanitizeUrl($item['url'] ?? ''),
                ];
            }
            $filtered['items'] = $items;
        } elseif ($type === 'button') {
            if (isset($content['menuItems']) && is_array($content['menuItems'])) {
                $menuItems = [];
                foreach ($content['menuItems'] as $mi) {
                    if (!is_array($mi)) {
                        continue;
                    }
                    $miType = $mi['type'] ?? 'url';
                    if (!in_array($miType, ['url', 'section', 'portalApp'], true)) {
                        $miType = 'url';
                    }

                    $menuItems[] = [
                        'type' => $miType,
                        'label' => $this->sanitizePlainText($mi['label'] ?? ''),
                        'icon' => $this->sanitizePlainText($mi['icon'] ?? ''),
                        'url' => $this->sanitizeUrl($mi['url'] ?? ''),
                        'appCode' => $this->sanitizePlainText($mi['appCode'] ?? ''),
                        'sectionId' => $this->sanitizePlainText($mi['sectionId'] ?? ''),
                    ];
                }
                $filtered['menuItems'] = $menuItems;
            }
        } elseif ($type === 'text' || $type === 'html') {
            $filtered['body'] = $this->sanitizeRichHtml($content['body'] ?? '');
        }

        // Section anchor, allowed on any block. Letters/numbers/-/_ only.
        if (array_key_exists('anchorId', $filtered)) {
            $anchor = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) $filtered['anchorId']));
            if ($anchor !== '' && preg_match('/^[A-Za-z]/', $anchor)) {
                $filtered['anchorId'] = $anchor;
            } else {
                unset($filtered['anchorId']);
            }
        }

        // Background pin flag (container children): coerce to a strict bool.
        if (array_key_exists('pinBackground', $filtered)) {
            $filtered['pinBackground'] = (bool) $filtered['pinBackground'];
        }

        // URL-bearing scalar fields.
        foreach (['url', 'src', 'buttonUrl', 'image'] as $urlKey) {
            if (array_key_exists($urlKey, $filtered)) {
                $filtered[$urlKey] = $this->sanitizeUrl($filtered[$urlKey]);
            }
        }

        return $filtered;
    }

    /**
     * Strip active content from AI-provided HTML (XSS hardening).
     */
    private function sanitizeRichHtml($html): string
    {
        $html = (string) $html;

        $html = preg_replace('#<(script|style|iframe|object|embed)\b[^>]*>.*?</\1>#is', '', $html) ?? '';
        $html = preg_replace('#<(script|style|iframe|object|embed)\b[^>]*/?>#is', '', $html) ?? '';
        $html = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        $html = preg_replace('/javascript\s*:/i', '', $html) ?? '';

        return trim($html);
    }

    /**
     * Collapse a value to plain text (no tags).
     */
    private function sanitizePlainText($value): string
    {
        return trim(strip_tags((string) $value));
    }

    /**
     * Allow only http(s)/mailto/tel/anchor/relative URLs; drop everything else
     * (e.g. javascript:).
     */
    private function sanitizeUrl($value): string
    {
        $url = trim((string) $value);
        if ($url === '') {
            return '';
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
            return preg_match('/^(https?|mailto|tel):/i', $url) ? $url : '';
        }

        return $url;
    }

    public function getCompletionStatus($id)
    {
        $form = FormMasterTitle::with(['shared'])->find($id);

        if (!$form) {
            return $this->handleError('Form not found.', []);
        }

        $assignedUsers = FormShareDet::where('cfmt_id', $id)
            ->whereNotNull('cfsd_to')
            ->where('cfsd_to', '!=', '')
            ->pluck('cfsd_to')
            ->unique()
            ->values()
            ->toArray();

        $roleUsers = FormShareDet::where('cfmt_id', $id)
            ->whereNotNull('cfsd_role_id')
            ->where('cfsd_role_id', '!=', '')
            ->get();

        foreach ($roleUsers as $ru) {
            $usersInRole = DB::connection('sqlsrv')->table('portal_users_det')
                ->join('portal_user_role_det', 'u_username', 'purd_username')
                ->where('purd_rlid', $ru->cfsd_role_id)
                ->where('pud_is_active', 1)
                ->pluck('u_username')
                ->toArray();
            $assignedUsers = array_merge($assignedUsers, $usersInRole);
        }

        $assignedUsers = array_unique($assignedUsers);

        $submittedUsers = FormAnswerUserDet::where('cfm_id', $id)
            ->select('p_u_username', DB::raw('MAX(cfaud_batch) as latest_batch'), DB::raw('MAX(created_at) as submitted_at'))
            ->groupBy('p_u_username')
            ->pluck('p_u_username')
            ->toArray();

        $result = [];
        foreach ($assignedUsers as $user) {
            $result[] = [
                'username' => $user,
                'submitted' => in_array($user, $submittedUsers),
            ];
        }

        return $this->handleResponse([
            'total_assigned' => count($assignedUsers),
            'total_submitted' => count($submittedUsers),
            'users' => $result,
        ], 'Completion status retrieved.');
    }

    public function viewByID($id, $username = '')
    {
        // The /viewByID/{id} route only passes the id; identity comes from the
        // request header (same convention as the rest of the portal).
        if (empty($username)) {
            $username = (string) request()->header('username', '');
        }

        $data = formMasterTitle::with([
            'formMaster' => function ($f) {
                $f->where('cfm_parent_id', 0);
                $f->with('formDetail.formAnswer');
                $f->with('allChildrenContent.formDetail.formAnswer');
            }
        ])->with(['quizSetup', 'shared'])
            ->whereHas('formMaster')
            ->where('id', $id)
            ->first();

        if (empty($data)) {
            return response([
                'status' => false,
                'message' => 'Form not found'
            ]);
        }

        if ($data && ($data->cfmt_quiz_flag == 2 || $data->cfmt_quiz_flag == 3)) {
            $getDataGencode = $this->getDataGencode(
                'URL_PAGE_GEN',
                ['pgm_value' => $id],
                [
                    'url' => 'pgm_desc|string',
                    'desc' => 'pgm_desc2|string',
                    'is_main' => 'pgm_value2|string',
                ],
                [],
                true,
                false
            );

            if ($data->cfmt_quiz_flag == 3) {
                $getTagsData = $this->getDataGencode(
                    'FP_TAGS_LIST',
                    ['pgm_value' => $id],
                    [
                        'tags' => 'pgm_value2|string',
                        'tags_desc' => 'pgm_desc|string',
                    ],
                    [],
                    false,
                    false
                );

                $getTags = [];
                if (!empty($getTagsData)) {
                    foreach ($getTagsData as $tagItem) {
                        if (isset($tagItem['tags'])) {
                            $getTags[] = $tagItem['tags'];
                        }
                    }
                }

                // Category mapping: a post in a category the viewer may not see
                // must not be reachable by direct link either.
                $hiddenCategories = \App\Support\CategoryAccess::hiddenCategories($username);

                if (!empty($hiddenCategories) && count(array_intersect($getTags, $hiddenCategories)) > 0) {
                    return response([
                        'status' => false,
                        'message' => 'You do not have access to this page.',
                    ], 403);
                }

                $getHashTagsData = $this->getDataGencode(
                    'FP_HASHTAGS_LIST',
                    ['pgm_value' => $id],
                    [
                        'hashtags' => 'pgm_value2|string',
                        'hashtags_desc' => 'pgm_desc|string',
                    ],
                    [],
                    false,
                    false
                );

                $getHashTags = [];
                if (!empty($getHashTagsData)) {
                    foreach ($getHashTagsData as $hashTagItem) {
                        if (isset($hashTagItem['hashtags'])) {
                            $getHashTags[] = $hashTagItem['hashtags'];
                        }
                    }
                }

                $getPublished = $this->getDataGencode(
                    'FP_PUBLISH_POSTS',
                    ['pgm_value' => $id],
                    [
                        'is_published' => 'pgm_value2|date',
                    ],
                    $request->orderBy ?? [],
                    true,
                    false
                );

                $hasil = null;
                // return response($getPublished);

                $getSubscription = $this->getDataGencode(
                    'FP_SUBSCRIBE_POSTS',
                    ['pgm_value3' => $username],
                    [
                        'type' => 'pgm_value|string',
                        'value' => 'pgm_value2|string',
                        'user_id' => 'pgm_value3|string',
                    ],
                );

                $hasil = array_merge($data->toArray(), [
                    'url' => $getDataGencode['url'] ?? '',
                    'desc' => $getDataGencode['desc'] ?? '',
                    'is_main' => !empty($getDataGencode['is_main']) ? $getDataGencode['is_main'] : '0',
                    'is_published' => !empty($getPublished) && !empty($getPublished['is_published']) ? 1 : 0,
                    'tags' => $getTags ?? [],
                    'hashtags' => $getHashTags ?? [],
                    'subscription' => $getSubscription
                ]);
            } else {
                // Page (flag 2). If it opted into the posts feed, return its
                // feed settings so the page editor can prefill them.
                $feedIncludeData = $this->getDataGencode(
                    'FP_INCLUDE_IN_FEED',
                    ['pgm_value' => $id],
                    ['included' => 'pgm_value2|string'],
                    [],
                    true,
                    false
                );

                $getFeedTagsData = $this->getDataGencode(
                    'FP_TAGS_LIST',
                    ['pgm_value' => $id],
                    ['tags' => 'pgm_value2|string'],
                    [],
                    false,
                    false
                );

                $feedCategories = [];
                if (!empty($getFeedTagsData)) {
                    foreach ($getFeedTagsData as $tagItem) {
                        if (isset($tagItem['tags'])) {
                            $feedCategories[] = $tagItem['tags'];
                        }
                    }
                }

                $getFeedPublished = $this->getDataGencode(
                    'FP_PUBLISH_POSTS',
                    ['pgm_value' => $id],
                    ['publish_date' => 'pgm_value2|string'],
                    [],
                    true,
                    false
                );

                $hasil = array_merge($data->toArray(), [
                    'url' => $getDataGencode['url'] ?? '',
                    'desc' => $getDataGencode['desc'] ?? '',
                    'is_main' => !empty($getDataGencode['is_main']) ? $getDataGencode['is_main'] : '0',
                    'tags' => [],
                    'hashtags' => [],
                    'subscription' => !empty($getSubscription) ? $getSubscription : [],
                    'feedInclude' => !empty($feedIncludeData),
                    'feedCategories' => $feedCategories,
                    'feedPublishDate' => $getFeedPublished['publish_date'] ?? '',
                ]);
            }

            if (empty($hasil)) {
                return response([
                    'status' => false,
                    'message' => 'Form not found'
                ]);
            } else {
                $hasilHeader = $this->getHeaderAllForms([$hasil]);

                // return response($hasilHeader);

                $hasils = [
                    'label' => $hasilHeader[0]['title'] . ' (' . count($hasilHeader[0]['forms']) . ' Rows Content)',
                    'value' => $hasilHeader[0]
                ];

                return response([
                    'status' => count($hasils) > 0,
                    'data' => $hasils
                ]);
            }
        }


        // Attach the form-level category tags (Create Forms Content) so the
        // editor can prefill them. Pages/posts already return tags above.
        $data = $this->attachFormTags(collect([$data]))->first();

        $hasilHeader = $this->getHeaderAllForms([$data->toArray()]);

        $hasil = [
            'label' => $hasilHeader[0]['title'] . ' (' . count($hasilHeader[0]['forms']) . ' Rows Content)',
            'value' => $hasilHeader[0]
        ];

        return response([
            'status' => count($hasil) > 0,
            'data' => $hasil
        ]);
    }

    /**
     * Lightweight list of forms/quizzes by type. Returns only headers (id, title,
     * status, tags, created_at) without the heavy forms/details data. Use this
     * for list dialogs; fetch full details via viewByID when an item is selected.
     */
    public function formsByType(Request $request, $type = '')
    {
        $type = trim((string) $type);
        $flag = 0;
        if ($type === 'quiz') {
            $flag = 1;
        } elseif ($type === 'page') {
            $flag = 2;
        } elseif ($type === 'post') {
            $flag = 3;
        }

        $data = FormMasterTitle::where('cfmt_quiz_flag', $flag)
            ->orderBy('created_at', 'desc')
            ->get(['id', 'cfmt_title', 'cfmt_status', 'cfmt_year', 'created_at']);

        $data = $this->attachFormTags($data);

        $hasil = [];
        foreach ($data as $item) {
            $hasil[] = [
                'label' => $item->cfmt_title,
                'value' => [
                    'id' => $item->id,
                    'title' => $item->cfmt_title,
                    'status' => $item->cfmt_status ?: 'draft',
                    'year' => $item->cfmt_year,
                    'created_at' => $item->created_at,
                    'tags' => $item->tags ?? [],
                ],
                'status' => $item->cfmt_status ?: 'draft',
                'year' => $item->cfmt_year,
                'created_at' => $item->created_at,
            ];
        }

        return response([
            'status' => count($hasil) > 0,
            'type' => $type,
            'flag' => $flag,
            'data' => $hasil,
        ]);
    }

    /**
     * Look up forms (Create Forms Content) by category tag. Tags are stored in
     * the dedicated CMS_FORM_TAGS_LIST gencode as pgm_value (form id) ->
     * pgm_value2 (tag). Defaults to flag 0 (forms); pass ?flag=1|2|3 to target
     * quizzes/pages/posts.
     */
    public function formsByCategory(Request $request, $category = '')
    {
        $category = trim((string) $category);
        $flag = $request->has('flag') ? (int) $request->flag : 0;

        $data = FormMasterTitle::with([
            'formMaster' => function ($f) {
                $f->where('cfm_parent_id', 0);
                $f->with('formDetail.formAnswer');
                $f->with('allChildrenContent.formDetail.formAnswer');
                $f->orderBy('cfm_seq_name', 'asc');
            }
        ])
            ->where('cfmt_quiz_flag', $flag)
            ->when($category !== '' && $category !== 'all', function ($q) use ($category) {
                $q->whereExists(function ($sub) use ($category) {
                    $sub->select(DB::raw(1))
                        ->from('STX_PORTAL.dbo.portal_gencode_mstr as pgTags')
                        ->whereColumn('pgTags.pgm_value', 'cms_form_mstr_title.id')
                        ->where('pgTags.pgm_code', 'CMS_FORM_TAGS_LIST')
                        ->whereRaw(SqlDialect::castText('pgTags.pgm_value2', 'sqlsrv_cms') . ' = ?', [$category]);
                });
            })
            ->orderBy('cms_form_mstr_title.created_at', 'desc')
            ->get();

        $data = $this->attachFormTags($data);

        $hasil = [];
        foreach ($this->getHeaderAllForms($data->toArray()) as $value) {
            $hasil[] = [
                'label' => $value['title'] . ' (' . count($value['forms']) . ' Rows Content)',
                'value' => $value,
            ];
        }

        return response([
            'status' => count($hasil) > 0,
            'category' => $category,
            'flag' => $flag,
            'data' => $hasil,
        ]);
    }

    public function viewBySlug(Request $request, $slug)
    {
        $roleId = trim((string) $request->header('roleid'));

        // Check if slug is an integer
        if (is_numeric($slug) && ctype_digit($slug)) {
            $checkByID = $this->viewByID($slug, $request->header('username'))->getOriginalContent();

            if (($checkByID['status'] ?? false) == true) {
                $denied = $this->pageRoleDenied((int) $slug, $roleId);
                if ($denied) {
                    return $denied;
                }

                $this->recordPageVisit($request, (int) $slug, (string) $slug);

                return $checkByID;
            }
        }

        $getGencode = PortalGencode::where('pgm_code', 'URL_PAGE_GEN')
            ->where('pgm_desc', $slug)
            ->first();

        if (!$getGencode || !$getGencode->pgm_value) {
            return response([
                'status' => false,
                'message' => 'Form not found'
            ]);
        }

        $denied = $this->pageRoleDenied((int) $getGencode->pgm_value, $roleId);
        if ($denied) {
            return $denied;
        }

        $this->recordPageVisit($request, (int) $getGencode->pgm_value, (string) $slug);

        return $this->viewByID((int) $getGencode->pgm_value, $request->header('username'))->getOriginalContent();
    }

    /**
     * Log a front-page view (who + from where) for the FP Configuration
     * "User Activity" menu. Never throws: analytics must not break rendering.
     */
    private function recordPageVisit(Request $request, int $formId, string $slug): void
    {
        app(\App\Http\Controllers\API\PORTAL\PageVisitController::class)
            ->record($request, $formId, $slug);
    }

    /**
     * Enforce a page's role allowlist ("pageRoles" in FORMS_SETUP). Returns a
     * 403 response when the requester's role is not allowed, or null to allow.
     * Only applies to front-page pages (cfmt_quiz_flag == 2). An empty allowlist
     * means the page is public.
     *
     * @return \Illuminate\Http\Response|null
     */
    /**
     * Resolve the front-page URL slug (URL_PAGE_GEN.pgm_desc) for a page/post.
     *
     * - An explicit slug from the editor is honored (sanitized via Str::slug).
     * - No explicit slug + an existing one -> keep it, so renaming a page never
     *   silently changes its URL (that used to break every shared link).
     * - No slug at all (new page) -> derive from the title.
     * - Uniqueness: appends -2, -3, ... because viewBySlug() takes the first
     *   match, so a duplicate slug would make one page unreachable.
     */
    private function resolvePageSlug($requested, $title, $pageId = null)
    {
        $existing = $pageId
            ? PortalGencode::where('pgm_code', 'URL_PAGE_GEN')
                ->where('pgm_value', (string) $pageId)
                ->value('pgm_desc')
            : null;

        $raw = trim((string) $requested);

        if ($raw === '' && !empty($existing)) {
            return $existing;
        }

        $base = Str::slug($raw !== '' ? $raw : (string) $title);

        if ($base === '') {
            return $existing ?: '';
        }

        $slug = $base;

        for ($suffix = 2; $suffix <= 100; $suffix++) {
            $query = PortalGencode::where('pgm_code', 'URL_PAGE_GEN')
                ->where('pgm_desc', $slug);

            if ($pageId) {
                $query->where('pgm_value', '<>', (string) $pageId);
            }

            if (!$query->exists()) {
                return $slug;
            }

            $slug = $base . '-' . $suffix;
        }

        return $slug;
    }

    /**
     * Backfill the URL slug of a page that has none (e.g. pages created by
     * DMS "Send to Frontpage", which never writes URL_PAGE_GEN).
     */
    public function generatePageSlug($id)
    {
        $page = FormMasterTitle::find($id);

        if (!$page) {
            return $this->handleError('Page not found');
        }

        $slug = $this->resolvePageSlug(null, $page->cfmt_title, $page->id);

        PortalGencode::updateOrCreate(
            [
                'pgm_code' => 'URL_PAGE_GEN',
                'pgm_value' => $page->id,
            ],
            [
                'pgm_code' => 'URL_PAGE_GEN',
                'pgm_value' => $page->id,
                'pgm_desc' => $slug,
            ]
        );

        return $this->handleResponse([
            'id' => (int) $page->id,
            'slug' => $slug,
        ], 'Slug generated');
    }

    private function pageRoleDenied(int $pageId, string $roleId)
    {
        $form = FormMasterTitle::find($pageId);
        if (!$form || (int) $form->cfmt_quiz_flag !== 2) {
            return null;
        }

        $setup = $this->getSetupFormsForForm($pageId);
        $roles = $setup['pageRoles'] ?? [];

        if (!is_array($roles) || count($roles) === 0) {
            return null;
        }

        $roles = array_map('strval', $roles);
        if ($roleId !== '' && in_array($roleId, $roles, true)) {
            return null;
        }

        return response([
            'status' => false,
            'message' => 'You do not have access to this page.',
        ], 403);
    }

    /**
     * AMS approval callback for CMS submissions.
     *
     * When the form holds submit actions until approval (legacy isApproval +
     * Submit Actions), the AMS onDone callback releases them on approval and
     * cancels them on rejection.
     */
    public function updateAMSMapping(Request $request)
    {
        $expected = $this->approvalCallbackKey();
        $provided = (string) $request->header('X-CMS-Approval-Key');

        if ($expected === '' || !hash_equals($expected, $provided)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $stage = strtolower(trim((string) $request->input('stage', '')));
        $status = strtolower(trim((string) $request->input(
            'approval.status',
            $request->input('status', '')
        )));
        $idRef = (int) ($request->input('idRef') ?? 0);
        $batchId = $request->input('batch_id');

        \Illuminate\Support\Facades\Log::info('CMS approval callback', [
            'stage' => $stage,
            'status' => $status,
            'idRef' => $idRef,
            'batch_id' => $batchId,
        ]);

        // onDone only fires once the approval is terminal. onApproval
        // (intermediate steps) must be ignored; a missing stage is treated as
        // onDone for backwards compatibility.
        if (($stage !== '' && $stage !== 'ondone') || $idRef <= 0) {
            return $this->handleResponse([], 'Approval event ignored.');
        }

        // Terminal callback: an explicit rejection cancels. Anything else
        // (approve/approved, or the legacy 'sent' label emitted before the
        // status fix) means the approval completed, so release the actions.
        $rejected = in_array($status, ['reject', 'rejected'], true);

        // Delete approvals are tracked with cfamd_desc = 'delete'. On approval
        // the answers are removed; on rejection the request is simply dropped.
        $deleteMappings = FormAMSMapDet::query()
            ->where('cfamd_cfm_id', $idRef)
            ->when($batchId !== null && $batchId !== '', function ($q) use ($batchId) {
                $q->where('cfamd_cfaud_batch', (int) $batchId);
            })
            ->where('cfamd_desc', 'delete')
            ->get();

        if ($deleteMappings->isNotEmpty()) {
            $deleted = 0;

            foreach ($deleteMappings as $mapping) {
                if (!$rejected) {
                    $deleted += $this->approveDeleteAnswers(
                        (int) $mapping->cfamd_cfm_id,
                        (int) $mapping->cfamd_cfaud_batch,
                        'AMS'
                    );
                }
            }

            FormAMSMapDet::whereIn('id', $deleteMappings->pluck('id'))->delete();

            return $this->handleResponse([
                'deleted' => $deleted,
                'status' => $status,
                'action' => 'delete',
            ], $rejected ? 'Deletion request rejected.' : 'Deletion approved and applied.');
        }

        $query = FormSubmission::query()
            ->where('cfm_id', $idRef)
            ->where('status', FormSubmission::STATUS_AWAITING_APPROVAL);

        if ($batchId !== null && $batchId !== '') {
            $query->where('cfaud_batch', (int) $batchId);
        }

        $submissions = $query->get();
        $affected = 0;

        foreach ($submissions as $submission) {
            if ($rejected) {
                $this->cancelHeldSubmission($submission, 'Approval was rejected.');
            } else {
                $this->releaseHeldSubmission($submission);
            }

            $affected++;
        }

        // The approval is final; drop the mapping so the form is editable again.
        FormAMSMapDet::query()
            ->where('cfamd_cfm_id', $idRef)
            ->when($batchId !== null && $batchId !== '', function ($q) use ($batchId) {
                $q->where('cfamd_cfaud_batch', (int) $batchId);
            })
            ->delete();

        return $this->handleResponse(
            ['released' => $affected, 'status' => $status],
            'Approval status updated.'
        );
    }

    private function releaseHeldSubmission(FormSubmission $submission): void
    {
        app(FormApprovalReconciler::class)->release($submission);
    }

    private function cancelHeldSubmission(FormSubmission $submission, string $reason): void
    {
        app(FormApprovalReconciler::class)->cancel($submission, $reason);
    }

    private function approvalCallbackKey(): string
    {
        $configured = trim((string) config('cms.approval_callback_key'));

        if ($configured !== '') {
            return $configured;
        }

        return hash_hmac('sha256', 'cms-approval-callback', (string) config('app.key'));
    }

    /**
     * Resolve which AMS approval code to use for a given action.
     *
     * Precedence:
     *  - action = edit   → approvalEditMode (fixed code / 'none' / fall through)
     *  - action = delete → approvalDeleteMode (fixed code / 'none' / fall through)
     *  - otherwise the conditional rules are evaluated, then the default code.
     */
    private function resolveApprovalCode(array $checkSetup, array $dataAnswers, Request $request, string $action): ?string
    {
        $defaultCode = $checkSetup['approvalCode'] ?? null;

        $modeKey = $action === 'edit'
            ? 'approvalEditMode'
            : ($action === 'delete' ? 'approvalDeleteMode' : null);

        if ($modeKey !== null) {
            $mode = trim((string) ($checkSetup[$modeKey] ?? ''));
            if ($mode !== '' && strtolower($mode) !== 'none') {
                return $mode;
            }
            if (strtolower($mode) === 'none') {
                return null;
            }
        }

        $conditions = $checkSetup['approvalConditions'] ?? [];
        if (!is_array($conditions) || count($conditions) === 0) {
            return $defaultCode;
        }

        // Legacy default condition field (older setups stored a single field).
        $legacyFieldId = $checkSetup['approvalConditionField'] ?? null;
        if (!$legacyFieldId && !empty($checkSetup['defaultFilterData']) && is_array($checkSetup['defaultFilterData'])) {
            $filters = $checkSetup['defaultFilterData'];
            $roleId = trim((string) $request->header('roleid'));
            // Prefer the role-scoped filter matching the current role; entries
            // without a role restriction apply to everyone (backward compatible).
            $matching = array_values(array_filter($filters, function ($f) use ($roleId) {
                $roles = $f['roles'] ?? [];
                if (empty($roles) || !is_array($roles)) {
                    return true;
                }
                return $roleId !== '' && in_array($roleId, array_map('strval', $roles), true);
            }));
            $firstFilter = $matching[0] ?? ($filters[0] ?? null);
            if (!empty($firstFilter)) {
                $colVal = $firstFilter['cols']['value'] ?? $firstFilter['cols']['field'] ?? $firstFilter['cols']['cols'] ?? null;
                if ($colVal) $legacyFieldId = str_replace('CMS_REPORT_', '', $colVal);
            }
        }

        // The creator of the submission drives creator/role conditions.
        $creator = (string) ($dataAnswers['created_by'] ?? $request->username ?? '');

        foreach ($conditions as $cond) {
            if (!is_array($cond) || empty($cond['approvalCode'])) {
                continue;
            }

            $type = strtolower(trim((string) ($cond['type'] ?? 'field')));
            $match = false;

            if ($type === 'creator') {
                $match = $creator !== '' && (string) ($cond['value'] ?? '') === $creator;
            } elseif ($type === 'role') {
                $roleId = $creator !== ''
                    ? PortalRoleUserMap::where('u_username', $creator)->value('rm_role_id')
                    : null;
                $match = $roleId !== null && (string) $roleId === (string) ($cond['value'] ?? '');
            } else {
                $fieldId = $cond['fieldId'] ?? $legacyFieldId;
                if (!$fieldId) {
                    continue;
                }
                $fieldKey = 'CMS_REPORT_' . str_replace('CMS_REPORT_', '', (string) $fieldId);
                $fieldVal = $dataAnswers[$fieldKey] ?? null;
                $condVal = $cond['value'] ?? null;

                // Multi-select answers may be stored as a JSON array string.
                if (is_string($fieldVal)) {
                    $decoded = json_decode($fieldVal, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                        $fieldVal = $decoded;
                    }
                }

                if (is_array($fieldVal)) {
                    $match = in_array((string) $condVal, array_map('strval', $fieldVal), true);
                } else {
                    $match = $condVal !== null && (string) $condVal === (string) $fieldVal;
                }
            }

            if ($match) {
                return (string) $cond['approvalCode'];
            }
        }

        return $defaultCode;
    }

    public function sendApproval(Request $request)
    {
        // Validate the request
        $request->validate([
            'idRef' => 'required|integer',
            'username' => 'required|string',
        ]);

        $checkSetup = $this->getSetupFormsForForm($request->idRef);

        $dataAnswers = $this->showHistory(new Request(), $request->idRef, $request->batch_id)->getOriginalContent()['data']['data'][0] ?? [];

        $action = strtolower(trim((string) $request->input('action', 'submit')));
        $approvalCode = $this->resolveApprovalCode($checkSetup, $dataAnswers, $request, $action);

        $getMasterResponse = $this->viewApprovalMasterByApprvCode($approvalCode);
        $getMasterContent = json_decode($getMasterResponse->getContent(), true);
        $getMasterData = isset($getMasterContent['data']) ? $getMasterContent['data'] : null;

        // You need to provide actual values for HSCD_DOCNO and item_det if required by your business logic.
        // For now, we will use placeholders or empty values to avoid undefined variable errors.
        $getUrl = config('app.url');
        $getApproval = $this->approveAction(new ApprovalRunningApproveActionRequest([
            'username' => $request->username,
            'amsm_id' => $getMasterData['id'] ?? null,
            'stat' => 1,
            'remarks' => 'Sending approval CMS!!',
            'data' => $dataAnswers,
            'onApproval' => [
                'methods' => 'post',
                'headers' => ['X-CMS-Approval-Key' => $this->approvalCallbackKey()],
                'params' => [
                    'idRef' => (int) $request->idRef,
                    'batch_id' => $request->batch_id,
                    'stage' => 'onApproval',
                ],
                    'url' => $getUrl . '/api/cms/updateApprovalStatus'
                // 'url' => 'http://localhost/STX/stx-api/public/api/cms/updateApprovalStatus'
            ],
            'onDone' => [
                'methods' => 'post',
                'headers' => ['X-CMS-Approval-Key' => $this->approvalCallbackKey()],
                'params' => [
                    'idRef' => (int) $request->idRef,
                    'batch_id' => $request->batch_id,
                    'stage' => 'onDone',
                ],
                'url' => $getUrl . '/api/cms/updateApprovalStatus'
                // 'url' => 'http://localhost/STX/stx-api/public/api/cms/updateApprovalStatus'
            ],
            'source' => 'cms',
            'source_ref' => [
                'form_id' => (int) $request->idRef,
                'batch_id' => $request->batch_id,
            ],
            'msgkey' => ''
        ]))->getOriginalContent();

        // return $getApproval;
        if ($getApproval['status'] == true) {            // amstd_token
            $mappingKey = ['cfamd_cfm_id' => (int) $request->idRef];
            if ($request->batch_id !== null && $request->batch_id !== '') {
                $mappingKey['cfamd_cfaud_batch'] = (int) $request->batch_id;
            }

            FormAMSMapDet::updateOrCreate(
                $mappingKey,
                [
                    'cfamd_cfm_id' => (int) $request->idRef,
                    'cfamd_cfaud_batch' => $request->batch_id,
                    'cfamd_amstd_token' => $getApproval['data']['amstd_token'],
                    // 'delete' marks a pending delete-approval; otherwise the
                    // remarks distinguish it from a submit approval.
                    'cfamd_desc' => $action === 'delete'
                        ? 'delete'
                        : ($getApproval['data']['amshd_remarks'] ?? null),
                ]
            );
        }

        return $getApproval;
    }

    public function sendAPIFormsSubmitted(Request $request)
    {
        // Validate the request
        $request->validate([
            'idRef' => 'required|integer',
            'username' => 'required|string',
            'apiUrl' => 'required|string',
            'method' => 'required|string',
            'headers' => 'nullable|string',
            'isDownload' => 'required|boolean',
            'params' => 'nullable|array',
        ]);
        // Answers are stored AFTER the API call, so on a first submission the
        // history query is empty. Fall back to an empty base and rely on the
        // request params merged below.
        $historyContent = $this->showHistory(new Request(), $request->idRef, $request->batch_id)->getOriginalContent();
        $dataAnswers = $historyContent['data']['data'][0] ?? [];
        $headersArray = [];
        if (!empty($request->headers)) {
            $headersArray = json_decode($request->headers, true);
        }
        $headersArray = is_array($headersArray) ? $headersArray : [];

        // API routes answer non-JSON requests with a redirect to the site root,
        // which would otherwise be downloaded and saved as "<time>_response.bin".
        // Advertise JSON (and the calling user) exactly like the queue engine does.
        $hasHeader = function (string $name) use ($headersArray): bool {
            foreach (array_keys($headersArray) as $key) {
                if (strcasecmp((string) $key, $name) === 0) {
                    return true;
                }
            }

            return false;
        };

        if (!$hasHeader('Accept')) {
            $headersArray['Accept'] = 'application/json';
        }
        if (!$hasHeader('X-Requested-With')) {
            $headersArray['X-Requested-With'] = 'XMLHttpRequest';
        }
        $apiUsername = trim((string) $request->input('username', ''));
        if ($apiUsername !== '' && !$hasHeader('username')) {
            $headersArray['username'] = $apiUsername;
        }
        // Merge params from request if provided
        if (!empty($request->params)) {
            $dataAnswers = array_merge($dataAnswers, $request->params);
        }
        $client = new \GuzzleHttp\Client();
        $options = [];

        try {
            $options = [
                'headers' => $headersArray,
                'json' => $dataAnswers,
                'timeout' => 60,
                'connect_timeout' => 30,
                'allow_redirects' => true,
                'http_errors' => false,
            ];

            if ($request->isDownload) {
                $contentType = '';
                // Make a HEAD request first to get content type
                logger('Starting HEAD request to determine content type for download...');
                try {
                    $headOptions = array_merge($options, ['timeout' => 10, 'connect_timeout' => 5]);
                    $headResponse = $client->head($request->input('apiUrl'), $headOptions);
                    $contentType = $headResponse->getHeaderLine('Content-Type');
                } catch (\Exception $e) {
                    // HEAD is only a best-effort content-type probe. Many endpoints
                    // (e.g. POST-only exports) reject HEAD with 405, so don't fail
                    // the whole submission here — default to pdf and proceed with
                    // the configured method below.
                    logger('HEAD request failed (non-fatal), falling back to default extension: ' . $e->getMessage());
                    $contentType = '';
                }

                logger('Header is done, content type: ' . $contentType);
                // Best-effort extension from the HEAD probe; may be corrected
                // from the actual response (and Content-Disposition) below. Use
                // "bin" (not "pdf") when unknown so it never masquerades as PDF.
                $extension = $this->extensionFromContentType($contentType) ?? 'bin';

                $downloadPath = Storage::disk('public')->path('downloads');
                if (!file_exists($downloadPath)) {
                    mkdir($downloadPath, 0755, true);
                }
                $fileName = time() . '_response.' . $extension;
                $options['sink'] = $downloadPath . '/' . $fileName;

                // After successful download, construct URL using APP_URL_DOWNLOAD env variable
                $downloadUrl = rtrim(env('APP_URL_DOWNLOAD', config('app.url') . '/storage/'), '/') . '/downloads/' . $fileName;
            }

            $httpMethod = strtoupper($request->input('method'));
            $apiUrl = $request->input('apiUrl');

            // For non-download requests, use form_params instead of json for better compatibility
            if (!$request->isDownload && $httpMethod !== 'GET') {
                unset($options['json']);
                $options['form_params'] = $dataAnswers;
            }

            $response = $client->request(
                $httpMethod,
                $apiUrl,
                $options,
            );

            $statusCode = $response->getStatusCode();
            logger('API request to ' . $apiUrl . ' completed with status ' . $statusCode);

            if ($statusCode < 200 || $statusCode >= 300) {
                $errorBody = '';

                if ($request->isDownload && !empty($options['sink'])) {
                    $sinkPath = $options['sink'];
                    if (is_file($sinkPath)) {
                        $errorBody = (string) @file_get_contents($sinkPath);
                        @unlink($sinkPath);
                    }
                }

                if ($errorBody === '') {
                    $errorBody = (string) $response->getBody();
                }

                return array_merge(
                    ['request' => $request->all()],
                    $this->apiErrorPayload($errorBody, $statusCode)
                );
            }

            if ($request->isDownload) {
                // The HEAD probe often can't report the type (POST-only endpoints
                // reject it), so use the actual response Content-Type and, when
                // available, the remote Content-Disposition filename. If both are
                // missing/unknown, sniff the downloaded file's magic bytes, then
                // fall back to "bin" so it never masquerades as PDF.
                $sinkPath = $options['sink'];

                $responseContentType = strtolower($response->getHeaderLine('Content-Type'));

                if (strpos($responseContentType, 'text/html') !== false) {
                    @unlink($sinkPath);

                    return [
                        'status' => false,
                        'message' => 'The API returned an HTML page instead of a file. Verify the API URL and request headers.',
                        'status_code' => $statusCode,
                    ];
                }

                if (strpos($responseContentType, 'application/json') !== false) {
                    $jsonBody = is_file($sinkPath) ? (string) @file_get_contents($sinkPath) : '';
                    $decodedJson = json_decode($jsonBody, true);

                    if (is_array($decodedJson) && (($decodedJson['status'] ?? null) === false)) {
                        @unlink($sinkPath);

                        return array_merge(
                            ['request' => $request->all()],
                            $this->apiErrorPayload($jsonBody, $statusCode)
                        );
                    }
                }

                $remoteName = null;
                $disposition = $response->getHeaderLine('Content-Disposition');
                if ($disposition && preg_match('/filename\*?=(?:UTF-8\'\')?"?([^\";]+)"?/i', $disposition, $matches)) {
                    $remoteName = basename(urldecode(trim($matches[1])));
                }

                $actualExtension = $this->extensionFromContentType($response->getHeaderLine('Content-Type'));

                if ($remoteName) {
                    $newFileName = time() . '_' . $remoteName;
                } else {
                    if (!$actualExtension) {
                        $actualExtension = $this->extensionFromMagicBytes($sinkPath) ?? 'bin';
                    }

                    $newFileName = $actualExtension !== $extension
                        ? pathinfo($fileName, PATHINFO_FILENAME) . '.' . $actualExtension
                        : $fileName;
                }

                if ($newFileName !== $fileName && @rename($sinkPath, $downloadPath . '/' . $newFileName)) {
                    $fileName = $newFileName;
                    $downloadUrl = rtrim(env('APP_URL_DOWNLOAD', config('app.url') . '/storage/'), '/') . '/downloads/' . $fileName;
                }

                return response()->json([
                    'status' => true,
                    'message' => 'File downloaded successfully',
                    'file_path' => $downloadUrl
                ]);
            }

            $bodyContents = (string) $response->getBody()->getContents();
            $decodedResponse = json_decode($bodyContents, true);

            if (is_array($decodedResponse) && (($decodedResponse['status'] ?? null) === false)) {
                return array_merge(
                    ['request' => $request->all()],
                    $this->apiErrorPayload($bodyContents, $statusCode)
                );
            }

            $response = [
                'status' => true,
                'message' => 'API request sent successfully',
                'response' => $decodedResponse,
                'status_code' => $statusCode
            ];
        } catch (\Throwable $e) {
            if ($request->isDownload && !empty($options['sink']) && is_file($options['sink'])) {
                @unlink($options['sink']);
            }

            $response = [
                'status' => false,
                'message' => 'API request failed: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ];
        }

        return array_merge([
            'request' => $request->all()
        ], $response);
    }

    /**
     * Convert an API error response body into a user-readable failure payload.
     *
     * @return array<string, mixed>
     */
    private function apiErrorPayload(string $body, int $statusCode): array
    {
        $decoded = json_decode(trim($body), true);
        $message = '';
        $errors = [];

        if (is_array($decoded)) {
            $message = trim((string) ($decoded['message'] ?? ''));

            if (isset($decoded['errors']) && is_array($decoded['errors'])) {
                $errors = $decoded['errors'];
            }

            $details = [];
            foreach ($errors as $fieldMessages) {
                $list = is_array($fieldMessages) ? $fieldMessages : [$fieldMessages];
                foreach ($list as $detail) {
                    $text = is_scalar($detail) ? trim((string) $detail) : json_encode($detail);
                    if ($text !== '') {
                        $details[] = $text;
                    }
                }
            }

            if (($message === '' || stripos($message, 'validation') !== false) && $details !== []) {
                $message = implode(' ', $details);
            } elseif ($message === '' && isset($decoded['error'])) {
                $message = trim((string) $decoded['error']);
            }
        } else {
            $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($body)));
            if ($text !== '') {
                $message = mb_substr($text, 0, 500);
            }
        }

        if ($message === '') {
            $message = 'API request failed (HTTP ' . $statusCode . ')';
        }

        $payload = [
            'status' => false,
            'message' => $message,
            'status_code' => $statusCode,
        ];

        if (is_array($decoded)) {
            $payload['response'] = $decoded;
            if ($errors !== []) {
                $payload['errors'] = $errors;
            }
        }

        return $payload;
    }

    /**
     * Resolve an API-option parameter to its outgoing value.
     *
     * The value comes from the bound form field (`form_id`) or, when unbound, the
     * configured default (`default_value`, then `param_default`). It is then cast
     * according to `param_type`: text (default), number/int/float, boolean,
     * json/array/object, date. A `text` param whose default is a JSON array/object
     * string is treated as structured data (e.g. wildcard `patterns`).
     */
    private function resolveApiParamValue(array $valueParam, array $source)
    {
        $formId = $valueParam['form_id'] ?? null;
        $default = $valueParam['default_value'] ?? $valueParam['param_default'] ?? null;

        $bound = $formId !== null && isset($source[$formId]) ? $source[$formId] : null;

        // A bound field the user left blank should still use the configured
        // default (bound fields are not always required).
        $isBlank = $bound === null
            || (is_string($bound) && trim($bound) === '')
            || (is_array($bound) && $bound === []);

        $value = $isBlank ? $default : $bound;

        $type = strtolower(trim((string) ($valueParam['param_type'] ?? 'text')));

        switch ($type) {
            case 'json':
            case 'array':
            case 'object':
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        return $decoded;
                    }
                }
                return $value;

            case 'int':
            case 'integer':
                return is_numeric($value) ? (int) $value : $value;

            case 'float':
            case 'double':
            case 'decimal':
            case 'number':
                return is_numeric($value) ? (float) $value : $value;

            case 'bool':
            case 'boolean':
                if (is_bool($value) || !is_scalar($value)) {
                    return $value;
                }
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                return $bool === null ? $value : $bool;

            case 'date':
                return $value;

            case 'text':
            default:
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                        return $decoded;
                    }
                }
                return $value;
        }
    }

    /**
     * Map a MIME content type to a file extension, or null when unknown.
     */
    private function extensionFromContentType(?string $contentType): ?string
    {
        $contentType = strtolower((string) $contentType);

        $map = [
            'application/pdf' => 'pdf',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/vnd.ms-powerpoint' => 'ppt',
            'application/zip' => 'zip',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'text/csv' => 'csv',
            'application/json' => 'json',
            'text/plain' => 'txt',
        ];

        foreach ($map as $mime => $extension) {
            if (strpos($contentType, $mime) !== false) {
                return $extension;
            }
        }

        return null;
    }

    /**
     * Detect a file extension from the downloaded file's content (magic bytes).
     * Prefers libmagic via fileinfo; falls back to signature sniffing.
     */
    private function extensionFromMagicBytes(?string $path): ?string
    {
        if (!$path || !is_file($path)) {
            return null;
        }

        if (class_exists(\finfo::class)) {
            try {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
                if (!empty($mime)) {
                    $extension = $this->extensionFromContentType($mime);
                    if ($extension) {
                        return $extension;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through to signature sniffing.
            }
        }

        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return null;
        }
        $bytes = fread($handle, 16);
        fclose($handle);

        if ($bytes === false || $bytes === '') {
            return null;
        }

        $signatures = [
            '%PDF' => 'pdf',
            "\x89PNG" => 'png',
            "\xFF\xD8\xFF" => 'jpg',
            'GIF8' => 'gif',
            "PK\x03\x04" => 'zip',
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" => 'doc',
        ];

        foreach ($signatures as $signature => $extension) {
            if (strncmp($bytes, $signature, strlen($signature)) === 0) {
                return $extension;
            }
        }

        return null;
    }
}