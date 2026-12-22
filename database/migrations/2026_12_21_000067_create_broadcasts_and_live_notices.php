<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal AI tahap 2: postingan foto, carousel, dan teks; pengumuman LIVE ke pengikut;
 * analisis video oleh Gemini sebelum caption ditulis; dan tanda lonceng posting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_schedule_plans', function (Blueprint $table) {
            $table->foreignId('content_planner_item_id')->nullable()->change();
            $table->string('title', 200)->nullable()->after('content_brief_id');
            $table->string('media_kind', 12)->default('video')->after('title');
            $table->json('images')->nullable()->after('media_kind');
            $table->string('status_message', 300)->nullable()->after('status');
            $table->text('video_summary')->nullable()->after('notes');
            $table->string('gemini_file_name', 120)->nullable();
            $table->text('gemini_file_uri')->nullable();
            $table->timestamp('gemini_file_expires_at')->nullable();
        });

        Schema::create('live_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('live_schedule_id')->unique()->constrained('live_schedules')->cascadeOnDelete();
            $table->string('status', 20)->default('draf');
            $table->json('drafts');
            $table->json('platforms');
            $table->string('poster_path', 255)->nullable();
            $table->string('ai_engine', 20)->default('template');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamps();
        });

        Schema::create('social_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->default('konten');
            $table->string('format', 12);
            $table->string('platform', 20);
            $table->string('title', 200)->nullable();
            $table->text('caption')->nullable();
            $table->json('images')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->json('tiktok_settings')->nullable();
            $table->string('external_id', 400)->nullable();
            $table->string('remote_post_id', 100)->nullable();
            $table->text('post_url')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('ai_schedule_slot_id')->nullable()->constrained('ai_schedule_slots')->nullOnDelete();
            $table->foreignId('live_notice_id')->nullable()->constrained('live_notices')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
        });

        Schema::table('ai_schedule_slots', function (Blueprint $table) {
            $table->foreignId('social_broadcast_id')->nullable()->after('social_post_id')->constrained('social_broadcasts')->nullOnDelete();
        });

        Schema::table('live_notices', function (Blueprint $table) {
            $table->json('wa_announcement_ids')->nullable()->after('poster_path');
        });

        Schema::create('posting_bells', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);
            $table->unsignedBigInteger('ref_id');
            $table->string('event', 20);
            $table->timestamp('created_at')->nullable();

            $table->unique(['source', 'ref_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_bells');
        Schema::table('ai_schedule_slots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('social_broadcast_id');
        });
        Schema::dropIfExists('social_broadcasts');
        Schema::dropIfExists('live_notices');
        Schema::table('ai_schedule_plans', function (Blueprint $table) {
            $table->dropColumn(['title', 'media_kind', 'images', 'status_message', 'video_summary', 'gemini_file_name', 'gemini_file_uri', 'gemini_file_expires_at']);
        });
    }
};
