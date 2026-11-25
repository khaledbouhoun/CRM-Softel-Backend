<?php

namespace App\Http\Requests\Api\V1;

class NewsPostImageRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return ['image' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif', 'max:5120']];
    }
}
