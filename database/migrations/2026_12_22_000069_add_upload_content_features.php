<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upload Konten: format per platform (Reels, Feed, Story, posting langsung, atau draf TikTok),
 * komentar pertama Instagram dan Facebook, dan data media untuk cek format.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_schedule_plans', function (Blueprint $table) {
            $table->json('media_meta')->nullable()->after('images');
        });

        Schema::table('ai_schedule_slots', function (Blueprint $table) {
            $table->string('format', 12)->nullable()->after('platform');
            $table->text('first_comment')->nullable()->after('caption');
            $table->string('first_comment_status', 12)->nullable()->after('first_comment');
            $table->string('first_comment_error', 300)->nullable()->after('first_comment_status');
            $table->string('first_comment_id', 100)->nullable()->after('first_comment_error');
        });
    }

    public function down(): void
    {
        Schema::table('ai_schedule_slots', function (Blueprint $table) {
            $table->dropColumn(['format', 'first_comment', 'first_comment_status', 'first_comment_error', 'first_comment_id']);
        });
        Schema::table('ai_schedule_plans', function (Blueprint $table) {
            $table->dropColumn('media_meta');
        });
    }
};
