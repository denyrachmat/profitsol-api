<?php

namespace App\Services\PROMASYS;

use App\Exceptions\PROMASYS\KbForbiddenException;
use App\Exceptions\PROMASYS\KbValidationException;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbLabel;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;

class KbBoardService
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbUserDirectory $users
    ) {
    }

    public function build(KbProject $project, string $actor, array $filters): array
    {
        $role = $this->permissions->projectRole($project->id, $actor);

        if ($role === null || !$this->permissions->portalHasAppAccess($actor)) {
            throw new KbForbiddenException('Forbidden.');
        }

        $permissions = $this->permissions->permissionsForRole($role);
        unset($permissions['role']);

        $stages = KbStage::where('kbp_id', $project->id)
            ->where('kbs_is_active', true)
            ->orderBy('kbs_order')
            ->orderBy('id')
            ->get();
        $stageIds = $stages->pluck('id')->all();

        $wipCounts = KbCard::where('kbp_id', $project->id)
            ->whereIn('kbs_id', $stageIds)
            ->where('kbc_status', 'active')
            ->whereNull('kbc_parent_id')
            ->selectRaw('kbs_id, COUNT(*) as aggregate')
            ->groupBy('kbs_id')
            ->pluck('aggregate', 'kbs_id')
            ->all();

        $includeArchived = filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $labelId = !empty($filters['label_id']) ? (int) $filters['label_id'] : null;

        if ($labelId !== null) {
            $validLabel = KbLabel::where('id', $labelId)
                ->where('kbp_id', $project->id)
                ->exists();

            if (!$validLabel) {
                throw new KbValidationException([
                    'label_id' => ['Label does not belong to this project.'],
                ]);
            }
        }

        $cards = $this->cardQuery($project, $stageIds, $filters, $includeArchived, $labelId)->get();

        $members = KbMember::where('kbp_id', $project->id)
            ->orderBy('kbm_role')
            ->orderBy('kbm_username')
            ->get();
        $names = $this->users->displayNames($members->pluck('kbm_username')->all());

        $labels = KbLabel::where('kbp_id', $project->id)
            ->orderBy('kbl_name')
            ->get();

        return [
            'project' => [
                'id' => (int) $project->id,
                'code' => $project->kbp_code,
                'name' => $project->kbp_name,
                'description' => $project->kbp_desc,
                'mode' => $project->kbp_mode,
                'visibility' => $project->kbp_visibility,
                'role' => $role,
            ],
            'permissions' => $permissions,
            'stages' => $stages->map(fn (KbStage $stage) => [
                'id' => (int) $stage->id,
                'code' => $stage->kbs_code,
                'name' => $stage->kbs_name,
                'color' => $stage->kbs_color,
                'order' => (int) $stage->kbs_order,
                'type' => $stage->kbs_type,
                'wip_limit' => $stage->kbs_wip_limit !== null ? (int) $stage->kbs_wip_limit : null,
                'wip_count' => (int) ($wipCounts[(int) $stage->id] ?? 0),
            ])->values(),
            'cards' => $cards->map(fn (KbCard $card) => array_merge([
                'id' => (int) $card->id,
                'code' => $card->kbc_code,
                'parent_id' => $card->kbc_parent_id !== null ? (int) $card->kbc_parent_id : null,
                'stage_id' => (int) $card->kbs_id,
                'title' => $card->kbc_title,
                'description' => $card->kbc_desc,
                'type' => $card->kbc_type,
                'priority' => $card->kbc_priority,
                'assignee' => $card->kbc_assignee,
                'reporter' => $card->kbc_reporter,
                'start_date' => $card->kbc_start_date?->toDateTimeString(),
                'due_date' => $card->kbc_due_date?->toDateTimeString(),
                'completed_at' => $card->kbc_completed_at?->toDateTimeString(),
                'status' => $card->kbc_status,
                'rank' => $card->kbc_rank,
                'kbc_version' => (int) $card->kbc_version,
                'labels' => $card->labels->map(fn (KbLabel $label) => [
                    'id' => (int) $label->id,
                    'name' => $label->kbl_name,
                    'color' => $label->kbl_color,
                ])->values()->all(),
                'comment_count' => (int) ($card->comments_count ?? 0),
                'link_count' => (int) ($card->links_count ?? 0),
            ], KbCardProgress::summary($card)))->values(),
            'members' => $members->map(fn (KbMember $member) => [
                'username' => $member->kbm_username,
                'role' => $member->kbm_role,
                'display_name' => $names[$member->kbm_username] ?? $member->kbm_username,
            ])->values(),
            'labels' => $labels->map(fn (KbLabel $label) => [
                'id' => (int) $label->id,
                'name' => $label->kbl_name,
                'color' => $label->kbl_color,
            ])->values(),
        ];
    }

    protected function cardQuery(
        KbProject $project,
        array $stageIds,
        array $filters,
        bool $includeArchived,
        ?int $labelId
    ) {
        $query = KbCard::query()
            ->select('kb_card_mstr.*')
            ->join('kb_stage_mstr', 'kb_stage_mstr.id', '=', 'kb_card_mstr.kbs_id')
            ->where('kb_card_mstr.kbp_id', $project->id)
            ->whereIn('kb_card_mstr.kbs_id', $stageIds)
            ->whereNull('kb_card_mstr.kbc_parent_id');

        if ($includeArchived) {
            $query->whereIn('kb_card_mstr.kbc_status', ['active', 'archived']);
        } else {
            $query->where('kb_card_mstr.kbc_status', 'active');
        }

        if (!empty($filters['assignee'])) {
            $query->where('kb_card_mstr.kbc_assignee', $filters['assignee']);
        }

        if (!empty($filters['priority'])) {
            $query->where('kb_card_mstr.kbc_priority', $filters['priority']);
        }

        if (!empty($filters['type'])) {
            $query->where('kb_card_mstr.kbc_type', $filters['type']);
        }

        if ($labelId !== null) {
            $query->whereHas('labels', function ($labelQuery) use ($labelId) {
                $labelQuery->where('kb_label_mstr.id', $labelId);
            });
        }

        return $query->with([
            'labels',
            'children' => fn ($childQuery) => $childQuery->where('kbc_status', 'active'),
        ])
            ->withCount(['comments', 'links'])
            ->orderBy('kb_stage_mstr.kbs_order')
            ->orderBy('kb_stage_mstr.id')
            ->orderBy('kb_card_mstr.kbc_rank')
            ->orderBy('kb_card_mstr.id');
    }
}
