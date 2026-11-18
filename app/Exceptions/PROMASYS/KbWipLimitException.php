<?php

namespace App\Exceptions\PROMASYS;

use RuntimeException;

class KbWipLimitException extends RuntimeException
{
    public function __construct(public readonly array $context)
    {
        parent::__construct('WIP limit reached.');
    }

    public function render($request)
    {
        return response()->json([
            'status' => false,
            'message' => $this->getMessage(),
            'errors' => array_merge(['code' => 'WIP_LIMIT_REACHED'], $this->context),
        ], 409);
    }
}
