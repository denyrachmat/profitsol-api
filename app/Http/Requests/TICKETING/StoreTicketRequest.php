<?php

namespace App\Http\Requests\TICKETING;

use Illuminate\Foundation\Http\FormRequest;

class StoreTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tenant_id' => ['nullable', 'integer'],
            'tktq_id' => ['nullable', 'integer'],
            'tktt_requester' => ['nullable', 'string', 'max:100'],
            'tktt_assignee' => ['nullable', 'string', 'max:100'],
            'tktt_priority' => ['nullable', 'string', 'max:30'],
            'tktt_category' => ['nullable', 'string', 'max:100'],
            'tktt_subject' => ['required', 'string', 'max:255'],
            'tktt_description' => ['nullable', 'string'],
            'tktt_channel' => ['nullable', 'string', 'max:20'],
            'tktt_source' => ['nullable', 'string', 'max:20'],
            'tktt_source_ref' => ['nullable', 'string', 'max:100'],
            'tktt_first_response_due_at' => ['nullable', 'date'],
            'tktt_resolution_due_at' => ['nullable', 'date'],
        ];
    }
}
