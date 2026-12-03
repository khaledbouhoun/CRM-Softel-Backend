<?php

namespace App\Http\Requests\Api\V1;

class AddCustomerQuotaRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:workstation,dossier'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
