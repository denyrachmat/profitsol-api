<?php
use App\Http\Controllers\API\AMS\ApprovalController;
use App\Http\Controllers\API\AMS\ApprovalDataSourceController;
use App\Http\Controllers\API\AMS\ApprovalDocSignController;
use App\Http\Controllers\API\AMS\ApprovalExternalController;
use App\Http\Controllers\API\AMS\ApprovalRunningController;
use App\Http\Controllers\API\AMS\ApprovalSettingsController;
use App\Http\Controllers\API\DMS\DocumenRootController;
use App\Http\Controllers\API\PORTAL\DomainController;
use App\Http\Controllers\API\PORTAL\GencodeController;
use App\Http\Controllers\API\PORTAL\MobileGencodeController;
use App\Http\Controllers\API\MOBILE\LabelManagerController;
use App\Http\Controllers\STXI\EMS2\labelPrintController;
use App\Http\Controllers\STXI\IT\MegaItemMasterController;
use App\Http\Controllers\API\PORTAL\FrontPageController;
use App\Http\Controllers\API\PORTAL\PageVisitController;
use App\Http\Controllers\API\PORTAL\FrontendConfigController;
use App\Http\Controllers\STXI\EMS2\TYOAutoBarcodeController;
use App\Http\Controllers\STXI\EMS2\YPODailyConfController;
use App\Http\Controllers\STXI\IT\PartScannerController;
use App\Http\Controllers\STXI\LOG\CeisaMonitoringController;
use App\Http\Controllers\STXI\LOG\HSCodeReportController;
use App\Http\Controllers\STXI\LOG\HSCodeUploadController;
use App\Http\Controllers\STXI\PC\autoEmailWMSConfirmation;
use App\Http\Controllers\STXI\PC\autoSyncBOMtoPSIController;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\API\CMS\FormController;
use App\Http\Controllers\API\CMS\QuizController;
use App\Http\Controllers\API\CMS\MediaController;
use App\Http\Controllers\API\CMS\DatasetController;
use App\Http\Controllers\API\CMS\DashboardController;
use App\Http\Controllers\API\PROMASYS\ActivityController;
use App\Http\Controllers\API\PROMASYS\BoardController;
use App\Http\Controllers\API\PROMASYS\CardController;
use App\Http\Controllers\API\PROMASYS\CommentController;
use App\Http\Controllers\API\PROMASYS\LabelController;
use App\Http\Controllers\API\PROMASYS\MemberController;
use App\Http\Controllers\API\PROMASYS\ProjectController;
use App\Http\Controllers\API\PROMASYS\StageController;
use App\Http\Controllers\API\PROMASYS\PromasysNotificationController;
use App\Http\Controllers\API\PROMASYS\TimelineController;
use App\Http\Controllers\API\TICKETING\TicketAdminController;
use App\Http\Controllers\API\TICKETING\TicketApprovalController;
use App\Http\Controllers\API\TICKETING\TicketCategoryController;
use App\Http\Controllers\API\TICKETING\TicketController;
use App\Http\Controllers\API\TICKETING\TicketMessageController;
use App\Http\Controllers\API\TICKETING\TicketNotificationController;
use App\Http\Controllers\API\TICKETING\TicketPriorityController;
use App\Http\Middleware\EnsureKbAppAccess;
use App\Http\Middleware\EnsureTicketActor;
use App\Http\Controllers\API\DMS\DocumentController;
use App\Http\Controllers\API\DMS\FolderController;
use App\Http\Controllers\API\MACROLIST\macroListController;
use App\Http\Controllers\API\MRS\DBConnectionController;
use App\Http\Controllers\API\MRS\ReportColsController;
use App\Http\Controllers\API\MRS\ReportController;
use App\Http\Controllers\API\PORTAL\NotifController;
use App\Http\Controllers\API\TOS\QuizViewController;
use App\Http\Controllers\API\TOS\TrainingController;
use App\Http\Controllers\API\TOS\TrainingListController;
use App\Http\Controllers\Scheduller\EMS2\WEBEdiTYOExtractor;
use App\Http\Controllers\STXI\BIM\CircullarTenController;
use App\Http\Controllers\STXI\BIM\CirtenUpdateController;
use App\Http\Controllers\STXI\BIM\MRPWeeklyBasedController;
use App\Http\Controllers\STXI\EMS2\ForcastDOTYOController;
use App\Http\Controllers\STXI\EMS2\yeidPOConfirmController;
use App\Http\Controllers\STXI\EMS2\YMICDCUController;
use App\Http\Controllers\STXI\EMS2\YMIQuotantionController;
use App\Http\Controllers\STXI\EMS2\deliveryMethodToPSIController;
use App\Http\Controllers\STXI\EMS2\poSummaryController;
use App\Http\Controllers\STXI\PU\PAApprovalController;
use App\Http\Controllers\STXI\LOG\INSWDataController;
use App\Http\Controllers\STXI\LOG\Ceisa40UploaderController;
use App\Http\Controllers\STXI\LOG\WISController;
use App\Http\Controllers\API\PORTAL\AuthController;
use App\Http\Controllers\API\PORTAL\ProfileController;
use App\Http\Controllers\API\PORTAL\ProfilesController;
use App\Http\Controllers\API\PORTAL\UsersController;
use App\Http\Controllers\API\PORTAL\AppController;
use App\Http\Controllers\API\PORTAL\RoleController;
use App\Http\Controllers\API\RPA\RPAMasterController;
use App\Http\Controllers\STXI\EMS2\YMIDeliveryScheduleCompController;
use App\Http\Controllers\STXI\EMS2\YEIDShortageCutoffController;
use App\Http\Controllers\STXI\EMS2\YeidPoAdvanceController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();
//     Route::post('profile', ProfileController::class);
//     // Route::group(['prefix' => 'portal'], function() {
//     //     Route::post('profile', ProfileController::class);
//     // });
// });

Route::get('phpinfo', function () {
    return phpinfo();
});

Route::get('/whoami', function () {
    $user = auth('sanctum')->user();

    return [
        'auth' => (bool) $user,
        'user' => optional($user)->only('id', 'email', 'username'),
        'secure' => request()->isSecure(),
        'ip' => request()->ip(),
        'host' => request()->getHost(),
    ];
});

