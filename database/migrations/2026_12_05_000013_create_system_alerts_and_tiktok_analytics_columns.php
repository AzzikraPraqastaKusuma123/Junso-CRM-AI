<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel peringatan insiden real-time khusus Administrator (API gagal, webhook ditolak,
 * token kedaluwarsa, push stok gagal) serta kolom external_id pada live_sessions
 * dan content_posts agar sinkron otomatis TikTok Shop Analytics API bebas duplikat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('channel_id')->nullable()->constrained('channels')->nullOnDelete();
            $table->string('code', 80)->index();
            $table->string('severity', 16)->default('critical'); // critical | warning | info
            $table->string('title', 180);
            $table->text('message');
            $table->text('action_hint')->nullable();
            $table->string('action_url', 255)->nullable();
            $table->string('status', 16)->default('open')->index(); // open | resolved
            $table->unsignedInteger('occurrences')->default(1);
            $table->json('context')->nullable();
            $table->dateTime('first_occurred_at');
            $table->dateTime('last_occurred_at')->index();
            $table->dateTime('notified_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->string('resolution_note', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'severity', 'last_occurred_at'], 'sys_alerts_status_sev_last_idx');
            $table->index(['code', 'status'], 'sys_alerts_code_status_idx');
        });

        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->string('external_id', 120)->nullable()->after('platform');
            $table->unique(['platform', 'external_id'], 'live_sessions_platform_ext_unique');
        });

        Schema::table('content_posts', function (Blueprint $table): void {
            $table->string('external_id', 120)->nullable()->after('platform');
            $table->unique(['platform', 'external_id'], 'content_posts_platform_ext_unique');
        });
    }

    public function down(): void
    {
        Schema::table('content_posts', function (Blueprint $table): void {
            $table->dropUnique('content_posts_platform_ext_unique');
            $table->dropColumn('external_id');
        });

        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropUnique('live_sessions_platform_ext_unique');
            $table->dropColumn('external_id');
        });

        Schema::dropIfExists('system_alerts');
    }
};
