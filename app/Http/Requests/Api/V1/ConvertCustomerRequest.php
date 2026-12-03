<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\OneProductPerPack;
use App\Rules\ValidateProductConfiguration;

class ConvertCustomerRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'product_ids' => ['sometimes', 'array', 'max:100', new OneProductPerPack],
            'product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
            // Exact configuration (plan, variants, modules, add-ons) of configurable products.
            'product_configurations' => ['sometimes', 'array', 'max:100', new ValidateProductConfiguration],
            'product_configurations.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'product_configurations.*.configuration' => ['required', 'array'],
            'note' => ['nullable', 'string', 'max:5000'],
            'won_stage_id' => ['nullable', 'integer', 'exists:sales_stages,id'],
            // Client quotas: Postes (PCs) and Dossiers (databases), only ever set by staff.
            'workstations_count' => ['required', 'integer', 'min:1', 'max:9999'],
            'dossiers_count' => ['required', 'integer', 'min:1', 'max:9999'],
        ];
    }
}