Route::group(['prefix' => 'portal' /* , 'middleware' => ['auth:sanctum','verified']*/], function () {
    // Settings Menu
    Route::group(['prefix' => 'users'], function () {
        Route::get('ActiveOnly', [UsersController::class, 'userActiveOnly']);
    });
    Route::resource('users', UsersController::class);

    Route::resource('profiles', ProfilesController::class);

    Route::resource('apps', AppController::class)->parameters(['apps' => 'app']);
    Route::get('appsParent', [AppController::class, 'indexParentOnly']);
    Route::get('apps/{code}/roles', [AppController::class, 'appRoles']);

    Route::resource('roles', RoleController::class);
    Route::post('change-password', [AuthController::class, 'change_password']);
    // Revoke the current Sanctum token (login lifetime / logout).
    Route::post('logout', [AuthController::class, 'logout']);
    // Slide a still-valid token's expiry forward ("extend session" prompt).
    Route::post('extend-session', [AuthController::class, 'extendSession']);

    // Dashboard
    Route::post('profile', [ProfileController::class, 'store'])->middleware('verified');
    Route::get('countryList', [ProfileController::class, 'getCountryList']);
    // Signed link from the admin "notification failed" alert e-mail.
    Route::get('notif/resubmit/{id}', [NotifController::class, 'resubmitFailure'])
        ->middleware('signed')
        ->name('portal.notif.resubmit');
    Route::resource('notif', NotifController::class);

    Route::resource('gencode', GencodeController::class);
    Route::group(['prefix' => 'gencode'], function () {
        Route::post('showDetail/{id}', [GencodeController::class, 'showDetail']);
        Route::post('deleteDetail/{id}', [GencodeController::class, 'deleteDetail']);
        Route::post('deleteDetailGroup/{id}', [GencodeController::class, 'deleteDetailGroup']);
        Route::post('saveGencode', [GencodeController::class, 'saveGencode']);
    });
});


Route::get('portal/frontend-config', [FrontendConfigController::class, 'globalConfig']);
Route::get('domain/{id}/frontend-config', [FrontendConfigController::class, 'show']);
Route::put('domain/{id}/frontend-config', [FrontendConfigController::class, 'update'])
    ->middleware(['auth:sanctum', 'portal.admin']);

Route::resource('domain', DomainController::class);
Route::group(['prefix' => 'domain'], function () {
    Route::post('startSetupCMS/{id}', [DomainController::class, 'activateCMS']);
});

Route::group(['prefix' => 'fpmanager'], function () {
    Route::get('getFPMenu', [FrontPageController::class, 'getFPMenu']);
    Route::get('getMyFPMenu', [FrontPageController::class, 'getMyFPMenu']);
    Route::post('saveNavMenu', [FrontPageController::class, 'saveNavMenu']);
    Route::get('getNavMenu', [FrontPageController::class, 'getNavMenuFromAPI']);
    Route::get('getNavMenu/{id}', [FrontPageController::class, 'getNavMenuFromAPI']);
    Route::put('updateMainPage/{id}/{state}', [FrontPageController::class, 'updateMainPage']);
    Route::post('updateOrderNavMenu', [FrontPageController::class, 'updateOrderNav']);

    Route::delete('deleteNavMenu/{id}', [FrontPageController::class, 'deleteNavMenu']);
    Route::get('getNavConf', [FrontPageController::class, 'getNavConf']);
    Route::get('getNavConf/{id}', [FrontPageController::class, 'getNavConf']);

    Route::get('getMainConf', [FrontPageController::class, 'getMainConf']);
    Route::post('saveMainConf', [FrontPageController::class, 'saveMainConf']);

    Route::get('getHeaderConf', [FrontPageController::class, 'getHeaderConf']);
    Route::post('saveHeaderConf', [FrontPageController::class, 'saveHeaderConf']);

    Route::get('getPostConf', [FrontPageController::class, 'getPostConf']);
    Route::post('savePostConf', [FrontPageController::class, 'savePostConf']);

    Route::post('saveTags', [FrontPageController::class, 'saveTags']);
    Route::delete('removeTag/{id}/{tag}', [FrontPageController::class, 'removeTag']);
    Route::post('publishPost/{id}/{state?}', [FrontPageController::class, 'publishPost']);

    Route::get('getNavAssignedDMS', [FrontPageController::class, 'getNavAssignedDMS']);
    Route::post('saveDMStoFrontPage', [FrontPageController::class, 'saveDMStoFrontPage']);

    // Category -> users/roles mapping (which users may view a category).
    Route::get('categoryMappings', [FrontPageController::class, 'getCategoryMappings']);
    Route::post('categoryMappings', [FrontPageController::class, 'saveCategoryMapping']);
    Route::delete('categoryMappings/{key}', [FrontPageController::class, 'deleteCategoryMapping']);
    Route::get('visibleCategories', [FrontPageController::class, 'visibleCategories']);

    Route::post('subscribe', [FrontPageController::class, 'subscribePosts']);
    Route::post('subscribeAllow', [FrontPageController::class, 'subscribe']);
    Route::post('unsubscribe', [FrontPageController::class, 'unsubscribe']);
    //Test

    Route::post('saveSubscriber', [FrontPageController::class, 'updateBulkSubscribePosts']);

    // Page/post activity (visits from email links and direct access).
    Route::post('pageVisits', [PageVisitController::class, 'index']);
    Route::post('pageVisits/export', [PageVisitController::class, 'export']);
    Route::post('pageVisits/deleteBulk', [PageVisitController::class, 'destroyBulk']);
    Route::delete('pageVisits/{id}', [PageVisitController::class, 'destroy']);
});

