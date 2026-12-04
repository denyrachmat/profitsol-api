<?php

namespace App\Exceptions\TICKETING;

use App\Models\TICKETING\Ticket;
use RuntimeException;

class TicketConflictException extends RuntimeException
{
    public function __construct(
        public string $conflictCode,
        public Ticket $ticket,
        string $message = 'Ticket conflict.'
    ) {
        parent::__construct($message);
    }
}
