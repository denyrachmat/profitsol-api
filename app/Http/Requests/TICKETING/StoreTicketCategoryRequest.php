<?php

namespace App\Http\Requests\TICKETING;

use Illuminate\Foundation\Http\FormRequest;

class StoreTicketCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tktc_code' => ['required', 'string', 'max:50', 'alpha_dash'],
            'tktc_name' => ['required', 'string', 'max:100'],
            'tktc_desc' => ['nullable', 'string', 'max:500'],
            'tktc_is_active' => ['nullable', 'boolean'],
            'queue_id' => ['nullable', 'integer'],
            'default_assignee' => ['nullable', 'string', 'max:100'],
            'web_amsm_id' => ['nullable', 'integer'],
            'phone_amsm_id' => ['nullable', 'integer'],
            'promasys_project_id' => ['nullable', 'integer'],
            'promasys_stage_id' => ['nullable', 'integer'],
        ];
    }
}
