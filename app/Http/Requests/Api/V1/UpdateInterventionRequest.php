<?php

namespace App\Http\Requests\Api\V1;

class UpdateInterventionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'intervention_priority_id' => ['sometimes', 'nullable', 'integer', 'exists:intervention_priorities,id'],
            'assigned_employee' => ['sometimes', 'nullable', 'string', 'max:100'],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'title' => ['sometimes', 'string', 'max:200'],
            'is_published' => ['sometimes', 'boolean'],
            'allow_customer_chat' => ['sometimes', 'boolean'],
            'customer_resolution' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'consultation_note' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'detail_ids' => ['sometimes', 'array', 'max:20'],
            'detail_ids.*' => ['integer', 'distinct', 'exists:intervention_details,id'],
        ];
    }
}
