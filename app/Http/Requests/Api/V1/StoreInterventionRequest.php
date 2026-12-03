<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Validation\Rule;

class StoreInterventionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'intervention_type_id' => ['required', 'integer', 'exists:intervention_types,id'],
            'intervention_priority_id' => ['nullable', 'integer', 'exists:intervention_priorities,id'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'customer_ids' => ['sometimes', 'array', 'max:500'],
            'customer_ids.*' => ['integer', 'distinct', 'exists:prospects,id'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:10000'],
            'assigned_employee' => ['nullable', 'string', 'max:100'],
            'assigned_to_id' => ['sometimes', 'nullable', 'integer', Rule::exists('employees', 'id')->where('is_active', true)],
            'scheduled_at' => ['nullable', 'date'],
            'is_published' => ['sometimes', 'boolean'],
            'allow_customer_chat' => ['sometimes', 'boolean'],
            'customer_resolution' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'consultation_note' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'detail_ids' => ['sometimes', 'array', 'max:20'],
            'detail_ids.*' => ['integer', 'distinct', 'exists:intervention_details,id'],
        ];
    }
}
