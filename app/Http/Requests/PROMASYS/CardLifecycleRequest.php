<?php

namespace App\Http\Requests\PROMASYS;

class CardLifecycleRequest extends KbFormRequest
{
    public function rules(): array
    {
        return [
            'kbc_version' => ['required', 'integer'],
        ];
    }
}
