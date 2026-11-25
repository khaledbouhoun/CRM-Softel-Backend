<?php

namespace App\Models;

use App\Casts\LocalDateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A news item / announcement shown on the public website. Content is Markdown. */
class NewsPost extends Model
{
    use HasFactory;

    /** Preset badge colours; badge_color may also be any #RGB / #RRGGBB hex value. */
    public const BADGE_PRESETS = ['primary', 'success', 'warning', 'danger', 'info', 'neutral'];

    public const HEX_COLOR_REGEX = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_pinned' => 'boolean',
            'is_published' => 'boolean',
            'published_at' => LocalDateTime::class,
        ];
    }

    /** Visible on the website: published and not scheduled for later. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_published', true)
            ->where(fn (Builder $q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()->format('Y-m-d H:i:s')));
    }

    /** Pinned first, then newest. */
    public function scopeFeedOrder(Builder $query): Builder
    {
        return $query->orderByDesc('is_pinned')
            ->orderByRaw('COALESCE(published_at, created_at) DESC')
            ->orderByDesc('id');
    }
}
