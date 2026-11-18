<?php

namespace App\Providers;

use App\Services\PROMASYS\EloquentPromasysNotificationStore;
use App\Services\PROMASYS\EloquentPromasysPortalStore;
use App\Services\PROMASYS\PortalPromasysNotificationMailer;
use App\Services\PROMASYS\PromasysNotificationMailer;
use App\Services\PROMASYS\PromasysNotificationStore;
use App\Services\PROMASYS\PromasysPortalStore;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Storage;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Http\Request;
use URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->bind(
            PromasysNotificationStore::class,
            EloquentPromasysNotificationStore::class
        );

        $this->app->bind(
            PromasysPortalStore::class,
            EloquentPromasysPortalStore::class
        );

        $this->app->bind(
            PromasysNotificationMailer::class,
            PortalPromasysNotificationMailer::class
        );
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadMigrationsFrom(database_path('migrations/custom'));

        Storage::disk('local')->buildTemporaryUrlsUsing(function ($path, $expiration, $options) {
            return URL::temporarySignedRoute(
                'local.temp',
                $expiration,
                array_merge($options, ['path' => $path])
            );
        });

        // Password reset link in email template...
        ResetPassword::createUrlUsing(static function ($notifiable, $token) {
            // Url of the fronted app for resetting password...
            return 'http://192.168.100.32:8081/portal_v2/#/reset-password/' . $token;
        });
    }

    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // Default biasanya Limit::perMinute(60)
            // Kamu bisa menaikkan limitnya, misal jadi 120 atau 300 per menit
            return Limit::perMinute(180)->by($request->user()?->id ?: $request->ip());
        });
    }
}
