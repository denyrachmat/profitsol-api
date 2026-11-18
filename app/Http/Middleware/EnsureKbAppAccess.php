<?php

namespace App\Http\Middleware;

use App\Services\PROMASYS\KbPermissionService;
use Closure;
use Illuminate\Http\Request;

class EnsureKbAppAccess
{
    public function __construct(protected KbPermissionService $permissions)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || !$this->permissions->portalHasAppAccess((string) $user->username)) {
            return response()->json([
                'status' => false,
                'message' => 'Forbidden.',
            ], 403);
        }

        return $next($request);
    }
}
