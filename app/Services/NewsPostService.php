<?php

namespace App\Services;

use App\Models\NewsPost;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class NewsPostService
{
    private const FIELDS = [
        'title', 'slug', 'content', 'badge_text', 'badge_color', 'action_url', 'action_button_text',
        'event_time', 'is_pinned', 'is_published', 'published_at',
    ];

    /** Images are public (the website shows them), unlike installers and receipts. */
    public const DISK = 'public';

    public function create(array $data, ?UploadedFile $image, ?string $by): NewsPost
    {
        return DB::transaction(function () use ($data, $image, $by) {
            $values = Arr::only($data, self::FIELDS);
            $values['slug'] = $this->uniqueSlug($values['slug'] ?? null, $values['title']);
            $values = $this->withPublishDate($values, null);

            $post = NewsPost::query()->create($values + ['created_by' => $by]);

            if ($image) {
                $this->attachImage($post, $image);
            }

            return $post->refresh();
        });
    }

    public function update(NewsPost $post, array $data): NewsPost
    {
        return DB::transaction(function () use ($post, $data) {
            $values = Arr::only($data, self::FIELDS);

            if (array_key_exists('slug', $values)) {
                $values['slug'] = $this->uniqueSlug($values['slug'], $post->title, $post->id);
            }

            $post->fill($this->withPublishDate($values, $post))->save();

            return $post->refresh();
        });
    }

    /** Replaces the image (the old file is removed). PUT cannot carry multipart, hence a dedicated call. */
    public function attachImage(NewsPost $post, UploadedFile $file): NewsPost
    {
        $old = $post->image_path;
        $path = $file->store('news/images', ['disk' => self::DISK]);

        $post->update(['image_path' => $path]);
        $this->deleteFile($old);

        return $post;
    }

    public function removeImage(NewsPost $post): NewsPost
    {
        $old = $post->image_path;
        $post->update(['image_path' => null]);
        $this->deleteFile($old);

        return $post;
    }

    public function delete(NewsPost $post): void
    {
        DB::transaction(function () use ($post) {
            $path = $post->image_path;
            $post->delete();
            $this->deleteFile($path);
        });
    }

    /** Publishing without an explicit date means "now"; unpublishing keeps the original date. */
    private function withPublishDate(array $values, ?NewsPost $existing): array
    {
        $publishing = $values['is_published'] ?? $existing?->is_published ?? true;
        $hasDate = array_key_exists('published_at', $values) ? filled($values['published_at']) : filled($existing?->published_at);

        if ($publishing && ! $hasDate) {
            $values['published_at'] = now();
        }

        return $values;
    }

    /** Latin slug (Arabic titles are transliterated by Str::slug); a numeric suffix keeps it unique. */
    private function uniqueSlug(?string $wanted, string $title, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($wanted ?: $title) ?: 'news', 200, '');
        $slug = $base;
        $i = 2;

        while (NewsPost::query()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    /** Uploaded files only: external http(s) image URLs are not ours to delete. */
    private function deleteFile(?string $path): void
    {
        if (filled($path) && ! preg_match('#^https?://#i', $path)) {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
