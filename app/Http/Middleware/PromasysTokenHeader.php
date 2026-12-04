<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class PromasysTokenHeader
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->bearerToken()) {
            $token = trim((string) (
                $request->header('X-Auth-Token')
                ?: $request->header('X-Authorization')
            ));

            if ($token !== '') {
                $request->headers->set('Authorization', 'Bearer ' . $token);
            }
        }

        if (config('promasys.allow_header_auth') && !auth('sanctum')->user()) {
            $username = trim((string) $request->header('username'));

            if ($username !== '') {
                $user = User::where('username', $username)->first();

                if ($user) {
                    auth('sanctum')->setUser($user);
                }
            }
        }

        return $next($request);
    }
}
