<?php

namespace App\Http\Resources\Api\V1;

use App\Models\NewsPost;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Website view of a live news post: no internal flags, no author. @mixin NewsPost */
class PublicNewsResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'excerpt' => self::excerpt($this->content),
            'content' => $this->content, // Markdown; the website renders it safely
            'badge_text' => $this->badge_text,
            'badge_color' => $this->badge_color,
            'image_url' => NewsPostResource::imageUrl($this->image_path),
            'action_url' => $this->action_url,
            'action_button_text' => $this->action_button_text,
            'event_time' => $this->event_time,
            'is_pinned' => $this->is_pinned,
            'published_at' => $this->iso($this->published_at ?? $this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }

    private static function excerpt(string $markdown): string
    {
        $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $markdown);   // links / images -> their label
        $text = preg_replace('/[#*_`>~|-]+/u', ' ', strip_tags((string) $text));

        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $text)), 160);
    }
}
