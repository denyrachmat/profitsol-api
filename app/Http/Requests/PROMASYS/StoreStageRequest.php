<?php

namespace App\Http\Requests\PROMASYS;

use App\Models\PROMASYS\KbProject;
use Illuminate\Validation\Rule;

class StoreStageRequest extends KbFormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('code') && is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        $project = $this->route('project');
        $projectId = $project instanceof KbProject ? $project->id : 0;

        return [
            'code' => [
                'required',
                'string',
                'max:30',
                'regex:/^[A-Z0-9_]+$/',
                Rule::unique('sqlsrv_kanban.kb_stage_mstr', 'kbs_code')
                    ->where('kbp_id', $projectId),
            ],
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', 'string', Rule::in(['backlog', 'todo', 'doing', 'done'])],
            'color' => ['nullable', 'string', 'max:20'],
            'wip_limit' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
