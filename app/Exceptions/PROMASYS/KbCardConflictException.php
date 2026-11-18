<?php

namespace App\Exceptions\PROMASYS;

use App\Models\PROMASYS\KbCard;
use RuntimeException;

class KbCardConflictException extends RuntimeException
{
    public function __construct(
        public readonly string $conflictCode,
        public readonly KbCard $card,
        string $message
    ) {
        parent::__construct($message);
    }
}
