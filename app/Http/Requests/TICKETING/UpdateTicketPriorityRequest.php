<?php

namespace App\Http\Requests\TICKETING;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTicketPriorityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tktp_name' => ['sometimes', 'required', 'string', 'max:100'],
            'tktp_order' => ['sometimes', 'integer', 'min:0'],
            'tktp_is_active' => ['sometimes', 'boolean'],
            'tktp_is_default' => ['sometimes', 'boolean'],
            'tktp_response_hours' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'tktp_resolution_hours' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'tktp_color' => ['sometimes', 'nullable', 'string', 'max:30'],
        ];
    }
}
