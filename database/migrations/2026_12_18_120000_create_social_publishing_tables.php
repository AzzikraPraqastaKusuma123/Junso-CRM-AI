<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Posting otomatis dari Content Planner ke Instagram, Facebook, dan TikTok
 * pada jam yang berbeda-beda per platform.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_planner_videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_planner_item_id')->unique()->constrained('content_planner_items')->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('original_name', 191);
            $table->string('mime', 80);
            $table->unsignedBigInteger('size');
            $table->decimal('duration_seconds', 8, 2)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_planner_item_id')->constrained('content_planner_items')->cascadeOnDelete();
            $table->string('platform', 20);
            $table->timestamp('scheduled_at');
            $table->text('caption')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->json('tiktok_settings')->nullable();
            $table->string('external_id', 100)->nullable();
            $table->string('remote_post_id', 100)->nullable();
            $table->text('post_url')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
            $table->index(['platform', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('content_planner_videos');
    }
};
