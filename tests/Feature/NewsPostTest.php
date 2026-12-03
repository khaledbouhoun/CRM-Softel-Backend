<?php

namespace Tests\Feature;

use App\Models\NewsPost;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NewsPostTest extends TestCase
{
    private const PUBLIC_API = '/api/public/v1';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function payload(array $over = []): array
    {
        return $over + ['title' => 'Planned maintenance', 'content' => 'The server will be **offline**.'];
    }

    public function test_staff_create_a_flexible_post_with_every_optional_part(): void
    {
        $response = $this->post(self::API.'/news', $this->payload([
            'badge_text' => 'تنبيه هام', 'badge_color' => 'warning', 'event_time' => 'اليوم من 16:00 إلى 17:00',
            'action_url' => 'https://forms.gle/abc', 'action_button_text' => 'املأ الاستبيان', 'is_pinned' => '1',
            'image' => UploadedFile::fake()->image('cover.png'),
        ]), ['Accept' => 'application/json', ...$this->staffHeaders('Samir')])->assertCreated();

        $response->assertJsonPath('data.slug', 'planned-maintenance')
            ->assertJsonPath('data.badge_text', 'تنبيه هام')
            ->assertJsonPath('data.event_time', 'اليوم من 16:00 إلى 17:00')
            ->assertJsonPath('data.is_pinned', true)
            ->assertJsonPath('data.is_published', true)
            ->assertJsonPath('data.is_live', true)
            ->assertJsonPath('data.created_by', 'Samir');

        $post = NewsPost::first();
        $this->assertNotNull($post->published_at);
        Storage::disk('public')->assertExists($post->image_path);
        $this->assertStringStartsWith('http', $response->json('data.image_url'));
    }

    public function test_a_plain_post_needs_only_a_title_and_content(): void
    {
        $this->postJson(self::API.'/news', $this->payload())->assertCreated()->assertJsonPath('data.badge_text', null);
        $this->postJson(self::API.'/news', ['title' => 'x'])->assertStatus(422)->assertJsonValidationErrors('content');
    }

    public function test_slugs_are_generated_and_kept_unique(): void
    {
        $this->postJson(self::API.'/news', $this->payload())->assertJsonPath('data.slug', 'planned-maintenance');
        $this->postJson(self::API.'/news', $this->payload())->assertJsonPath('data.slug', 'planned-maintenance-2');
        $this->postJson(self::API.'/news', $this->payload(['title' => 'تحديث جديد']))->assertCreated();
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', NewsPost::latest('id')->first()->slug);
    }

    public function test_validation(): void
    {
        $this->postJson(self::API.'/news', $this->payload(['badge_color' => 'purple']))->assertStatus(422)->assertJsonValidationErrors('badge_color');
        $this->postJson(self::API.'/news', $this->payload(['badge_color' => '#D97706']))->assertCreated();
        $this->postJson(self::API.'/news', $this->payload(['action_url' => 'javascript:alert(1)']))->assertStatus(422)->assertJsonValidationErrors('action_url');
        $this->postJson(self::API.'/news', $this->payload(['action_button_text' => 'Open']))->assertStatus(422)->assertJsonValidationErrors('action_url');
        $this->post(self::API.'/news', $this->payload(['image' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml')]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image');
    }

    public function test_update_is_partial_and_publishing_sets_the_date(): void
    {
        $post = NewsPost::factory()->draft()->create(['published_at' => null]);

        $this->patchJson(self::API.'/news/'.$post->id, ['is_pinned' => true])->assertOk()->assertJsonPath('data.title', $post->title);
        $this->assertNull($post->fresh()->published_at);

        $this->patchJson(self::API.'/news/'.$post->id, ['is_published' => true])->assertOk();
        $this->assertNotNull($post->fresh()->published_at);

        $this->putJson(self::API.'/news/'.$post->id, ['event_time' => null])->assertOk();
    }

    public function test_image_can_be_replaced_removed_and_is_deleted_with_the_post(): void
    {
        $post = NewsPost::factory()->create();
        $this->post(self::API.'/news/'.$post->id.'/image', ['image' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertOk();
        $first = $post->fresh()->image_path;
        Storage::disk('public')->assertExists($first);

        $this->post(self::API.'/news/'.$post->id.'/image', ['image' => UploadedFile::fake()->image('b.jpg')], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('public')->assertMissing($first);
        $second = $post->fresh()->image_path;

        $this->deleteJson(self::API.'/news/'.$post->id.'/image')->assertOk()->assertJsonPath('data.image_url', null);
        Storage::disk('public')->assertMissing($second);

        $this->post(self::API.'/news/'.$post->id.'/image', ['image' => UploadedFile::fake()->image('c.jpg')], ['Accept' => 'application/json']);
        $path = $post->fresh()->image_path;
        $this->deleteJson(self::API.'/news/'.$post->id)->assertOk();
        $this->assertDatabaseMissing('news_posts', ['id' => $post->id]);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_staff_list_filters_and_orders_pinned_first(): void
    {
        NewsPost::factory()->create(['title' => 'Older', 'published_at' => now()->subDays(2)]);
        NewsPost::factory()->pinned()->create(['title' => 'Pinned one', 'published_at' => now()->subDays(5)]);
        NewsPost::factory()->draft()->create(['title' => 'Hidden draft', 'badge_text' => 'استبيان']);

        $this->getJson(self::API.'/news')->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.title', 'Pinned one');
        $this->getJson(self::API.'/news?is_published=0')->assertJsonPath('meta.total', 1);
        $this->getJson(self::API.'/news?search=Older')->assertJsonPath('meta.total', 1);
        $this->getJson(self::API.'/news?badge='.urlencode('استبيان'))->assertJsonPath('meta.total', 1);
        $this->getJson(self::API.'/news?is_pinned=1')->assertJsonPath('meta.total', 1);
    }

    public function test_public_feed_shows_only_live_posts_pinned_first_then_newest(): void
    {
        NewsPost::factory()->create(['title' => 'Old', 'published_at' => now()->subDays(3)]);
        NewsPost::factory()->create(['title' => 'New', 'published_at' => now()->subHour()]);
        NewsPost::factory()->pinned()->create(['title' => 'Pinned', 'published_at' => now()->subDays(9)]);
        NewsPost::factory()->draft()->create(['title' => 'Draft']);
        NewsPost::factory()->create(['title' => 'Scheduled', 'published_at' => now()->addDay()]);

        $response = $this->getJson(self::PUBLIC_API.'/news')->assertOk()->assertHeader('Cache-Control');

        $this->assertSame(['Pinned', 'New', 'Old'], collect($response->json('data'))->pluck('title')->all());
        $this->assertArrayNotHasKey('is_published', $response->json('data.0'));
        $this->assertArrayNotHasKey('created_by', $response->json('data.0'));
    }

    public function test_public_single_post_by_slug_hides_unpublished_ones(): void
    {
        $live = NewsPost::factory()->create(['title' => 'Live post', 'slug' => 'live-post', 'content' => '# Hello **world**']);
        NewsPost::factory()->draft()->create(['slug' => 'secret-draft']);
        NewsPost::factory()->create(['slug' => 'later', 'published_at' => now()->addDay()]);

        $this->getJson(self::PUBLIC_API.'/news/live-post')->assertOk()->assertJsonPath('data.id', $live->id)->assertJsonPath('data.excerpt', 'Hello world');
        $this->getJson(self::PUBLIC_API.'/news/secret-draft')->assertNotFound();
        $this->getJson(self::PUBLIC_API.'/news/later')->assertNotFound();
        $this->getJson(self::PUBLIC_API.'/news/missing')->assertNotFound();
    }
}
