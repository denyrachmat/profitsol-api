<?php

namespace App\Services\PROMASYS;

use App\Models\PROMASYS\KbStage;
use Illuminate\Support\Facades\DB;

class KbWipService
{
    public function lockAndCount(KbStage $stage): int
    {
        $row = DB::connection('sqlsrv_kanban')->selectOne(
            "SELECT COUNT(*) AS aggregate FROM kb_card_mstr WITH (UPDLOCK, HOLDLOCK) WHERE kbp_id = ? AND kbs_id = ? AND kbc_status = 'active' AND kbc_parent_id IS NULL AND deleted_at IS NULL",
            [$stage->kbp_id, $stage->id]
        );

        return (int) ($row->aggregate ?? 0);
    }
}
