<?php

namespace App\Support;

/**
 * Resolves the front-end base URL for links embedded in e-mails/notifications.
 *
 * - Uses FE_URL when configured (any environment).
 * - Otherwise falls back based on APP_ENV: local for development, the
 *   deployed intranet portal for production.
 *
 * Links are always emitted in hash-router form: "<base>/#/<path>".
 */
final class FeUrl
{
    public static function base(): string
    {
        $url = trim((string) config('app.fe_url'));

        if ($url === '') {
            $url = config('app.env') === 'production'
                ? 'http://192.168.100.32:8081/portal_v2'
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

        return self::base() . '/#' . ($path === '' ? '' : '/' . $path);
    }
}
