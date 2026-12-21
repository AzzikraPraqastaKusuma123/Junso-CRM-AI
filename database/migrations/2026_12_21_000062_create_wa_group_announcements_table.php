<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_group_announcements')) {
            return;
        }

        Schema::create('wa_group_announcements', function (Blueprint $table): void {
            $table->id();
            // Kosong berarti dikirim ke semua grup yang sudah disetujui.
            $table->foreignId('wa_group_session_id')->nullable()->constrained('wa_group_sessions')->cascadeOnDelete();
            $table->text('body');
            $table->timestamp('send_at')->index();
            $table->string('status', 16)->default('scheduled')->index(); // scheduled | sent | failed | cancelled
            $table->timestamp('sent_at')->nullable();
            $table->json('result')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_group_announcements');
    }
};
