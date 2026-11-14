<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class ProtectLogReader
{
    public function handle(Request $request, Closure $next)
    {
        $username = (string) config('laravel-log-reader.auth.username');
        $password = (string) config('laravel-log-reader.auth.password');

        if ($username === '' || $password === '') {
            abort(403, 'Log reader credentials are not configured.');
        }

        $givenUsername = (string) $request->getUser();
        $givenPassword = (string) $request->getPassword();

        if (! hash_equals($username, $givenUsername) || ! hash_equals($password, $givenPassword)) {
            return response('Unauthorized', 401, [
                'WWW-Authenticate' => 'Basic realm="Log Reader"',
            ]);
        }

        return $next($request);
    }
}
