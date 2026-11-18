<?php

namespace App\Http\Requests\PROMASYS;

use App\Services\PROMASYS\KbCardOptions;
use Illuminate\Validation\Rule;

class StoreCardRequest extends KbFormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];

        if (is_string($this->input('title'))) {
            $merge['title'] = trim($this->input('title'));
        }

        if (is_string($this->input('description'))) {
            $merge['description'] = trim($this->input('description'));
        }

        if (is_string($this->input('assignee'))) {
            $merge['assignee'] = trim($this->input('assignee'));
        }

        if (is_string($this->input('type'))) {
            $merge['type'] = strtolower(trim($this->input('type')));
        }

        if (is_string($this->input('priority'))) {
            $merge['priority'] = strtolower(trim($this->input('priority')));
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        return [
            'stage_id' => ['required', 'integer'],
            'parent_id' => ['nullable', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['nullable', 'string', Rule::in(KbCardOptions::types())],
            'priority' => ['nullable', 'string', Rule::in(KbCardOptions::priorities())],
            'assignee' => ['nullable', 'string', 'max:100'],
            'start_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'progress' => ['nullable', 'integer', 'between:0,100'],
            'label_ids' => ['nullable', 'array'],
            'label_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->filled('start_date') && $this->filled('due_date')
                && strtotime((string) $this->input('start_date')) > strtotime((string) $this->input('due_date'))) {
                $validator->errors()->add('start_date', 'Start date must be on or before due date.');
            }
        });
    }
}