Route::group(['prefix' => 'ams'], function () {
    Route::resource('approval', ApprovalController::class);
    Route::get('approval/{id}/usage', [ApprovalController::class, 'usage']);
    Route::get('approval/{id}/last-data', [ApprovalController::class, 'lastData']);

    // Data-source catalogs for approval content (Ticketing / CMS fields).
    Route::get('datasource/ticketing-fields', [ApprovalDataSourceController::class, 'ticketingFields']);
    Route::get('datasource/cms-forms', [ApprovalDataSourceController::class, 'cmsForms']);
    Route::get('datasource/cms-fields', [ApprovalDataSourceController::class, 'cmsFields']);
    Route::resource('approvalSettings', ApprovalSettingsController::class);

    // For sending approval
    Route::post('approveAction', [ApprovalRunningController::class, 'approveAction']);
    Route::post('approveHist', [ApprovalRunningController::class, 'approveHist']);
    Route::get('getMasterApprovalByToken/{token}/{tokenHist}/{isView?}', [ApprovalRunningController::class, 'getMasterApprovalByToken']);
    Route::get('readAllNotif', [ApprovalRunningController::class, 'readAllNotif']);
    Route::post('viewListSentApproval', [ApprovalRunningController::class, 'viewListSentApproval']);

    // Doc sign boxes
    Route::get('docsign/{amsm_id}', [ApprovalDocSignController::class, 'getSignBoxes']);
    Route::post('docsign/save', [ApprovalDocSignController::class, 'saveSignBoxes']);
    Route::post('docsign/upload', [ApprovalDocSignController::class, 'uploadDocumentForSigning']);
    Route::delete('docsign/{amsm_id}', [ApprovalDocSignController::class, 'deleteSignBoxes']);

    // External API (requires API key)
    Route::post('external/initialize', [ApprovalExternalController::class, 'initialize']);
    Route::get('external/approvals', [ApprovalExternalController::class, 'listApprovals']);
    Route::post('external/key/register', [ApprovalExternalController::class, 'registerKey']);

    // API key management (Ticketing Settings UI).
    Route::get('external/keys', [ApprovalExternalController::class, 'listKeys']);
    Route::delete('external/keys/{id}', [ApprovalExternalController::class, 'revokeKey']);
});

Route::group(['prefix' => 'dms'], function () {
    Route::post('documents/chunk', [DocumentController::class, 'storeChunk']);
    Route::get('documents/bulkDownload', [DocumentController::class, 'bulkDownload']);
    Route::get('documents/{id}/thumb', [DocumentController::class, 'thumb']);
    Route::get('documents/{id}/stream', [DocumentController::class, 'stream']);
    Route::get('documents/{id}/renditions', [DocumentController::class, 'renditions']);
    Route::post('documents/{id}/renditions/prepare', [DocumentController::class, 'prepareRenditions']);

    // Move files/folders between folders.
    Route::post('move', [DocumentController::class, 'move']);

    // Version history.
    Route::get('documents/{id}/versions', [DocumentController::class, 'versions']);
    Route::post('documents/{id}/versions', [DocumentController::class, 'storeVersion']);
    Route::get('documents/{id}/versions/{vid}/download', [DocumentController::class, 'downloadVersion']);
    Route::post('documents/{id}/versions/{vid}/restore', [DocumentController::class, 'restoreVersion']);
    Route::resource('documents', DocumentController::class);
    Route::get('documents/getSourceOnly/{id}', [DocumentController::class, 'sourceOnly']);

    Route::resource('documentsRoot', DocumenRootController::class);
    Route::group(['prefix' => 'documentsRoots'], function () {
        Route::post('getDataFilter', [DocumenRootController::class, 'getDataFilter']);
        Route::get('getMapping/{root}', [DocumenRootController::class, 'getMapping']);
        Route::post('storeMappingRoot', [DocumenRootController::class, 'storeMappingRoot']);
        Route::get('getRegisteredRoot/{users}', [DocumenRootController::class, 'getRegisteredRoot']);
        Route::get('installDisk/{id}', [DocumenRootController::class, 'installDisk']);
        Route::get('resyncFolderToDB/{users}/{root}', [DocumenRootController::class, 'folderFilesSync']);
        Route::get('resyncFolderToDBStart/{users}/{root}', [DocumenRootController::class, 'folderFilesSyncStart']);
        Route::get('resyncFolderToDBPoll/{token}', [DocumenRootController::class, 'folderFilesSyncPoll']);
        Route::get('resyncFolderToDBInfo/{token}', [DocumenRootController::class, 'folderFilesSyncInfo']);
        Route::post('shareFileFolder', [DocumenRootController::class, 'shareFileFolder']);
        Route::post('unshareFileFolder', [DocumenRootController::class, 'unshareFileFolder']);
        Route::get('getSharedToken/{token}/{sharedId?}/{users?}', [DocumenRootController::class, 'getSharedToken']);
        Route::get('getSharedFilesFolder/{token}/{sharedId?}/{users?}/{idFiles?}', [DocumenRootController::class, 'getSharedFilesFolder']);
        Route::get('getfiles/{root}/{path?}', [DocumenRootController::class, 'getfiles']);
    });

    Route::resource('folders', FolderController::class);
    Route::group(['prefix' => 'folderList'], function () {
        Route::get('list/{username}/{root}/{idParent?}/{isFetchAll?}/{id?}/{shared?}', [FolderController::class, 'showList']);
        Route::get('search/{username}/{root?}', [FolderController::class, 'search']);
        // Collect folders by name across own + shared trees (files widget mode).
        Route::get('collect/{username}', [FolderController::class, 'collectByName']);
        // Cheap existence/parent probe used by auto-refreshing viewers to detect
        // that a folder was deleted while it was open.
        Route::get('exists/{id}', [FolderController::class, 'exists']);
    });
    Route::get('migrateToDB/{users}/{path?}/{isCheck?}', [FolderController::class, 'migrateRealFileToDB']);
    // Tester
    Route::get('checkFolders/{users}', [FolderController::class, 'checkPerm']);
    Route::get('checkPath/{users}/{path?}', [FolderController::class, 'checkPath']);
    Route::get('browse/{users}/{root}/{path?}', [FolderController::class, 'browse'])->where('path', '.*');
    Route::get('checkDeletedFolders/{users}', [FolderController::class, 'dbSyncToRealDoc']);
    Route::get('syncRootFiles/{users}', [FolderController::class, 'syncRootFiles']);
    Route::post('uploadFiles', [DocumentController::class, 'uploadFilesForAPI']);
});

