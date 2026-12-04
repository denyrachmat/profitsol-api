<?php

namespace App\Http\Middleware;

use App\Services\TICKETING\TicketAdminService;
use Closure;
use Illuminate\Http\Request;

class EnsureTicketingAdmin
{
    public function __construct(protected TicketAdminService $admins)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || !$this->admins->isAdmin($user->username)) {
            return response()->json([
                'status' => false,
                'message' => 'Forbidden.',
            ], 403);
        }

        return $next($request);
    }
}
