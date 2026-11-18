<?php

namespace App\Http\Requests\PROMASYS;

class MoveCardRequest extends KbFormRequest
{
    public function rules(): array
    {
        return [
            'target_stage_id' => ['required', 'integer'],
            'before_card_id' => ['nullable', 'integer'],
            'after_card_id' => ['nullable', 'integer'],
            'kbc_version' => ['required', 'integer'],
        ];
    }
}