Route::group(['prefix' => 'cms'], function () {
    Route::get('forms/list/{type?}', [FormController::class, 'indexByType']);
    Route::resource('forms', FormController::class);
    // Backfill a missing URL slug (pages created outside the page editor, e.g.
    // from DMS "Send to Frontpage", have no URL_PAGE_GEN row).
    Route::post('forms/{id}/slug', [FormController::class, 'generatePageSlug']);
    Route::get('forms/{id}/{tags?}', [FormController::class, 'show']);
    Route::post('formsDetail', [FormController::class, 'showDetail']);

    // Media: upload images once, store only the returned URL in page content.
    Route::post('uploadImage', [MediaController::class, 'uploadImage']);

    Route::post('storeAnswers', [FormController::class, 'storeAnswers']);
    Route::get('openFiles/{id}/{batch}/{field?}', [FormController::class, 'openFiles']);
    Route::get('drafts', [FormController::class, 'listDrafts']);
    Route::post('drafts', [FormController::class, 'saveDraft']);
    Route::delete('drafts/{draftId}', [FormController::class, 'deleteDraft']);
    Route::post('submitDrafts', [FormController::class, 'submitDrafts']);
    Route::post('storeBulkAnswers', [FormController::class, 'storeBulkAnswers']);
    Route::get('submissions/{submissionKey}', [FormController::class, 'submissionStatus']);
    Route::post('cloneForm', [FormController::class, 'cloneForm']);
    Route::post('aiPageBuild', [FormController::class, 'buildPageWithAi']);
    Route::get('completionStatus/{id}', [FormController::class, 'getCompletionStatus']);
    Route::delete('deleteAnswers/{id}/{batchID}', [FormController::class, 'destroyAnswers']);
    Route::post('deleteAnswersBulk', [FormController::class, 'destroyAnswersBulk']);
    Route::get('getConnectedMRS/{id}', [FormController::class, 'getConnectedMRS']);
    Route::get('viewByLinkForm/{link}', [FormController::class, 'viewByLinkForm']);
    Route::get('viewByID/{id}', [FormController::class, 'viewByID']);
    Route::get('viewBySlug/{id}', [FormController::class, 'viewBySlug']);
    Route::get('formsByCategory/{category?}', [FormController::class, 'formsByCategory']);
    Route::get('formsByType/{type?}', [FormController::class, 'formsByType']);
    Route::post('showHistory/{id}', [FormController::class, 'showHistory']);
    Route::post('updateApprovalStatus', [FormController::class, 'updateAMSMapping']);
    Route::post('sendApproval', [FormController::class, 'sendApproval']);
    Route::post('updateStatus', [FormController::class, 'updateStatus']);
    Route::post('saveSetupTraining', [FormController::class, 'saveSetupTraining']);
    Route::post('restore/{id}', [FormController::class, 'restore']);
    Route::get('trashed', [FormController::class, 'trashed']);

    Route::resource('quiz', QuizController::class);

    Route::get('migrationHRMS', [QuizController::class, 'migrationHRMS']);
    Route::get('migrationHRMSUserAns', [QuizController::class, 'migrateUsersAnswers']);
    Route::get('viewHTMLOnlyQuiz/{id}', [QuizController::class, 'getHTMLList']);
    Route::post('downloadHTMLMaterial/{id}', [QuizController::class, 'downloadHTMLMaterial']);
    Route::get('downloadQuizTemplate', [QuizController::class, 'downloadQuizTemplate']);
    Route::post('uploadQuizTemplate', [QuizController::class, 'uploadQuizTemplate']);

    Route::post('uploadQuizTemplateAi', [QuizController::class, 'parseDocumentForAI']);
    Route::post('chatQuizAi', [QuizController::class, 'chatQuizAi']);

    Route::get('downloadTemplateBulk/{id}', [FormController::class, 'downloadTemplateBulk']);

    Route::get('datasets/connections', [DatasetController::class, 'connections']);
    Route::post('datasets/test', [DatasetController::class, 'test']);
    Route::post('datasets/data/{code}', [DatasetController::class, 'data']);
    Route::resource('datasets', DatasetController::class);

    Route::get('dashboards/viewByCode/{code}', [DashboardController::class, 'viewByCode']);
    Route::resource('dashboards', DashboardController::class);
});

Route::group(['prefix' => 'kb', 'middleware' => [\App\Http\Middleware\PromasysTokenHeader::class, EnsureKbAppAccess::class]], function () {
    Route::get('timeline', [TimelineController::class, 'index']);
    Route::get('notifications', [PromasysNotificationController::class, 'index']);
    Route::post('notifications/read-all', [PromasysNotificationController::class, 'markAllRead']);
    Route::post('notifications/{notification}/read', [PromasysNotificationController::class, 'markRead']);
    Route::get('approval-options', [ProjectController::class, 'approvalOptions']);
    Route::get('projects', [ProjectController::class, 'index']);
    Route::post('projects', [ProjectController::class, 'store']);
    Route::get('projects/{project}', [ProjectController::class, 'show']);
    Route::put('projects/{project}', [ProjectController::class, 'update']);
    Route::get('projects/{project}/board', [BoardController::class, 'index']);
    Route::get('projects/{project}/members', [MemberController::class, 'index']);
    Route::post('projects/{project}/members', [MemberController::class, 'store']);
    Route::delete('projects/{project}/members/{username}', [MemberController::class, 'destroy']);
    Route::get('projects/{project}/stages', [StageController::class, 'index']);
    Route::post('projects/{project}/stages', [StageController::class, 'store']);
    Route::post('projects/{project}/stages/reorder', [StageController::class, 'reorder']);
    Route::put('stages/{stage}', [StageController::class, 'update']);
    Route::delete('stages/{stage}', [StageController::class, 'destroy']);
    Route::post('projects/{project}/cards', [CardController::class, 'store']);
    Route::get('cards/{card}', [CardController::class, 'show']);
    Route::put('cards/{card}', [CardController::class, 'update']);
    Route::patch('cards/{card}/move', [CardController::class, 'move']);
    Route::patch('cards/{card}/assign', [CardController::class, 'assign']);
    Route::post('cards/{card}/archive', [CardController::class, 'archive']);
    Route::post('cards/{card}/cancel', [CardController::class, 'cancel']);
    Route::get('projects/{project}/labels', [LabelController::class, 'index']);
    Route::post('projects/{project}/labels', [LabelController::class, 'store']);
    Route::post('projects/{project}/labels/import', [LabelController::class, 'import']);
    Route::put('labels/{label}', [LabelController::class, 'update']);
    Route::delete('labels/{label}', [LabelController::class, 'destroy']);
    Route::get('cards/{card}/comments', [CommentController::class, 'index']);
    Route::post('cards/{card}/comments', [CommentController::class, 'store']);
    Route::get('cards/{card}/activity', [ActivityController::class, 'index']);
});

