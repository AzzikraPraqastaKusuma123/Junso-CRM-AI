<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_tasks')) {
            return;
        }

        if (! Schema::hasColumn('daily_tasks', 'is_system_room')) {
            Schema::table('daily_tasks', function (Blueprint $table): void {
                $table->boolean('is_system_room')->default(false)->after('is_private')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('daily_tasks') && Schema::hasColumn('daily_tasks', 'is_system_room')) {
            Schema::table('daily_tasks', function (Blueprint $table): void {
                $table->dropIndex(['is_system_room']);
                $table->dropColumn('is_system_room');
            });
        }
    }
};
