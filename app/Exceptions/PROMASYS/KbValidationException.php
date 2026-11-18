<?php

namespace App\Exceptions\PROMASYS;

use RuntimeException;

class KbValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors, string $message = 'Validation failed.')
    {
        parent::__construct($message);
    }

    public function render($request)
    {
        return response()->json([
            'status' => false,
            'message' => $this->getMessage(),
            'errors' => $this->errors,
        ], 422);
    }
}
