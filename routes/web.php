<?php

use App\Http\Controllers\InstallController;
use App\Models\PORTAL\PortalDomain;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

/*
|--------------------------------------------------------------------------
| WordPress-style installer (blocked automatically once installed)
|--------------------------------------------------------------------------
*/
Route::prefix('install')->name('install.')->middleware('install.installed')->group(function () {
    Route::get('/', [InstallController::class, 'index'])->name('index');
    Route::get('/database', [InstallController::class, 'database'])->name('database');
    Route::post('/database', [InstallController::class, 'store'])->name('store');
    Route::post('/test-connection', [InstallController::class, 'testConnection'])->name('test');
    Route::get('/run', [InstallController::class, 'run'])->name('run');
    Route::post('/run', [InstallController::class, 'execute'])->name('execute');
    Route::get('/complete', [InstallController::class, 'complete'])->name('complete')->withoutMiddleware('install.installed');
});

/*
|--------------------------------------------------------------------------
| Frontpage gate — domain with pd_fp_enabled = 0 sends "/" to the portal.
|--------------------------------------------------------------------------
| Only "/" is gated. Unknown host or missing column keeps the old behaviour.
*/
Route::get('/', function () {
    $spa = public_path('index.html');

    if (Schema::hasTable('portal_domain') && Schema::hasColumn('portal_domain', 'pd_fp_enabled')) {
        $domain = PortalDomain::where('pd_name', request()->getHost())->first();
        if ($domain && (int) $domain->pd_fp_enabled === 0) {
            return redirect('/portal');
        }
    }

    abort_unless(is_file($spa), 404);

    return response()->file($spa, ['Content-Type' => 'text/html; charset=utf-8']);
});

/*
|--------------------------------------------------------------------------
| SPA (Quasar history mode) — public/index.html serves every non-API path.
|--------------------------------------------------------------------------
*/
Route::get('/{any?}', function () {
    $spa = public_path('index.html');

    abort_unless(is_file($spa), 404);

    return response()->file($spa, ['Content-Type' => 'text/html; charset=utf-8']);
})->where('any', '^(?!api/|install/|laravel-log-reader/).*$');
