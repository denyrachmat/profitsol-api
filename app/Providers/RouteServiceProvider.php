<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            // Identify the caller by identity, not by IP: this app authenticates
            // with a custom Bearer token + `username` header, so user() is null
            // and the old per-IP bucket was shared by everyone behind one NAT
            // (a workshop of 20 people = 60 requests/min for the whole room).
            $identity = trim((string) $request->header('username'));

            $key = optional($request->user())->id
                ? 'u:' . $request->user()->id
                : ($identity !== ''
                    ? 'user:' . strtolower($identity)
                    : 'ip:' . $request->ip());

            // Folder grids and the media viewer legitimately fire one request
            // per image/video, so they get their own bucket. Sharing the
            // general API quota made a photo folder return 429 after ~60
            // thumbnails (Laravel's default is per-minute, per IP).
            if ($request->is('api/dms/documents/*/thumb', 'api/dms/documents/*/stream')) {
                $limit = (int) config('portal.dms_media_rate_limit', 1200);

                return Limit::perMinute(max(60, $limit))->by('dms-media:' . $key);
            }

            // Per signed-in user; can be raised during events via env.
            $perMinute = max(60, (int) config('portal.api_rate_limit', 240));

            return Limit::perMinute($perMinute)->by($key);
        });
    }
}