Route::post('ticketing/approval-callback', [TicketApprovalController::class, 'callback']);

Route::group(['prefix' => 'ticketing', 'middleware' => [\App\Http\Middleware\PromasysTokenHeader::class, EnsureTicketActor::class]], function () {
    Route::get('options', [TicketController::class, 'options']);
    Route::get('card-options', [TicketController::class, 'cardOptions']);
    Route::get('tickets', [TicketController::class, 'index']);
    Route::post('tickets', [TicketController::class, 'store']);
    Route::get('tickets/{ticket}', [TicketController::class, 'show']);
    Route::patch('tickets/{ticket}', [TicketController::class, 'update']);
    Route::delete('tickets/{ticket}', [TicketController::class, 'destroy']);
    Route::post('tickets/{ticket}/messages', [TicketMessageController::class, 'store']);
    Route::get('tickets/{ticket}/messages', [TicketMessageController::class, 'index']);
    Route::post('tickets/{ticket}/link-card', [TicketController::class, 'linkCard']);

    Route::get('notifications', [TicketNotificationController::class, 'index']);
    Route::post('notifications/read-all', [TicketNotificationController::class, 'markAllRead']);
    Route::post('notifications/{notification}/read', [TicketNotificationController::class, 'markRead']);

    Route::group(['middleware' => [\App\Http\Middleware\EnsureTicketingAdmin::class]], function () {
        Route::get('settings-options', [TicketController::class, 'settingsOptions']);
        Route::get('admins', [TicketAdminController::class, 'index']);
        Route::post('admins', [TicketAdminController::class, 'store']);
        Route::delete('admins/{username}', [TicketAdminController::class, 'destroy']);
        Route::get('categories', [TicketCategoryController::class, 'index']);
        Route::post('categories', [TicketCategoryController::class, 'store']);
        Route::patch('categories/{category}', [TicketCategoryController::class, 'update']);
        Route::delete('categories/{category}', [TicketCategoryController::class, 'destroy']);
        Route::get('priorities', [TicketPriorityController::class, 'index']);
        Route::post('priorities', [TicketPriorityController::class, 'store']);
        Route::patch('priorities/{priority}', [TicketPriorityController::class, 'update']);
        Route::delete('priorities/{priority}', [TicketPriorityController::class, 'destroy']);
    });
});

Route::group(['prefix' => 'tos'], function () {
    Route::resource('quizView', QuizViewController::class);
    Route::resource('training', TrainingController::class);
    Route::resource('trainingList', TrainingListController::class);

    Route::get('trainingListExport/{id}', [TrainingListController::class, 'exportData']);
    Route::get('showHistoryPerUser/{username}/{id}', [TrainingListController::class, 'showHistoryPerUser']);

    Route::get('exportAnalyticsQuestion/{id}', [TrainingListController::class, 'exportAnalyticsQuestion']);

    // showHistoryPerUser
});

Route::group(['prefix' => 'mrs'], function () {
    Route::resource('dbconn', DBConnectionController::class);
    Route::get('listDB/{id}/{type?}/{dbname?}', [DBConnectionController::class, 'listDB']);
    Route::get('getParameterSP/{id}/{dbname?}/{spname?}', [DBConnectionController::class, 'getParameterSP']);
    Route::post('checkConnection', [DBConnectionController::class, 'testConnection']);

    Route::resource('report', ReportController::class);
    Route::post('simRunning', [ReportController::class, 'simRunning']);
    Route::post('runningReport/{id}', [ReportController::class, 'runningReport']);
    Route::post('exportReport/{id}', [ReportController::class, 'exportToExcel']);

    Route::get('runningReportFromAPI/{token}', [ReportController::class, 'runningReportFromAPI']);
    Route::get('getListAPIColection/{idReport}', [ReportController::class, 'getListAPIColection']);
    Route::post('storeSearchForAPI', [ReportController::class, 'storeSearchForAPI']);

    Route::resource('reportCols', ReportColsController::class);
});

Route::group(['prefix' => 'rpa'], function () {
    Route::get('rpaMaster', [RPAMasterController::class, 'index']);
    Route::post('rpaMaster', [RPAMasterController::class, 'store']);
    Route::get('rpaMaster/{id}', [RPAMasterController::class, 'show']);
    Route::put('rpaMaster/{id}', [RPAMasterController::class, 'update']);
    Route::delete('rpaMaster/{id}', [RPAMasterController::class, 'destroy']);

    Route::get('rpaHist', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'index']);
    Route::get('rpaHist/{id}', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'show']);

    Route::middleware(['rpa.callback'])->group(function () {
        Route::post('rpaHist', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'store']);
        Route::put('rpaHist/{id}', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'update']);
        Route::patch('rpaHist/{id}', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'update']);
        Route::delete('rpaHist/{id}', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'destroy']);
        Route::post('rpaHist/{id}/callback', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'callback']);
        Route::post('callback', [\App\Http\Controllers\API\RPA\RPAHistController::class, 'callback']);
    });
});

