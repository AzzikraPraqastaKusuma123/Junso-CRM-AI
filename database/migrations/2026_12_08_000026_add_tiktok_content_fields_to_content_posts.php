<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Konten TikTok biasa (bukan hanya TikTok Shop) dari TikTok Display API.
 * - from_tiktok_content: video ini ada di akun TikTok yang disambungkan (video.list)
 * - cover_url: gambar sampul dari TikTok
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_posts', function (Blueprint $table): void {
            $table->boolean('from_tiktok_content')->default(false)->after('account_type');
            $table->string('cover_url', 1000)->nullable()->after('url');
        });
    }

    public function down(): void
    {
        Schema::table('content_posts', function (Blueprint $table): void {
            $table->dropColumn(['from_tiktok_content', 'cover_url']);
        });
    }
};
