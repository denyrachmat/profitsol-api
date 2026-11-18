<?php

namespace App\Services\PROMASYS;

use App\Exceptions\PROMASYS\KbForbiddenException;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbLabel;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;

class KbTimelineService
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbUserDirectory $users
    ) {
    }

    public function build(string $actor): array
    {
        if (!$this->permissions->portalHasAppAccess($actor)) {
            throw new KbForbiddenException('Forbidden.');
        }

        $projects = KbProject::with(['members' => function ($query) use ($actor) {
            $query->where('kbm_username', $actor);
        }])
            ->whereHas('members', function ($query) use ($actor) {
                $query->where('kbm_username', $actor);
            })
            ->where('kbp_is_active', true)
            ->orderBy('kbp_name')
            ->orderBy('kbp_code')
            ->get();

        $projectIds = $projects->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($projectIds === []) {
            return [
                'projects' => [],
                'stages' => [],
                'cards' => [],
                'members' => [],
                'labels' => [],
            ];
        }

        $roles = $projects->mapWithKeys(fn (KbProject $project) => [
            (int) $project->id => $project->members->first()->kbm_role ?? null,
        ])->all();

        $stages = KbStage::whereIn('kbp_id', $projectIds)
            ->where('kbs_is_active', true)
            ->orderBy('kbp_id')
            ->orderBy('kbs_order')
            ->orderBy('id')
            ->get();

        $stageIds = $stages->pluck('id')->map(fn ($id) => (int) $id)->all();

        $cards = $stageIds === []
            ? collect()
            : KbCard::query()
                ->select('kb_card_mstr.*')
                ->join('kb_stage_mstr', 'kb_stage_mstr.id', '=', 'kb_card_mstr.kbs_id')
                ->whereIn('kb_card_mstr.kbp_id', $projectIds)
                ->whereIn('kb_card_mstr.kbs_id', $stageIds)
                ->where('kb_card_mstr.kbc_status', 'active')
                ->whereNull('kb_card_mstr.kbc_parent_id')
                ->with([
                    'labels',
                    'children' => fn ($childQuery) => $childQuery->where('kbc_status', 'active'),
                ])
                ->withCount('comments')
                ->orderBy('kb_stage_mstr.kbs_order')
                ->orderBy('kb_stage_mstr.id')
                ->orderBy('kb_card_mstr.kbc_rank')
                ->orderBy('kb_card_mstr.id')
                ->get();

        $members = KbMember::whereIn('kbp_id', $projectIds)
            ->orderBy('kbm_username')
            ->get()
            ->unique('kbm_username')
            ->values();
        $names = $this->users->displayNames($members->pluck('kbm_username')->all());

        $labels = KbLabel::whereIn('kbp_id', $projectIds)
            ->orderBy('kbp_id')
            ->orderBy('kbl_name')
            ->get();

        $projectMap = $projects->mapWithKeys(fn (KbProject $project) => [
            (int) $project->id => [
                'id' => (int) $project->id,
                'code' => $project->kbp_code,
                'name' => $project->kbp_name,
                'role' => $roles[(int) $project->id] ?? null,
            ],
        ])->all();

        return [
            'projects' => array_values($projectMap),
            'stages' => $stages->map(fn (KbStage $stage) => [
                'id' => (int) $stage->id,
                'project_id' => (int) $stage->kbp_id,
                'code' => $stage->kbs_code,
                'name' => $stage->kbs_name,
                'color' => $stage->kbs_color,
                'order' => (int) $stage->kbs_order,
                'type' => $stage->kbs_type,
                'wip_limit' => $stage->kbs_wip_limit !== null ? (int) $stage->kbs_wip_limit : null,
            ])->values(),
            'cards' => $cards->map(function (KbCard $card) use ($projectMap) {
                $project = $projectMap[(int) $card->kbp_id] ?? null;

                return array_merge([
                    'id' => (int) $card->id,
                    'code' => $card->kbc_code,
                    'project_id' => (int) $card->kbp_id,
                    'project_code' => $project['code'] ?? null,
                    'project_name' => $project['name'] ?? null,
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
                ], KbCardProgress::summary($card));
            })->values(),
            'members' => $members->map(fn (KbMember $member) => [
                'username' => $member->kbm_username,
                'display_name' => $names[$member->kbm_username] ?? $member->kbm_username,
            ])->values(),
            'labels' => $labels->map(fn (KbLabel $label) => [
                'id' => (int) $label->id,
                'project_id' => (int) $label->kbp_id,
                'name' => $label->kbl_name,
                'color' => $label->kbl_color,
            ])->values(),
        ];
    }
}
