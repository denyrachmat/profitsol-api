<?php

namespace App\Http\Requests\PROMASYS;

class ImportLabelsRequest extends KbFormRequest
{
    public function rules(): array
    {
        return [
            'label_ids' => ['required', 'array', 'min:1'],
            'label_ids.*' => ['integer', 'distinct'],
        ];
    }
}
