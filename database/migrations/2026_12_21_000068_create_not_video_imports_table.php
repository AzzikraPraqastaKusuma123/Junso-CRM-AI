<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Video yang dikirim di grup NOT "Konten Video Baru" lalu dijadikan draf Content Planner, satu kali per pesan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('not_video_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('daily_task_message_id')->unique()->constrained('daily_task_messages')->cascadeOnDelete();
            $table->foreignId('daily_task_id')->constrained('daily_tasks')->cascadeOnDelete();
            $table->foreignId('content_planner_item_id')->nullable()->constrained('content_planner_items')->nullOnDelete();
            $table->string('status', 16);
            $table->string('error', 500)->nullable();
            $table->timestamp('posted_back_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('not_video_imports');
    }
};
