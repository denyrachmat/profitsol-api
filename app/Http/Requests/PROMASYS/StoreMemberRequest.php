<?php

namespace App\Http\Requests\PROMASYS;

use App\Models\PROMASYS\KbProject;
use Illuminate\Validation\Rule;

class StoreMemberRequest extends KbFormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('username') && is_string($this->input('username'))) {
            $this->merge(['username' => trim($this->input('username'))]);
        }
    }

    public function rules(): array
    {
        $project = $this->route('project');
        $projectId = $project instanceof KbProject ? $project->id : 0;

        return [
            'username' => [
                'required',
                'string',
                'max:100',
                Rule::unique('sqlsrv_kanban.kb_member_map', 'kbm_username')
                    ->where('kbp_id', $projectId),
            ],
            'role' => ['required', 'string', Rule::in(['admin', 'member', 'viewer'])],
        ];
    }
}
