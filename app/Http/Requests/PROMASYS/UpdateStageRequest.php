<?php

namespace App\Http\Requests\PROMASYS;

use Illuminate\Validation\Rule;

class UpdateStageRequest extends KbFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'type' => ['sometimes', 'required', 'string', Rule::in(['backlog', 'todo', 'doing', 'done'])],
            'color' => ['sometimes', 'nullable', 'string', 'max:20'],
            'wip_limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