// Custom API For STXI
Route::group(['prefix' => 'div'], function () {
    Route::post('getItemMaster/{conn}', [MegaItemMasterController::class, 'search']);
    Route::group(['prefix' => 'ems2'], function () {
        // Start DLV TYO
        Route::get('itemSearch/{filter}', [deliveryMethodToPSIController::class, 'searchItemMaster']);
        Route::get('spq', [deliveryMethodToPSIController::class, 'SPQIndex']);
        Route::post('spq', [deliveryMethodToPSIController::class, 'SPQCreateUpdate']);
        Route::delete('spq/{id}', [deliveryMethodToPSIController::class, 'SPQDeleteData']);
        Route::get('spqChecker/{qty}/{qtyDel}/{model}', [deliveryMethodToPSIController::class, 'DLVCalSPQRes']);

        Route::get('dlv/{paginate}/{date?}', [deliveryMethodToPSIController::class, 'DLVIndex']);
        Route::get('dlvEmail/{date}', [deliveryMethodToPSIController::class, 'DLVSendEmail']);
        Route::post('dlv', [deliveryMethodToPSIController::class, 'DLVWithBarcode']);
        Route::post('dlvStore', [deliveryMethodToPSIController::class, 'DLVStore']);
        Route::get('dlvExport', [deliveryMethodToPSIController::class, 'DLVExport']);
        Route::get('dlvDelete/{date}/{loc?}/{item_num?}', [deliveryMethodToPSIController::class, 'deleteDelivery']);

        Route::post('uploadSPQ', [deliveryMethodToPSIController::class, 'UploadSPQ']);
        Route::get('syncBOMToPSI', [deliveryMethodToPSIController::class, 'syncBOMToPSI']);
        Route::get('DLVStockDelivery/{date}/{item?}', [deliveryMethodToPSIController::class, 'DLVStockDelivery']);

        Route::get('fifoData/{date?}/{item?}/{saved?}/{byItemOnly?}/{dateFifoStart?}/{do?}/{qty?}', [deliveryMethodToPSIController::class, 'fifoUpdateDLV']);
        Route::get('getFifoData/{date?}/{item?}', [deliveryMethodToPSIController::class, 'showFifoDLV']);

        Route::get('exportDOExcel/{date}/{item?}', [deliveryMethodToPSIController::class, 'exportDOExcel']);
        Route::get('getNextDN/{date}', [deliveryMethodToPSIController::class, 'deliveryLatestNo']);
        Route::post('deliveryToTYO', [deliveryMethodToPSIController::class, 'deliveryToTYO']);

        Route::post('uploadWeeklyPOData', [deliveryMethodToPSIController::class, 'uploadWeeklyPOData']);
        Route::get('getUploadedWeeklyPO/{date}', [deliveryMethodToPSIController::class, 'getUploadedWeeklyPO']);
        Route::get('exportWeeklyReport/{date}', [deliveryMethodToPSIController::class, 'ExportWeeklyReport']);
        Route::post('updateFIFO', [deliveryMethodToPSIController::class, 'replaceFIFODO']);
        Route::get('deleteFIFO/{id}', [deliveryMethodToPSIController::class, 'deleteFIFO']);
        Route::post('uploadPOTYO', [deliveryMethodToPSIController::class, 'uploadPO']);
        Route::post('getDataPOTYO', [deliveryMethodToPSIController::class, 'getDataPOTYO']);
        Route::post('storeDraftPOTYO', [deliveryMethodToPSIController::class, 'storeDraftPOTYO']);
        Route::post('deleteDraftPOTYO', [deliveryMethodToPSIController::class, 'deleteDraftPOTYO']);
        Route::get('getPOTYOMegaReady/{date}', [deliveryMethodToPSIController::class, 'getPOTYOMegaReady']);
        Route::post('UpdatePOTYOCells', [deliveryMethodToPSIController::class, 'UpdatePOTYOCells']);
        Route::post('deleteToDraft', [deliveryMethodToPSIController::class, 'deleteToDraft']);
        Route::get('getAllRecordDateOnly', [deliveryMethodToPSIController::class, 'getAllRecordDateOnly']);
        Route::post('ExportTYODOMega/{date}', [deliveryMethodToPSIController::class, 'ExportTYODOMega']);
        Route::get('ExportDOChecker/{date}', [deliveryMethodToPSIController::class, 'ExportDOChecker']);
        Route::post('uploadFifoDOData', [deliveryMethodToPSIController::class, 'uploadFifoDOData']);
        // End DLV TYO

        // Start PO Summary
        Route::post('uploadRawPO', [poSummaryController::class, 'uploadPO']);
        Route::get('POGetData/{date}', [poSummaryController::class, 'POGetData']);
        Route::get('POGetDataDet/{date}', [poSummaryController::class, 'POGetDataDet']);
        Route::get('POExportData/{date}', [poSummaryController::class, 'exportPO']);
        Route::get('PODetExportData/{date}', [poSummaryController::class, 'exportPODet']);
        // End PO Summary

        // Start DO Forcast TYO
        Route::resource('forecastDLVTYO', ForcastDOTYOController::class);
        Route::post('getReport/{export?}', [ForcastDOTYOController::class, 'getReport']);
        Route::get('getItemList/{item?}', [ForcastDOTYOController::class, 'getItemList']);
        Route::post('exportForcast', [ForcastDOTYOController::class, 'exportForcast']);
        Route::post('uploadForecast', [ForcastDOTYOController::class, 'uploadForecast']);
        // End DO Forcast TYO

        // Start YEID PO Confirmation
        Route::resource('ypoConfirm', yeidPOConfirmController::class);
        Route::get('checkYeidItem/{item}/{col?}', [yeidPOConfirmController::class, 'searchItem']);
        Route::get('searchPO/{item}/{po?}/{col?}', [yeidPOConfirmController::class, 'searchPO']);
        Route::post('getYPOData', [yeidPOConfirmController::class, 'getDataPagination']);
        Route::post('YPOExportExcel', [yeidPOConfirmController::class, 'exportExcel']);
        Route::get('updateData', [yeidPOConfirmController::class, 'cekData']);
        Route::post('uploadPOManual', [yeidPOConfirmController::class, 'uploadManualPO']);
        Route::post('uploadFC', [yeidPOConfirmController::class, 'uploadFC']);

        // End YEID PO Confirmation

        // Start CD/CU Price MRI
        Route::resource('ymiCDCU', YMICDCUController::class);
        Route::post('ymiCDCUPage', [YMICDCUController::class, 'getData']);
        Route::post('uploadPriceList', [YMICDCUController::class, 'uploadPriceList']);
        Route::post('registerPOMRI', [YMICDCUController::class, 'registerPO']);
        Route::post('exportExcelPriceList', [YMICDCUController::class, 'exportExcel']);


        Route::post('ymiQuoList', [YMIQuotantionController::class, 'getData']);
        Route::post('exportPriceList', [YMIQuotantionController::class, 'exportPriceList']);

        Route::resource('ypoDailyConf', YPODailyConfController::class);
        // End CD/CU Price MRI

        // Start Auto create barcode TYO
        Route::resource('tyoAutoBarcode', TYOAutoBarcodeController::class);
        Route::group(['prefix' => 'tyoAutoBarcodes'], function () {
            Route::post('downloadExcel/{id}', [TYOAutoBarcodeController::class, 'downloadExcel']);
            Route::post('downloadBarcodeRange/{fdate}/{ldate}/{type}', [TYOAutoBarcodeController::class, 'downloadBarcodebyDate']);
        });

        Route::resource('labelPrint', labelPrintController::class);
        Route::group(['prefix' => 'labelPrints'], function () {
            Route::post('search', [labelPrintController::class, 'searchItems']);
            Route::post('searchGIT', [labelPrintController::class, 'searchGIT']);
            Route::post('splitSPQData', [labelPrintController::class, 'splitData']);
            Route::post('searchAllItemFromGRN', [labelPrintController::class, 'searchAllItemFromGRN']);
            Route::post('searchAllInvByItem/{item}', [labelPrintController::class, 'searchAllInvByItem']);

        });

        Route::post('exportYMIDeliverySchedule', [YMIDeliveryScheduleCompController::class, 'export']);
        Route::post('exportYEIDShortageCutoff', [YEIDShortageCutoffController::class, 'export']);

        // Start YEID PO Advance
        Route::post('poAdvance/generate', [YeidPoAdvanceController::class, 'generate']);
        Route::post('poAdvance/export', [YeidPoAdvanceController::class, 'export']);
        // End YEID PO Advance
    });

    Route::group(['prefix' => 'log'], function () {

        Route::get('INSWGetDataMaster/{filter?}/{siza?}', [INSWDataController::class, 'getListMaster']);
        Route::get('INSWGetDataDetail/{filter}', [INSWDataController::class, 'getData']);
        Route::get('INSWGetData/{filter?}/{size?}', [INSWDataController::class, 'getListHSCode']);
        Route::get('runINSWSyncData/{filter?}', [INSWDataController::class, 'syncINSWData']);
        Route::get('runINSWSyncDataHeader/{filter?}', [INSWDataController::class, 'syncINSWDirectHeader']);
        Route::get('resyncUnsyncedRegulationDet', [INSWDataController::class, 'resyncUnsyncedRegulationDet']);

        Route::post('uploadData', [Ceisa40UploaderController::class, 'uploadData']);
        Route::post('getNopen', [Ceisa40UploaderController::class, 'getNopen']);
        Route::post('getDetPerusahaan', [Ceisa40UploaderController::class, 'getDetPerusahaan']);
        Route::post('syncCeisatoITInventory', [Ceisa40UploaderController::class, 'syncCeisatoITInventory']);
        Route::post('getHeaderCeisa', [Ceisa40UploaderController::class, 'getHeader']);

        Route::get('downloadExcelCeisa40/{noAju}/{bc}/{id}', [Ceisa40UploaderController::class, 'downloadExcel']);
        Route::get('syncCeisa/{noAju}/{bc}/{id}', [Ceisa40UploaderController::class, 'syncCeisaToWebBased']);

        Route::resource('ceisaMon', CeisaMonitoringController::class);
        Route::post('searchApi', [CeisaMonitoringController::class, 'searchApi']);
        Route::get('ceisaMonDet/{noAju}/{noDaftar}/{idHeader?}', [CeisaMonitoringController::class, 'show']);

        Route::get('testData/{db}/{data}', [Ceisa40UploaderController::class, 'test']);
        Route::get('interfaceBC', [CeisaMonitoringController::class, 'interfaceBCDOCMEGAtoWEB']);
        Route::get('interfaceByDate/{fdate}/{ldate}/{isInterMega?}/{isInterCeisa?}', [Ceisa40UploaderController::class, 'syncByDate']);
        Route::get('syncBCNo/{bcno}/{bcdate}', [Ceisa40UploaderController::class, 'syncBCNo']);

        Route::get('syncStatusCeisaByIDHeader/{id}', [Ceisa40UploaderController::class, 'syncStatusCeisaByIDHeader']);
        Route::get('syncStatusCeisaAll', [Ceisa40UploaderController::class, 'syncStatusCeisaAll']);

        // Upload Data HS Code
        Route::resource('HSCode', HSCodeUploadController::class);
        Route::post('uploadAttachment', [HSCodeUploadController::class, 'uploadAttachment']);
        Route::post('HSCodeFilter', [HSCodeUploadController::class, 'HSCodeFilter']);
        Route::get('testRecurs', [HSCodeUploadController::class, 'testHeaderData']);
        Route::post('exportData/{hist?}/{lastDonwload?}', [HSCodeUploadController::class, 'exportData']);
        Route::post('exportDataPDF', [HSCodeUploadController::class, 'exportDataPDF']);
        Route::post('HSCodeSendApproval', [HSCodeUploadController::class, 'sendApproval']);
        Route::post('updateApprovalHSCode', [HSCodeUploadController::class, 'updateApprovalHSCode']);

        // Route::resource('HSCode', HSCodeReportController::class);
        Route::post('HSCodeINSWFilter', [HSCodeReportController::class, 'HSCodeFilter']);
        Route::get('HSCodeBeaDetail', [HSCodeReportController::class, 'HSCodeBeaDetail']);
        Route::get('HSCodeRegulationDet/{hsCode}', [HSCodeReportController::class, 'HSCodeRegulationDet']);

        Route::get('autoExportData/{withHist}', [HSCodeUploadController::class, 'autoExportData']);

        Route::post('filterQRIncData', [WISController::class, 'filterQRIncData']);
        Route::post('autocompleteQRIncData', [WISController::class, 'autocompleteQRIncData']); //new
    });

    Route::group(['prefix' => 'pu'], function () {
        Route::resource('PAApproval', PAApprovalController::class);
        Route::get('PAApproval/{id}/{username}/{table}', [PAApprovalController::class, 'show']);
        Route::get('approvePartInfo/{id}/{username}', [PAApprovalController::class, 'approvePartInfo']);
    });

    Route::group(['prefix' => 'bim'], function () {
        Route::resource('cirten', CircullarTenController::class);
        Route::post('uploadCirten', [CircullarTenController::class, 'uploadCirTenFolder']);
        Route::get('generateDocument/{ten}/{isExport?}', [CircullarTenController::class, 'generateDocument']);
        Route::get('listModelFromHTM/{ten}', [CircullarTenController::class, 'listModelFromHTM']);
        Route::get('sendToDMS/{ten}', [CircullarTenController::class, 'sendToDMS']);
        Route::get('sendToDMSNew/{ten}', [CircullarTenController::class, 'sendToDMSNew']);
        Route::get('findModelCode/{item}', [CircullarTenController::class, 'findItem']);
        Route::get('addModelDetail/{ten}/{item}', [CircullarTenController::class, 'addModelDetail']);

        Route::resource('cirtenUpdate', CirtenUpdateController::class);

        Route::get('resubmitCirten/{ten}/{username?}', [CirtenUpdateController::class, 'resubmitCirten']);
        Route::get('tenList/{date}', [CirtenUpdateController::class, 'showByDateTen']);
        Route::get('syncTenList/{date}', [CirtenUpdateController::class, 'syncTenList']);
        Route::get('generateDocumentUp/{ten}/{username?}', [CirtenUpdateController::class, 'generateDocument']);
        Route::get('cekViewPrint/{ten}', [CirtenUpdateController::class, 'cekViewPrint']);
        Route::get('cekFilePDF/{ten}', [CirtenUpdateController::class, 'cekFilePDF']);
        Route::get('deleteModel/{tenid}/{model}', [CirtenUpdateController::class, 'deleteSelectedModel']);

        Route::get('sendToDMSNew/{ten}', [CircullarTenController::class, 'sendToDMSNew']);

        Route::get('viewListItemDesc/{ten}', [CirtenUpdateController::class, 'viewListItemDesc']);
        Route::get('getDataMRPWeekDatas/{fdate}/{ldate}', [MRPWeeklyBasedController::class, 'getData']);
        // Route::post('getDataMRPWeek', [MRPWeeklyBasedController::class, 'getReport']);
        Route::match(['post', 'head'], 'getDataMRPWeek', [MRPWeeklyBasedController::class, 'getReport']);
        Route::get('getReportTest/{mrpDate}/{firstDate}/{poRelDate?}/{poIssDate?}/{mrpCutoffDate?}/{weekCount?}/{lt?}', [MRPWeeklyBasedController::class, 'getReportTest']);


        // CirtenUpdateController
    });

    Route::group(['prefix' => 'pc'], function () {
        Route::get('syncBOMtoPSI', [autoSyncBOMtoPSIController::class, 'syncBOM']);
        Route::get('syncBOMtoPSIByItem/{item}', [autoSyncBOMtoPSIController::class, 'syncBOMbyItem']);
        Route::post('syncBOMMultipleItem', [autoSyncBOMtoPSIController::class, 'syncWithoutJobs']);
        Route::get('syncAllNotInterfaced', [autoSyncBOMtoPSIController::class, 'syncAllNotInterfaced']);
        Route::get('syncSGLStock', [autoSyncBOMtoPSIController::class, 'updateStockSGL']);

        Route::get('autoMailOSDOList', [autoEmailWMSConfirmation::class, 'sendEmailFun']);
    });

    Route::group(['prefix' => 'it'], function () {
        Route::resource('scan', PartScannerController::class);
        Route::post('generateLabel', [PartScannerController::class, 'ZPLGenerate']);
        Route::post('renderLabel', [PartScannerController::class, 'renderLabel']);
        Route::get('listLabels', [PartScannerController::class, 'listLabels']);
    });

    Route::group(['prefix' => 'ocd'], function () {
        Route::resource('autoScanKitting', PartScannerController::class);
        Route::post('getWHFromMega', [PartScannerController::class, 'getWHFromMega']);
        Route::post('getBGFromMega', [PartScannerController::class, 'getBGFromMega']);
        Route::post('getDOFromMegaWMS', [PartScannerController::class, 'getDOFromMegaWMS']);
    });
});

