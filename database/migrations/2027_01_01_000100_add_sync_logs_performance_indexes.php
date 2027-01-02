<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sync_logs')) {
            Schema::table('sync_logs', function (Blueprint $table): void {
                $table->index('created_at', 'sync_logs_created_at_index');
                $table->index(['topic', 'status', 'created_at'], 'sync_logs_topic_status_created_at_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sync_logs')) {
            Schema::table('sync_logs', function (Blueprint $table): void {
                $table->dropIndex('sync_logs_created_at_index');
                $table->dropIndex('sync_logs_topic_status_created_at_index');
            });
        }
    }
};
