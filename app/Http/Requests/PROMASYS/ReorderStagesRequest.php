<?php

namespace App\Http\Requests\PROMASYS;

class ReorderStagesRequest extends KbFormRequest
{
    public function rules(): array
    {
        return [
            'stage_ids' => ['required', 'array', 'min:1'],
            'stage_ids.*' => ['required', 'integer', 'distinct'],
        ];
    }
}