Route::group((['prefix' => 'scheduller']), function () {
    Route::get('downloadData', [WEBEdiTYOExtractor::class, 'downloadData']);
});

Route::group(['prefix' => 'macro'], function () {
    Route::resource('list', macroListController::class);
    Route::get('download/{path}', [macroListController::class, 'download']);
    Route::get('listRole', [macroListController::class, 'listFolderStxiWebSystem']);

});

Route::post('login', [AuthController::class, 'login']);
Route::post('register', [AuthController::class, 'register']);
Route::get('countryList', [ProfileController::class, 'getCountryList']);
Route::resource('mobileGencode', MobileGencodeController::class);
Route::resource('labelManager', LabelManagerController::class);

Route::post('forgot-password', [AuthController::class, 'forgot_password']);
Route::post('reset-password/{token}', [AuthController::class, 'submitResetPasswordForm']);

Route::get('redis', function () {
    try {
        $redis = \Redis::connect('192.168.100.32', 6379);
        return response('redis working');
    } catch (\Predis\Connection\ConnectionException $e) {
        return $e;
        return response('error connection redis');
    }
});

Route::get('testredis', function () {
    // $redis = Redis::connection();
    // $redis->publish('message', json_encode([
    //     'app' => 'log',
    //     'status' => 'positive',
    //     'message' => 'Incoming on progress added',
    //     'data' => []
    // ]));

    Redis::publish('portalv2', json_encode([
        'app' => 'testing',
        'message' => "You have new notification Testing notif",
        'type' => 'info',
        'data' => []
    ]));

    Redis::publish('test-channel', 'a test message');

    $prefix = config('database.redis.options.prefix');
    $channel = $prefix . 'test-channel';

    return "Done. (published on $channel)";
});

Route::get('local/temp/{path}', function (string $path) {
    return Storage::disk('local')->download($path);
})->name('local.temp');

