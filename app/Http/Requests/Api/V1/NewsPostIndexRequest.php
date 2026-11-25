<?php

namespace App\Http\Requests\Api\V1;

/** Filters for the staff news list. */
class NewsPostIndexRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return $this->paginationRules() + [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_published' => ['sometimes', 'boolean'],
            'is_pinned' => ['sometimes', 'boolean'],
            'badge' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
