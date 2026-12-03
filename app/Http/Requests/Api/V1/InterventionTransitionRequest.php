<?php

namespace App\Http\Requests\Api\V1;

class InterventionTransitionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'status_id' => ['required', 'integer', 'exists:intervention_statuses,id'],
            'customer_message' => ['nullable', 'string', 'max:5000'],
            'customer_resolution' => ['sometimes', 'nullable', 'string', 'max:10000'],
            // Optional when completing / closing: consultation note and reusable details.
            'consultation_note' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'detail_ids' => ['sometimes', 'array', 'max:20'],
            'detail_ids.*' => ['integer', 'distinct', 'exists:intervention_details,id'],
        ];
    }
}
