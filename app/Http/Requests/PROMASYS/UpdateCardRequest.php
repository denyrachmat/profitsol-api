<?php

namespace App\Http\Requests\PROMASYS;

use App\Models\PROMASYS\KbCard;
use App\Services\PROMASYS\KbCardOptions;
use Illuminate\Validation\Rule;

class UpdateCardRequest extends KbFormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('title') && is_string($this->input('title'))) {
            $merge['title'] = trim($this->input('title'));
        }

        if ($this->has('description') && is_string($this->input('description'))) {
            $merge['description'] = trim($this->input('description'));
        }

        if ($this->has('type') && is_string($this->input('type'))) {
            $merge['type'] = strtolower(trim($this->input('type')));
        }

        if ($this->has('priority') && is_string($this->input('priority'))) {
            $merge['priority'] = strtolower(trim($this->input('priority')));
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'type' => ['sometimes', 'required', 'string', Rule::in(KbCardOptions::types())],
            'priority' => ['sometimes', 'required', 'string', Rule::in(KbCardOptions::priorities())],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'progress' => ['sometimes', 'nullable', 'integer', 'between:0,100'],
            'label_ids' => ['sometimes', 'nullable', 'array'],
            'label_ids.*' => ['integer', 'distinct'],
            'kbc_version' => ['required', 'integer'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $card = $this->route('card');

            if (!$card instanceof KbCard) {
                return;
            }

            $start = $this->has('start_date')
                ? $this->input('start_date')
                : $card->kbc_start_date?->toDateTimeString();
            $due = $this->has('due_date')
                ? $this->input('due_date')
                : $card->kbc_due_date?->toDateTimeString();

            if ($start !== null && $start !== '' && $due !== null && $due !== ''
                && strtotime((string) $start) > strtotime((string) $due)) {
                $validator->errors()->add('start_date', 'Start date must be on or before due date.');
            }
        });
    }
}
