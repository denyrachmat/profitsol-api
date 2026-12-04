<?php

namespace App\Http\Middleware;

use App\Models\User;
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
        $user = $request->user() ?: auth('sanctum')->user();

        if (!$user && config('promasys.allow_header_auth', true)) {
            $username = trim((string) $request->header('username'));

            if ($username !== '') {
                $user = User::where('username', $username)->first();
            }
        }

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $request->setUserResolver(fn () => $user);

        if (!$this->permissions->portalHasAppAccess((string) $user->username)) {
            return response()->json([
                'status' => false,
                'message' => 'Forbidden.',
            ], 403);
        }

        return $next($request);
    }
}
