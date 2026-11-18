<?php

namespace App\Http\Requests\PROMASYS;

use Illuminate\Validation\Rule;

class StoreProjectRequest extends KbFormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('code') && is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                'min:2',
                'max:20',
                'regex:/^[A-Z0-9]+$/',
                Rule::unique('sqlsrv_kanban.kb_project_mstr', 'kbp_code'),
            ],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'visibility' => ['nullable', 'string', Rule::in(['private', 'internal'])],
            'mode' => ['nullable', 'string', Rule::in(['kanban'])],
            'settings' => ['nullable', 'array'],
        ];
    }
}
