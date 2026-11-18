<?php

namespace App\Services\PROMASYS;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class KbCardCodeService
{
    public const PADDING = 6;

    public function nextCode(string $projectKey, int $projectId): string
    {
        $row = DB::connection('sqlsrv_kanban')->selectOne(
            'UPDATE kb_card_seq WITH (UPDLOCK, ROWLOCK) SET kbsq_last = kbsq_last + 1 OUTPUT inserted.kbsq_last WHERE kbp_id = ?',
            [$projectId]
        );

        if ($row === null) {
            throw new RuntimeException('CARD_SEQUENCE_MISSING');
        }

        return $this->formatCode($projectKey, (int) $row->kbsq_last);
    }

    public function formatCode(string $projectKey, int $number): string
    {
        $key = strtoupper(trim($projectKey));

        if (!preg_match('/^[A-Z0-9]{1,20}$/', $key)) {
            throw new InvalidArgumentException('Invalid project key.');
        }

        if ($number < 1) {
            throw new InvalidArgumentException('Card number must be positive.');
        }

        return $key . '-' . str_pad((string) $number, self::PADDING, '0', STR_PAD_LEFT);
    }
}
