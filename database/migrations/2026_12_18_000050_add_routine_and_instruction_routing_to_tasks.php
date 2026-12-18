<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->boolean('is_daily_routine')->default(false)->after('is_system_room');
            $table->index('is_daily_routine');
        });

        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('routed_task_id')->nullable()->after('reply_to_message_id');
            $table->string('routed_scope', 20)->nullable()->after('routed_task_id');
            $table->string('routed_category', 40)->nullable()->after('routed_scope');
            $table->index('routed_task_id');
        });
    }

    public function down(): void
    {
        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->dropIndex(['routed_task_id']);
            $table->dropColumn(['routed_task_id', 'routed_scope', 'routed_category']);
        });

        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->dropIndex(['is_daily_routine']);
            $table->dropColumn('is_daily_routine');
        });
    }
};
