<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analisis Link di AI Marketing: link video dari TikTok, Instagram, Facebook, YouTube,
 * Shopee, atau Threads dibedah AI. Satu baris untuk satu link.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('content_link_analyses')) {
            return;
        }

        Schema::create('content_link_analyses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('url', 500);
            $table->string('canonical_url', 500)->nullable();
            $table->string('platform', 20)->default('lainnya');
            $table->string('ownership', 10)->default('luar');
            $table->foreignId('content_post_id')->nullable()->constrained('content_posts')->nullOnDelete();
            $table->string('mode', 12)->nullable();
            $table->string('status', 16)->default('antre')->index();
            $table->string('title', 300)->nullable();
            $table->string('author', 120)->nullable();
            $table->string('cover_url', 1000)->nullable();
            $table->json('metrics')->nullable();
            $table->string('video_path')->nullable();
            $table->string('video_mime', 80)->nullable();
            $table->string('gemini_file_name', 120)->nullable();
            $table->string('gemini_file_uri')->nullable();
            $table->timestamp('gemini_file_expires_at')->nullable();
            $table->json('result')->nullable();
            $table->json('claims')->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('tokens')->default(0);
            $table->string('model', 80)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_link_analyses');
    }
};
