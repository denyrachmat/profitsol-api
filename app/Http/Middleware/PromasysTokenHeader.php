<?php

namespace App\Http\Middleware;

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

        return $next($request);
    }
}
