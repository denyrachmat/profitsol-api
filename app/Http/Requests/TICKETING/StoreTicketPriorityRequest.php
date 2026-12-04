<?php

namespace App\Http\Requests\TICKETING;

use Illuminate\Foundation\Http\FormRequest;

class StoreTicketPriorityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tktp_code' => ['required', 'string', 'max:30', 'alpha_dash'],
            'tktp_name' => ['required', 'string', 'max:100'],
            'tktp_order' => ['nullable', 'integer', 'min:0'],
            'tktp_is_active' => ['nullable', 'boolean'],
            'tktp_is_default' => ['nullable', 'boolean'],
            'tktp_response_hours' => ['nullable', 'integer', 'min:0'],
            'tktp_resolution_hours' => ['nullable', 'integer', 'min:0'],
            'tktp_color' => ['nullable', 'string', 'max:30'],
        ];
    }
}
