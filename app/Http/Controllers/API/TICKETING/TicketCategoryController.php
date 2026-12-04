<?php

namespace App\Http\Controllers\API\TICKETING;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\TICKETING\StoreTicketCategoryRequest;
use App\Http\Requests\TICKETING\UpdateTicketCategoryRequest;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;
use App\Models\TICKETING\TicketCategory;
use App\Models\TICKETING\TicketQueue;
use App\Models\User;
use Illuminate\Http\Request;

class TicketCategoryController extends BaseController
{
    public function index()
    {
        return $this->handleResponse(
            TicketCategory::with(['queue', 'project', 'stage'])
                ->orderBy('tktc_name')
                ->get()
                ->map(fn (TicketCategory $category) => $this->payload($category))
                ->values(),
            'Data Found !'
        );
    }

    public function store(StoreTicketCategoryRequest $request)
    {
        $data = $request->validated();
        $code = strtoupper(trim($data['tktc_code']));

        if (TicketCategory::withTrashed()->where('tktc_code', $code)->exists()) {
            abort(422, 'Category code already exists.');
        }

        $mapping = $this->mapping($data);

        $category = TicketCategory::create(array_merge($mapping, [
            'tktc_code' => $code,
            'tktc_name' => trim($data['tktc_name']),
            'tktc_desc' => $data['tktc_desc'] ?? null,
            'tktc_is_active' => $data['tktc_is_active'] ?? true,
            'created_by' => $request->user()->username,
            'updated_by' => $request->user()->username,
        ]));

        return $this->handleResponse($this->payload($category->load(['queue', 'project', 'stage'])), 'Category created.');
    }

    public function update(UpdateTicketCategoryRequest $request, TicketCategory $category)
    {
        $data = $request->validated();

        if (array_key_exists('promasys_project_id', $data) && !array_key_exists('promasys_stage_id', $data)) {
            $data['promasys_stage_id'] = null;
        }

        $mapping = $this->mapping($data, $category);

        $category->update(array_merge($mapping, [
            'tktc_name' => array_key_exists('tktc_name', $data) ? trim($data['tktc_name']) : $category->tktc_name,
            'tktc_desc' => array_key_exists('tktc_desc', $data) ? $data['tktc_desc'] : $category->tktc_desc,
            'tktc_is_active' => array_key_exists('tktc_is_active', $data) ? (bool) $data['tktc_is_active'] : $category->tktc_is_active,
            'updated_by' => $request->user()->username,
        ]));

        return $this->handleResponse($this->payload($category->refresh()->load(['queue', 'project', 'stage'])), 'Category updated.');
    }

    public function destroy(Request $request, TicketCategory $category)
    {
        $category->update([
            'tktc_is_active' => false,
            'updated_by' => $request->user()->username,
        ]);

        return $this->handleResponse($this->payload($category->refresh()), 'Category deactivated.');
    }

    protected function mapping(array $data, ?TicketCategory $category = null): array
    {
        $mapping = [];

        if (array_key_exists('queue_id', $data) || $category === null) {
            $queueId = $data['queue_id'] ?? null;
            if ($queueId !== null) {
                $queue = TicketQueue::where('id', (int) $queueId)
                    ->where('tktq_is_active', true)
                    ->first();

                if (!$queue) {
                    abort(422, 'Queue does not exist or is inactive.');
                }
            }
            $mapping['tktq_id'] = $queueId;
        }

        if (array_key_exists('default_assignee', $data) || $category === null) {
            $assignee = trim((string) ($data['default_assignee'] ?? ''));
            if ($assignee !== '' && !User::where('username', $assignee)->exists()) {
                abort(422, 'Default assignee does not exist.');
            }
            $mapping['tktc_default_assignee'] = $assignee === '' ? null : $assignee;
        }

        foreach ([
            'web_amsm_id' => 'tktc_web_amsm_id',
            'phone_amsm_id' => 'tktc_phone_amsm_id',
        ] as $input => $column) {
            if (array_key_exists($input, $data) || $category === null) {
                $mapping[$column] = $data[$input] ?? null;
            }
        }

        $projectId = array_key_exists('promasys_project_id', $data)
            ? $data['promasys_project_id']
            : $category?->tktc_kbp_id;
        $stageId = array_key_exists('promasys_stage_id', $data)
            ? $data['promasys_stage_id']
            : $category?->tktc_kbs_id;

        if ($projectId !== null) {
            $project = KbProject::where('id', (int) $projectId)
                ->where('kbp_is_active', true)
                ->first();

            if (!$project) {
                abort(422, 'Promasys project does not exist or is inactive.');
            }
        }

        if ($stageId !== null) {
            if ($projectId === null) {
                abort(422, 'Promasys project is required when a stage is selected.');
            }

            $stage = KbStage::where('id', (int) $stageId)
                ->where('kbp_id', (int) $projectId)
                ->where('kbs_is_active', true)
                ->first();

            if (!$stage) {
                abort(422, 'Promasys stage does not belong to the selected project or is inactive.');
            }
        }

        if (array_key_exists('promasys_project_id', $data) || $category === null) {
            $mapping['tktc_kbp_id'] = $projectId;
        }
        if (array_key_exists('promasys_stage_id', $data) || $category === null) {
            $mapping['tktc_kbs_id'] = $stageId;
        }

        return $mapping;
    }

    protected function payload(TicketCategory $category): array
    {
        return [
            'id' => (int) $category->id,
            'code' => $category->tktc_code,
            'name' => $category->tktc_name,
            'description' => $category->tktc_desc,
            'is_active' => (bool) $category->tktc_is_active,
            'queue_id' => $category->tktq_id !== null ? (int) $category->tktq_id : null,
            'queue' => $category->queue ? [
                'id' => (int) $category->queue->id,
                'code' => $category->queue->tktq_code,
                'name' => $category->queue->tktq_name,
            ] : null,
            'default_assignee' => $category->tktc_default_assignee,
            'web_amsm_id' => $category->tktc_web_amsm_id,
            'phone_amsm_id' => $category->tktc_phone_amsm_id,
            'promasys_project_id' => $category->tktc_kbp_id !== null ? (int) $category->tktc_kbp_id : null,
            'promasys_project' => $category->project ? [
                'id' => (int) $category->project->id,
                'code' => $category->project->kbp_code,
                'name' => $category->project->kbp_name,
            ] : null,
            'promasys_stage_id' => $category->tktc_kbs_id !== null ? (int) $category->tktc_kbs_id : null,
            'promasys_stage' => $category->stage ? [
                'id' => (int) $category->stage->id,
                'code' => $category->stage->kbs_code,
                'name' => $category->stage->kbs_name,
            ] : null,
            'updated_at' => $category->updated_at,
        ];
    }
}
