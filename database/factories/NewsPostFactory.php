<?php

namespace Database\Factories;

use App\Models\NewsPost;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<NewsPost> */
class NewsPostFactory extends Factory
{
    protected $model = NewsPost::class;

    public function definition(): array
    {
        $title = 'News '.$this->faker->unique()->numerify('####');

        return [
            'title' => $title,
            'slug' => Str::slug($title),
            'content' => $this->faker->paragraph(),
            'is_pinned' => false,
            'is_published' => true,
            'published_at' => now()->subHour(),
        ];
    }

    public function draft(): static
    {
        return $this->state(['is_published' => false]);
    }

    public function pinned(): static
    {
        return $this->state(['is_pinned' => true]);
    }
}
