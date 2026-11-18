<?php

namespace App\Http\Requests\PROMASYS;

use Illuminate\Validation\Rule;

class UpdateProjectRequest extends KbFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'visibility' => ['sometimes', 'string', Rule::in(['private', 'internal'])],
            'mode' => ['sometimes', 'string', Rule::in(['kanban'])],
            'settings' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
