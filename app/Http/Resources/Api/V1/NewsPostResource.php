<?php

namespace App\Http\Resources\Api\V1;

use App\Models\NewsPost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Staff view of a news post. @mixin NewsPost */
class NewsPostResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'content' => $this->content,
            'badge_text' => $this->badge_text,
            'badge_color' => $this->badge_color,
            'image_path' => $this->image_path,
            'image_url' => self::imageUrl($this->image_path),
            'action_url' => $this->action_url,
            'action_button_text' => $this->action_button_text,
            'event_time' => $this->event_time,
            'is_pinned' => $this->is_pinned,
            'is_published' => $this->is_published,
            'published_at' => $this->iso($this->published_at),
            'is_live' => $this->is_published && ($this->published_at === null || $this->published_at->lte(now())),
            'created_by' => $this->created_by,
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }

    /** Absolute URL for an uploaded image; http(s) values are kept as they are. */
    public static function imageUrl(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        return preg_match('#^https?://#i', $path) ? $path : url(Storage::disk('public')->url($path));
    }
}
