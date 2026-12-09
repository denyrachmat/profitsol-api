<?php

namespace App\Support;

/**
 * Resolves the front-end base URL for links embedded in e-mails/notifications.
 *
 * - Uses FE_URL when configured (any environment).
 * - Otherwise falls back based on APP_ENV: local for development, the
 *   deployed intranet portal for production.
 *
 * The portal runs vue-router in history mode, so links are emitted without a
 * hash: "<base>/<path>". Configs that still carry a trailing "/#" (legacy
 * hash-router base URL) are normalised by stripping it.
 */
final class FeUrl
{
    public static function base(): string
    {
        $url = trim((string) config('app.fe_url'));

        if ($url === '') {
            $url = config('app.env') === 'production'
                ? 'https://intranet.sumitronics-indonesia.com'
                : 'http://localhost:8080';
        }

        $url = rtrim($url, '/');

        // Accept configs that already end with the hash root (".../#").
        if (str_ends_with($url, '/#')) {
            $url = rtrim(substr($url, 0, -2), '/');
        }

        return $url;
    }

    public static function link(string $path = ''): string
    {
        $path = ltrim($path, '/');

        return self::base() . ($path === '' ? '' : '/' . $path);
    }
}
