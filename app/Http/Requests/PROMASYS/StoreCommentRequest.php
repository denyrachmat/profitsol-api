<?php

namespace App\Http\Requests\PROMASYS;

class StoreCommentRequest extends KbFormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('body') && is_string($this->input('body'))) {
            $this->merge(['body' => trim($this->input('body'))]);
        }
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string'],
        ];
    }
}
