<?php

namespace App\Http\Requests\Api\V1;

use App\Models\NewsPost;
use Illuminate\Validation\Validator;

/** Create (POST, may carry the image as multipart) and partial update (PUT/PATCH, JSON) of a news post. */
class NewsPostRequest extends ApiFormRequest
{
    public function rules(): array
    {
        /** @var NewsPost|null $post */
        $post = $this->route('newsPost');
        $required = $post ? ['sometimes', 'required'] : ['required'];

        return [
            'title' => [...$required, 'string', 'max:200'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'content' => [...$required, 'string', 'max:50000'],
            'badge_text' => ['sometimes', 'nullable', 'string', 'max:50'],
            'badge_color' => ['sometimes', 'nullable', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail) {
                if (! in_array($value, NewsPost::BADGE_PRESETS, true) && ! preg_match(NewsPost::HEX_COLOR_REGEX, (string) $value)) {
                    $fail('The badge colour must be a preset ('.implode(', ', NewsPost::BADGE_PRESETS).') or a hex colour such as #D97706.');
                }
            }],
            'action_url' => ['sometimes', 'nullable', 'url:http,https', 'max:500'],
            'action_button_text' => ['sometimes', 'nullable', 'string', 'max:100'],
            'event_time' => ['sometimes', 'nullable', 'string', 'max:150'],
            'is_pinned' => ['sometimes', 'boolean'],
            'is_published' => ['sometimes', 'boolean'],
            'published_at' => ['sometimes', 'nullable', 'date'],
            // SVG is excluded on purpose: it can carry scripts and is served from our own origin.
            'image' => ['sometimes', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif', 'max:5120'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $post = $this->route('newsPost');
            $url = $this->has('action_url') ? $this->input('action_url') : $post?->action_url;
            $label = $this->has('action_button_text') ? $this->input('action_button_text') : $post?->action_button_text;

            if (filled($label) && blank($url)) {
                $v->errors()->add('action_url', 'A button label needs an action URL.');
            }
        });
    }
}
