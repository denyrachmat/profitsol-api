<?php

namespace App\Services\PROMASYS;

use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class KbStageService
{
    public function createStage(KbProject $project, string $actor, array $data): KbStage
    {
        return DB::connection('sqlsrv_kanban')->transaction(function () use ($project, $actor, $data) {
            $maxOrder = (int) KbStage::where('kbp_id', $project->id)
                ->where('kbs_is_active', true)
                ->lockForUpdate()
                ->max('kbs_order');

            return KbStage::create([
                'kbp_id' => $project->id,
                'kbs_code' => strtoupper(trim((string) $data['code'])),
                'kbs_name' => $data['name'],
                'kbs_color' => $data['color'] ?? null,
                'kbs_order' => $maxOrder + 1,
                'kbs_type' => $data['type'],
                'kbs_wip_limit' => $data['wip_limit'] ?? null,
                'kbs_is_active' => true,
                'created_by' => $actor,
                'updated_by' => $actor,
            ])->refresh();
        });
    }

    public function updateStage(KbStage $stage, string $actor, array $data): KbStage
    {
        $stage->fill([
            'kbs_name' => $data['name'] ?? $stage->kbs_name,
            'kbs_color' => array_key_exists('color', $data) ? $data['color'] : $stage->kbs_color,
            'kbs_type' => $data['type'] ?? $stage->kbs_type,
            'kbs_wip_limit' => array_key_exists('wip_limit', $data) ? $data['wip_limit'] : $stage->kbs_wip_limit,
            'updated_by' => $actor,
        ]);

        $stage->save();

        return $stage->refresh();
    }

    public function reorderStages(KbProject $project, string $actor, array $stageIds): Collection
    {
        return DB::connection('sqlsrv_kanban')->transaction(function () use ($project, $actor, $stageIds) {
            $stages = KbStage::where('kbp_id', $project->id)
                ->whereIn('id', $stageIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($stageIds as $index => $stageId) {
                $stage = $stages->get($stageId);

                if (!$stage) {
                    throw new DomainException('STAGE_REORDER_INVALID');
                }

                $stage->kbs_order = $index + 1;
                $stage->updated_by = $actor;
                $stage->save();
            }

            return KbStage::where('kbp_id', $project->id)
                ->where('kbs_is_active', true)
                ->orderBy('kbs_order')
                ->orderBy('id')
                ->get();
        });
    }

    public function deactivateStage(KbStage $stage, string $actor): KbStage
    {
        $stage->kbs_is_active = false;
        $stage->updated_by = $actor;
        $stage->save();

        return $stage->refresh();
    }

    public function stageHasCards(KbStage $stage): bool
    {
        return KbCard::where('kbs_id', $stage->id)->exists();
    }
}
