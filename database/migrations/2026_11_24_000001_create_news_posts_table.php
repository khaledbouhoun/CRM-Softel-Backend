<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Open-ended news / announcements published from the CRM to the website.
        // There is deliberately no "type" column: the badge, the optional event time and the
        // optional call-to-action describe any use (maintenance notice, milestone, survey link, promo...).
        Schema::create('news_posts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('slug', 220)->unique();
            $table->longText('content');                       // Markdown
            $table->string('badge_text', 50)->nullable();      // free-form label, any language
            $table->string('badge_color', 20)->nullable();     // preset name (primary|success|warning|danger|info|neutral) or #hex
            $table->string('image_path', 500)->nullable();     // path on the public disk, or an http(s) URL
            $table->string('action_url', 500)->nullable();     // e.g. a Google Form link
            $table->string('action_button_text', 100)->nullable();
            $table->string('event_time', 150)->nullable();     // free text: "اليوم من 16:00 إلى 17:00"
            $table->boolean('is_pinned')->default(false);
            $table->boolean('is_published')->default(true);
            $table->dateTime('published_at')->nullable();      // application-timezone local time; a future value schedules the post
            $table->string('created_by', 100)->nullable();
            $table->timestamps();

            $table->index(['is_published', 'is_pinned', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('news_posts');
    }
};
