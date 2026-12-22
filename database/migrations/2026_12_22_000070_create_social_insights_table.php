<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Angka performa konten Instagram, Facebook, dan Threads dari API insights Meta.
 * Sengaja terpisah dari content_posts supaya hitungan TikTok di fitur lain tidak tercampur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_insights', function (Blueprint $table): void {
            $table->id();
            $table->string('platform', 20);
            $table->string('remote_id', 100);
            $table->foreignId('social_post_id')->nullable()->constrained('social_posts')->nullOnDelete();
            $table->foreignId('social_broadcast_id')->nullable()->constrained('social_broadcasts')->nullOnDelete();
            $table->string('format', 20)->nullable();
            $table->string('title', 200)->nullable();
            $table->string('url', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('views')->nullable();
            $table->unsignedBigInteger('reach')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('comments')->nullable();
            $table->unsignedBigInteger('shares')->nullable();
            $table->unsignedBigInteger('saves')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamps();

            $table->unique(['platform', 'remote_id']);
            $table->index(['platform', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_insights');
    }
};
