<?php

namespace App\Http\Requests\TICKETING;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tktt_status' => ['sometimes', 'required', 'string', Rule::in(config('ticketing.statuses', []))],
            'tktq_id' => ['sometimes', 'nullable', 'integer'],
            'tktt_assignee' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tktt_priority' => ['sometimes', 'required', 'string', 'max:30'],
            'tktt_category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tktt_first_response_due_at' => ['sometimes', 'nullable', 'date'],
            'tktt_resolution_due_at' => ['sometimes', 'nullable', 'date'],
            'tktt_version' => ['required', 'integer'],
        ];
    }
}
