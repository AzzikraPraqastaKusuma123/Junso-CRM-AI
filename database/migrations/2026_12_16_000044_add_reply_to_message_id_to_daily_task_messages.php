<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Balasan mengutip pesan tertentu (Quote Reply) di dalam chat NOT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->foreignId('reply_to_message_id')
                ->nullable()
                ->after('user_id')
                ->constrained('daily_task_messages')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reply_to_message_id');
        });
    }
};
