<?php

namespace App\Services\PROMASYS;

use App\Exceptions\PROMASYS\KbMemberHasActiveCardsException;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbCardSeq;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use Illuminate\Support\Facades\DB;

class KbProjectService
{
    public function createProject(string $actor, array $data): KbProject
    {
        return DB::connection('sqlsrv_kanban')->transaction(function () use ($actor, $data) {
            $project = KbProject::create([
                'kbp_code' => strtoupper(trim((string) $data['code'])),
                'kbp_name' => $data['name'],
                'kbp_desc' => $data['description'] ?? null,
                'kbp_mode' => $data['mode'] ?? 'kanban',
                'kbp_owner' => $actor,
                'kbp_visibility' => $data['visibility'] ?? 'private',
                'kbp_is_active' => true,
                'kbp_settings' => $data['settings'] ?? null,
                'created_by' => $actor,
                'updated_by' => $actor,
            ]);

            KbMember::create([
                'kbp_id' => $project->id,
                'kbm_username' => $actor,
                'kbm_role' => KbPermissionService::ROLE_OWNER,
                'created_by' => $actor,
                'updated_by' => $actor,
            ]);

            KbCardSeq::create([
                'kbp_id' => $project->id,
                'kbsq_last' => 0,
            ]);

            return $project->refresh();
        });
    }

    public function updateProject(KbProject $project, string $actor, array $data): KbProject
    {
        $project->fill([
            'kbp_name' => $data['name'] ?? $project->kbp_name,
            'kbp_desc' => array_key_exists('description', $data) ? $data['description'] : $project->kbp_desc,
            'kbp_visibility' => $data['visibility'] ?? $project->kbp_visibility,
            'kbp_mode' => $data['mode'] ?? $project->kbp_mode,
            'kbp_settings' => array_key_exists('settings', $data) ? $data['settings'] : $project->kbp_settings,
            'updated_by' => $actor,
        ]);

        $project->save();

        return $project->refresh();
    }

    public function addMember(KbProject $project, string $actor, string $username, string $role): KbMember
    {
        return KbMember::create([
            'kbp_id' => $project->id,
            'kbm_username' => $username,
            'kbm_role' => $role,
            'created_by' => $actor,
            'updated_by' => $actor,
        ]);
    }

    public function removeMember(KbProject $project, string $username): bool
    {
        return DB::connection('sqlsrv_kanban')->transaction(function () use ($project, $username) {
            $member = KbMember::where('kbp_id', $project->id)
                ->where('kbm_username', $username)
                ->lockForUpdate()
                ->first();

            if (!$member) {
                return false;
            }

            $activeAssignments = KbCard::where('kbp_id', $project->id)
                ->where('kbc_assignee', $username)
                ->where('kbc_status', 'active');

            $count = (clone $activeAssignments)->lockForUpdate()->count();

            if ($count > 0) {
                $preview = (clone $activeAssignments)
                    ->with('stage')
                    ->orderBy('id')
                    ->limit(5)
                    ->get(['id', 'kbc_code', 'kbc_title', 'kbs_id']);

                $cards = $preview->map(fn (KbCard $card) => [
                    'id' => (int) $card->id,
                    'code' => $card->kbc_code,
                    'title' => $card->kbc_title,
                    'stage' => $card->stage ? [
                        'id' => (int) $card->stage->id,
                        'name' => $card->stage->kbs_name,
                    ] : null,
                ])->values()->all();

                throw new KbMemberHasActiveCardsException($count, $cards);
            }

            $member->delete();

            return true;
        });
    }
}
