<?php

namespace App\Http\Requests\PROMASYS;

use App\Services\PROMASYS\KbCardOptions;
use Illuminate\Validation\Rule;

class BoardRequest extends KbFormRequest
{
    public function rules(): array
    {
        return [
            'assignee' => ['nullable', 'string', 'max:100'],
            'label_id' => ['nullable', 'integer'],
            'priority' => ['nullable', 'string', Rule::in(KbCardOptions::priorities())],
            'type' => ['nullable', 'string', Rule::in(KbCardOptions::types())],
            'include_archived' => ['nullable', 'boolean'],
        ];
    }
}
