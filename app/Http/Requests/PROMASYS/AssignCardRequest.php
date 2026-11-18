<?php

namespace App\Http\Requests\PROMASYS;

class AssignCardRequest extends KbFormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('assignee') && is_string($this->input('assignee'))) {
            $this->merge(['assignee' => trim($this->input('assignee'))]);
        }
    }

    public function rules(): array
    {
        return [
            'assignee' => ['nullable', 'string', 'max:100'],
            'kbc_version' => ['required', 'integer'],
        ];
    }
}
