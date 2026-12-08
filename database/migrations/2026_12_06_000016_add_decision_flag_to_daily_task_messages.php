<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tandai pesan chat NOT sebagai "Keputusan penting".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->boolean('is_decision')->default(false)->after('is_daily_note');
            $table->foreignId('decision_marked_by')->nullable()->after('is_decision')->constrained('users')->nullOnDelete();
            $table->timestamp('decision_marked_at')->nullable()->after('decision_marked_by');
        });
    }

    public function down(): void
    {
        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('decision_marked_by');
            $table->dropColumn(['is_decision', 'decision_marked_at']);
        });
    }
};
