<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsurePortalAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $isAdmin = $user && $user->roles()->whereHas('role', function ($query) {
            $query->whereRaw('LOWER(rm_role_name) LIKE ?', ['%admin%']);
        })->exists();

        if (!$isAdmin) {
            return response()->json([
                'status' => false,
                'message' => 'Portal administrator role required.',
            ], 403);
        }

        return $next($request);
    }
}
