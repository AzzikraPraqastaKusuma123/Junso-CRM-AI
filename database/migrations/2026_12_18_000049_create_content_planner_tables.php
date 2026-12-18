<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal Konten & Content Planner di NOT (mengikuti struktur Kalender Posting & Content Planner):
 * Semua staf di NOT bisa melihat seluruh jadwal dan brief, sedangkan membuat/mengubah/menghapus
 * dibatasi untuk Owner atau Karyawan yang diberi izin Administrator (content_planner.manage).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_planner_items', function (Blueprint $table): void {
            $table->id();
            $table->date('post_date')->nullable();
            $table->date('work_date')->nullable();
            $table->string('creator_name', 80)->nullable();
            $table->string('title', 200);
            $table->json('products')->nullable();
            $table->json('platforms')->nullable();
            $table->json('content_pillars')->nullable();
            $table->string('content_type', 32)->default('REEL');
            $table->text('hook')->nullable();
            $table->text('key_message')->nullable();
            $table->text('cta')->nullable();
            $table->longText('script_text')->nullable();
            $table->text('visual_reference')->nullable();
            $table->longText('voice_over')->nullable();
            $table->text('asset_needed')->nullable();
            $table->string('approval_status', 32)->nullable();
            $table->text('revision_notes')->nullable();
            $table->text('caption')->nullable();
            $table->text('video_link')->nullable();
            $table->text('post_link')->nullable();
            $table->string('status', 32)->default('SCHEDULED');
            $table->text('note')->nullable();
            $table->string('source_sheet', 40)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index('post_date');
            $table->index('work_date');
            $table->index('creator_name');
            $table->index('status');
            $table->index('approval_status');
        });

        Schema::create('content_planner_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('content_planner_item_id')->nullable();
            $table->string('action', 24);
            $table->string('summary', 255);
            $table->date('affected_date')->nullable();
            $table->timestamps();

            $table->index('content_planner_item_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_planner_logs');
        Schema::dropIfExists('content_planner_items');
    }
};
