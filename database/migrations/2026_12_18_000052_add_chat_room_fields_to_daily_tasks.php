<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_tasks')) {
            return;
        }

        Schema::table('daily_tasks', function (Blueprint $table): void {
            if (! Schema::hasColumn('daily_tasks', 'room_kind')) {
                $table->string('room_kind', 20)->default('task')->after('is_system_room')->index();
            }
            if (! Schema::hasColumn('daily_tasks', 'direct_key')) {
                $table->string('direct_key', 64)->nullable()->after('room_kind')->unique();
            }
        });

        DB::table('daily_tasks')
            ->where('is_system_room', true)
            ->update(['room_kind' => 'system']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('daily_tasks')) {
            return;
        }

        Schema::table('daily_tasks', function (Blueprint $table): void {
            if (Schema::hasColumn('daily_tasks', 'direct_key')) {
                $table->dropUnique(['direct_key']);
                $table->dropColumn('direct_key');
            }
            if (Schema::hasColumn('daily_tasks', 'room_kind')) {
                $table->dropIndex(['room_kind']);
                $table->dropColumn('room_kind');
            }
        });
    }
};
