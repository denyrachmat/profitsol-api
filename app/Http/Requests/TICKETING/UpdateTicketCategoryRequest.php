<?php

namespace App\Http\Requests\TICKETING;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTicketCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tktc_name' => ['sometimes', 'required', 'string', 'max:100'],
            'tktc_desc' => ['sometimes', 'nullable', 'string', 'max:500'],
            'tktc_is_active' => ['sometimes', 'boolean'],
            'queue_id' => ['sometimes', 'nullable', 'integer'],
            'default_assignee' => ['sometimes', 'nullable', 'string', 'max:100'],
            'web_amsm_id' => ['sometimes', 'nullable', 'integer'],
            'phone_amsm_id' => ['sometimes', 'nullable', 'integer'],
            'promasys_project_id' => ['sometimes', 'nullable', 'integer'],
            'promasys_stage_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
