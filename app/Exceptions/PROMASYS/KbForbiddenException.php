<?php

namespace App\Exceptions\PROMASYS;

use Illuminate\Auth\Access\AuthorizationException;

class KbForbiddenException extends AuthorizationException
{
    public function render($request)
    {
        return response()->json([
            'status' => false,
            'message' => $this->getMessage() ?: 'Forbidden.',
        ], 403);
    }
}
