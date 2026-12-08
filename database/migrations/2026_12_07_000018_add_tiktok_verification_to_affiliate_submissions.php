<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_submissions', function (Blueprint $table): void {
            $table->string('tiktok_verify_status', 32)->default('pending')->index()->after('tiktok_username');
            $table->string('tiktok_creator_id', 120)->nullable()->after('tiktok_verify_status');
            $table->string('tiktok_nickname', 150)->nullable()->after('tiktok_creator_id');
            $table->string('tiktok_avatar_url', 500)->nullable()->after('tiktok_nickname');
            $table->unsignedTinyInteger('tiktok_creator_level')->nullable()->after('tiktok_avatar_url');
            $table->unsignedBigInteger('tiktok_followers')->nullable()->after('tiktok_creator_level');
            $table->unsignedBigInteger('tiktok_avg_video_views')->nullable()->after('tiktok_followers');
            $table->unsignedBigInteger('tiktok_avg_live_views')->nullable()->after('tiktok_avg_video_views');
            $table->unsignedBigInteger('tiktok_creator_gmv')->nullable()->after('tiktok_avg_live_views');
            $table->string('tiktok_verify_note', 255)->nullable()->after('tiktok_creator_gmv');
            $table->timestamp('tiktok_verified_at')->nullable()->after('tiktok_verify_note');
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_submissions', function (Blueprint $table): void {
            $table->dropColumn([
                'tiktok_verify_status',
                'tiktok_creator_id',
                'tiktok_nickname',
                'tiktok_avatar_url',
                'tiktok_creator_level',
                'tiktok_followers',
                'tiktok_avg_video_views',
                'tiktok_avg_live_views',
                'tiktok_creator_gmv',
                'tiktok_verify_note',
                'tiktok_verified_at',
            ]);
        });
    }
};
