<?php

namespace App\Http\Requests\TICKETING;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTicketMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tktm_body' => ['required', 'string'],
            'tktm_visibility' => ['nullable', 'string', Rule::in(['public', 'internal_note'])],
            'tktm_channel' => ['nullable', 'string', 'max:20'],
            'tktm_external_message_id' => ['nullable', 'string', 'max:255'],
        ];
    }
}
