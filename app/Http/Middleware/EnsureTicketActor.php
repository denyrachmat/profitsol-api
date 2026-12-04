<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class EnsureTicketActor
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth('sanctum')->user();

        if (!$user && config('ticketing.allow_header_auth', true)) {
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

        return $next($request);
    }
}
