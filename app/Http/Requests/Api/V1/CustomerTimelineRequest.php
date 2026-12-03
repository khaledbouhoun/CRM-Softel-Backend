<?php

namespace App\Http\Requests\Api\V1;

use App\Models\CustomerEvent;
use Illuminate\Validation\Rule;

class CustomerTimelineRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'category' => ['sometimes', 'nullable', Rule::in(CustomerEvent::CATEGORIES)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
