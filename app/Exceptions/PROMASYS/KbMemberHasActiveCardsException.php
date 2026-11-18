<?php

namespace App\Exceptions\PROMASYS;

use RuntimeException;

class KbMemberHasActiveCardsException extends RuntimeException
{
    public function __construct(
        public readonly int $count,
        public readonly array $cards
    ) {
        parent::__construct('This member is still assigned to active cards.');
    }

    public function render($request)
    {
        return response()->json([
            'status' => false,
            'message' => $this->getMessage(),
            'errors' => [
                'code' => 'MEMBER_HAS_ACTIVE_CARDS',
                'count' => $this->count,
                'cards' => $this->cards,
            ],
        ], 409);
    }
}
